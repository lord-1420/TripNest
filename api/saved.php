<?php
// Saved destinations and attractions of the signed-in user.
require __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_login();
    $destinations = array_column(find_destinations(), null, 'id');
    $attractions = array_column(find_attractions(), null, 'id');
    $out = ['destinations' => [], 'attractions' => []];
    foreach (query('SELECT * FROM saved_places WHERE user_id = ? ORDER BY id DESC', [$user['id']]) as $row) {
        $extra = ['saved_id' => $row['id'], 'saved_at' => $row['created_at']];
        if (isset($destinations[$row['destination_id'] ?? 0])) {
            $out['destinations'][] = $destinations[$row['destination_id']] + $extra;
        } elseif (isset($attractions[$row['attraction_id'] ?? 0])) {
            $out['attractions'][] = $attractions[$row['attraction_id']] + $extra;
        }
    }
    send($out);
}

// POST: save the place, or remove it if it was already saved
$in = body();
$user = require_login();
$kind = choice($in, 'kind', ['destination', 'attraction'], '');
if ($kind === '') {
    fail('kind is required.');
}
$id = need_id($in);
$column = $kind === 'destination' ? 'destination_id' : 'attraction_id';

if (query("DELETE FROM saved_places WHERE user_id = ? AND $column = ?", [$user['id'], $id])->rowCount()) {
    send(['saved' => false]);
}
$exists = $kind === 'destination' ? find_destinations(['id' => $id]) : find_attractions(['id' => $id]);
if (!$exists) {
    fail('Place not found.', 404);
}
query("INSERT INTO saved_places (user_id, $column) VALUES (?, ?)", [$user['id'], $id]);
send(['saved' => true]);
