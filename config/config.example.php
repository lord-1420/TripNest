<?php
// Copy this file to config/config.php and fill in your own details.
// config.php is listed in .gitignore, so your password is never uploaded.
return [
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    // The tests set TRIPNEST_DB_NAME so they never touch your real data.
    'db_name' => getenv('TRIPNEST_DB_NAME') ?: 'tripnest',
    'db_user' => 'root',
    'db_pass' => '', // put your MySQL password here
];
