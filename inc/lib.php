<?php
// Gemeinsame Grundlagen: Konfiguration, Datenbank, Zeit, Codes.
declare(strict_types=1);

const CONFIG_FILE = __DIR__ . '/config.php';
const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // ohne 0/O, 1/I/L
const SCHEMA = 10;            // Stand der Datenbank-Struktur
const KEEP_DAYS = 30;          // vergangene Einträge danach löschen
const SESSION_DAYS = 180;      // ungenutzte Anmeldungen danach löschen
const INVITE_DAYS = 14;
const INVITE_USES = 5;         // iPhone: Safari und Home-Bildschirm zählen getrennt

final class ApiError extends Exception
{
    public function __construct(public string $key, public int $status = 400)
    {
        parent::__construct($key);
    }
}

function config(): ?array
{
    static $c = null;
    if ($c === null && is_file(CONFIG_FILE)) {
        $c = require CONFIG_FILE;
    }
    return is_array($c) ? $c : null;
}

function connect(array $c): PDO
{
    return new PDO(
        "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
        $c['db_user'],
        $c['db_pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

/** Führt SQL aus; {name} wird zum Tabellennamen mit Präfix. */
final class Db
{
    public function __construct(public PDO $pdo, private string $prefix)
    {
    }

    public function run(string $sql, array $args = []): PDOStatement
    {
        $sql = preg_replace_callback('/\{(\w+)\}/', fn($m) => "`{$this->prefix}{$m[1]}`", $sql);
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public function all(string $sql, array $args = []): array
    {
        return $this->run($sql, $args)->fetchAll();
    }

    public function row(string $sql, array $args = []): ?array
    {
        return $this->run($sql, $args)->fetch() ?: null;
    }

    public function val(string $sql, array $args = []): mixed
    {
        return $this->run($sql, $args)->fetchColumn();
    }

    public function tx(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function setting(string $k, string $default = ''): string
    {
        $v = $this->val('SELECT v FROM {settings} WHERE k=?', [$k]);
        return $v === false ? $default : (string)$v;
    }

    public function setSetting(string $k, string $v): void
    {
        $this->run('REPLACE INTO {settings} (k,v) VALUES (?,?)', [$k, $v]);
    }
}

function createSchema(Db $db): void
{
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        "CREATE TABLE IF NOT EXISTS {settings} (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) $t",
        "CREATE TABLE IF NOT EXISTS {spots} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(40) NOT NULL, sort INT NOT NULL) $t",
        "CREATE TABLE IF NOT EXISTS {users} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, spot_id INT UNSIGNED NULL, name VARCHAR(60) NOT NULL, is_admin TINYINT NOT NULL DEFAULT 0, KEY (spot_id), FOREIGN KEY (spot_id) REFERENCES {spots}(id)) $t",
        "CREATE TABLE IF NOT EXISTS {codes} (code_hash CHAR(64) PRIMARY KEY, user_id INT UNSIGNED NOT NULL, expires_at BIGINT NOT NULL, uses_left INT NOT NULL, FOREIGN KEY (user_id) REFERENCES {users}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {sessions} (token_hash CHAR(64) PRIMARY KEY, user_id INT UNSIGNED NOT NULL, last_seen BIGINT NOT NULL, FOREIGN KEY (user_id) REFERENCES {users}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {releases} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, spot_id INT UNSIGNED NOT NULL, start_at BIGINT NOT NULL, end_at BIGINT NOT NULL, KEY (spot_id, start_at), FOREIGN KEY (spot_id) REFERENCES {spots}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {bookings} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, spot_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, start_at BIGINT NOT NULL, end_at BIGINT NOT NULL, KEY (spot_id, start_at), FOREIGN KEY (spot_id) REFERENCES {spots}(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES {users}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {requests} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, start_at BIGINT NOT NULL, end_at BIGINT NOT NULL, note VARCHAR(120) NOT NULL DEFAULT '', FOREIGN KEY (user_id) REFERENCES {users}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {notices} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, label VARCHAR(40) NOT NULL, start_at BIGINT NOT NULL, end_at BIGINT NOT NULL, FOREIGN KEY (user_id) REFERENCES {users}(id) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {subs} (endpoint_hash CHAR(64) PRIMARY KEY, token_hash CHAR(64) NOT NULL, endpoint TEXT NOT NULL, p256dh VARCHAR(100) NOT NULL, auth VARCHAR(40) NOT NULL, lang CHAR(2) NOT NULL DEFAULT 'de', FOREIGN KEY (token_hash) REFERENCES {sessions}(token_hash) ON DELETE CASCADE) $t",
        "CREATE TABLE IF NOT EXISTS {plan} (id INT UNSIGNED PRIMARY KEY, mime VARCHAR(20) NOT NULL, w INT NOT NULL, h INT NOT NULL, data MEDIUMBLOB NOT NULL) $t",
        "CREATE TABLE IF NOT EXISTS {attempts} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip_hash CHAR(64) NOT NULL, at BIGINT NOT NULL, KEY (ip_hash, at)) $t",
    ] as $sql) {
        $db->run($sql);
    }
    // Neue Spalten für bestehende Installationen
    if (!$db->row("SHOW COLUMNS FROM {requests} LIKE 'spot_id'")) {
        $db->run('ALTER TABLE {requests} ADD spot_id INT UNSIGNED NULL, ADD FOREIGN KEY (spot_id) REFERENCES {spots}(id) ON DELETE CASCADE');
    }
    if (!$db->row("SHOW COLUMNS FROM {spots} LIKE 'pos'")) { // Lage im Plan: [x, y, Breite, Höhe] als Anteil von 0 bis 1
        $db->run('ALTER TABLE {spots} ADD pos VARCHAR(80) NULL');
    }
    if (!$db->row("SHOW COLUMNS FROM {spots} LIKE 'hidden'")) { // stillgelegt: Name und Lage bleiben zum Wiederherstellen erhalten
        $db->run('ALTER TABLE {spots} ADD hidden TINYINT NOT NULL DEFAULT 0');
    }
    if (!$db->row("SHOW COLUMNS FROM {bookings} LIKE 'note'")) { // Nachricht der Person, die ihren Platz gegeben hat
        $db->run("ALTER TABLE {bookings} ADD note VARCHAR(120) NOT NULL DEFAULT ''");
    }
    $db->setSetting('schema', (string)SCHEMA);
}

/** Datenbank nach einem Update automatisch anpassen. */
function migrate(Db $db): void
{
    if ((int)$db->setting('schema', '0') >= SCHEMA) {
        return;
    }
    $db->val("SELECT GET_LOCK('parkapp_migrate', 10)");
    try {
        if ((int)$db->setting('schema', '0') < SCHEMA) {
            createSchema($db);
        }
    } finally {
        $db->val("SELECT RELEASE_LOCK('parkapp_migrate')");
    }
}

function isHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function isLocal(): bool
{
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '') === 1;
}

function normCode(string $code): string
{
    return preg_replace('/[^0-9A-Z]/', '', strtoupper($code));
}

function codeHash(array $c, string $code): string
{
    return hash_hmac('sha256', normCode($code), $c['secret']);
}

/** Neuer Code; ältere Codes derselben Person werden ungültig. */
function newCode(Db $db, array $c, int $userId, int $days = INVITE_DAYS): string
{
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= CODE_ALPHABET[random_int(0, strlen(CODE_ALPHABET) - 1)];
    }
    $db->run('DELETE FROM {codes} WHERE user_id=?', [$userId]);
    $db->run(
        'INSERT INTO {codes} (code_hash,user_id,expires_at,uses_left) VALUES (?,?,?,?)',
        [codeHash($c, $code), $userId, time() + $days * 86400, INVITE_USES]
    );
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

/** Bremst das Durchprobieren von Codes: 10 Fehlversuche in 15 Minuten. */
function checkAttempts(Db $db, array $c): string
{
    $ip = hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $c['secret']);
    $db->run('DELETE FROM {attempts} WHERE at<?', [time() - 900]);
    if ((int)$db->val('SELECT COUNT(*) FROM {attempts} WHERE ip_hash=?', [$ip]) >= 10) {
        throw new ApiError('too_many', 429);
    }
    return $ip;
}

function addAttempt(Db $db, string $ip): void
{
    $db->run('INSERT INTO {attempts} (ip_hash,at) VALUES (?,?)', [$ip, time()]);
}

function cleanText(mixed $s, int $max): string
{
    $s = is_string($s) ? $s : '';
    $s = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $s));
    return mb_substr($s, 0, $max);
}
