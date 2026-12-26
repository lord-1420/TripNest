<?php
// Trip planner: trips, their day-by-day stops and their budget items.
// Every query checks user_id, so people only reach their own trips.
require __DIR__ . '/../includes/bootstrap.php';

const MAX_MONEY = 10000000;
const COST_CATEGORIES = ['ACCOMMODATION', 'FOOD', 'TRANSPORT', 'ACTIVITIES', 'OTHER'];

function own_trip(int $id, int $userId): array
{
    return query('SELECT * FROM trips WHERE id = ? AND user_id = ?', [$id, $userId])->fetch()
        ?: fail('Trip not found.', 404);
}

function trip_details(int $id, int $userId): array
{
    $trip = query(
        "SELECT t.*, d.name AS destination_name, d.slug AS destination_slug,
                COALESCE(d.hero_image, 'assets/images/editorial-coast.jpg') AS destination_image
         FROM trips t LEFT JOIN destinations d ON d.id = t.destination_id
         WHERE t.id = ? AND t.user_id = ?",
        [$id, $userId]
    )->fetch() ?: fail('Trip not found.', 404);

    $trip['entries'] = query(
        "SELECT id, trip_id, entry_date, TIME_FORMAT(start_time, '%H:%i') AS start_time, title, category,
                attraction_id, notes, estimated_cost, sort
         FROM itinerary_entries WHERE trip_id = ?
         ORDER BY entry_date, itinerary_entries.start_time, sort, id",
        [$id]
    )->fetchAll();
    $trip['budgets'] = query('SELECT * FROM budget_entries WHERE trip_id = ? ORDER BY id', [$id])->fetchAll();

    // Stops and budget items both count towards their category
    $totals = array_fill_keys(COST_CATEGORIES, 0.0);
    $trip['itinerary_total'] = 0.0;
    foreach ($trip['entries'] as &$e) {
        $e['estimated_cost'] = (float) $e['estimated_cost'];
        $trip['itinerary_total'] += $e['estimated_cost'];
        $totals[$e['category']] += $e['estimated_cost'];
    }
    unset($e);
    foreach ($trip['budgets'] as &$b) {
        $b['amount'] = (float) $b['amount'];
        $totals[$b['category']] += $b['amount'];
    }
    unset($b);
    // Round away tiny decimal errors such as 0.1 + 0.2 = 0.30000000000000004
    $trip['itinerary_total'] = round($trip['itinerary_total'], 2);
    $trip['category_totals'] = array_map(fn($total) => round($total, 2), $totals);
    $trip['budget_total'] = round(array_sum($totals), 2);
    return $trip;
}

// Checks the trip form. Used for both creating and updating.
function trip_fields(array $in, ?int $currentDestination = null): array
{
    $name = text($in, 'name', 120);
    if (mb_strlen($name) < 2) {
        fail('Give your trip a name.');
    }
    $destinationId = id_or_null($in, 'destinationId');
    // A trip may keep a destination that an admin has since hidden
    if ($destinationId !== null && $destinationId !== $currentDestination
        && !find_destinations(['id' => $destinationId])) {
        fail('Destination not found.');
    }
    $start = date_or_null($in, 'startDate');
    $end = date_or_null($in, 'endDate');
    if ($start !== null && $end !== null && $end < $start) {
        fail('The end date cannot be before the start date.');
    }
    return [$name, $destinationId, $start, $end,
            whole_number($in, 'travellers', 1, 20, 1), text_or_null($in, 'notes', 2000)];
}

// Finds a stop or budget item, but only in the user's own trips.
// $table is always a fixed name from our own code, never user input.
function own_item(string $table, int $id, int $userId): array
{
    return query("SELECT x.* FROM $table x JOIN trips t ON t.id = x.trip_id WHERE x.id = ? AND t.user_id = ?", [$id, $userId])
        ->fetch() ?: fail('Item not found.', 404);
}

// Checks the stop form. Used for both adding and updating; $old is the stop being edited.
function stop_fields(array $in, array $trip, ?array $old = null): array
{
    $title = text($in, 'title', 150);
    if ($title === '') {
        fail('Enter a stop title.');
    }
    $date = date_or_null($in, 'entryDate') ?? $old['entry_date'] ?? $trip['start_date']
        ?? min(date('Y-m-d'), $trip['end_date'] ?? '9999-12-31');
    if (($trip['start_date'] !== null && $date < $trip['start_date'])
        || ($trip['end_date'] !== null && $date > $trip['end_date'])) {
        fail('The stop date must be within the trip dates (' . ($trip['start_date'] ?? 'any day') . ' to '
            . ($trip['end_date'] ?? 'any day') . ').');
    }
    $attractionId = id_or_null($in, 'attractionId');
    // A stop may keep an attraction that an admin has since hidden
    if ($attractionId !== null && $attractionId !== ($old['attraction_id'] ?? null)
        && !find_attractions(['id' => $attractionId])) {
        fail('Attraction not found.');
    }
    return [$date, time_or_null($in, 'startTime'), $title, choice($in, 'category', COST_CATEGORIES, 'OTHER'),
            $attractionId, text_or_null($in, 'notes', 2000), decimal($in, 'estimatedCost', 0, MAX_MONEY, 0)];
}

function budget_fields(array $in): array
{
    $label = text($in, 'label', 150);
    if ($label === '') {
        fail('Enter a budget item label.');
    }
    return [choice($in, 'category', COST_CATEGORIES, 'OTHER'), $label,
            decimal($in, 'amount', 0, MAX_MONEY, 0), text_or_null($in, 'notes', 2000)];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_login();
    $id = id_or_null($_GET, 'id');
    if ($id !== null) {
        send(['trip' => trip_details($id, $user['id'])]);
    }
    $trips = query(
        "SELECT t.*, d.name AS destination_name, d.slug AS destination_slug,
                COALESCE(d.hero_image, 'assets/images/editorial-coast.jpg') AS destination_image,
                (SELECT COUNT(*) FROM itinerary_entries e WHERE e.trip_id = t.id) AS entry_count,
                (SELECT COALESCE(SUM(estimated_cost), 0) FROM itinerary_entries e WHERE e.trip_id = t.id) AS itinerary_total,
                (SELECT COALESCE(SUM(amount), 0) FROM budget_entries b WHERE b.trip_id = t.id) AS budget_total
         FROM trips t LEFT JOIN destinations d ON d.id = t.destination_id
         WHERE t.user_id = ? ORDER BY t.id DESC",
        [$user['id']]
    )->fetchAll();
    foreach ($trips as &$t) {
        $t['itinerary_total'] = (float) $t['itinerary_total'];
        $t['budget_total'] = round((float) $t['budget_total'] + $t['itinerary_total'], 2);
    }
    send(['trips' => $trips]);
}

$in = body();
$user = require_login();

switch ($_GET['action'] ?? '') {
    case 'create':
        query(
            'INSERT INTO trips (name, destination_id, start_date, end_date, travellers, notes, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [...trip_fields($in), $user['id']]
        );
        send(['trip' => trip_details((int) db()->lastInsertId(), $user['id'])], 201);

    case 'update':
        $trip = own_trip(need_id($in), $user['id']);
        query(
            'UPDATE trips SET name = ?, destination_id = ?, start_date = ?, end_date = ?, travellers = ?, notes = ?
             WHERE id = ?',
            [...trip_fields($in, $trip['destination_id']), $trip['id']]
        );
        send(['trip' => trip_details($trip['id'], $user['id'])]);

    case 'delete': // the database deletes the stops and budget items too
        $trip = own_trip(need_id($in), $user['id']);
        query('DELETE FROM trips WHERE id = ?', [$trip['id']]);
        send();

    case 'add_stop':
        $trip = own_trip(need_id($in, 'tripId'), $user['id']);
        $values = stop_fields($in, $trip);
        $sort = query('SELECT COALESCE(MAX(sort), 0) + 1 FROM itinerary_entries WHERE trip_id = ?', [$trip['id']])
            ->fetchColumn();
        query(
            'INSERT INTO itinerary_entries
                (entry_date, start_time, title, category, attraction_id, notes, estimated_cost, trip_id, sort)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [...$values, $trip['id'], $sort]
        );
        $entryId = (int) db()->lastInsertId();
        send(['entryId' => $entryId, 'trip' => trip_details($trip['id'], $user['id'])], 201);

    case 'update_stop':
        $old = own_item('itinerary_entries', need_id($in), $user['id']);
        query(
            'UPDATE itinerary_entries SET entry_date = ?, start_time = ?, title = ?, category = ?, attraction_id = ?,
                notes = ?, estimated_cost = ? WHERE id = ?',
            [...stop_fields($in, own_trip($old['trip_id'], $user['id']), $old), $old['id']]
        );
        send(['trip' => trip_details($old['trip_id'], $user['id'])]);

    case 'add_budget':
        $trip = own_trip(need_id($in, 'tripId'), $user['id']);
        query(
            'INSERT INTO budget_entries (category, label, amount, notes, trip_id) VALUES (?, ?, ?, ?, ?)',
            [...budget_fields($in), $trip['id']]
        );
        $entryId = (int) db()->lastInsertId();
        send(['entryId' => $entryId, 'trip' => trip_details($trip['id'], $user['id'])], 201);

    case 'update_budget':
        $old = own_item('budget_entries', need_id($in), $user['id']);
        query(
            'UPDATE budget_entries SET category = ?, label = ?, amount = ?, notes = ? WHERE id = ?',
            [...budget_fields($in), $old['id']]
        );
        send(['trip' => trip_details($old['trip_id'], $user['id'])]);

    case 'delete_stop':
    case 'delete_budget':
        $table = $_GET['action'] === 'delete_stop' ? 'itinerary_entries' : 'budget_entries';
        $deleted = query(
            "DELETE x FROM $table x JOIN trips t ON t.id = x.trip_id WHERE x.id = ? AND t.user_id = ?",
            [need_id($in), $user['id']]
        )->rowCount();
        $deleted ? send() : fail('Item not found.', 404);

    default:
        fail('Unknown action.', 404);
}
