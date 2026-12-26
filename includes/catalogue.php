<?php
// Reads destinations, attractions and accommodation from the database.
// Public pages and the admin area share these functions.
// Give $paging (see read_paging) to get one page; it is filled in with the totals.

function split_list(?string $value): array
{
    return $value === null || $value === '' ? [] : explode(',', $value);
}

function to_float(mixed $value): ?float
{
    return $value === null ? null : (float) $value;
}

function find_destinations(array $f = [], bool $includeHidden = false, ?array &$paging = null): array
{
    $where = $includeHidden ? ['1 = 1'] : ['d.published = 1'];
    $params = [];
    if (($f['id'] ?? null) !== null) {
        $where[] = 'd.id = ?';
        $params[] = $f['id'];
    }
    if (($f['slug'] ?? '') !== '') {
        $where[] = 'd.slug = ?';
        $params[] = $f['slug'];
    }
    if (($f['country'] ?? '') !== '') {
        $where[] = 'd.country = ?';
        $params[] = $f['country'];
    }
    if (($f['region'] ?? '') !== '') {
        $where[] = 'd.region = ?';
        $params[] = $f['region'];
    }
    if (!empty($f['featured'])) {
        $where[] = 'd.featured = 1';
    }
    if (($f['category'] ?? '') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM destination_categories x JOIN categories c ON c.id = x.category_id
                            WHERE x.destination_id = d.id AND c.slug = ?)';
        $params[] = $f['category'];
    }
    if (!empty($f['month'])) {
        $where[] = 'EXISTS (SELECT 1 FROM destination_months m WHERE m.destination_id = d.id AND m.month = ?)';
        $params[] = $f['month'];
    }
    if (($f['q'] ?? '') !== '') {
        $where[] = "(CONCAT_WS(' ', d.name, d.country, d.region, d.tagline, d.summary) LIKE ?
                     OR EXISTS (SELECT 1 FROM destination_categories x JOIN categories c ON c.id = x.category_id
                                WHERE x.destination_id = d.id AND c.name LIKE ?))";
        array_push($params, like($f['q']), like($f['q']));
    }
    $order = match ($f['sort'] ?? '') {
        'az' => 'd.name, d.id', // the id keeps equal names in the same order on every page
        'region' => 'd.region, d.name, d.id',
        default => 'd.featured DESC, d.sort, d.name, d.id',
    };
    $from = 'destinations d WHERE ' . implode(' AND ', $where);
    $limit = limit_sql($paging, $from, $params);

    $rows = query(
        "SELECT d.*,
            (SELECT GROUP_CONCAT(c.slug ORDER BY c.sort) FROM destination_categories x
                JOIN categories c ON c.id = x.category_id WHERE x.destination_id = d.id) AS categories,
            (SELECT GROUP_CONCAT(m.month ORDER BY m.month) FROM destination_months m
                WHERE m.destination_id = d.id) AS best_months,
            (SELECT COUNT(*) FROM attractions a WHERE a.destination_id = d.id AND a.published = 1) AS attraction_count,
            (SELECT COUNT(*) FROM accommodations s WHERE s.destination_id = d.id
                AND s.published = 1 AND s.status = 'APPROVED') AS stay_count
         FROM $from ORDER BY $order$limit",
        $params
    )->fetchAll();

    foreach ($rows as &$r) {
        $r['lat'] = to_float($r['lat']);
        $r['lng'] = to_float($r['lng']);
        $r['categories'] = split_list($r['categories']);
        $r['best_months'] = array_map('intval', split_list($r['best_months']));
        foreach (['gallery', 'tips', 'checklist'] as $key) {
            $r[$key] = json_decode($r[$key], true);
        }
    }
    return $rows;
}

function find_attractions(array $f = [], bool $includeHidden = false, ?array &$paging = null): array
{
    $where = $includeHidden ? ['1 = 1'] : ['a.published = 1'];
    $params = [];
    if (($f['id'] ?? null) !== null) {
        $where[] = 'a.id = ?';
        $params[] = $f['id'];
    }
    if (($f['slug'] ?? '') !== '') {
        $where[] = 'a.slug = ?';
        $params[] = $f['slug'];
    }
    if (($f['destinationId'] ?? null) !== null) {
        $where[] = 'a.destination_id = ?';
        $params[] = $f['destinationId'];
    }
    if (($f['region'] ?? '') !== '') {
        $where[] = 'a.region = ?';
        $params[] = $f['region'];
    }
    if (!empty($f['hidden'])) {
        $where[] = 'a.hidden_gem = 1';
    }
    if (!empty($f['featured'])) {
        $where[] = 'a.featured = 1';
    }
    if (($f['category'] ?? '') !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM attraction_categories x JOIN categories c ON c.id = x.category_id
                            WHERE x.attraction_id = a.id AND c.slug = ?)';
        $params[] = $f['category'];
    }
    if (($f['q'] ?? '') !== '') {
        $where[] = "(CONCAT_WS(' ', a.name, a.region, a.nearest_town, d.name, a.summary) LIKE ?
                     OR EXISTS (SELECT 1 FROM attraction_categories x JOIN categories c ON c.id = x.category_id
                                WHERE x.attraction_id = a.id AND c.name LIKE ?))";
        array_push($params, like($f['q']), like($f['q']));
    }

    // A hidden destination's name must not leak through its attractions
    $join = $includeHidden ? '' : ' AND d.published = 1';
    $from = "attractions a LEFT JOIN destinations d ON d.id = a.destination_id$join WHERE " . implode(' AND ', $where);
    $limit = limit_sql($paging, $from, $params);
    $rows = query(
        "SELECT a.*, d.name AS destination_name, d.slug AS destination_slug,
            (SELECT GROUP_CONCAT(c.slug ORDER BY c.sort) FROM attraction_categories x
                JOIN categories c ON c.id = x.category_id WHERE x.attraction_id = a.id) AS categories
         FROM $from
         ORDER BY a.featured DESC, a.hidden_gem DESC, a.name, a.id$limit",
        $params
    )->fetchAll();

    foreach ($rows as &$r) {
        $r['lat'] = to_float($r['lat']);
        $r['lng'] = to_float($r['lng']);
        $r['categories'] = split_list($r['categories']);
    }
    return $rows;
}

// Visitors only see listings that an admin approved. Pass $includeAll for
// the admin area and for a provider's own listings.
function find_stays(array $f = [], bool $includeAll = false, ?array &$paging = null): array
{
    $where = $includeAll ? ['1 = 1'] : ["s.published = 1 AND s.status = 'APPROVED' AND d.published = 1"];
    $params = [];
    $equals = ['id' => 's.id', 'slug' => 's.slug', 'destinationId' => 's.destination_id',
               'providerId' => 's.provider_id', 'type' => 's.type', 'status' => 's.status', 'region' => 'd.region'];
    foreach ($equals as $key => $column) {
        if (($f[$key] ?? '') !== '') {
            $where[] = "$column = ?";
            $params[] = $f[$key];
        }
    }
    if (($f['minPrice'] ?? null) !== null) {
        $where[] = 's.price_per_night >= ?';
        $params[] = $f['minPrice'];
    }
    if (($f['maxPrice'] ?? null) !== null) {
        $where[] = 's.price_per_night <= ?';
        $params[] = $f['maxPrice'];
    }
    if (($f['q'] ?? '') !== '') {
        $where[] = "(CONCAT_WS(' ', s.name, s.area, d.name, d.region, s.description) LIKE ?
                     OR EXISTS (SELECT 1 FROM accommodation_amenities x JOIN amenities m ON m.id = x.amenity_id
                                WHERE x.accommodation_id = s.id AND m.name LIKE ?))";
        array_push($params, like($f['q']), like($f['q']));
    }
    $order = ($f['sort'] ?? '') === 'price_desc' ? 'DESC' : 'ASC';
    $from = 'accommodations s JOIN destinations d ON d.id = s.destination_id WHERE ' . implode(' AND ', $where);
    $limit = limit_sql($paging, $from, $params);

    $rows = query(
        "SELECT s.*, d.name AS destination_name, d.slug AS destination_slug, d.region,
            (SELECT GROUP_CONCAT(m.name ORDER BY m.id) FROM accommodation_amenities x
                JOIN amenities m ON m.id = x.amenity_id WHERE x.accommodation_id = s.id) AS amenities
         FROM $from ORDER BY s.price_per_night $order, s.name, s.id$limit",
        $params
    )->fetchAll();

    foreach ($rows as &$r) {
        $r['price_per_night'] = (float) $r['price_per_night'];
        $r['lat'] = to_float($r['lat']);
        $r['lng'] = to_float($r['lng']);
        $r['amenities'] = split_list($r['amenities']);
        // 1 = the picture shows the area, 0 = it shows the property itself
        $r['is_area_photo'] = $r['image_kind'] === 'PROPERTY_PHOTO' ? 0 : 1;
    }
    return $rows;
}
