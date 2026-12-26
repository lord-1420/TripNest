<?php
// Public list of attractions (experiences), or one with ?slug=
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$slug = text($_GET, 'slug', 140);
if ($slug !== '') {
    $found = find_attractions(['slug' => $slug]);
    send(['attraction' => $found[0] ?? fail('Attraction not found.', 404)]);
}

send_list('attractions', 'find_attractions', [
    'q' => text($_GET, 'q', 100),
    'destinationId' => id_or_null($_GET, 'destinationId'),
    'region' => text($_GET, 'region', 80),
    'category' => text($_GET, 'category', 60),
    'hidden' => text($_GET, 'hidden') === '1',
    'featured' => text($_GET, 'featured') === '1',
]);
