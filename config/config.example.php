<?php
// Copy this file to config/config.php and fill in your own details.
// config.php is listed in .gitignore, so your password is never uploaded.
// On a server you can set the TRIPNEST_DB_* environment variables instead.
return [
    'db_host' => getenv('TRIPNEST_DB_HOST') ?: '127.0.0.1',
    'db_port' => (int) (getenv('TRIPNEST_DB_PORT') ?: 3306),
    // The tests set TRIPNEST_DB_NAME so they never touch your real data.
    'db_name' => getenv('TRIPNEST_DB_NAME') ?: 'tripnest',
    'db_user' => getenv('TRIPNEST_DB_USER') ?: 'root',
    'db_pass' => getenv('TRIPNEST_DB_PASS') ?: '', // put your MySQL password here
];
// One more setting is only read from the environment: TRIPNEST_TRUST_PROXY=1 when the
// site runs behind one HTTPS proxy, as on most hosting services. Leave it unset on XAMPP.
