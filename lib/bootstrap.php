<?php
declare(strict_types=1);

function app_env(): string { return getenv('APP_ENV') ?: 'production'; }
function app_secret(): string {
    $secret = getenv('APP_SECRET') ?: '';
    if ($secret === '') { throw new RuntimeException('APP_SECRET is not configured.'); }
    return $secret;
}
function database(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) { return $pdo; }
    $directory = __DIR__ . '/../storage';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) { throw new RuntimeException('Unable to create storage directory.'); }
    $pdo = new PDO('sqlite:' . $directory . '/exam.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, identity_hash TEXT NOT NULL UNIQUE, identity_last6_hash TEXT, exam_no TEXT UNIQUE, remaining_uses INTEGER NOT NULL DEFAULT 0 CHECK (remaining_uses >= 0), created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $columns = $pdo->query('PRAGMA table_info(users)')->fetchAll();
    $columnNames = array_column($columns, 'name');
    if (!in_array('identity_last6_hash', $columnNames, true)) { $pdo->exec('ALTER TABLE users ADD COLUMN identity_last6_hash TEXT'); }
    if (!in_array('exam_no', $columnNames, true)) { $pdo->exec('ALTER TABLE users ADD COLUMN exam_no TEXT'); }
    $pdo->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY AUTOINCREMENT, order_no TEXT NOT NULL UNIQUE, access_token_hash TEXT NOT NULL, amount_fen INTEGER NOT NULL, state TEXT NOT NULL CHECK (state IN (\'pending\', \'paid\', \'activated\', \'closed\')), transaction_id TEXT UNIQUE, user_id INTEGER REFERENCES users(id), paid_at TEXT, activated_at TEXT, created_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL UNIQUE, user_id INTEGER NOT NULL REFERENCES users(id), expires_at TEXT NOT NULL, created_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS usage_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), change_amount INTEGER NOT NULL, reason TEXT NOT NULL, order_id INTEGER REFERENCES orders(id), created_at TEXT NOT NULL)');
    return $pdo;
}
function now(): string { return gmdate('c'); }
function json_response(array $payload, int $status = 200): never { http_response_code($status); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($payload, JSON_UNESCAPED_UNICODE); exit; }
function request_data(): array { $raw = file_get_contents('php://input'); $decoded = $raw ? json_decode($raw, true) : null; return is_array($decoded) ? $decoded : $_POST; }
function normalized_identity(string $identity): string { return strtoupper(preg_replace('/\s+/', '', trim($identity)) ?? ''); }
function identity_hash(string $identity): string { return hash_hmac('sha256', normalized_identity($identity), app_secret()); }
function identity_last6_hash(string $identity): string { return opaque_hash(substr(normalized_identity($identity), -6)); }
function opaque_hash(string $value): string { return hash_hmac('sha256', $value, app_secret()); }
function random_token(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
function valid_name(string $name): bool { return mb_strlen(trim($name), 'UTF-8') >= 2 && mb_strlen(trim($name), 'UTF-8') <= 40; }
function valid_identity(string $identity): bool { return preg_match('/^(?:\d{17}[\dX]|\d{15})$/i', normalized_identity($identity)) === 1; }
function valid_exam_no(string $examNo): bool { return preg_match('/^\d{14}$/', trim($examNo)) === 1; }
function valid_identity_last6(string $last6): bool { return preg_match('/^[\dX]{6}$/i', strtoupper(trim($last6))) === 1; }
function generate_exam_no(PDO $pdo): string {
    $exists = $pdo->prepare('SELECT 1 FROM users WHERE exam_no = :exam_no');
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $examNo = (string)random_int(1, 9);
        for ($digit = 1; $digit < 14; $digit++) { $examNo .= (string)random_int(0, 9); }
        $exists->execute([':exam_no' => $examNo]);
        if (!$exists->fetchColumn()) { return $examNo; }
    }
    throw new RuntimeException('Unable to allocate exam number.');
}
function session_user(string $token): ?array {
    if ($token === '') { return null; }
    $statement = database()->prepare('SELECT users.id, users.name, users.exam_no, users.remaining_uses, sessions.expires_at FROM sessions JOIN users ON users.id = sessions.user_id WHERE sessions.token_hash = :token AND sessions.expires_at > :now');
    $statement->execute([':token' => opaque_hash($token), ':now' => now()]);
    $user = $statement->fetch();
    return $user ?: null;
}
