<?php
// Issues a REST API token from the command line and writes it straight into files, so it never has to be copied, pasted or
// shown on screen (useful over SSH, where pasting may not work). Command line only.
//
//   sudo -u www-data php tools/api-token.php <admin-user> "<token name>" <folder for the files>
//   e.g. sudo -u www-data php tools/api-token.php santono "ha_cli" /tmp/wefo-tok
//
// Writes, with permissions 600:
//   <folder>/wefo-token.txt     "Authorization: Bearer wefo_…"   for: curl -H @<folder>/wefo-token.txt https://…/api/v1/…
//   <folder>/ha-secrets.yaml    wefo_auth: "Bearer wefo_…"       the line for Home Assistant's secrets.yaml
// It prints only the token id and its first characters (as the My account > API list shows them). The token acts for <admin-user>,
// who must be an administrator; revoke it in My account > API. Creating it is written to the activity log, never the token.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../api/db.php';
require __DIR__ . '/../api/api_tokens_lib.php';

[, $user, $name, $dir] = $argv + [null, null, null, null];
if (!$user || !$name || !$dir) { fwrite(STDERR, "usage: php tools/api-token.php <admin-user> \"<token name>\" <folder>\n"); exit(2); }
$name = trim(mb_substr($name, 0, 60));
$pdo = db();
$st = $pdo->prepare('SELECT id, username, role FROM users WHERE username = ?');
$st->execute([$user]);
$u = fetch_one($st);
if (!$u || $u['role'] !== 'admin') { fwrite(STDERR, "not an administrator: $user\n"); exit(1); }
if (!is_dir($dir) && !mkdir($dir, 0700, true)) { fwrite(STDERR, "cannot create $dir\n"); exit(1); }
umask(0077);
$files = [$dir . '/wefo-token.txt', $dir . '/ha-secrets.yaml'];
foreach ($files as $f) if (file_exists($f)) { fwrite(STDERR, "already exists, not overwritten: $f\n"); exit(1); }

[$id, $token] = api_token_create($pdo, $name, (int)$u['id'], null);
file_put_contents($files[0], "Authorization: Bearer $token\n");
file_put_contents($files[1], "wefo_auth: \"Bearer $token\"\n");
foreach ($files as $f) chmod($f, 0600);
app_log('api', 'Token #' . $id . ' created («' . $name . '», command line)', $u['username']);
echo "token #{$id} «{$name}» created: " . substr($token, 0, API_TOKEN_SHOWN) . "…\n";
foreach ($files as $f) echo "  written: $f\n";
