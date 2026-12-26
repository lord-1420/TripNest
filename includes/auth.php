<?php
// Registration, sign in, sign out and permission checks.

const MAX_FAILS_PER_ACCOUNT = 5;  // same email from the same address
const MAX_FAILS_PER_ADDRESS = 20; // any email from the same address
const LOCK_MINUTES = 15;

// A hosting service often puts a proxy in front of PHP. The proxy then handles
// HTTPS and passes on the visitor's address in X-Forwarded-* headers. Anyone can
// fake those headers, so they are only used when TRIPNEST_TRUST_PROXY says how
// many proxies there are (usually 1). Leave it unset on XAMPP.
function trusted_proxies(): int
{
    return max(0, (int) getenv('TRIPNEST_TRUST_PROXY'));
}

function is_https(): bool
{
    if (trusted_proxies() > 0 && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        return strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https';
    }
    return ($_SERVER['HTTPS'] ?? 'off') !== 'off';
}

function client_ip(): string
{
    // Each proxy adds the address it saw to the end of the list, so count from the end
    $list = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    $ip = trusted_proxies() > 0 ? ($list[count($list) - trusted_proxies()] ?? '') : '';
    return filter_var($ip, FILTER_VALIDATE_IP) ?: $_SERVER['REMOTE_ADDR'];
}

function start_session(): void
{
    session_name('TRIPNEST_SESSION');
    session_start([
        'use_strict_mode' => 1,
        'cookie_httponly' => 1, // JavaScript cannot read the cookie
        'cookie_samesite' => 'Lax',
        'cookie_secure' => is_https() ? 1 : 0,
    ]);
}

// A secret that only our own pages can read. Every POST must send it back, so
// another website cannot act as a signed-in user (CSRF).
function csrf_token(): string
{
    return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
}

function check_csrf_token(): void
{
    if (!hash_equals(csrf_token(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        fail('Your session has changed. Please try again.', 403, ['csrf' => true]);
    }
}

// Only these fields ever leave the server. The password hash never does.
function public_user(array $u): array
{
    return ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role']];
}

// Remembers which password the session was opened with, so that changing
// the password signs out every other device.
function password_mark(string $hash): string
{
    return hash('sha256', $hash);
}

function open_session_for(array $user): void
{
    session_regenerate_id(true); // new id, so an old stolen one is useless
    unset($_SESSION['csrf_token']); // a new session gets a new token too
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['password_mark'] = password_mark($user['password_hash']);
}

// Reads the user from the database each time, so a role change or a
// blocked account takes effect immediately.
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (isset($_SESSION['user_id'])) {
            $row = query('SELECT * FROM users WHERE id = ? AND is_active = 1', [$_SESSION['user_id']])->fetch();
            if ($row && hash_equals(password_mark($row['password_hash']), $_SESSION['password_mark'] ?? '')) {
                $user = $row;
            }
        }
    }
    return $user;
}

function require_login(): array
{
    return current_user() ?? fail('Sign in required.', 401, ['authRequired' => true]);
}

function require_role(string ...$roles): array
{
    $user = require_login();
    return in_array($user['role'], $roles, true) ? $user : fail('You do not have permission to do this.', 403);
}

function check_new_password(mixed $password): string
{
    if (!is_string($password) || mb_strlen($password) < 8) {
        fail('Password must be at least 8 characters.');
    }
    if (strlen($password) > 72) { // bcrypt ignores anything after 72 bytes
        fail('Password must be 72 characters or fewer.');
    }
    if (str_contains($password, "\0")) {
        fail('Password contains a character that is not allowed.');
    }
    return $password;
}

function register_user(array $in): array
{
    $name = text($in, 'name', 100);
    if (mb_strlen($name) < 2) {
        fail('Please enter your full name.');
    }
    $email = email($in, 'email') ?? fail('Please enter a valid email address.');
    $password = check_new_password($in['password'] ?? '');
    // ADMIN is not in this list, so nobody can register as an admin.
    $role = choice($in, 'role', ['TRAVELLER', 'PROVIDER'], 'TRAVELLER');

    if (query('SELECT 1 FROM users WHERE email = ?', [$email])->fetch()) {
        fail('An account with this email already exists.', 409);
    }
    query(
        'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)',
        [$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]
    );
    return query('SELECT * FROM users WHERE id = ?', [db()->lastInsertId()])->fetch();
}

function login_user(array $in): array
{
    $email = strtolower(text($in, 'email', 190));
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';
    $ip = client_ip();

    query('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL ' . LOCK_MINUTES . ' MINUTE');
    // Count this attempt before checking the password, so that sending many
    // guesses at the same moment cannot get past the limit.
    query('INSERT INTO login_attempts (email, ip) VALUES (?, ?)', [$email, $ip]);
    $attemptId = db()->lastInsertId();
    $tries = query(
        'SELECT COUNT(*) AS total, COALESCE(SUM(email = ?), 0) AS same_email FROM login_attempts WHERE ip = ?',
        [$email, $ip]
    )->fetch();
    if ($tries['same_email'] > MAX_FAILS_PER_ACCOUNT || $tries['total'] > MAX_FAILS_PER_ADDRESS) {
        query('DELETE FROM login_attempts WHERE id = ?', [$attemptId]); // waiting does not start again
        fail('Too many failed attempts. Try again in ' . LOCK_MINUTES . ' minutes.', 429);
    }

    $user = query('SELECT * FROM users WHERE email = ?', [$email])->fetch();
    if ($user) {
        $correct = password_verify($password, $user['password_hash']);
    } else {
        // Do the same slow work, so timing does not reveal which emails exist
        password_hash('no such user', PASSWORD_DEFAULT);
        $correct = false;
    }
    if (!$correct) {
        fail('Incorrect email or password.', 401);
    }
    query('DELETE FROM login_attempts WHERE email = ? AND ip = ?', [$email, $ip]);
    if (!$user['is_active']) {
        fail('This account has been blocked. Contact an administrator.', 403);
    }
    return $user;
}

function logout_user(): void
{
    $_SESSION = [];
    session_regenerate_id(true); // deletes the old session and starts an empty one
}
