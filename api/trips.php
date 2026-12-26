<?php
// Trip planner: trips, their day-by-day stops and their budget items.
// Every query checks user_id, so people only reach their own trips.
require __DIR__ . '/../includes/bootstrap.php';

const MAX_MONEY = 10000000;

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
        "SELECT id, trip_id, entry_date, TIME_FORMAT(start_time, '%H:%i') AS start_time, title,
                attraction_id, notes, estimated_cost, sort
         FROM itinerary_entries WHERE trip_id = ?
         ORDER BY entry_date, itinerary_entries.start_time, sort, id",
        [$id]
    )->fetchAll();
    $trip['budgets'] = query('SELECT * FROM budget_entries WHERE trip_id = ? ORDER BY id', [$id])->fetchAll();

    $trip['itinerary_total'] = 0.0;
    foreach ($trip['entries'] as &$e) {
        $e['estimated_cost'] = (float) $e['estimated_cost'];
        $trip['itinerary_total'] += $e['estimated_cost'];
    }
    unset($e);
    $trip['budget_total'] = $trip['itinerary_total'];
    foreach ($trip['budgets'] as &$b) {
        $b['amount'] = (float) $b['amount'];
        $trip['budget_total'] += $b['amount'];
    }
    unset($b);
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
        $t['budget_total'] = (float) $t['budget_total'] + $t['itinerary_total'];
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
        $title = text($in, 'title', 150);
        if ($title === '') {
            fail('Enter a stop title.');
        }
        $attractionId = id_or_null($in, 'attractionId');
        if ($attractionId !== null && !find_attractions(['id' => $attractionId])) {
            fail('Attraction not found.');
        }
        $sort = query('SELECT COALESCE(MAX(sort), 0) + 1 FROM itinerary_entries WHERE trip_id = ?', [$trip['id']])
            ->fetchColumn();
        query(
            'INSERT INTO itinerary_entries
                (trip_id, entry_date, start_time, title, attraction_id, notes, estimated_cost, sort)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$trip['id'], date_or_null($in, 'entryDate') ?? $trip['start_date'] ?? date('Y-m-d'),
             time_or_null($in, 'startTime'), $title, $attractionId, text_or_null($in, 'notes', 2000),
             decimal($in, 'estimatedCost', 0, MAX_MONEY, 0), $sort]
        );
        $entryId = (int) db()->lastInsertId();
        send(['entryId' => $entryId, 'trip' => trip_details($trip['id'], $user['id'])], 201);

    case 'add_budget':
        $trip = own_trip(need_id($in, 'tripId'), $user['id']);
        $label = text($in, 'label', 150);
        if ($label === '') {
            fail('Enter a budget item label.');
        }
        query(
            'INSERT INTO budget_entries (trip_id, category, label, amount, notes) VALUES (?, ?, ?, ?, ?)',
            [$trip['id'],
             choice($in, 'category', ['ACCOMMODATION', 'FOOD', 'TRANSPORT', 'ACTIVITIES', 'OTHER'], 'OTHER'),
             $label, decimal($in, 'amount', 0, MAX_MONEY, 0), text_or_null($in, 'notes', 2000)]
        );
        $entryId = (int) db()->lastInsertId();
        send(['entryId' => $entryId, 'trip' => trip_details($trip['id'], $user['id'])], 201);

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
