<?php
// Suggestions for the search box: up to 7 destinations and attractions.
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$q = text($_GET, 'q', 100);
if ($q === '') {
    send(['suggestions' => []]);
}

$results = [];
$add = function (array $rows, string $kind, string $page) use (&$results): void {
    foreach ($rows as $r) {
        $results[] = ['slug' => $r['slug'], 'name' => $r['name'], 'region' => $r['region'],
                      'kind' => $kind, 'href' => "$page?slug=" . rawurlencode($r['slug'])];
    }
};
$add(array_slice(find_destinations(['q' => $q]), 0, 5), 'destination', 'destination.html');
$add(array_slice(find_attractions(['q' => $q]), 0, 4), 'attraction', 'experience.html');
send(['suggestions' => array_slice($results, 0, 7)]);
