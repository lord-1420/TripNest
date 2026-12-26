<?php
// Small functions for sending answers and checking input.

function send(array $data = [], int $status = 200): never
{
    http_response_code($status);
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function fail(string $message, int $status = 422, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function require_method(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header("Allow: $method");
        fail("This action needs a $method request.", 405);
    }
}

// Reads the JSON body of a POST request. Insisting on JSON also stops
// forms on other websites from acting as a signed-in user (CSRF).
function body(): array
{
    require_method('POST');
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        fail('Send the data as JSON (Content-Type: application/json).', 415);
    }
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        fail('The request body is not valid JSON.', 400);
    }
    return $data;
}

// Returns trimmed text, or '' when the field was not sent.
function text(array $in, string $key, int $max = 255): string
{
    $value = $in[$key] ?? '';
    if (!is_scalar($value) || !mb_check_encoding((string) $value, 'UTF-8')) {
        fail("$key must be text.");
    }
    $value = trim((string) $value);
    if (mb_strlen($value) > $max) {
        fail("$key must be $max characters or fewer.");
    }
    return $value;
}

function text_or_null(array $in, string $key, int $max = 255): ?string
{
    $value = text($in, $key, $max);
    return $value === '' ? null : $value;
}

// Returns a positive whole number, or null when the field was left empty.
function id_or_null(array $in, string $key): ?int
{
    $value = text($in, $key, 20);
    if ($value === '') {
        return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
    if ($id === false) {
        fail("$key must be a valid id.");
    }
    return $id;
}

function need_id(array $in, string $key = 'id'): int
{
    return id_or_null($in, $key) ?? fail("$key is required.");
}

function whole_number(array $in, string $key, int $min, int $max, int $default): int
{
    $value = text($in, $key, 20);
    if ($value === '') {
        return $default;
    }
    $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    return $n === false ? fail("$key must be a whole number from $min to $max.") : $n;
}

function decimal(array $in, string $key, float $min, float $max, ?float $default = null): ?float
{
    $value = text($in, $key, 30);
    if ($value === '') {
        return $default;
    }
    if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
        fail("$key must be a number from $min to $max.");
    }
    return (float) $value;
}

function choice(array $in, string $key, array $allowed, string $default): string
{
    $value = text($in, $key, 50);
    if ($value === '') {
        return $default;
    }
    return in_array($value, $allowed, true) ? $value : fail("$key must be one of: " . implode(', ', $allowed) . '.');
}

function date_or_null(array $in, string $key): ?string
{
    $value = text($in, $key, 20);
    if ($value === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return $d && $d->format('Y-m-d') === $value ? $value : fail("$key must be a real date like 2026-12-31.");
}

function time_or_null(array $in, string $key): ?string
{
    $value = text($in, $key, 10);
    if ($value === '') {
        return null;
    }
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : fail("$key must be a time like 14:30.");
}

function email(array $in, string $key): ?string
{
    $value = text_or_null($in, $key, 190);
    if ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
        fail('Please enter a valid email address.');
    }
    return $value === null ? null : strtolower($value);
}

function list_of(array $in, string $key): array
{
    $value = $in[$key] ?? [];
    return is_array($value) ? array_values($value) : fail("$key must be a list.");
}

// Turns "Osu Garden Lodge" into "osu-garden-lodge", adding -2, -3... if taken.
// $table is always a fixed name from our own code, never user input.
function unique_slug(string $table, string $name): string
{
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'item';
    $slug = $base;
    for ($n = 2; query("SELECT 1 FROM $table WHERE slug = ?", [$slug])->fetch(); $n++) {
        $slug = "$base-$n";
    }
    return $slug;
}

// Prepares a word for LIKE so that % and _ are treated as normal characters.
function like(string $q): string
{
    return '%' . addcslashes($q, '\\%_') . '%';
}
