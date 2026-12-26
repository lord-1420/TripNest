<?php
// Public list of destinations, or one destination with ?slug=
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$slug = text($_GET, 'slug', 140);
if ($slug !== '') {
    $found = find_destinations(['slug' => $slug]);
    send(['destination' => $found[0] ?? fail('Destination not found.', 404)]);
}

send_list('destinations', 'find_destinations', [
    'q' => text($_GET, 'q', 100),
    'country' => text($_GET, 'country', 80),
    'region' => text($_GET, 'region', 80),
    'category' => text($_GET, 'category', 60),
    'month' => whole_number($_GET, 'month', 1, 12, 0),
    'featured' => text($_GET, 'featured') === '1',
    'sort' => choice($_GET, 'sort', ['az', 'region', 'featured'], 'featured'),
]);
