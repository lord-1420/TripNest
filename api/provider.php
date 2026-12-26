<?php
// Accommodation providers manage their own listings here.
// New and edited listings wait for an admin before the public sees them.
require __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = require_role('PROVIDER', 'ADMIN');
    send(['listings' => find_stays(['providerId' => $user['id']], true)]);
}

$in = body();
$user = require_role('PROVIDER', 'ADMIN');
$isAdmin = $user['role'] === 'ADMIN';

function editable_listing(int $id, array $user, bool $isAdmin): array
{
    $listing = query('SELECT * FROM accommodations WHERE id = ?', [$id])->fetch();
    if (!$listing || (!$isAdmin && $listing['provider_id'] !== $user['id'])) {
        fail('Listing not found.', 404);
    }
    return $listing;
}

switch ($_GET['action'] ?? '') {
    case 'save': // creates a listing, or edits one when editId is sent
        $editId = id_or_null($in, 'editId');
        $existing = $editId === null ? null : editable_listing($editId, $user, $isAdmin);

        $name = text($in, 'name', 120);
        if (mb_strlen($name) < 3) {
            fail('Property name must be at least 3 characters.');
        }
        $destinationId = id_or_null($in, 'destinationId') ?? fail('Please select a destination.');
        $sameDestination = $existing && $existing['destination_id'] === $destinationId;
        $destination = find_destinations(['id' => $destinationId], $isAdmin || $sameDestination)[0]
            ?? fail('Please select a destination.');
        $price = decimal($in, 'pricePerNight', 1, 1000000) ?? fail('Enter a price per night.');
        $description = text($in, 'description', 5000);
        if (mb_strlen($description) < 12) {
            fail('Please provide a brief property description.');
        }
        $type = choice($in, 'type', ['HOTEL', 'HOSTEL', 'APARTMENT'], 'HOTEL');
        $phones = [];
        foreach (['phone', 'whatsapp'] as $key) {
            $phones[$key] = text_or_null($in, $key, 30);
            if ($phones[$key] !== null && !preg_match('/^\+?[0-9 ()-]{7,}$/', $phones[$key])) {
                fail("$key must be a valid phone number.");
            }
        }
        // Without a picture of its own, a listing shows the destination's photo
        $image = image_path($in, 'image');
        $isAreaPhoto = whole_number($in, 'isAreaPhoto', 0, 1, 1) === 1 || $image === null;
        $values = [$name, $destination['id'], $type, $price, $description, text_or_null($in, 'address'),
                   text_or_null($in, 'area', 120) ?? $destination['name'], $destination['lat'], $destination['lng'],
                   $phones['phone'], $phones['whatsapp'], email($in, 'email'), $image ?? $destination['hero_image'],
                   $isAreaPhoto ? 'AREA_ILLUSTRATION' : 'PROPERTY_PHOTO'];

        $amenityIds = [];
        foreach (list_of($in, 'amenities') as $amenity) {
            $id = is_string($amenity)
                ? query('SELECT id FROM amenities WHERE name = ?', [$amenity])->fetchColumn() : false;
            $amenityIds[] = $id ?: fail('Unknown amenity in the list.');
        }

        db()->beginTransaction(); // save the listing and amenities together, or neither
        if ($existing) {
            $id = $existing['id'];
            query(
                'UPDATE accommodations SET name = ?, destination_id = ?, type = ?, price_per_night = ?,
                    description = ?, address = ?, area = ?, lat = ?, lng = ?, phone = ?, whatsapp = ?, email = ?,
                    image = ?, image_kind = ?, status = ?, reviewer_note = ? WHERE id = ?',
                // A provider's edit goes back to the queue, so the old feedback no longer applies
                [...$values, $isAdmin ? $existing['status'] : 'PENDING',
                 $isAdmin ? $existing['reviewer_note'] : null, $id]
            );
            query('DELETE FROM accommodation_amenities WHERE accommodation_id = ?', [$id]);
        } else {
            query(
                'INSERT INTO accommodations (name, destination_id, type, price_per_night, description, address,
                    area, lat, lng, phone, whatsapp, email, image, image_kind, provider_id, slug)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...$values, $user['id'], unique_slug('accommodations', $name)]
            );
            $id = (int) db()->lastInsertId();
        }
        foreach (array_unique($amenityIds) as $amenityId) {
            query('INSERT INTO accommodation_amenities VALUES (?, ?)', [$id, $amenityId]);
        }
        db()->commit();
        send(['listing' => find_stays(['id' => $id], true)[0]], $existing ? 200 : 201);

    case 'delete':
        $listing = editable_listing(need_id($in), $user, $isAdmin);
        query('DELETE FROM accommodations WHERE id = ?', [$listing['id']]);
        send();

    default:
        fail('Unknown action.', 404);
}
