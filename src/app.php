<?php
declare(strict_types=1);

require __DIR__ . '/loyalty.php';

function config(string $key, string $default = ''): string
{
    static $file = null;
    if ($file === null) {
        $path = dirname(__DIR__) . '/.env';
        $file = is_file($path) ? (parse_ini_file($path, false, INI_SCANNER_RAW) ?: []) : [];
    }
    $env = getenv($key);
    $value = $env !== false ? $env : ($file[$key] ?? '');
    return $value !== '' ? (string) $value : $default;
}

/** A secret that is unset or still a placeholder is treated as missing. */
function secret(string $key): string
{
    $value = config($key);
    return str_starts_with($value, 'change-me') ? '' : $value;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dir = config('STORAGE_DIR', dirname(__DIR__) . '/storage');
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Storage directory is not writable.');
    }
    $pdo = new PDO('sqlite:' . $dir . '/loyalty.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
    return $pdo;
}

function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

/** Holds SQLite's write lock so that check-then-write cannot race. */
function transaction(callable $work): mixed
{
    db()->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        db()->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        db()->exec('ROLLBACK');
        throw $e;
    }
}

function e(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function start_page(): void
{
    // Without this, dates follow the server's setting (UTC here, Europe/Berlin on many XAMPP installs).
    date_default_timezone_set(config('APP_TIMEZONE', 'Asia/Kolkata'));
    header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'path' => '/']);
    session_name('loyalty');
    session_start();
}

function csrf_field(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

function require_csrf(): void
{
    $given = $_POST['csrf'] ?? null;
    if (!is_string($given) || !isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $given)) {
        throw new InvalidArgumentException('Your form expired. Please try again.');
    }
}

function post(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function redirect(string $to, string $message): never
{
    $_SESSION['message'] = $message;
    header('Location: ' . $to, true, 303);
    exit;
}

function page_top(string $title, string $error = ''): void
{
    $message = $_SESSION['message'] ?? '';
    unset($_SESSION['message']);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title><link rel="stylesheet" href="style.css"></head><body><main>'
        . '<h1>' . e($title) . '</h1>';
    if ($error !== '') {
        echo '<p class="notice error" role="alert">' . e($error) . '</p>';
    }
    if ($message !== '') {
        echo '<p class="notice" role="status">' . e($message) . '</p>';
    }
}
