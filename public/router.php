<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/static/style.css') {
    return false;
}
require __DIR__ . '/index.php';
