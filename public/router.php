<?php
require_once dirname(__DIR__) . '/app/paths.php';

$path = app_request_path($_SERVER['REQUEST_URI'] ?? '/');
if ($path === '/static/style.css') {
    if (app_base_path() !== '') {
        header('Content-Type: text/css; charset=utf-8');
        readfile(__DIR__ . '/static/style.css');
        return true;
    }
    return false;
}
require __DIR__ . '/index.php';
