<?php
// Συγκεντρώνει προβλέψεις από πολλά μοντέλα και τις επιστρέφει σε ενιαία μορφή (η δουλειά γίνεται στο api/forecast_lib.php)
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/forecast_lib.php';

$lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lon = filter_var($_GET['lon'] ?? null, FILTER_VALIDATE_FLOAT);
if ($lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180) json_out(['error' => 'Invalid coordinates'], 400);
$lat = round($lat, 3);
$lon = round($lon, 3);
// optional height (m) the forecast is corrected to (a saved location's own elevation); without it Open-Meteo uses its terrain model
$elevRaw = $_GET['elevation'] ?? null;
$elev = ($elevRaw !== null && $elevRaw !== '' && is_numeric($elevRaw) && $elevRaw >= -500 && $elevRaw <= 9000) ? round((float)$elevRaw) : null;

$r = forecast_build($lat, $lon, $elev, !empty($_GET['refresh']));
if (isset($r['error'])) json_out(['error' => $r['error']], $r['status']);
header('Content-Type: application/json; charset=utf-8');
header('X-Cache: ' . $r['cache']);
echo $r['body'];
