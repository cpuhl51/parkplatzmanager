<?php
// Einrichtung (einmalig) und Notzugang für den Admin.
declare(strict_types=1);
if (!@filesize(__DIR__ . '/inc/lib.php')) {
    exit('inc/lib.php fehlt oder ist leer. Bitte noch einmal hochladen. / inc/lib.php is missing or empty. Please upload it again.');
}
require __DIR__ . '/inc/lib.php';
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");

$en = ($_GET['lang'] ?? '') === 'en';
$t = fn(string $de, string $eng): string => $en ? $eng : $de;
$h = fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES);
$p = fn(string $k, string $d = ''): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : $d;
$c = config();
$err = '';
$code = '';
$codeFor = '';
$isBeta = basename(__DIR__) === 'beta';
// Live neben einer eingerichteten Beta (Unterordner „beta“): deren Stammdaten können übernommen werden.
$betaConf = !$c && !$isBeta && is_file(__DIR__ . '/beta/inc/config.php') ? require __DIR__ . '/beta/inc/config.php' : null;
$betaConf = is_array($betaConf) && ($betaConf['db_pass'] ?? '') !== '' ? $betaConf : null;
$takeover = $betaConf && ($_GET['neu'] ?? '') !== '1';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$secure = isHttps() || isLocal();
// Abgebrochene Uploads hinterlassen oft leere Dateien.
$broken = array_filter(
    ['.htaccess', 'inc/.htaccess', 'inc/push.php', 'api.php', 'app.js', 'i18n.js', 'index.html', 'manifest.php', 'style.css', 'sw.js', 'version.json', 'datenschutz.html',
        'img/icon-192.png', 'img/icon-512.png', 'img/icon-maskable.png', 'img/apple-touch-icon.png', 'img/badge.png'],
    fn($f) => !is_file(__DIR__ . "/$f") || filesize(__DIR__ . "/$f") === 0
);

/** Code für den ersten Admin; legt einen an, falls keiner existiert. */
function adminCode(Db $db, array $c, string $name): string
{
    return $db->tx(function () use ($db, $c, $name) {
        $id = $db->val('SELECT id FROM {users} WHERE is_admin=1 ORDER BY id LIMIT 1');
        if (!$id) {
            $db->run('INSERT INTO {users} (name,is_admin) VALUES (?,1)', [$name]);
            $id = $db->pdo->lastInsertId();
        }
        return newCode($db, $c, (int)$id);
    });
}

if ($post && $secure && !$broken) {
    try {
        if ($c) {
            $db = new Db(connect($c), $c['prefix']);
            $ip = checkAttempts($db, $c);
            $pass = is_string($_POST['db_pass'] ?? null) ? $_POST['db_pass'] : '';
            if ($c['db_pass'] === '' || !hash_equals($c['db_pass'], $pass)) {
                addAttempt($db, $ip);
                $err = $t('Das Datenbank-Passwort stimmt nicht.', 'The database password is wrong.');
            } else {
                $code = adminCode($db, $c, 'Admin');
            }
        } else {
            $count = (int)$p('count');
            $new = [
                'db_host' => $p('db_host'), 'db_name' => $p('db_name'), 'db_user' => $p('db_user'),
                'db_pass' => is_string($_POST['db_pass'] ?? null) ? $_POST['db_pass'] : '',
                'prefix' => $p('prefix'), 'channel' => $p('channel') === 'live' ? 'live' : 'beta',
                'timezone' => $p('timezone'), 'secret' => bin2hex(random_bytes(32)),
            ];
            $community = cleanText($p('community'), 60);
            $admin = cleanText($p('admin'), 60);
            $from = null;
            if ($takeover) {
                $from = new Db(connect($betaConf), $betaConf['prefix']);
                $ip = checkAttempts($from, $betaConf);
                if (!hash_equals($betaConf['db_pass'], $new['db_pass'])) {
                    addAttempt($from, $ip);
                    $err = $t('Das Datenbank-Passwort stimmt nicht.', 'The database password is wrong.');
                } else {
                    migrate($from);
                    $new = ['prefix' => $betaConf['prefix'] === 'park_' ? 'parklive_' : 'park_', 'channel' => 'live', 'secret' => $new['secret']] + $betaConf;
                    [$community, $admin, $count] = [$from->setting('community', 'Parkplatz'), 'Admin', 1];
                }
            }
            if ($err !== '') {
                // Passwort falsch: nichts anlegen
            } elseif ($community === '' || $admin === '' || $count < 1 || $count > 200) {
                $err = $t('Bitte Name der Gemeinschaft, deinen Namen und 1 bis 200 Stellplätze angeben.', 'Please enter the community name, your name and 1 to 200 spaces.');
            } elseif (!preg_match('/^[a-z0-9_]{1,20}$/', $new['prefix'])) {
                $err = $t('Tabellen-Präfix: nur Kleinbuchstaben, Ziffern und _', 'Table prefix: only lowercase letters, digits and _');
            } elseif (!preg_match('/^[\w.:-]+$/', $new['db_host']) || !preg_match('/^[\w-]+$/', $new['db_name'])) {
                $err = $t('Datenbank-Server oder -Name enthält ungültige Zeichen.', 'Database host or name contains invalid characters.');
            } elseif (!in_array($new['timezone'], DateTimeZone::listIdentifiers(), true)) {
                $err = $t('Unbekannte Zeitzone.', 'Unknown time zone.');
            } else {
                try {
                    $pdo = connect($new);
                } catch (PDOException) {
                    $pdo = null;
                    $err = $t('Keine Verbindung zur Datenbank. Bitte Server, Name, Benutzer und Passwort prüfen.', 'Cannot connect to the database. Please check host, name, user and password.');
                }
                if ($pdo) {
                    $f = @fopen(CONFIG_FILE, 'x');
                    if (!$f) {
                        $err = $t('Der Ordner „inc“ ist nicht beschreibbar. Bitte im FTP-Programm Schreibrechte setzen.', 'The folder "inc" is not writable. Please set write permission in your FTP program.');
                    } else {
                        try {
                            $db = new Db($pdo, $new['prefix']);
                            createSchema($db);
                            if (!$db->val('SELECT id FROM {spots} LIMIT 1') && $from) {
                                $old = $betaConf['prefix']; // stammt aus der eigenen Konfiguration und ist dort geprüft
                                $db->tx(function () use ($db, $old, $community, $from) {
                                    $db->run("INSERT INTO {spots} (id,label,sort,pos,hidden) SELECT id,label,sort,pos,hidden FROM `{$old}spots`");
                                    $db->run("INSERT INTO {users} (id,spot_id,name,is_admin) SELECT id,spot_id,name,is_admin FROM `{$old}users`");
                                    $db->run("INSERT INTO {plan} (id,mime,w,h,data) SELECT id,mime,w,h,data FROM `{$old}plan`");
                                    $db->setSetting('community', $community);
                                    $db->setSetting('contact', $from->setting('contact'));
                                });
                            } elseif (!$db->val('SELECT id FROM {spots} LIMIT 1')) {
                                for ($i = 1; $i <= $count; $i++) {
                                    $db->run('INSERT INTO {spots} (label,sort) VALUES (?,?)', ["Platz $i", $i]);
                                }
                                $db->setSetting('community', $community);
                                $db->setSetting('contact', cleanText($p('contact'), 200));
                            }
                            $code = adminCode($db, $new, $admin);
                            fwrite($f, "<?php\n// Zugangsdaten: niemals weitergeben oder auf GitHub stellen.\nreturn " . var_export($new, true) . ";\n");
                            fclose($f);
                            @chmod(CONFIG_FILE, 0600);
                            if (function_exists('opcache_invalidate')) {
                                @opcache_invalidate(CONFIG_FILE, true);
                            }
                        } catch (Throwable $e) {
                            fclose($f);
                            unlink(CONFIG_FILE);
                            $code = '';
                            throw $e;
                        }
                    }
                }
            }
        }
    } catch (ApiError) {
        $err = $t('Zu viele Versuche. Bitte in 15 Minuten wieder probieren.', 'Too many attempts. Please try again in 15 minutes.');
    } catch (Throwable $e) {
        error_log('Parkplatzmanager Einrichtung: ' . $e->getMessage());
        $err = $t('Unerwarteter Fehler. Details stehen im Fehlerprotokoll des Servers.', 'Unexpected error. See the server error log for details.');
    }
}
if ($code !== '') {
    $codeFor = (string)$db->val('SELECT name FROM {users} WHERE is_admin=1 ORDER BY id LIMIT 1');
}
$field = function (string $name, string $label, string $default = '', string $hint = '', string $attr = 'required') use ($h, $p): void {
    $v = str_contains($attr, 'password') ? '' : $p($name, $default);
    echo '<label class="field"><span>' . $h($label) . '</span><input name="' . $name . '" value="' . $h($v) . '" ' . $attr . '>'
        . ($hint !== '' ? '<small>' . $h($hint) . '</small>' : '') . '</label>';
};
?>
<!doctype html>
<html lang="<?= $en ? 'en' : 'de' ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= $t('Parkplatzmanager einrichten', 'Set up Parkplatzmanager') ?></title><link rel="stylesheet" href="style.css">
</head>
<body><main class="page">
<p class="right"><a href="?lang=<?= $en ? 'de' : 'en' ?>"><?= $en ? 'Deutsch' : 'English' ?></a></p>
<h1><?= $c ? $t('Notzugang für den Admin', 'Admin recovery') : $t('Parkplatzmanager einrichten', 'Set up Parkplatzmanager') ?></h1>
<?php if ($err !== ''): ?><p class="notice bad" role="alert"><?= $h($err) ?></p><?php endif ?>
<?php if ($broken): ?>
<p class="notice bad" role="alert"><?= $t('Diese Dateien fehlen oder sind leer angekommen. Bitte noch einmal hochladen und die Seite neu laden:', 'These files are missing or arrived empty. Please upload them again and reload this page:') ?> <strong><?= $h(implode(', ', $broken)) ?></strong></p>
<?php elseif (!$secure): ?>
<p class="notice bad"><?= $t('Bitte diese Seite über https:// aufrufen. Dafür muss beim Hoster ein SSL-Zertifikat für die Adresse aktiv sein.', 'Please open this page via https://. Your host needs an active SSL certificate for this address.') ?></p>
<?php elseif (version_compare(PHP_VERSION, '8.1', '<') || !extension_loaded('pdo_mysql') || !extension_loaded('mbstring')): ?>
<p class="notice bad"><?= $t('Benötigt werden PHP 8.1 oder neuer sowie pdo_mysql und mbstring.', 'PHP 8.1 or newer with pdo_mysql and mbstring is required.') ?></p>
<?php elseif ($code !== ''): ?>
<p><?= $h($t('Fertig. Das ist der Anmeldecode für den Admin „' . $codeFor . '“. Er gilt 14 Tage für bis zu 5 Geräte und wird nur jetzt angezeigt.', 'Done. This is the sign-in code for the admin "' . $codeFor . '". It is valid for 14 days on up to 5 devices and is shown only now.')) ?></p>
<p class="code"><?= $h($code) ?></p>
<p><a class="btn primary" href="./#code=<?= $h($code) ?>"><?= $t('Zur App', 'Open the app') ?></a></p>
<?php elseif ($c): ?>
<p><?= $t('Die App ist bereits eingerichtet. Falls sich kein Admin mehr anmelden kann, gib das Datenbank-Passwort ein und du bekommst einen neuen Admin-Code.', 'The app is already set up. If no admin can sign in any more, enter the database password to get a new admin code.') ?></p>
<form method="post"><?php $field('db_pass', $t('Datenbank-Passwort', 'Database password'), '', '', 'type="password" autocomplete="off" required') ?>
<button class="btn primary"><?= $t('Neuen Admin-Code erstellen', 'Create new admin code') ?></button></form>
<?php elseif ($takeover): ?>
<p><?= $t('Neben dieser Adresse läuft schon eine Beta. Ihre Stellplätze, ihr Plan, ihre Benutzer und der Datenschutz-Kontakt werden in die Live-Version kopiert. Buchungen, Freigaben und Anfragen aus der Beta kommen nicht mit. Die Beta bleibt unverändert.', 'A beta is already running next to this address. Its spaces, map, users and privacy contact will be copied to the live version. Bookings, releases and requests from the beta are not copied. The beta stays unchanged.') ?></p>
<form method="post"><?php $field('db_pass', $t('Datenbank-Passwort', 'Database password'), '', $t('Dasselbe wie bei der Beta. Es steht dort in inc/config.php bei db_pass.', 'The same as for the beta. You find it there in inc/config.php at db_pass.'), 'type="password" autocomplete="off" required') ?>
<button class="btn primary"><?= $t('Live-Version einrichten', 'Set up the live version') ?></button></form>
<p><a href="?neu=1<?= $en ? '&amp;lang=en' : '' ?>"><?= $t('Lieber leer beginnen', 'Start empty instead') ?></a></p>
<?php else: ?>
<form method="post">
<h2><?= $t('Eure Gemeinschaft', 'Your community') ?></h2>
<?php
    $field('community', $t('Name der Gemeinschaft', 'Community name'), '', '', 'required maxlength="60"');
    $field('count', $t('Anzahl der Stellplätze', 'Number of parking spaces'), '6', $t('Später änderbar', 'Can be changed later'), 'type="number" min="1" max="200" required');
    $field('admin', $t('Dein Name (Admin)', 'Your name (admin)'), '', '', 'required maxlength="60"');
    $field('contact', $t('Kontakt für den Datenschutzhinweis', 'Contact for the privacy notice'), '', $t('Name und E-Mail. Wird auch ohne Anmeldung angezeigt.', 'Name and email. Visible without signing in.'), 'maxlength="200"');
    $field('timezone', $t('Zeitzone', 'Time zone'), 'Europe/Vienna');
?>
<h2><?= $t('Datenbank', 'Database') ?></h2>
<p><?= $t('Diese Angaben stehen in der Verwaltung deines Hosters bei der MySQL-Datenbank.', 'Your host shows these details next to the MySQL database.') ?></p>
<?php
    $field('db_host', 'Server (Host)', 'localhost');
    $field('db_name', $t('Datenbank-Name', 'Database name'), '', '', 'required autocomplete="off"');
    $field('db_user', $t('Datenbank-Benutzer', 'Database user'), '', '', 'required autocomplete="off"');
    $field('db_pass', $t('Datenbank-Passwort', 'Database password'), '', '', 'type="password" autocomplete="off"');
    $field('prefix', $t('Tabellen-Präfix', 'Table prefix'), $isBeta ? 'parkbeta_' : 'park_', $t('Beta und Live brauchen verschiedene Präfixe, z. B. parkbeta_ und park_', 'Beta and live need different prefixes, e.g. parkbeta_ and park_'));
?>
<label class="field"><span><?= $t('Fassung', 'Edition') ?></span><select name="channel">
<option value="beta"><?= $t('Beta (zum Testen)', 'Beta (for testing)') ?></option>
<option value="live"<?= $p('channel', $isBeta ? 'beta' : 'live') === 'live' ? ' selected' : '' ?>>Live</option></select></label>
<button class="btn primary"><?= $t('Einrichten', 'Set up') ?></button>
</form>
<?php endif ?>
</main></body></html>
