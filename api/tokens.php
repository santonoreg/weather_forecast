<?php
// REST API tokens, administrators only (My account > API). Same protection as the other administrator endpoints (api/users.php):
// a logged-in administrator's session cookie (SameSite=Lax) and a JSON body; in addition a POST must be sent as application/json,
// which a cross-site HTML form cannot do.
//   GET                                           -> { tokens: [{id, name, prefix, created, created_by, last_used, expires, revoked, state}] }
//   POST {action:"create", name, expires: "YYYY-MM-DD"|""}  -> 201 { id, token, prefix }  (the token is returned this ONE time only)
//   POST {action:"revoke", id}                     -> { ok }
declare(strict_types=1);
require __DIR__ . '/db.php';
require_once __DIR__ . '/auth_lib.php';
require_once __DIR__ . '/api_tokens_lib.php';
auth_require_admin();

$pdo = db();
$me = auth_user();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $rows = $pdo->query('SELECT t.id, t.name, t.token_prefix, t.created_at, t.last_used_at, t.expires_at, t.revoked_at, u.username AS creator
        FROM api_tokens t LEFT JOIN users u ON u.id = t.created_by ORDER BY t.revoked_at IS NOT NULL, t.id DESC')->fetchAll();
    json_out(['tokens' => array_map(fn($r) => [
        'id' => (int)$r['id'], 'name' => $r['name'], 'prefix' => $r['token_prefix'], 'created' => (int)$r['created_at'], 'created_by' => $r['creator'],
        'last_used' => $r['last_used_at'] === null ? null : (int)$r['last_used_at'], 'expires' => $r['expires_at'] === null ? null : (int)$r['expires_at'],
        'revoked' => $r['revoked_at'] === null ? null : (int)$r['revoked_at'], 'state' => api_token_state($r),
    ], $rows)]);
}

if ($method !== 'POST') json_out(['error' => 'Method not allowed'], 405);
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) json_out(['error' => 'Send JSON'], 415);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$action = (string)($in['action'] ?? '');

if ($action === 'create') {
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 60) json_out(['error' => 'Name: 1-60 characters', 'code' => 'bad_name'], 400);
    $exp = trim((string)($in['expires'] ?? ''));
    $expiresAt = null;
    if ($exp !== '') {
        $d = DateTime::createFromFormat('!Y-m-d', $exp, new DateTimeZone('Europe/Athens'));
        if (!$d || $d->format('Y-m-d') !== $exp) json_out(['error' => 'Expiry date: YYYY-MM-DD', 'code' => 'bad_date'], 400);
        $expiresAt = $d->setTime(23, 59, 59)->getTimestamp();    // valid until the end of that day, Greek time
        if ($expiresAt <= time()) json_out(['error' => 'The expiry date is in the past', 'code' => 'bad_date'], 400);
    }
    [$id, $token] = api_token_create($pdo, $name, (int)$me['id'], $expiresAt);
    app_log('api', 'Token #' . $id . ' created («' . $name . '»)', $me['name']);
    header('Cache-Control: no-store');
    json_out(['id' => $id, 'token' => $token, 'prefix' => substr($token, 0, API_TOKEN_SHOWN)], 201);
}

if ($action === 'revoke') {
    $id = (int)($in['id'] ?? 0);
    $st = $pdo->prepare('UPDATE api_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL');
    $st->execute([time(), $id]);
    if ($st->rowCount()) app_log('api', 'Token #' . $id . ' revoked', $me['name']);
    json_out(['ok' => true]);
}

json_out(['error' => 'Unknown action'], 400);
