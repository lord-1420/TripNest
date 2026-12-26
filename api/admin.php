<?php
// Admin area. The role check below protects every action in this file.
require __DIR__ . '/../includes/bootstrap.php';

$isGet = $_SERVER['REQUEST_METHOD'] === 'GET';
$in = $isGet ? [] : body();
$admin = require_role('ADMIN');
$action = $_GET['action'] ?? '';

// Replaces the categories linked to a destination or attraction.
function save_categories(string $table, string $column, int $id, array $slugs): void
{
    query("DELETE FROM $table WHERE $column = ?", [$id]);
    foreach (array_unique($slugs, SORT_REGULAR) as $slug) {
        $categoryId = is_string($slug)
            ? query('SELECT id FROM categories WHERE slug = ?', [$slug])->fetchColumn() : false;
        query("INSERT INTO $table ($column, category_id) VALUES (?, ?)", [$id, $categoryId ?: fail('Unknown category.')]);
    }
}

// Inserts a row, or updates it when $id is given. Column names come from our code.
function save_row(string $table, array $values, ?int $id): int
{
    if ($id === null) {
        $marks = implode(', ', array_fill(0, count($values), '?'));
        query("INSERT INTO $table (" . implode(', ', array_keys($values)) . ") VALUES ($marks)", array_values($values));
        return (int) db()->lastInsertId();
    }
    $set = implode(' = ?, ', array_keys($values)) . ' = ?';
    query("UPDATE $table SET $set WHERE id = ?", [...array_values($values), $id]);
    return $id;
}

// Fields that destinations and attractions have in common.
function place_fields(array $in): array
{
    $v = [
        'name' => text($in, 'name', 120),
        'region' => text($in, 'region', 80),
        'summary' => text($in, 'summary', 500),
        'description' => text($in, 'description', 10000),
    ];
    foreach ($v as $key => $value) {
        if ($value === '') {
            fail("$key is required.");
        }
    }
    return $v + [
        'lat' => decimal($in, 'lat', -90, 90),
        'lng' => decimal($in, 'lng', -180, 180),
        'geo_precision' => choice($in, 'geo_precision', ['exact', 'approximate'], 'approximate'),
        'featured' => whole_number($in, 'featured', 0, 1, 0),
        'published' => whole_number($in, 'published', 0, 1, 1),
    ];
}

// Keeps only the expected text fields of gallery, tips and checklist items.
function clean_items(array $in, string $key, array $fields, bool $numbered): string
{
    $out = [];
    foreach (list_of($in, $key) as $i => $item) {
        if (!is_array($item)) {
            fail("Each item in $key must be an object.");
        }
        $row = $numbered ? ['id' => $i + 1] : [];
        foreach ($fields as $field) {
            $row[$field] = $field === 'url' ? image_path($item, 'url') : text($item, $field, 1000);
        }
        if (($row[$fields[0]] ?? '') === '') {
            fail("Each item in $key needs a {$fields[0]}.");
        }
        $out[] = $row;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

if ($isGet) {
    switch ($action) {
        case 'stats':
            send(['stats' => query(
                "SELECT
                    (SELECT COUNT(*) FROM destinations) AS destinations,
                    (SELECT COUNT(*) FROM destinations WHERE published = 1) AS publishedDestinations,
                    (SELECT COUNT(*) FROM attractions) AS attractions,
                    (SELECT COUNT(*) FROM attractions WHERE hidden_gem = 1) AS hiddenGems,
                    (SELECT COUNT(*) FROM accommodations) AS accommodations,
                    (SELECT COUNT(*) FROM accommodations WHERE status = 'APPROVED' AND published = 1) AS approvedStays,
                    (SELECT COUNT(*) FROM accommodations WHERE status = 'PENDING') AS pendingStays,
                    (SELECT COUNT(*) FROM users WHERE role = 'TRAVELLER') AS travellers,
                    (SELECT COUNT(*) FROM users WHERE role = 'PROVIDER') AS providers,
                    (SELECT COUNT(*) FROM users WHERE role = 'ADMIN') AS admins,
                    (SELECT COUNT(*) FROM trips) AS trips,
                    (SELECT COUNT(*) FROM saved_places) AS savedPlaces"
            )->fetch()]);
        case 'users':
            send_list('users', function (array $f, bool $all, ?array &$paging): array {
                $limit = limit_sql($paging, 'users');
                return query("SELECT id, name, email, role, is_active, created_at FROM users ORDER BY id$limit")->fetchAll();
            });
        case 'destinations':
            send_list('destinations', 'find_destinations', [], true);
        case 'attractions':
            send_list('attractions', 'find_attractions', [], true);
        case 'accommodations':
            $status = choice($_GET, 'status', ['PENDING', 'APPROVED', 'REJECTED'], '');
            send_list('accommodations', 'find_stays', ['status' => $status], true);
        default:
            fail('Unknown action.', 404);
    }
}

switch ($action) {
    case 'toggle_destination':
    case 'toggle_attraction':
        $table = $action === 'toggle_destination' ? 'destinations' : 'attractions';
        $fields = ['published', 'featured', 'verified'];
        if ($table === 'attractions') {
            $fields[] = 'hidden_gem';
        }
        $id = need_id($in);
        $field = choice($in, 'field', $fields, '') ?: fail('field is required.');
        $change = $field === 'verified'
            ? "content_status = IF(content_status = 'VERIFIED', 'SEED', 'VERIFIED')"
            : "$field = 1 - $field"; // $field was checked against the list above
        query("UPDATE $table SET $change WHERE id = ?", [$id])->rowCount() ? send() : fail('Item not found.', 404);

    case 'save_destination': // fields left out of an edit keep their old value
        $id = id_or_null($in, 'id');
        if ($id !== null) {
            $in += find_destinations(['id' => $id], true)[0] ?? fail('Destination not found.', 404);
        }
        $months = array_unique(array_map(
            fn($m) => filter_var($m, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]])
                ?: fail('best_months must contain numbers from 1 to 12.'),
            list_of($in, 'best_months')
        ));
        $values = place_fields($in) + [
            'country' => text($in, 'country', 80) ?: 'Ghana',
            'tagline' => text_or_null($in, 'tagline', 200),
            'hero_image' => image_path($in, 'hero_image'),
            'hero_credit' => text_or_null($in, 'hero_credit'),
            'best_time' => text_or_null($in, 'best_time', 2000),
            'getting_there' => text_or_null($in, 'getting_there', 2000),
            'getting_around' => text_or_null($in, 'getting_around', 2000),
            'gallery' => clean_items($in, 'gallery', ['url', 'alt', 'caption', 'credit'], false),
            'tips' => clean_items($in, 'tips', ['title', 'body'], true),
            'checklist' => clean_items($in, 'checklist', ['label'], true),
            'sort' => whole_number($in, 'sort', 0, 100000, 0),
        ];
        db()->beginTransaction();
        $newId = save_row('destinations', $values + ($id ? [] : ['slug' => unique_slug('destinations', $values['name'])]), $id);
        save_categories('destination_categories', 'destination_id', $newId, list_of($in, 'categories'));
        query('DELETE FROM destination_months WHERE destination_id = ?', [$newId]);
        foreach ($months as $month) {
            query('INSERT INTO destination_months VALUES (?, ?)', [$newId, $month]);
        }
        db()->commit();
        send(['destination' => find_destinations(['id' => $newId], true)[0]], $id ? 200 : 201);

    case 'save_attraction':
        $id = id_or_null($in, 'id');
        if ($id !== null) {
            $in += find_attractions(['id' => $id], true)[0] ?? fail('Attraction not found.', 404);
        }
        $destinationId = id_or_null($in, 'destination_id');
        if ($destinationId !== null && !find_destinations(['id' => $destinationId], true)) {
            fail('Destination not found.');
        }
        $values = place_fields($in) + [
            'destination_id' => $destinationId,
            'nearest_town' => text_or_null($in, 'nearest_town', 120),
            'image' => image_path($in, 'image'),
            'hidden_gem' => whole_number($in, 'hidden_gem', 0, 1, 0),
        ];
        db()->beginTransaction();
        $newId = save_row('attractions', $values + ($id ? [] : ['slug' => unique_slug('attractions', $values['name'])]), $id);
        save_categories('attraction_categories', 'attraction_id', $newId, list_of($in, 'categories'));
        db()->commit();
        send(['attraction' => find_attractions(['id' => $newId], true)[0]], $id ? 200 : 201);

    case 'delete_destination':
        $id = need_id($in);
        if (query('SELECT 1 FROM accommodations WHERE destination_id = ? LIMIT 1', [$id])->fetch()) {
            fail('This destination still has accommodation listings. Hide it instead.', 409);
        }
        query('DELETE FROM destinations WHERE id = ?', [$id])->rowCount() ? send() : fail('Destination not found.', 404);

    case 'delete_attraction':
        query('DELETE FROM attractions WHERE id = ?', [need_id($in)])->rowCount()
            ? send() : fail('Attraction not found.', 404);

    case 'set_stay_status':
        $id = need_id($in);
        $status = choice($in, 'status', ['PENDING', 'APPROVED', 'REJECTED', 'TOGGLE_PUBLISH'], '')
            ?: fail('status is required.');
        if (!find_stays(['id' => $id], true)) {
            fail('Listing not found.', 404);
        }
        if ($status === 'TOGGLE_PUBLISH') {
            query('UPDATE accommodations SET published = 1 - published WHERE id = ?', [$id]);
        } elseif ($status === 'APPROVED') {
            // VERIFIED takes away the "Sample listing" label of the starter data
            query("UPDATE accommodations SET status = 'APPROVED', published = 1, reviewer_note = NULL,
                       content_status = 'VERIFIED' WHERE id = ?", [$id]);
        } else {
            $note = null;
            if ($status === 'REJECTED') {
                $note = text_or_null($in, 'note', 500) ?? fail('Write a note telling the provider why it was rejected.');
            }
            query('UPDATE accommodations SET status = ?, reviewer_note = ? WHERE id = ?', [$status, $note, $id]);
        }
        send(['accommodation' => find_stays(['id' => $id], true)[0]]);

    case 'set_user_active': // block or unblock an account
        $id = need_id($in);
        $active = whole_number($in, 'active', 0, 1, 1);
        if ($id === $admin['id']) {
            fail('You cannot block your own account.');
        }
        if (!query('SELECT 1 FROM users WHERE id = ?', [$id])->fetch()) {
            fail('User not found.', 404);
        }
        query('UPDATE users SET is_active = ? WHERE id = ?', [$active, $id]);
        send();

    case 'set_user_role':
        $id = need_id($in);
        $role = choice($in, 'role', ['TRAVELLER', 'PROVIDER', 'ADMIN'], '') ?: fail('role is required.');
        if ($id === $admin['id']) { // so there is always at least one admin
            fail('You cannot change your own role.');
        }
        if (!query('SELECT 1 FROM users WHERE id = ?', [$id])->fetch()) {
            fail('User not found.', 404);
        }
        query('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
        send(['user' => query('SELECT id, name, email, role, is_active, created_at FROM users WHERE id = ?', [$id])->fetch()]);

    case 'save_guide_item':
        $id = id_or_null($in, 'id');
        if ($id !== null) {
            $in += query('SELECT * FROM guide_items WHERE id = ?', [$id])->fetch() ?: fail('Guide item not found.', 404);
        }
        $title = text($in, 'title', 150);
        if ($title === '') {
            fail('title is required.');
        }
        $newId = save_row('guide_items', [
            'kind' => choice($in, 'kind', ['TIP', 'CHECKLIST'], 'TIP'),
            'title' => $title,
            'body' => text_or_null($in, 'body', 2000),
            'sort' => whole_number($in, 'sort', 0, 100000, 0),
        ], $id);
        send(['item' => query('SELECT * FROM guide_items WHERE id = ?', [$newId])->fetch()], $id ? 200 : 201);

    case 'delete_guide_item':
        query('DELETE FROM guide_items WHERE id = ?', [need_id($in)])->rowCount()
            ? send() : fail('Guide item not found.', 404);

    default:
        fail('Unknown action.', 404);
}
