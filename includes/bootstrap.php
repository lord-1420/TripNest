<?php
// Every file in api/ loads this first.
declare(strict_types=1);

ini_set('display_errors', '0'); // errors go to the log, not to visitors
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/catalogue.php';

set_exception_handler(function (Throwable $e): void {
    error_log('TripNest: ' . $e);
    // 23000 = the database refused a duplicate or a broken link between tables
    if ($e instanceof PDOException && $e->getCode() === '23000') {
        fail('This conflicts with existing data.', 409);
    }
    fail('Something went wrong on the server.', 500);
});

start_session();
