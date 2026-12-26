<?php
// Registration, sign in, sign out and permission checks.

const MAX_FAILS_PER_ACCOUNT = 5;  // same email from the same address
const MAX_FAILS_PER_ADDRESS = 20; // any email from the same address
const LOCK_MINUTES = 15;

function start_session(): void
{
    session_name('TRIPNEST_SESSION');
    session_start([
        'use_strict_mode' => 1,
        'cookie_httponly' => 1, // JavaScript cannot read the cookie
        'cookie_samesite' => 'Lax',
        'cookie_secure' => (($_SERVER['HTTPS'] ?? 'off') !== 'off') ? 1 : 0,
    ]);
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
    if (!is_string($password) || mb_strlen($password) < 6) {
        fail('Password must be at least 6 characters.');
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
    $ip = $_SERVER['REMOTE_ADDR'];

    query('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL ' . LOCK_MINUTES . ' MINUTE');
    $fails = query(
        'SELECT COUNT(*) AS total, COALESCE(SUM(email = ?), 0) AS same_email FROM login_attempts WHERE ip = ?',
        [$email, $ip]
    )->fetch();
    if ($fails['same_email'] >= MAX_FAILS_PER_ACCOUNT || $fails['total'] >= MAX_FAILS_PER_ADDRESS) {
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
        query('INSERT INTO login_attempts (email, ip) VALUES (?, ?)', [$email, $ip]);
        fail('Incorrect email or password.', 401);
    }
    if (!$user['is_active']) {
        fail('This account has been blocked. Contact an administrator.', 403);
    }
    query('DELETE FROM login_attempts WHERE email = ? AND ip = ?', [$email, $ip]);
    return $user;
}

function logout_user(): void
{
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $p['path'],
        'secure' => $p['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_destroy();
}
