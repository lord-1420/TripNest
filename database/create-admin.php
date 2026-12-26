<?php
// Creates an admin account, for a new website that has no admin yet.
// Usage: php database/create-admin.php "Full Name" name@example.com
// It then asks for the password. To run it without questions (for example on a
// hosting service), put the password in TRIPNEST_ADMIN_PASSWORD first.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { // never from a browser
    http_response_code(404);
    exit;
}
require __DIR__ . '/../includes/db.php';

function stop(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$name = trim($argv[1] ?? '');
$email = strtolower(trim($argv[2] ?? ''));
if ($name === '' || strlen($name) > 100 || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    stop('Usage: php database/create-admin.php "Full Name" name@example.com');
}

$password = getenv('TRIPNEST_ADMIN_PASSWORD');
if ($password === false || $password === '') {
    echo 'Password (12 or more characters, visible while you type): ';
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
// Stricter than the sign-up form, because an admin can change everything
if (mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
    stop('The password must have 12 to 72 characters.');
}

try {
    if (query('SELECT 1 FROM users WHERE email = ?', [$email])->fetch()) {
        stop("There is already an account for $email. Nothing was changed.");
    }
    query(
        "INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'ADMIN')",
        [$name, $email, password_hash($password, PASSWORD_DEFAULT)]
    );
} catch (Throwable $e) {
    stop('Could not create the admin: ' . $e->getMessage());
}
echo "Admin account created for $email.\n";
