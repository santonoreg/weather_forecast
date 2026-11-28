<?php
// Real probabilities from ensemble forecasts: GET api/ensemble.php?lat=&lon=[&elevation=][&refresh=1] (the work and the description of the output are in api/ensemble_lib.php)
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/ensemble_lib.php';

$lat = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lon = filter_var($_GET['lon'] ?? null, FILTER_VALIDATE_FLOAT);
if ($lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180) json_out(['error' => 'Invalid coordinates'], 400);
$lat = round($lat, 3); $lon = round($lon, 3);
$elevRaw = $_GET['elevation'] ?? null;
$elev = ($elevRaw !== null && $elevRaw !== '' && is_numeric($elevRaw) && $elevRaw >= -500 && $elevRaw <= 9000) ? round((float)$elevRaw) : null;

$r = ensemble_build($lat, $lon, $elev, !empty($_GET['refresh']));
if (isset($r['error'])) json_out(['error' => $r['error']], $r['status']);
header('Content-Type: application/json; charset=utf-8');
echo $r['body'];
