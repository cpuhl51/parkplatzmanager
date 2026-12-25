<?php
// Schnittstelle der App. Aufruf: POST api.php?a=<aktion> mit JSON.
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/push.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $status = 200): never
{
    global $push;
    http_response_code($status);
    $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($status !== 200 || !$push?->pending()) {
        echo $body;
        exit;
    }
    // Erst antworten, dann Push senden: Niemand soll auf Google oder Apple warten.
    ignore_user_abort(true);
    ini_set('zlib.output_compression', '0');
    header('Content-Length: ' . strlen($body));
    echo $body;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
    try {
        $push->flush();
    } catch (Throwable $e) {
        error_log('Parkplatzmanager Push: ' . $e->getMessage());
    }
    exit;
}

/** Alle Benutzer eines Stellplatzes außer einer Person. */
function spotUsers(Db $db, int $spot, int $except): array
{
    return array_column($db->all('SELECT id FROM {users} WHERE spot_id=? AND id<>?', [$spot, $except]), 'id');
}

function spotLabel(Db $db, int $spot): string
{
    return (string)$db->val('SELECT label FROM {spots} WHERE id=?', [$spot]);
}

function id(array $in, string $k = 'id'): int
{
    $v = $in[$k] ?? null;
    if (!is_int($v) || $v < 1) {
        throw new ApiError('bad_input');
    }
    return $v;
}

function nowMin(): int
{
    return intdiv(time(), 60) * 60;
}

function parseTime(mixed $s, DateTimeZone $tz): DateTimeImmutable
{
    if ($s === 'now') {
        return (new DateTimeImmutable('@' . nowMin()))->setTimezone($tz);
    }
    $d = is_string($s) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $s, $tz) : false;
    $e = DateTimeImmutable::getLastErrors();
    if (!$d || ($e && $e['warning_count'] > 0)) {
        throw new ApiError('bad_period');
    }
    return $d;
}

/** Zeitraum aus start + end oder start + n + unit (h/d). */
function period(array $in, DateTimeZone $tz, int $maxDays): array
{
    $start = parseTime($in['start'] ?? null, $tz);
    if (isset($in['end'])) {
        $end = parseTime($in['end'], $tz);
    } else {
        $n = $in['n'] ?? null;
        if (!is_int($n) || $n < 1 || $n > 999) {
            throw new ApiError('bad_period');
        }
        $end = ($in['unit'] ?? '') === 'd'
            ? $start->modify("+$n day")
            : $start->setTimestamp($start->getTimestamp() + $n * 3600);
    }
    $s = max($start->getTimestamp(), nowMin());
    $e = $end->getTimestamp();
    if ($e <= $s) {
        throw new ApiError('bad_period');
    }
    if ($e - $s > $maxDays * 86400 + 7200) {
        throw new ApiError('too_long');
    }
    if ($s > time() + 366 * 86400) {
        throw new ApiError('too_far');
    }
    return [$s, $e];
}

function lockSpot(Db $db, int $spot): void
{
    if (!$db->val('SELECT id FROM {spots} WHERE id=? AND hidden=0 FOR UPDATE', [$spot])) {
        throw new ApiError('not_found', 404);
    }
}

function isBooked(Db $db, int $spot, int $s, int $e): bool
{
    return (bool)$db->val('SELECT id FROM {bookings} WHERE spot_id=? AND start_at<? AND end_at>? LIMIT 1', [$spot, $e, $s]);
}

/** Freigabe eintragen, überlappende und angrenzende werden zusammengefasst. */
function addRelease(Db $db, int $spot, int $s, int $e): void
{
    foreach ($db->all('SELECT id,start_at,end_at FROM {releases} WHERE spot_id=? AND start_at<=? AND end_at>=?', [$spot, $e, $s]) as $r) {
        $s = min($s, $r['start_at']);
        $e = max($e, $r['end_at']);
        $db->run('DELETE FROM {releases} WHERE id=?', [$r['id']]);
    }
    $db->run('INSERT INTO {releases} (spot_id,start_at,end_at) VALUES (?,?,?)', [$spot, $s, $e]);
}

function freeSpots(Db $db, array $me, int $s, int $e): array
{
    return $db->all(
        'SELECT s.id, s.label FROM {spots} s
         WHERE s.id<>? AND s.hidden=0 AND EXISTS (SELECT 1 FROM {releases} r WHERE r.spot_id=s.id AND r.start_at<=? AND r.end_at>=?)
         AND NOT EXISTS (SELECT 1 FROM {bookings} b WHERE b.spot_id=s.id AND b.start_at<? AND b.end_at>?)
         ORDER BY s.sort',
        [(int)$me['spot_id'], $s, $e, $e, $s]
    );
}

/** Laufende und künftige Buchungen stornieren; die Betroffenen bekommen einen Hinweis und eine Push-Nachricht. */
function cancelBookings(Db $db, int $spot, int $s, int $e): int
{
    global $push;
    $bs = $db->all('SELECT b.*,s.label FROM {bookings} b JOIN {spots} s ON s.id=b.spot_id WHERE b.spot_id=? AND b.start_at<? AND b.end_at>? AND b.end_at>?', [$spot, $e, $s, time()]);
    foreach ($bs as $b) {
        $db->run('INSERT INTO {notices} (user_id,label,start_at,end_at) VALUES (?,?,?,?)', [$b['user_id'], $b['label'], $b['start_at'], $b['end_at']]);
        $db->run('DELETE FROM {bookings} WHERE id=?', [$b['id']]);
        $push->add([$b['user_id']], 'cancelled', ['s' => $b['label']], $b['start_at'], $b['end_at'], '#home', 'b' . $b['id']);
    }
    return count($bs);
}

/** Alles zu einem Stellplatz löschen (Verkauf, letzter Benutzer weg). */
function clearSpot(Db $db, int $spot): void
{
    cancelBookings($db, $spot, 0, PHP_INT_MAX);
    $db->run('DELETE FROM {bookings} WHERE spot_id=?', [$spot]);
    $db->run('DELETE FROM {releases} WHERE spot_id=?', [$spot]);
    $db->run('UPDATE {requests} SET spot_id=NULL WHERE spot_id=?', [$spot]); // niemand mehr da: Anfrage geht an alle
}

function spotStates(Db $db, int $now): array
{
    $rel = $book = [];
    foreach ($db->all('SELECT spot_id,start_at,end_at FROM {releases} WHERE end_at>? ORDER BY start_at', [$now]) as $r) {
        $rel[$r['spot_id']][] = $r;
    }
    foreach ($db->all('SELECT b.spot_id,b.start_at,b.end_at,u.name FROM {bookings} b JOIN {users} u ON u.id=b.user_id WHERE b.end_at>? ORDER BY b.start_at', [$now]) as $b) {
        $book[$b['spot_id']][] = $b;
    }
    $used = array_flip(array_column($db->all('SELECT DISTINCT spot_id FROM {users} WHERE spot_id IS NOT NULL'), 'spot_id'));
    $out = [];
    foreach ($db->all('SELECT id,label,pos FROM {spots} WHERE hidden=0 ORDER BY sort') as $s) {
        $st = ['id' => $s['id'], 'label' => $s['label'], 'pos' => $s['pos'] === null ? null : json_decode($s['pos']), 'status' => 'unknown', 'until' => null, 'by' => null, 'from' => null, 'free' => [], 'busy' => array_map(fn($b) => [$b['start_at'], $b['end_at']], $book[$s['id']] ?? []), 'askable' => isset($used[$s['id']])];
        $bs = $book[$s['id']] ?? [];
        if ($bs && $bs[0]['start_at'] <= $now) {
            $st['status'] = 'busy';
            $st['until'] = $bs[0]['end_at'];
            $st['by'] = $bs[0]['name'];
        } else {
            foreach ($rel[$s['id']] ?? [] as $r) {
                if ($r['start_at'] <= $now) {
                    $st['status'] = 'free';
                    $st['until'] = $bs ? min($r['end_at'], $bs[0]['start_at']) : $r['end_at'];
                } else {
                    $st['from'] = $r['start_at'];
                }
                break;
            }
        }
        // Freie Zeiträume: Freigaben abzüglich Buchungen
        foreach ($rel[$s['id']] ?? [] as $r) {
            $from = $r['start_at'];
            foreach ($bs as $b) {
                if ($b['end_at'] <= $from || $b['start_at'] >= $r['end_at']) {
                    continue;
                }
                if ($b['start_at'] > $from) {
                    $st['free'][] = [$from, $b['start_at']];
                }
                $from = $b['end_at'];
            }
            if ($from < $r['end_at']) {
                $st['free'][] = [$from, $r['end_at']];
            }
        }
        $out[] = $st;
    }
    return $out;
}

function state(Db $db, array $me): array
{
    $now = time();
    $releases = [];
    if ($me['spot_id']) {
        $bs = $db->all('SELECT b.start_at,b.end_at,u.name FROM {bookings} b JOIN {users} u ON u.id=b.user_id WHERE b.spot_id=? AND b.end_at>? ORDER BY b.start_at', [$me['spot_id'], $now]);
        foreach ($db->all('SELECT id,start_at,end_at FROM {releases} WHERE spot_id=? AND end_at>? ORDER BY start_at', [$me['spot_id'], $now]) as $r) {
            $r['bookings'] = array_values(array_filter($bs, fn($b) => $b['start_at'] < $r['end_at'] && $b['end_at'] > $r['start_at']));
            $releases[] = $r;
        }
    }
    return [
        'plan' => $db->row('SELECT id AS v,w,h FROM {plan} LIMIT 1'),
        'spots' => spotStates($db, $now),
        'releases' => $releases,
        'notices' => $db->all('SELECT id,label,start_at,end_at FROM {notices} WHERE user_id=? ORDER BY start_at', [$me['id']]),
        'bookings' => $db->all('SELECT b.id,s.label,b.start_at,b.end_at,b.note FROM {bookings} b JOIN {spots} s ON s.id=b.spot_id WHERE b.user_id=? AND b.end_at>? ORDER BY b.start_at', [$me['id'], $now]),
        'requests' => $db->all('SELECT r.id,r.start_at,r.end_at,r.note,u.name,(r.user_id=?) AS mine,s.label AS spot FROM {requests} r JOIN {users} u ON u.id=r.user_id LEFT JOIN {spots} s ON s.id=r.spot_id WHERE r.end_at>? AND (r.spot_id IS NULL OR r.user_id=? OR r.spot_id=?) ORDER BY r.start_at', [$me['id'], $now, $me['id'], (int)$me['spot_id']]),
    ];
}

function adminState(Db $db): array
{
    return [
        'community' => $db->setting('community'),
        'contact' => $db->setting('contact'),
        'spots' => $db->all('SELECT id,label FROM {spots} WHERE hidden=0 ORDER BY sort'),
        'hidden' => array_column($db->all('SELECT label FROM {spots} WHERE hidden=1 ORDER BY sort'), 'label'),
        'users' => $db->all('SELECT u.id,u.name,u.spot_id,u.is_admin,EXISTS(SELECT 1 FROM {sessions} s WHERE s.user_id=u.id) AS active FROM {users} u ORDER BY u.name'),
    ];
}

function getUser(Db $db, int $id): array
{
    return $db->row('SELECT * FROM {users} WHERE id=? FOR UPDATE', [$id]) ?? throw new ApiError('not_found', 404);
}

function ensureAdminLeft(Db $db): void
{
    if ((int)$db->val('SELECT COUNT(*) FROM {users} WHERE is_admin=1') < 1) {
        throw new ApiError('last_admin');
    }
}

try {
    $c = config();
    if (!$c) {
        out(['error' => 'not_installed'], 503);
    }
    if (!isHttps() && !isLocal()) {
        out(['error' => 'https_required'], 403);
    }
    // Eigener Header: fremde Webseiten können ihn nicht mitsenden (Schutz vor CSRF).
    $a = (string)($_GET['a'] ?? '');
    $image = $a === 'plan' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'; // Bild: nur lesen, daher ohne Header
    if (!$image && (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_PARKAPP'] ?? '') !== '1')) {
        out(['error' => 'bad_input'], 400);
    }
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, $a === 'adm_plan' ? 4000000 : 20000), true);
    $in = is_array($in) ? $in : [];

    $db = new Db(connect($c), $c['prefix']);
    migrate($db);
    $tz = new DateTimeZone($c['timezone']);
    $push = new Push($db, $c['timezone']);
    $now = time();
    $cookie = 'parkapp_' . substr(hash('sha256', $c['prefix'] . $c['secret']), 0, 8);
    $cookieOpt = [
        'path' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/',
        'secure' => isHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];

    $token = $_COOKIE[$cookie] ?? '';
    $th = is_string($token) && $token !== '' ? hash('sha256', $token) : '';
    $me = $th === '' ? null : $db->row(
        'SELECT u.*, s.last_seen FROM {sessions} s JOIN {users} u ON u.id=s.user_id WHERE s.token_hash=? AND s.last_seen>?',
        [$th, $now - SESSION_DAYS * 86400]
    );
    if ($me && $me['last_seen'] < $now - 86400) {
        $db->run('UPDATE {sessions} SET last_seen=? WHERE token_hash=?', [$now, $th]);
        setcookie($cookie, $token, $cookieOpt + ['expires' => $now + SESSION_DAYS * 86400]);
    }

    // Aufräumen: Datensparsamkeit, höchstens einmal pro Stunde.
    if ((int)$db->setting('cleaned', '0') < $now - 3600) {
        $db->setSetting('cleaned', (string)$now);
        $old = $now - KEEP_DAYS * 86400;
        foreach (['releases', 'bookings', 'requests', 'notices'] as $t) {
            $db->run("DELETE FROM {{$t}} WHERE end_at<?", [$old]);
        }
        $db->run('DELETE FROM {codes} WHERE expires_at<? OR uses_left<1', [$now]);
        $db->run('DELETE FROM {sessions} WHERE last_seen<?', [$now - SESSION_DAYS * 86400]);
        $db->run('DELETE FROM {attempts} WHERE at<?', [$now - 900]);
    }

    $base = fn(?array $u) => [
        'community' => $db->setting('community'),
        'contact' => $db->setting('contact'),
        'beta' => $c['channel'] === 'beta',
        'tz' => $c['timezone'],
        'now' => time(),
        'vapid' => $u ? $push->publicKey() : null,
        'me' => $u ? ['name' => $u['name'], 'admin' => (bool)$u['is_admin'], 'spot' => $u['spot_id'],
            'spotLabel' => $u['spot_id'] ? $db->val('SELECT label FROM {spots} WHERE id=?', [$u['spot_id']]) : null] : null,
    ];

    // --- ohne Anmeldung ---
    if ($a === 'state') {
        out($base($me) + ($me ? state($db, $me) : []));
    }
    if ($a === 'login') {
        $ip = checkAttempts($db, $c);
        $code = is_string($in['code'] ?? null) ? $in['code'] : '';
        $h = codeHash($c, $code);
        $ok = $db->run('UPDATE {codes} SET uses_left=uses_left-1 WHERE code_hash=? AND uses_left>0 AND expires_at>?', [$h, $now])->rowCount();
        if ($ok !== 1) {
            addAttempt($db, $ip);
            throw new ApiError('bad_code', 403);
        }
        $uid = $db->val('SELECT user_id FROM {codes} WHERE code_hash=?', [$h]);
        $new = bin2hex(random_bytes(32));
        $db->run('INSERT INTO {sessions} (token_hash,user_id,last_seen) VALUES (?,?,?)', [hash('sha256', $new), $uid, $now]);
        if ($th !== '') {
            $db->run('DELETE FROM {sessions} WHERE token_hash=?', [$th]);
        }
        setcookie($cookie, $new, $cookieOpt + ['expires' => $now + SESSION_DAYS * 86400]);
        out(['ok' => true]);
    }

    if (!$me) {
        throw new ApiError('login_required', 401);
    }

    if ($image) {
        $p = $db->row('SELECT mime,data FROM {plan} LIMIT 1') ?? throw new ApiError('not_found', 404);
        header('Content-Type: ' . $p['mime']);
        header('Cache-Control: private, max-age=2592000'); // neues Bild bekommt eine neue Adresse (v=)
        echo $p['data'];
        exit;
    }

    // --- Bewohner ---
    switch ($a) {
        case 'logout':
            $db->run('DELETE FROM {sessions} WHERE token_hash=?', [$th]);
            setcookie($cookie, '', $cookieOpt + ['expires' => 1]);
            out(['ok' => true]);

        case 'devicecode':
            out(['code' => $db->tx(fn() => newCode($db, $c, $me['id'], ($in['relogin'] ?? false) === true ? INVITE_DAYS : 1))]);

        case 'push_on': // Gerät für Nachrichten anmelden, gebunden an diese Anmeldung
            $end = is_string($in['endpoint'] ?? null) ? $in['endpoint'] : '';
            $key = is_string($in['p256dh'] ?? null) ? $in['p256dh'] : '';
            $auth = is_string($in['auth'] ?? null) ? $in['auth'] : '';
            if (!Push::available() || !Push::validSubscription($end, $key, $auth)) {
                throw new ApiError('push_service');
            }
            $db->tx(function () use ($db, $in, $th, $end, $key, $auth) {
                $db->run('DELETE FROM {subs} WHERE token_hash=?', [$th]);
                $db->run('REPLACE INTO {subs} (endpoint_hash,token_hash,endpoint,p256dh,auth,lang) VALUES (?,?,?,?,?,?)',
                    [hash('sha256', $end), $th, $end, $key, $auth, ($in['lang'] ?? '') === 'en' ? 'en' : 'de']);
            });
            out(['ok' => true]);

        case 'push_off':
            $db->run('DELETE FROM {subs} WHERE token_hash=?', [$th]);
            out(['ok' => true]);

        case 'push_test':
            $sub = $db->row('SELECT * FROM {subs} WHERE token_hash=?', [$th]) ?? throw new ApiError('push_gone');
            $code = $push->test($sub);
            if ($code === 404 || $code === 410) {
                throw new ApiError('push_gone');
            }
            if ($code < 200 || $code > 299) {
                throw new ApiError('push_send');
            }
            out(['ok' => true]);

        case 'release':
            if (!$me['spot_id']) {
                throw new ApiError('no_spot');
            }
            [$s, $e] = period($in, $tz, 366);
            $db->tx(function () use ($db, $me, $s, $e) {
                lockSpot($db, $me['spot_id']);
                addRelease($db, $me['spot_id'], $s, $e);
            });
            $push->add(spotUsers($db, $me['spot_id'], $me['id']), 'released', ['s' => spotLabel($db, $me['spot_id']), 'n' => $me['name']], $s, $e, '#mine', "f$s");
            out(['ok' => true]);

        case 'unrelease':
            $rid = id($in);
            $cancelled = $db->tx(function () use ($db, $push, $me, $rid) {
                lockSpot($db, (int)$me['spot_id']);
                $r = $db->row('SELECT * FROM {releases} WHERE id=? AND spot_id=?', [$rid, $me['spot_id']]) ?? throw new ApiError('not_found', 404);
                $db->run('DELETE FROM {releases} WHERE id=?', [$rid]);
                $push->add(spotUsers($db, $me['spot_id'], $me['id']), 'unreleased', ['s' => spotLabel($db, $me['spot_id']), 'n' => $me['name']], $r['start_at'], $r['end_at'], '#mine', 'f' . $r['start_at']);
                return cancelBookings($db, $me['spot_id'], $r['start_at'], $r['end_at']);
            });
            out(['ok' => true, 'cancelled' => $cancelled]);

        case 'noticeok':
            $db->run('DELETE FROM {notices} WHERE id=? AND user_id=?', [id($in), $me['id']]);
            out(['ok' => true]);

        case 'find':
            [$s, $e] = period($in, $tz, 31);
            out(['start' => $s, 'end' => $e, 'spots' => freeSpots($db, $me, $s, $e)]);

        case 'book':
            $spot = id($in, 'spot');
            [$s, $e] = period($in, $tz, 31);
            $bid = $db->tx(function () use ($db, $me, $spot, $s, $e) {
                lockSpot($db, $spot);
                if (!in_array($spot, array_column(freeSpots($db, $me, $s, $e), 'id'), true)) {
                    throw new ApiError('taken', 409);
                }
                $db->run('INSERT INTO {bookings} (spot_id,user_id,start_at,end_at) VALUES (?,?,?,?)', [$spot, $me['id'], $s, $e]);
                return $db->pdo->lastInsertId();
            });
            $push->add(spotUsers($db, $spot, $me['id']), 'booked', ['s' => spotLabel($db, $spot), 'n' => $me['name']], $s, $e, '#mine', "b$bid");
            out(['ok' => true]);

        case 'unbook':
            $b = $db->row('SELECT * FROM {bookings} WHERE id=? AND user_id=?', [id($in), $me['id']]);
            if (!$b || !$db->run('DELETE FROM {bookings} WHERE id=?', [$b['id']])->rowCount()) {
                throw new ApiError('not_found', 404);
            }
            if ($b['end_at'] > $now) {
                $push->add(spotUsers($db, $b['spot_id'], $me['id']), 'unbooked', ['s' => spotLabel($db, $b['spot_id']), 'n' => $me['name']], $b['start_at'], $b['end_at'], '#mine', 'b' . $b['id']);
            }
            out(['ok' => true]);

        case 'request':
            [$s, $e] = period($in, $tz, 31);
            if ((int)$db->val('SELECT COUNT(*) FROM {requests} WHERE user_id=? AND end_at>?', [$me['id'], $now]) >= 5) {
                throw new ApiError('too_many_requests');
            }
            $spot = ($in['spot'] ?? null) === null ? null : id($in, 'spot');
            if ($spot && ($spot === $me['spot_id'] || !$db->val('SELECT id FROM {users} WHERE spot_id=? LIMIT 1', [$spot]))) {
                throw new ApiError('not_found', 404);
            }
            $note = cleanText($in['note'] ?? '', 120);
            $db->run('INSERT INTO {requests} (user_id,spot_id,start_at,end_at,note) VALUES (?,?,?,?,?)', [$me['id'], $spot, $s, $e, $note]);
            $rid = (int)$db->pdo->lastInsertId();
            // An alle: nur wer einen Platz hat, der in dieser Zeit nicht schon vergeben ist.
            $to = $spot ? spotUsers($db, $spot, $me['id']) : array_column($db->all(
                'SELECT u.id FROM {users} u WHERE u.spot_id IS NOT NULL AND u.spot_id<>? AND u.id<>?
                 AND NOT EXISTS (SELECT 1 FROM {bookings} b WHERE b.spot_id=u.spot_id AND b.start_at<? AND b.end_at>?)',
                [(int)$me['spot_id'], $me['id'], $e, $s]
            ), 'id');
            $push->add($to, $spot ? 'requestone' : 'request', ['n' => $me['name'], 'm' => $note], $s, $e, "#give=$rid", "r$rid");
            // Bestätigung an die eigenen Geräte, damit man sieht, dass die Anfrage draußen ist.
            $push->add([$me['id']], $spot ? 'sentone' : 'sent', ['s' => $spot ? spotLabel($db, $spot) : ''], $s, $e, '#mine', "r$rid");
            out(['ok' => true]);

        case 'unrequest':
            $n = $db->run('DELETE FROM {requests} WHERE id=? AND user_id=?', [id($in), $me['id']])->rowCount();
            if (!$n) {
                throw new ApiError('not_found', 404);
            }
            out(['ok' => true]);

        case 'accept': // eigenen Platz für eine Anfrage freigeben und gleich buchen
            if (!$me['spot_id']) {
                throw new ApiError('no_spot');
            }
            $rid = id($in);
            $note = cleanText($in['note'] ?? '', 120);
            $db->tx(function () use ($db, $push, $me, $rid, $note) {
                lockSpot($db, $me['spot_id']);
                $r = $db->row('SELECT * FROM {requests} WHERE id=? FOR UPDATE', [$rid]);
                if (!$r || $r['end_at'] <= time() || ($r['spot_id'] && $r['spot_id'] !== $me['spot_id'])) {
                    throw new ApiError('request_gone', 409);
                }
                if ($r['user_id'] === $me['id']) {
                    throw new ApiError('bad_input');
                }
                $s = max($r['start_at'], nowMin());
                if (isBooked($db, $me['spot_id'], $s, $r['end_at'])) {
                    throw new ApiError('taken', 409);
                }
                addRelease($db, $me['spot_id'], $s, $r['end_at']);
                $db->run('INSERT INTO {bookings} (spot_id,user_id,start_at,end_at,note) VALUES (?,?,?,?,?)', [$me['spot_id'], $r['user_id'], $s, $r['end_at'], $note]);
                $tag = 'b' . $db->pdo->lastInsertId();
                $db->run('DELETE FROM {requests} WHERE id=?', [$rid]);
                $label = spotLabel($db, $me['spot_id']);
                $push->add([$r['user_id']], 'given', ['s' => $label, 'n' => $me['name'], 'm' => $note], $s, $r['end_at'], '#mine', $tag);
                $others = array_values(array_diff(spotUsers($db, $me['spot_id'], $me['id']), [$r['user_id']]));
                $push->add($others, 'booked', ['s' => $label, 'n' => (string)$db->val('SELECT name FROM {users} WHERE id=?', [$r['user_id']])], $s, $r['end_at'], '#mine', $tag);
            });
            out(['ok' => true]);
    }

    // --- Verwaltung ---
    if (!str_starts_with($a, 'adm_')) {
        throw new ApiError('bad_input');
    }
    if (!$me['is_admin']) {
        throw new ApiError('forbidden', 403);
    }
    $extra = [];
    switch ($a) {
        case 'adm_state':
            break;

        case 'adm_settings':
            $name = cleanText($in['community'] ?? '', 60);
            if ($name === '') {
                throw new ApiError('name_missing');
            }
            $count = $in['count'] ?? null;
            if (!is_int($count) || $count < 1 || $count > 200) {
                throw new ApiError('bad_count');
            }
            $db->tx(function () use ($db, $in, $name, $count) {
                $all = $db->all('SELECT id,sort,hidden FROM {spots} ORDER BY sort FOR UPDATE');
                $ids = array_column(array_filter($all, fn($s) => !$s['hidden']), 'id');
                $old = array_column(array_filter($all, fn($s) => $s['hidden']), 'id');
                foreach (array_slice($ids, $count) as $sid) {
                    if ($db->val('SELECT id FROM {users} WHERE spot_id=? LIMIT 1', [$sid])) {
                        throw new ApiError('spot_in_use');
                    }
                    clearSpot($db, $sid);
                    $db->run('UPDATE {spots} SET hidden=1 WHERE id=?', [$sid]);
                }
                // Mehr Plätze: zuerst die stillgelegten mit Name und Lage zurückholen, dann neue anlegen
                $more = max(0, $count - count($ids));
                foreach (array_slice($old, 0, $more) as $sid) {
                    $db->run('UPDATE {spots} SET hidden=0 WHERE id=?', [$sid]);
                }
                $sort = $all ? max(array_column($all, 'sort')) : 0;
                for ($i = count($old); $i < $more; $i++) {
                    $sort++;
                    $db->run('INSERT INTO {spots} (label,sort) VALUES (?,?)', ["Platz $sort", $sort]);
                }
                $db->setSetting('community', $name);
                $db->setSetting('contact', cleanText($in['contact'] ?? '', 200));
            });
            break;

        case 'adm_label':
            $label = cleanText($in['label'] ?? '', 40);
            if ($label === '') {
                throw new ApiError('name_missing');
            }
            $db->run('UPDATE {spots} SET label=? WHERE id=?', [$label, id($in)]);
            break;

        case 'adm_plan': // Bild (nur wenn neu) und Lage der Stellplätze
            $img = null;
            if (isset($in['image'])) {
                $data = is_string($in['image']) ? (string)base64_decode($in['image'], true) : '';
                $size = $data === '' ? false : @getimagesizefromstring($data);
                if (!$size || !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) || strlen($data) > 2500000 || max($size[0], $size[1]) > 4000) {
                    throw new ApiError('bad_image');
                }
                $img = [$size['mime'], $size[0], $size[1], $data];
            }
            $pos = [];
            foreach (is_array($in['pos'] ?? null) ? $in['pos'] : [] as $p) {
                $v = is_array($p) ? array_values(is_array($p['p'] ?? null) ? $p['p'] : []) : [];
                if (count($v) !== 4 || array_filter($v, fn($n) => !(is_int($n) || is_float($n)) || $n < 0 || $n > 1)) {
                    throw new ApiError('bad_input');
                }
                $pos[id($p)] = '[' . implode(',', array_map(fn($n) => sprintf('%.4F', $n), $v)) . ']'; // feste Länge, unabhängig von serialize_precision
            }
            $db->tx(function () use ($db, $img, $pos) {
                $was = $db->row('SELECT w,h FROM {plan} LIMIT 1');
                if ($img && $was && abs($was['w'] / $was['h'] / ($img[1] / $img[2]) - 1) > 0.02) {
                    $db->run('UPDATE {spots} SET pos=NULL WHERE hidden=1'); // anderes Format: alte Lage passt nicht mehr
                }
                if ($img) {
                    $db->run('DELETE FROM {plan}');
                    $db->run('INSERT INTO {plan} (id,mime,w,h,data) VALUES (?,?,?,?,?)', [random_int(1, 2000000000), ...$img]);
                } elseif (!$db->val('SELECT id FROM {plan} LIMIT 1')) {
                    throw new ApiError('bad_image');
                }
                $db->run('UPDATE {spots} SET pos=NULL WHERE hidden=0');
                foreach ($pos as $sid => $p) {
                    $db->run('UPDATE {spots} SET pos=? WHERE id=? AND hidden=0', [$p, $sid]);
                }
            });
            break;

        case 'adm_plandel':
            $db->tx(function () use ($db) {
                $db->run('DELETE FROM {plan}');
                $db->run('UPDATE {spots} SET pos=NULL');
            });
            break;

        case 'adm_useradd':
            $name = cleanText($in['name'] ?? '', 60);
            if ($name === '') {
                throw new ApiError('name_missing');
            }
            $spot = ($in['spot'] ?? null) === null ? null : id($in, 'spot');
            $extra = $db->tx(function () use ($db, $c, $in, $name, $spot) {
                if ($spot) {
                    lockSpot($db, $spot);
                }
                $db->run('INSERT INTO {users} (name,spot_id,is_admin) VALUES (?,?,?)', [$name, $spot, ($in['admin'] ?? false) === true ? 1 : 0]);
                return ['code' => newCode($db, $c, (int)$db->pdo->lastInsertId()), 'name' => $name];
            });
            break;

        case 'adm_useredit': // Rolle und Stellplatz ändern
            $spot = ($in['spot'] ?? null) === null ? null : id($in, 'spot');
            $db->tx(function () use ($db, $in, $spot) {
                $u = getUser($db, id($in));
                if ($spot) {
                    lockSpot($db, $spot);
                }
                $db->run('UPDATE {users} SET is_admin=?, spot_id=? WHERE id=?', [($in['admin'] ?? false) === true ? 1 : 0, $spot, $u['id']]);
                ensureAdminLeft($db);
                if ($u['spot_id'] && $u['spot_id'] !== $spot && !$db->val('SELECT id FROM {users} WHERE spot_id=? LIMIT 1', [$u['spot_id']])) {
                    clearSpot($db, $u['spot_id']);
                }
            });
            break;

        case 'adm_code':
            $extra = $db->tx(function () use ($db, $c, $in) {
                $u = getUser($db, id($in));
                return ['code' => newCode($db, $c, $u['id']), 'name' => $u['name']];
            });
            break;

        case 'adm_userdel':
            $db->tx(function () use ($db, $in) {
                $u = getUser($db, id($in));
                $db->run('DELETE FROM {users} WHERE id=?', [$u['id']]); // Codes, Anmeldungen, Buchungen, Anfragen gehen mit
                ensureAdminLeft($db);
                if ($u['spot_id'] && !$db->val('SELECT id FROM {users} WHERE spot_id=? LIMIT 1', [$u['spot_id']])) {
                    clearSpot($db, $u['spot_id']);
                }
            });
            break;

        case 'adm_sold': // Verkauf: alle Benutzer des Platzes samt Daten löschen
            $db->tx(function () use ($db, $in) {
                $spot = id($in);
                lockSpot($db, $spot);
                $db->run('DELETE FROM {users} WHERE spot_id=?', [$spot]);
                ensureAdminLeft($db);
                clearSpot($db, $spot);
            });
            break;

        default:
            throw new ApiError('bad_input');
    }
    // Der Admin kann sich selbst entfernt oder herabgestuft haben.
    $still = $db->val('SELECT is_admin FROM {users} WHERE id=?', [$me['id']]);
    out($extra + ($still ? adminState($db) : ['gone' => true]));
} catch (ApiError $e) {
    out(['error' => $e->key], $e->status);
} catch (Throwable $e) {
    error_log('Parkplatzmanager: ' . $e->getMessage());
    out(['error' => 'server'], 500);
}
