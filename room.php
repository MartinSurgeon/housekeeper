<?php
// Rooms now open inside the apartment screen. Old links and bookmarks land there.
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

redirect(url('unit.php', [
    'u' => is_string($_GET['u'] ?? null) ? $_GET['u'] : null,
    'd' => is_ymd($_GET['d'] ?? null) && $_GET['d'] !== today() ? $_GET['d'] : null,
    'r' => is_string($_GET['r'] ?? null) ? $_GET['r'] : null,
]));
