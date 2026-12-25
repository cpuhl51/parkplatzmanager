<?php
declare(strict_types=1);
require __DIR__ . '/inc/lib.php';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
$beta = (config()['channel'] ?? '') === 'beta';
echo json_encode([
    'id' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/app', // Beta und Live sind für das Handy zwei verschiedene Apps
    'name' => 'Parkplatzmanager' . ($beta ? ' Beta' : ''),
    'short_name' => $beta ? 'Parken Beta' : 'Parkplatz',
    'start_url' => './',
    'scope' => './',
    'display' => 'standalone',
    'lang' => 'de',
    'background_color' => '#f4f5f6',
    'theme_color' => '#0b4f9e',
    'icons' => [
        ['src' => 'img/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => 'img/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => 'img/icon-maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES);
