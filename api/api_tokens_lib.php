<?php
// REST API tokens (api/v1/): issued by an administrator (api/tokens.php, My account > API), used by Home Assistant as
// "Authorization: Bearer <token>". Independent of the session cookie.
//
//   - A token is "wefo_" + 32 random bytes from random_bytes() in base64url (43 characters). It is shown ONCE when it is created;
//     the database keeps only its SHA-256 (token_hash) and its first characters (token_prefix) so it can be recognised in the list.
//   - Checking a token: the SHA-256 of what was sent is looked up, then compared again with hash_equals() (constant time).
//     Revoked, expired, or issued by an account that is no longer an administrator (or no longer exists) = refused.
//   - A token is never written to a log or an error message. The log (app_log, kind 'api') keeps only the token id, the
//     endpoint and the HTTP status.
//   - Rate limit: API_RATE_DEFAULT requests a minute per token (config 'api_rate_per_minute'), and a cap on failed
//     authentications per IP so that guessing is pointless (it already is with 256 random bits).
declare(strict_types=1);

const API_TOKEN_PREFIX = 'wefo_';
const API_TOKEN_SHOWN = 12;            // characters kept in token_prefix ("wefo_" + 7)
const API_RATE_DEFAULT = 60;           // requests per minute per token
const API_FAIL_WINDOW = 900;           // failed authentications per IP: window (s) ...
const API_FAIL_MAX = 30;               // ... and how many are allowed in it

/* A new random token (the only time it exists in clear) */
function api_token_new(): string
{
    return API_TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function api_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/* Creates a token row; returns [id, token]. $expiresAt: Unix time or null (never) */
function api_token_create(PDO $pdo, string $name, int $userId, ?int $expiresAt): array
{
    $token = api_token_new();
    $pdo->prepare('INSERT INTO api_tokens (name, token_hash, token_prefix, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$name, api_token_hash($token), substr($token, 0, API_TOKEN_SHOWN), $userId, time(), $expiresAt]);
    return [(int)$pdo->lastInsertId(), $token];
}

/* "active" | "revoked" | "expired" */
function api_token_state(array $row): string
{
    if ($row['revoked_at'] !== null) return 'revoked';
    if ($row['expires_at'] !== null && (int)$row['expires_at'] <= time()) return 'expired';
    return 'active';
}

/* The bearer token of this request, or '' (Apache under CGI/FastCGI passes it as REDIRECT_HTTP_AUTHORIZATION, see api/v1/.htaccess) */
function api_bearer(): string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) if (strcasecmp((string)$k, 'Authorization') === 0) { $h = (string)$v; break; }
    }
    return preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $h, $m) ? $m[1] : '';
}

/**
 * Checks the bearer token. Returns ['ok' => true, 'token' => row] or ['ok' => false, 'status' => 401|403|429, 'error' => message].
 * The messages say nothing about why a token was refused (unknown, revoked and expired all look the same).
 */
function api_authenticate(PDO $pdo): array
{
    $failKey = 'apifail:' . api_client_ip();
    if (api_counter($pdo, $failKey, API_FAIL_WINDOW) >= API_FAIL_MAX) return ['ok' => false, 'status' => 429, 'error' => 'Too many failed attempts, try again later', 'retry' => API_FAIL_WINDOW];
    $tok = api_bearer();
    $bad = ['ok' => false, 'status' => 401, 'error' => 'Invalid or missing API token'];
    if ($tok === '' || !preg_match('/^wefo_[A-Za-z0-9_-]{43}$/', $tok)) { api_counter_bump($pdo, $failKey, API_FAIL_WINDOW); return $bad; }
    $hash = api_token_hash($tok);
    $st = $pdo->prepare('SELECT t.*, u.role AS creator_role FROM api_tokens t LEFT JOIN users u ON u.id = t.created_by WHERE t.token_hash = ?');
    $st->execute([$hash]);
    $row = fetch_one($st);
    if (!$row || !hash_equals((string)$row['token_hash'], $hash) || api_token_state($row) !== 'active') { api_counter_bump($pdo, $failKey, API_FAIL_WINDOW); return $bad; }
    // the token acts for the administrator who issued it: an account that was deleted or is no longer an administrator disables it
    if (($row['creator_role'] ?? null) !== 'admin') return ['ok' => false, 'status' => 403, 'error' => 'This token is not allowed to use the API', 'token' => $row];
    $limit = api_rate_limit();
    $rateKey = 'apirate:' . (int)$row['id'];
    if (api_counter($pdo, $rateKey, 60) >= $limit) return ['ok' => false, 'status' => 429, 'error' => 'Rate limit exceeded', 'retry' => 60, 'token' => $row];
    api_counter_bump($pdo, $rateKey, 60);
    if ($row['last_used_at'] === null || time() - (int)$row['last_used_at'] >= 60) {   // one write a minute is enough for "last used"
        $pdo->prepare('UPDATE api_tokens SET last_used_at = ? WHERE id = ?')->execute([time(), (int)$row['id']]);
    }
    return ['ok' => true, 'token' => $row];
}

function api_rate_limit(): int
{
    $v = (int)(app_config()['api_rate_per_minute'] ?? 0);
    return $v > 0 ? min($v, 10000) : API_RATE_DEFAULT;
}

function api_client_ip(): string
{
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '?');
    return substr(preg_replace('/[^0-9a-fA-F:.]/', '', $ip) ?: '?', 0, 45);
}

/* A fixed-window counter kept in the cache table (body = count, fetched_at = start of the window) */
function api_counter(PDO $pdo, string $key, int $window): int
{
    $st = $pdo->prepare('SELECT body, fetched_at FROM cache WHERE k = ?');
    $st->execute([$key]);
    $row = fetch_one($st);
    return ($row && time() - (int)$row['fetched_at'] < $window) ? (int)$row['body'] : 0;
}

function api_counter_bump(PDO $pdo, string $key, int $window): void
{
    $st = $pdo->prepare('SELECT body, fetched_at FROM cache WHERE k = ?');
    $st->execute([$key]);
    $row = fetch_one($st);
    $fresh = $row && time() - (int)$row['fetched_at'] < $window;
    $pdo->prepare('INSERT OR REPLACE INTO cache (k, body, fetched_at) VALUES (?, ?, ?)')
        ->execute([$key, (string)($fresh ? (int)$row['body'] + 1 : 1), $fresh ? (int)$row['fetched_at'] : time()]);
}

/* Minimal log line for an API call: token id, endpoint, status. No IP, no query string, never the token. Best effort. */
function api_log(?int $tokenId, string $method, string $endpoint, int $status): void
{
    try {
        db()->prepare('INSERT INTO app_log (ts, kind, user, ip, message) VALUES (?, ?, NULL, NULL, ?)')
            ->execute([time(), 'api', ($tokenId !== null ? 'token #' . $tokenId : (api_bearer() !== '' ? 'rejected token' : 'no token')) . ' ' . $method . ' ' . $endpoint . ' ' . $status]);
    } catch (Throwable $e) { /* the log is best effort */ }
}
