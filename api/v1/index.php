<?php
// REST API v1, for Home Assistant (rest_command / RESTful sensor) and other local clients. See README.md, "REST API".
//
//   GET /api/v1/health                                      {"status":"ok"}  (no token)
//   GET /api/v1/forecast?lat=&lon=&location=&days=&start=          full daily forecast, per model, with model agreement
//   GET /api/v1/forecast/summary?location=&lat=&lon=&days=&start=  {"summary": Greek text for text-to-speech, "days": [...]}
//   start: first day, 0 = today (default), 1 = tomorrow ... 6; start + days at most 7
//
// Authentication: "Authorization: Bearer <token>" (tokens: My account > API, administrators only). Independent of the login session:
// this endpoint never reads or sets the session cookie. Errors are {"error": "..."} with 400 / 401 / 403 / 404 / 405 / 429 / 502.
// Routing: /api/v1/<path> is rewritten to this file by api/v1/.htaccess (Apache); without rewriting use /api/v1/index.php/<path>.
// No CORS headers are sent (Home Assistant calls from its server, not from a browser).
declare(strict_types=1);
define('WEFO_PUBLIC', true);   // no login session: the token below is the authentication
require __DIR__ . '/../db.php';
require __DIR__ . '/../api_tokens_lib.php';
require __DIR__ . '/../forecast_lib.php';
require __DIR__ . '/../ensemble_lib.php';
require __DIR__ . '/../weather_api_lib.php';

const API_DAYS_MAX = 7;
const API_DEFAULT_PLACE = 'Σπίτι|38.290,21.777';   // used when a request names no place and api_default_location is not set ("name|lat,lon", "lat,lon" or a place name)
const API_NAME_KM = 2.0;                        // a default given as coordinates takes the name of a city / saved location this close

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// Unexpected errors: a short JSON answer without internals (the details go to the administrator's log, never with a token)
set_exception_handler(function (Throwable $e) {
    app_log('error', 'API exception: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Server error']);
});

/* The endpoint: what follows /v1/ in the URL (index.php and the query string removed) */
function api_route(): string
{
    $path = (string)($_SERVER['PATH_INFO'] ?? '');
    if ($path === '') {
        $uri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $pos = strpos($uri, '/v1/');
        $path = $pos === false ? '' : substr($uri, $pos + 3);
    }
    $path = preg_replace('#^/index\.php#', '', $path);
    return '/' . trim((string)$path, '/');
}

$route = api_route();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$tokenId = null;

/* Answer, with one minimal log line (token id, endpoint, status) for everything except /health */
function api_out(array $data, int $status = 200): void
{
    global $route, $method, $tokenId;
    if ($route !== '/health') api_log($tokenId, $method, $route, $status);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$known = ['/health', '/forecast', '/forecast/summary'];
if (!in_array($route, $known, true)) api_out(['error' => 'Not found'], 404);
if ($method !== 'GET') { header('Allow: GET'); api_out(['error' => 'Method not allowed'], 405); }
if ($route === '/health') api_out(['status' => 'ok']);

$pdo = db();
$auth = api_authenticate($pdo);
$tokenId = isset($auth['token']['id']) ? (int)$auth['token']['id'] : null;
if (!$auth['ok']) {
    if ($auth['status'] === 401) header('WWW-Authenticate: Bearer realm="wefo"');
    if (!empty($auth['retry'])) header('Retry-After: ' . $auth['retry']);
    api_out(['error' => $auth['error']], $auth['status']);
}
$creatorId = (int)$auth['token']['created_by'];

/* ---------- parameters ---------- */
$q = fn(string $k) => isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : null;
foreach (['lat', 'lon', 'location', 'days', 'start'] as $k) if (isset($_GET[$k]) && !is_string($_GET[$k])) api_out(['error' => "Parameter $k: a single value"], 400);

// days: 1-7, default 1. Out of range or not a whole number = 400 (not clamped), so a wrong automation is noticed at once
$days = 1;
if (($d = $q('days')) !== null && $d !== '') {
    if (!preg_match('/^\d{1,2}$/', $d) || (int)$d < 1 || (int)$d > API_DAYS_MAX) api_out(['error' => 'Parameter days: a whole number from 1 to ' . API_DAYS_MAX], 400);
    $days = (int)$d;
}
// start: the first day, 0 = today, 1 = tomorrow (e.g. "τι καιρό θα κάνει αύριο"); start + days may not go past the 7th day
$start = 0;
if (($s = $q('start')) !== null && $s !== '') {
    if (!preg_match('/^\d$/', $s) || (int)$s > API_DAYS_MAX - 1) api_out(['error' => 'Parameter start: a whole number from 0 (today) to ' . (API_DAYS_MAX - 1)], 400);
    $start = (int)$s;
}
if ($start + $days > API_DAYS_MAX) api_out(['error' => 'Parameters start + days: at most ' . API_DAYS_MAX . ' (the forecast covers the next ' . API_DAYS_MAX . ' days)'], 400);

/* accent- and case-insensitive key of a place name (as norm() in js/app.js) */
function place_key(string $s): string
{
    $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
    return strtr($s, ['ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ']);
}

/**
 * A place by name: the built-in Greek cities (English or Greek name) and the saved locations of the administrator who issued the
 * token, then the Open-Meteo geocoder (Greek names first). Returns ['name','lat','lon','elevation'] or null.
 */
function find_place(PDO $pdo, string $name, int $userId): ?array
{
    $key = place_key($name);
    $st = $pdo->prepare("SELECT name, name_el, lat, lon, elevation, kind FROM locations WHERE kind = 'city' OR (kind = 'saved' AND user_id = ?) ORDER BY kind = 'saved' DESC, id");
    $st->execute([$userId]);
    foreach ($st->fetchAll() as $r) {
        if (place_key((string)$r['name']) === $key || ($r['name_el'] !== null && place_key((string)$r['name_el']) === $key)) {
            return ['name' => (string)($r['name_el'] ?: $r['name']), 'lat' => (float)$r['lat'], 'lon' => (float)$r['lon'], 'elevation' => $r['elevation'] === null ? null : (float)$r['elevation']];
        }
    }
    $body = http_get('https://geocoding-api.open-meteo.com/v1/search?count=5&language=el&name=' . rawurlencode($name));
    $res = $body ? (json_decode($body, true)['results'] ?? []) : [];
    if (!$res) return null;
    usort($res, fn($a, $b) => (($b['country_code'] ?? '') === 'GR') <=> (($a['country_code'] ?? '') === 'GR'));   // Greece first, otherwise the geocoder's order
    $r = $res[0];
    return ['name' => (string)$r['name'], 'lat' => (float)$r['latitude'], 'lon' => (float)$r['longitude'], 'elevation' => null];
}

/* The name of a built-in city or a saved location (of the token's administrator) within API_NAME_KM of a point, or null */
function near_place_name(PDO $pdo, float $lat, float $lon, int $userId): ?string
{
    $st = $pdo->prepare("SELECT name, name_el, lat, lon FROM locations WHERE kind = 'city' OR (kind = 'saved' AND user_id = ?)");
    $st->execute([$userId]);
    $best = null; $bestKm = API_NAME_KM;
    foreach ($st->fetchAll() as $r) {
        $dLat = deg2rad((float)$r['lat'] - $lat); $dLon = deg2rad((float)$r['lon'] - $lon);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad((float)$r['lat'])) * sin($dLon / 2) ** 2;
        $km = 12742 * asin(min(1, sqrt($a)));
        if ($km <= $bestKm) { $bestKm = $km; $best = (string)($r['name_el'] ?: $r['name']); }
    }
    return $best;
}

$lat = $q('lat'); $lon = $q('lon'); $locName = $q('location');
if ($locName !== null && mb_strlen($locName) > 100) api_out(['error' => 'Parameter location: at most 100 characters'], 400);
if (($lat !== null && $lat !== '') xor ($lon !== null && $lon !== '')) api_out(['error' => 'Parameters lat and lon go together'], 400);
if ($lat !== null && $lat !== '') {
    $la = filter_var($lat, FILTER_VALIDATE_FLOAT); $lo = filter_var($lon, FILTER_VALIDATE_FLOAT);
    if ($la === false || $lo === false || abs($la) > 90 || abs($lo) > 180) api_out(['error' => 'Parameters lat / lon: decimal degrees (-90..90, -180..180)'], 400);
    $place = ['name' => ($locName !== null && $locName !== '') ? $locName : null, 'lat' => (float)$la, 'lon' => (float)$lo, 'elevation' => null];
} else {
    $def = trim((string)(app_config()['api_default_location'] ?? ''));
    if ($def === '') $def = API_DEFAULT_PLACE;
    $defName = null; $defWhere = $def;                               // the default may carry its own name: "Σπίτι|38.290,21.777"
    if (strpos($def, '|') !== false) {
        [$defName, $defWhere] = array_map('trim', explode('|', $def, 2));
        if ($defName === '') $defName = null;
    }
    $asked = ($locName !== null && $locName !== '') ? $locName : null;
    if ($asked !== null && $defName !== null && place_key($asked) === place_key($defName)) $asked = null;   // "στο σπίτι" = the default
    $wanted = $asked ?? $defWhere;
    if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $wanted, $m) && abs((float)$m[1]) <= 90 && abs((float)$m[2]) <= 180) {
        $name = $asked === null ? ($defName ?? near_place_name($pdo, (float)$m[1], (float)$m[2], $creatorId)) : null;
        $place = ['name' => $name, 'lat' => (float)$m[1], 'lon' => (float)$m[2], 'elevation' => null];      // coordinates
    } else {
        $place = find_place($pdo, $wanted, $creatorId);
        if (!$place) api_out(['error' => 'Location not found'], 404);
        if ($asked === null && $defName !== null) $place['name'] = $defName;
    }
}
$plat = round($place['lat'], 3); $plon = round($place['lon'], 3);
$pel = $place['elevation'] !== null ? round($place['elevation']) : null;

/* ---------- data ---------- */
$fcr = forecast_build($plat, $plon, $pel);
if (isset($fcr['error'])) api_out(['error' => 'Forecast data unavailable, try again later'], 502);
$fc = json_decode($fcr['body'], true);
if (!is_array($fc) || empty($fc['providers'])) api_out(['error' => 'Forecast data unavailable, try again later'], 502);
$ens = null;
$er = ensemble_build($plat, $plon, $pel);          // optional: without it the chances are the model vote alone
if (!isset($er['error'])) $ens = json_decode($er['body'], true) ?: null;

$daily = api_daily($fc, $ens, $days, $start);
if (!$daily) api_out(['error' => 'Forecast data unavailable, try again later'], 502);
$where = ['name' => $place['name'], 'lat' => $plat, 'lon' => $plon, 'elevation' => $pel ?? ($fc['elevation'] ?? null), 'timezone' => $fc['timezone'] ?? null];
$meta = ['generated' => $fc['generated'] ?? null, 'ensemble' => $ens !== null, 'ensemble_systems' => $ens ? count($ens['systems'] ?? []) : 0];

if ($route === '/forecast') {
    api_out(['location' => $where, 'days' => $daily] + $meta);
}

// /forecast/summary: the text plus the main numbers of each day (no per-model detail)
api_out([
    'location' => $where,
    'summary' => tts_summary($daily, $place['name']),
    'days' => array_map(fn($d) => [
        'date' => $d['date'], 'weekday' => $d['weekday'], 'day_offset' => $d['day_offset'],
        'conditions' => $d['conditions']['code'], 'conditions_el' => $d['conditions']['label'],
        'temp_min_c' => $d['temperature']['min_c'], 'temp_max_c' => $d['temperature']['max_c'],
        'rain_probability_pct' => $d['precipitation']['probability_pct'], 'rain_mm' => $d['precipitation']['amount_mm'],
        'wind_kmh' => $d['wind']['speed_kmh'], 'gust_kmh' => $d['wind']['gust_kmh'], 'wind_direction' => $d['wind']['direction'],
        'agreement' => $d['agreement']['level'],
    ], $daily),
] + $meta);
