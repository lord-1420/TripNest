<?php
// Short lists used by filters and forms, plus the public totals.
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

send([
    'categories' => query('SELECT * FROM categories ORDER BY sort, name')->fetchAll(),
    'amenities' => query('SELECT * FROM amenities ORDER BY id')->fetchAll(),
    'countries' => query('SELECT DISTINCT country FROM destinations WHERE published = 1 ORDER BY country')
        ->fetchAll(PDO::FETCH_COLUMN),
    'regions' => query('SELECT DISTINCT region FROM destinations WHERE published = 1 ORDER BY region')
        ->fetchAll(PDO::FETCH_COLUMN),
    'attractionRegions' => query('SELECT DISTINCT region FROM attractions WHERE published = 1 ORDER BY region')
        ->fetchAll(PDO::FETCH_COLUMN),
    'stats' => query(
        "SELECT
            (SELECT COUNT(*) FROM destinations WHERE published = 1) AS destinations,
            (SELECT COUNT(*) FROM attractions WHERE published = 1) AS experiences,
            (SELECT COUNT(*) FROM attractions WHERE published = 1 AND hidden_gem = 1) AS hiddenGems,
            (SELECT COUNT(*) FROM accommodations s JOIN destinations d ON d.id = s.destination_id
                WHERE s.published = 1 AND s.status = 'APPROVED' AND d.published = 1) AS stays,
            (SELECT COUNT(DISTINCT region) FROM destinations WHERE published = 1) AS regions"
    )->fetch(),
]);
