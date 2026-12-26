<?php
// Budget estimator. Accommodation uses real listing prices; the daily costs
// for food, transport and activities come from the budget_rates table.
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$destinationId = id_or_null($_GET, 'destinationId');
$nights = whole_number($_GET, 'nights', 1, 90, 1);
$people = whole_number($_GET, 'travellers', 1, 20, 1);
$type = choice($_GET, 'type', ['HOTEL', 'HOSTEL', 'APARTMENT'], '');
$style = choice($_GET, 'style', ['BUDGET', 'STANDARD', 'COMFORT'], 'STANDARD');

if ($destinationId !== null && !find_destinations(['id' => $destinationId])) {
    fail('Destination not found.', 404);
}

// Use prices at the destination; if it has no listings, use all listings.
$source = 'destination';
$stays = $destinationId === null ? [] : find_stays(['destinationId' => $destinationId, 'type' => $type]);
if (!$stays) {
    $source = 'all_listings';
    $stays = find_stays(['type' => $type]);
}
if (!$stays) {
    fail('There are no accommodation prices to estimate from yet.', 404);
}
$prices = array_column($stays, 'price_per_night');
$pricePerNight = round(match ($style) {
    'BUDGET' => min($prices),
    'STANDARD' => array_sum($prices) / count($prices),
    'COMFORT' => max($prices),
}, 2);

$rate = query('SELECT * FROM budget_rates WHERE style = ?', [$style])->fetch()
    ?: throw new RuntimeException('budget_rates is empty. Import seed.sql.');
$rooms = (int) ceil($people / 2); // two people share a room
$days = $nights + 1;
$costs = [
    'accommodation' => round($pricePerNight * $rooms * $nights, 2),
    'food' => round($rate['food'] * $people * $days, 2),
    'transport' => round($rate['transport'] * $people * $days, 2),
    'activities' => round($rate['activities'] * $people * $days, 2),
];
$total = round(array_sum($costs), 2);

send(['estimate' => [
    'currency' => 'GHS',
    'style' => $style,
    'nights' => $nights,
    'days' => $days,
    'travellers' => $people,
    'rooms' => $rooms,
    'price_per_night' => $pricePerNight,
    'price_source' => $source,
    'costs' => $costs,
    'total' => $total,
    'per_person' => round($total / $people, 2),
]]);
