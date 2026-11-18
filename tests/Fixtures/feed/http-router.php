<?php

declare(strict_types=1);

if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: /feed');
    echo 'intermediate redirect body';
    exit;
}

if ($_SERVER['REQUEST_URI'] === '/loop') {
    header('Location: /loop');
    exit;
}

if ($_SERVER['REQUEST_URI'] === '/unavailable') {
    http_response_code(503);
    header('Retry-After: 30');
    echo 'temporarily unavailable';
    exit;
}

if ($_SERVER['REQUEST_URI'] === '/oversize') {
    echo str_repeat('x', 8 * 1024 * 1024 + 1);
    exit;
}
header('Content-Type: application/rss+xml');
header('ETag: "fixture-v1"');
header('Last-Modified: Tue, 01 Jan 2019 12:00:00 GMT');
echo file_get_contents(__DIR__ . '/ordinary.xml');
