<?php
declare(strict_types=1);

function start_app_session(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('SHELFSESSID');
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => app_base_path() !== '' ? app_base_path() : '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars((string)$_SESSION['csrf_token'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
}

function csrf_is_valid(): bool
{
    $token = $_POST['csrf_token'] ?? null;
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals((string)$_SESSION['csrf_token'], $token);
}

function admin_account_exists(PDO $db): bool
{
    return (bool)$db->query('SELECT 1 FROM admin_account WHERE id = 1')->fetchColumn();
}

function is_authenticated(): bool
{
    return ($_SESSION['authenticated'] ?? false) === true;
}

function password_policy_error(string $password): ?string
{
    if (strlen($password) > 72) {
        return 'Password must be 72 UTF-8 bytes or fewer.';
    }
    if (preg_match_all('/./us', $password, $characters) === false) {
        return 'Password must be valid UTF-8.';
    }
    if (count($characters[0]) < 12) {
        return 'Choose a password with at least 12 characters.';
    }
    return null;
}

function require_authentication(): void
{
    if (!is_authenticated()) {
        redirect(app_url('/login'));
    }
}

function regenerate_authenticated_session(): void
{
    session_regenerate_id(true);
    $_SESSION['authenticated'] = true;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
