<?php
// Public accommodation search, or one property with ?slug=
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$slug = text($_GET, 'slug', 140);
if ($slug !== '') {
    $found = find_stays(['slug' => $slug]);
    send(['accommodation' => $found[0] ?? fail('Accommodation not found.', 404)]);
}

send_list('accommodations', 'find_stays', [
    'q' => text($_GET, 'q', 100),
    'destinationId' => id_or_null($_GET, 'destinationId'),
    'region' => text($_GET, 'region', 80),
    'type' => choice($_GET, 'type', ['HOTEL', 'HOSTEL', 'APARTMENT'], ''),
    'minPrice' => decimal($_GET, 'minPrice', 0, 1000000),
    'maxPrice' => decimal($_GET, 'maxPrice', 0, 1000000),
    'sort' => choice($_GET, 'sort', ['price_asc', 'price_desc'], 'price_asc'),
]);
