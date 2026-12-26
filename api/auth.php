<?php
// Register, sign in, sign out and account settings.
require __DIR__ . '/../includes/bootstrap.php';

switch ($_GET['action'] ?? '') {
    case 'me':
        require_method('GET');
        $user = current_user();
        send(['user' => $user ? public_user($user) : null, 'csrfToken' => csrf_token()]);

    case 'register':
        $user = register_user(body());
        open_session_for($user);
        send(['user' => public_user($user), 'csrfToken' => csrf_token()], 201);

    case 'login':
        $user = login_user(body());
        open_session_for($user);
        send(['user' => public_user($user), 'csrfToken' => csrf_token()]);

    case 'logout':
        body();
        logout_user();
        send(['csrfToken' => csrf_token()]);

    case 'update_profile':
        $in = body();
        $user = require_login();
        $name = text($in, 'name', 100);
        if (mb_strlen($name) < 2) {
            fail('Please enter your full name.');
        }
        query('UPDATE users SET name = ? WHERE id = ?', [$name, $user['id']]);
        send(['user' => public_user(['name' => $name] + $user)]);

    case 'change_password':
        $in = body();
        $user = require_login();
        $current = is_string($in['currentPassword'] ?? null) ? $in['currentPassword'] : '';
        if (!password_verify($current, $user['password_hash'])) {
            fail('Your current password is incorrect.');
        }
        $hash = password_hash(check_new_password($in['newPassword'] ?? ''), PASSWORD_DEFAULT);
        query('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $user['id']]);
        open_session_for(['password_hash' => $hash] + $user);
        send(['csrfToken' => csrf_token()]);

    default:
        fail('Unknown action.', 404);
}
