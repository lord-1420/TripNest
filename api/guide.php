<?php
// Tips and preparation checklist for first-time travellers.
require __DIR__ . '/../includes/bootstrap.php';
require_method('GET');

$get = fn(string $kind) => query(
    'SELECT id, title, body FROM guide_items WHERE kind = ? ORDER BY sort, id',
    [$kind]
)->fetchAll();
send(['tips' => $get('TIP'), 'checklist' => $get('CHECKLIST')]);
