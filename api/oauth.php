<?php
/* OAuth 2.1 authorization server for the "Aras Media Manager" MCP connector.
   /.well-known/oauth-protected-resource[/mcp]  /.well-known/oauth-authorization-server  /.well-known/openid-configuration
   /oauth/authorize (admin sign-in + consent)   /oauth/token (code+PKCE, refresh with rotation)   /oauth/register (dynamic client registration)
   Clients: dynamic registration or a client ID metadata document (https client_id). PKCE S256 is required. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/mcp.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
mcp_schema();
$base = mcp_base();

function oa_json(array $a, int $code = 200): never {
    http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Access-Control-Allow-Origin: *');
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
function oa_err(string $e, string $d, int $code = 400): never { oa_json(['error' => $e, 'error_description' => $d], $code); }
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: GET, POST, OPTIONS'); header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version'); http_response_code(204); exit; }

/* ---------- discovery ---------- */
$wk = (string)($_GET['wk'] ?? '');
if ($wk === 'oauth-protected-resource') {
    oa_json(['resource' => mcp_resource(), 'authorization_servers' => [$base], 'scopes_supported' => array_keys(MCP_SCOPES), 'bearer_methods_supported' => ['header'],
        'resource_name' => 'Aras Media Manager', 'resource_documentation' => $base . '/api/mcp.php?docs=1']);
}
if ($wk === 'oauth-authorization-server' || $wk === 'openid-configuration') {
    oa_json(['issuer' => $base, 'authorization_endpoint' => $base . '/oauth/authorize', 'token_endpoint' => $base . '/oauth/token', 'registration_endpoint' => $base . '/oauth/register',
        'revocation_endpoint' => $base . '/oauth/revoke',
        'scopes_supported' => array_keys(MCP_SCOPES), 'response_types_supported' => ['code'], 'response_modes_supported' => ['query'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'], 'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
        'code_challenge_methods_supported' => ['S256'], 'client_id_metadata_document_supported' => true, 'authorization_response_iss_parameter_supported' => true,
        'service_documentation' => $base . '/api/mcp.php?docs=1']);
}
if ($wk !== '') oa_err('not_found', 'Unknown metadata document', 404);

$r = (string)($_GET['r'] ?? '');

/* client lookup: registered clients, or a metadata document at an https client_id (cached for a day) */
function oa_client(string $cid): ?array {
    if ($cid === '' || strlen($cid) > 500) return null;
    $c = q1('SELECT * FROM oauth_clients WHERE client_id = ?', [$cid]);
    if (str_starts_with($cid, 'https://') && (!$c || time() - (int)$c['fetched'] > 86400)) {
        $u = parse_url($cid); if (empty($u['path']) || $u['path'] === '/' || isset($u['fragment'])) return null;
        $doc = mcp_fetch($cid, 64 * 1024); if (is_array($doc)) return $c ?: null;
        $j = json_decode($doc, true);
        if (!is_array($j) || ($j['client_id'] ?? '') !== $cid || !is_array($j['redirect_uris'] ?? null)) return $c ?: null;
        $uris = array_values(array_filter($j['redirect_uris'], fn($x) => is_string($x) && mcp_redirect_ok($x)));
        if (!$uris) return null;
        qexec('INSERT OR REPLACE INTO oauth_clients(client_id, name, redirect_uris, kind, secret_hash, auth_method, fetched, created) VALUES(?,?,?,?,?,?,?,?)',
            [$cid, mb_substr((string)($j['client_name'] ?? parse_url($cid, PHP_URL_HOST)), 0, 80), json_encode($uris), 'cimd', null, 'none', time(), $c['created'] ?? now()]);
        $c = q1('SELECT * FROM oauth_clients WHERE client_id = ?', [$cid]);
    }
    return $c ?: null;
}
function oa_client_auth(array $c): bool {
    if (($c['auth_method'] ?? 'none') === 'none') return true;
    $sec = (string)($_POST['client_secret'] ?? '');
    if ($sec === '' && preg_match('~^Basic\s+(\S+)~i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) { $p = explode(':', (string)base64_decode($m[1]), 2); if (rawurldecode($p[0]) === $c['client_id']) $sec = rawurldecode($p[1] ?? ''); }
    return $sec !== '' && hash_equals((string)$c['secret_hash'], mcp_hash($sec));
}
function oa_issue(string $cid, int $uid, string $scope, string $resource, string $family): array {
    $at = mcp_rand('amm_at_'); $rt = mcp_rand('amm_rt_'); $t = time();
    qexec('INSERT INTO oauth_tokens(token_hash, kind, client_id, user_id, scope, resource, family, exp, created) VALUES(?,?,?,?,?,?,?,?,?)', [mcp_hash($at), 'access', $cid, $uid, $scope, $resource, $family, $t + MCP_ACCESS_TTL, now()]);
    qexec('INSERT INTO oauth_tokens(token_hash, kind, client_id, user_id, scope, resource, family, exp, created) VALUES(?,?,?,?,?,?,?,?,?)', [mcp_hash($rt), 'refresh', $cid, $uid, $scope, $resource, $family, $t + MCP_REFRESH_TTL, now()]);
    if (random_int(1, 20) === 1) qexec('DELETE FROM oauth_tokens WHERE exp < ?', [$t - 86400 * 7]);
    return ['access_token' => $at, 'token_type' => 'Bearer', 'expires_in' => MCP_ACCESS_TTL, 'refresh_token' => $rt, 'scope' => $scope];
}

/* ---------- dynamic client registration (RFC 7591) ---------- */
if ($r === 'register') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') oa_err('invalid_request', 'POST a JSON body', 405);
    if (!mcp_on()) oa_err('access_denied', 'The connector is turned off in the site settings', 403);
    if (!rate_ok('oauth-reg:' . client_ip(), 20, 3600)) oa_err('slow_down', 'Too many registrations', 429);
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) oa_err('invalid_client_metadata', 'Send JSON');
    $uris = array_values(array_filter((array)($in['redirect_uris'] ?? []), 'is_string'));
    if (!$uris) oa_err('invalid_redirect_uri', 'redirect_uris is required');
    foreach ($uris as $u) if (!mcp_redirect_ok($u)) oa_err('invalid_redirect_uri', 'Redirect address not allowed: ' . $u . ' (allowed hosts: ' . implode(', ', mcp_hosts()) . ')');
    $method = in_array($in['token_endpoint_auth_method'] ?? 'none', ['none', 'client_secret_post', 'client_secret_basic'], true) ? (string)($in['token_endpoint_auth_method'] ?? 'none') : 'none';
    $cid = mcp_rand('amm_c_', 18); $secret = $method === 'none' ? null : mcp_rand('amm_cs_');
    $name = mb_substr(trim((string)($in['client_name'] ?? '')) ?: (string)parse_url($uris[0], PHP_URL_HOST), 0, 80);
    qexec('INSERT INTO oauth_clients(client_id, name, redirect_uris, kind, secret_hash, auth_method, fetched, created) VALUES(?,?,?,?,?,?,?,?)', [$cid, $name, json_encode($uris), 'dcr', $secret ? mcp_hash($secret) : null, $method, 0, now()]);
    mcp_log(null, 'oauth:register', true, $name . ' ' . implode(' ', $uris));
    oa_json(['client_id' => $cid, 'client_id_issued_at' => time(), 'client_name' => $name, 'redirect_uris' => $uris, 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
        'token_endpoint_auth_method' => $method, 'scope' => implode(' ', array_keys(MCP_SCOPES))] + ($secret ? ['client_secret' => $secret, 'client_secret_expires_at' => 0] : []), 201);
}

/* ---------- token endpoint ---------- */
if ($r === 'token' || $r === 'revoke') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') oa_err('invalid_request', 'Use POST', 405);
    if (!rate_ok('oauth-tok:' . client_ip(), 60, 300)) oa_err('slow_down', 'Too many requests', 429);
    if (str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) { $j = json_decode((string)file_get_contents('php://input'), true); if (is_array($j)) $_POST = array_map('strval', array_filter($j, 'is_scalar')); }
    $P = fn($k) => trim((string)($_POST[$k] ?? ''));
    $cid = $P('client_id');
    if ($cid === '' && preg_match('~^Basic\s+(\S+)~i', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $cid = rawurldecode(explode(':', (string)base64_decode($m[1]), 2)[0]);
    $client = oa_client($cid);
    if (!$client || !oa_client_auth($client)) oa_err('invalid_client', 'Unknown client or wrong client secret', 401);
    if ($r === 'revoke') { $t = q1('SELECT family FROM oauth_tokens WHERE token_hash = ? AND client_id = ?', [mcp_hash($P('token')), $cid]); if ($t) qexec('UPDATE oauth_tokens SET revoked = 1 WHERE family = ?', [$t['family']]); http_response_code(200); exit; }
    if (!mcp_on()) oa_err('access_denied', 'The connector is turned off in the site settings', 403);
    $grant = $P('grant_type');
    if ($grant === 'authorization_code') {
        $code = q1('SELECT * FROM oauth_codes WHERE code_hash = ?', [mcp_hash($P('code'))]);
        if ($code) qexec('DELETE FROM oauth_codes WHERE code_hash = ?', [$code['code_hash']]); // single use
        if (!$code || (int)$code['exp'] < time() || $code['client_id'] !== $cid) oa_err('invalid_grant', 'The code is invalid, used or expired');
        if ($P('redirect_uri') !== '' && $P('redirect_uri') !== $code['redirect_uri']) oa_err('invalid_grant', 'redirect_uri does not match');
        $ver = $P('code_verifier');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $ver) || !hash_equals((string)$code['challenge'], rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '='))) oa_err('invalid_grant', 'PKCE verification failed');
        if ($P('resource') !== '' && rtrim($P('resource'), '/') !== rtrim((string)$code['resource'], '/')) oa_err('invalid_target', 'resource does not match the authorization');
        $tok = oa_issue($cid, (int)$code['user_id'], (string)$code['scope'], (string)$code['resource'], bin2hex(random_bytes(12)));
        mcp_log(['user' => ['id' => $code['user_id']], 'client_name' => $client['name']], 'oauth:token', true, 'connected, scopes: ' . $code['scope']);
        oa_json($tok);
    }
    if ($grant === 'refresh_token') {
        $old = q1("SELECT * FROM oauth_tokens WHERE token_hash = ? AND kind = 'refresh'", [mcp_hash($P('refresh_token'))]);
        if (!$old || $old['client_id'] !== $cid) oa_err('invalid_grant', 'Unknown refresh token');
        if ((int)$old['revoked']) { qexec('UPDATE oauth_tokens SET revoked = 1 WHERE family = ?', [$old['family']]); mcp_log(['user' => ['id' => $old['user_id']], 'client_name' => $client['name']], 'oauth:reuse', false, 'old refresh token used again: connection closed'); oa_err('invalid_grant', 'Refresh token was already used; the connection was closed for safety. Connect again.'); }
        if ((int)$old['exp'] < time()) oa_err('invalid_grant', 'Refresh token expired. Connect again.');
        $u = q1('SELECT * FROM users WHERE id = ?', [(int)$old['user_id']]);
        if (!$u || !in_array('posts', user_perms($u), true)) { qexec('UPDATE oauth_tokens SET revoked = 1 WHERE family = ?', [$old['family']]); oa_err('invalid_grant', 'The site user of this connection no longer has access to articles'); }
        $scope = (string)$old['scope'];
        if ($P('scope') !== '') { $want = mcp_scope_list($P('scope')); $scope = implode(' ', array_values(array_intersect(mcp_scope_list($scope), $want))) ?: $scope; }
        qexec('UPDATE oauth_tokens SET revoked = 1 WHERE token_hash = ?', [$old['token_hash']]);
        qexec("UPDATE oauth_tokens SET revoked = 1 WHERE family = ? AND kind = 'access'", [$old['family']]);
        oa_json(oa_issue($cid, (int)$old['user_id'], $scope, (string)$old['resource'], (string)$old['family']));
    }
    oa_err('unsupported_grant_type', 'Use authorization_code or refresh_token');
}

/* ---------- authorize: admin signs in, then approves ---------- */
if ($r !== 'authorize') oa_err('not_found', 'Unknown endpoint', 404);
start_session();
$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$S = fn($k) => trim((string)($src[$k] ?? ''));
$client = oa_client($S('client_id'));
$redir = $S('redirect_uri');
$uris = $client ? (json_decode((string)$client['redirect_uris'], true) ?: []) : [];
if (!$client || ($redir !== '' && !in_array($redir, $uris, true))) oa_page('لا يمكن إكمال الربط', '<p>التطبيق الذي طلب الاتصال غير معروف، أو عنوان العودة غير مسموح. ابدأ الربط من جديد من ChatGPT.</p>', 400);
if ($redir === '') { if (count($uris) !== 1) oa_page('لا يمكن إكمال الربط', '<p>عنوان العودة مفقود.</p>', 400); $redir = $uris[0]; }
$back = function (array $q) use ($redir, $S, $base): never { $q['state'] = $S('state'); $q['iss'] = $base; $q = array_filter($q, fn($v) => $v !== ''); header('Location: ' . $redir . (str_contains($redir, '?') ? '&' : '?') . http_build_query($q)); exit; };
if (!mcp_on()) $back(['error' => 'access_denied', 'error_description' => 'The connector is turned off in the site settings']);
if ($S('response_type') !== 'code') $back(['error' => 'unsupported_response_type']);
if ($S('code_challenge_method') !== 'S256' || !preg_match('~^[A-Za-z0-9_-]{43}$~', $S('code_challenge'))) $back(['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required']);
$resource = $S('resource') !== '' ? rtrim($S('resource'), '/') : mcp_resource();
if ($resource !== mcp_resource() && $resource !== $base) $back(['error' => 'invalid_target', 'error_description' => 'Unknown resource']);
$want = $S('scope') !== '' ? mcp_scope_list($S('scope')) : ['articles:read', 'articles:write'];
if (!$want) $want = ['articles:read'];

$uid = (int)($_SESSION['uid'] ?? 0);
$me = $uid ? q1('SELECT * FROM users WHERE id = ?', [$uid]) : null;
if (!$me) { $_SESSION['oauth_back'] = '/oauth/authorize?' . http_build_query(array_intersect_key($src, array_flip(['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource']))); header('Location: /admin/'); exit; }
if (!in_array('posts', user_perms($me), true)) oa_page('لا تملك الصلاحية', '<p>حسابك في اللوحة لا يملك صلاحية «المقالات»، لذلك لا يمكنه ربط ChatGPT بالموقع. اطلب من مدير الموقع إضافة الصلاحية.</p>', 403);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf($_POST['csrf'] ?? null)) oa_page('انتهت صلاحية الصفحة', '<p>أعد المحاولة من ChatGPT.</p>', 400);
    if (($_POST['decision'] ?? '') !== 'allow') { mcp_log(['user' => $me, 'client_name' => $client['name']], 'oauth:deny', false, 'connection refused'); $back(['error' => 'access_denied', 'error_description' => 'The site admin refused the connection']); }
    $granted = array_values(array_intersect($want, (array)($_POST['scopes'] ?? [])));
    if (!in_array('articles:read', $granted, true)) array_unshift($granted, 'articles:read');
    $code = mcp_rand('amm_code_');
    qexec('INSERT INTO oauth_codes(code_hash, client_id, user_id, redirect_uri, challenge, scope, resource, exp) VALUES(?,?,?,?,?,?,?,?)', [mcp_hash($code), $client['client_id'], $uid, $redir, $S('code_challenge'), implode(' ', $granted), mcp_resource(), time() + 600]);
    qexec('DELETE FROM oauth_codes WHERE exp < ?', [time()]);
    notify('post', 'تم ربط ' . $client['name'] . ' بالموقع عبر Aras Media Manager', 'الصلاحيات: ' . implode('، ', array_map(fn($s) => MCP_SCOPES[$s], $granted)), '?p=gpt', (string)($me['name'] ?: $me['email']));
    $back(['code' => $code]);
}
$host = (string)parse_url($redir, PHP_URL_HOST);
$rows = '';
foreach ($want as $s) $rows .= '<label class="sc"><input type="checkbox" name="scopes[]" value="' . h($s) . '"' . ($s === 'articles:read' ? ' checked disabled' : ($s === 'articles:write' ? ' checked' : '')) . '><span><b>' . h(MCP_SCOPES[$s]) . '</b><small>' . h($s) . '</small></span></label>'
    . ($s === 'articles:read' ? '<input type="hidden" name="scopes[]" value="articles:read">' : '');
$hid = ''; foreach (['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource'] as $k) $hid .= '<input type="hidden" name="' . $k . '" value="' . h($S($k)) . '">';
oa_page('ربط ' . $client['name'] . ' بموقع آراس ميديا', '<p class="who">مسجّل باسم <b>' . h($me['name'] ?: $me['email']) . '</b></p>
<div class="app"><b>' . h($client['name']) . '</b><small>يعود إلى: ' . h($host) . '</small></div>
<p>يطلب هذا التطبيق الاتصال بموقع aras-tr.com عبر «Aras Media Manager». اختر ما تسمح به:</p>
<form method="post" action="/oauth/authorize">' . $hid . '<input type="hidden" name="csrf" value="' . h(csrf()) . '">' . $rows . '
<p class="note">المقالات التي ينشئها ChatGPT تُحفظ دائماً كمسودات. تعديلات المقالات المنشورة تُحفظ كنسخة بانتظار الموافقة. النشر يحتاج صلاحية «النشر» وطلباً صريحاً في كل مرة. يمكنك إلغاء الاتصال في أي وقت من لوحة الإدارة.</p>
<div class="bt"><button name="decision" value="allow" class="ok">السماح بالاتصال</button><button name="decision" value="deny" class="no">رفض</button></div></form>');

function oa_page(string $title, string $body, int $code = 200): never {
    http_response_code($code); header('Content-Type: text/html; charset=utf-8'); header('X-Frame-Options: DENY'); header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . h($title) . '</title>
<style>body{margin:0;background:#EEF2FB;font:16px/1.7 system-ui,"Segoe UI",Tahoma,sans-serif;color:#0C0F60;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}
.c{background:#fff;border-radius:20px;box-shadow:0 10px 40px rgba(12,15,96,.12);max-width:480px;width:100%;padding:28px}h1{font-size:21px;margin:0 0 12px}.brand{color:#3B5BFF;font-weight:800;font-size:14px;margin-bottom:6px}
.app{background:#F4F6FE;border-radius:14px;padding:12px 16px;margin:12px 0;display:flex;flex-direction:column}.app small,.sc small,.who{color:#5A6185}.sc{display:flex;gap:10px;align-items:flex-start;border:1px solid #E1E6F5;border-radius:12px;padding:10px 12px;margin:8px 0;cursor:pointer}
.sc input{margin-top:6px;width:18px;height:18px}.sc span{display:flex;flex-direction:column}.note{font-size:13px;color:#5A6185;background:#FFF8E6;border-radius:12px;padding:10px 12px}
.bt{display:flex;gap:10px;margin-top:14px}button{flex:1;border:0;border-radius:999px;padding:12px;font:inherit;font-weight:700;cursor:pointer}.ok{background:#3B5BFF;color:#fff}.no{background:#EEF0F7;color:#0C0F60}</style>
<div class="c"><div class="brand">Aras Media Manager</div><h1>' . h($title) . '</h1>' . $body . '</div></html>';
    exit;
}
