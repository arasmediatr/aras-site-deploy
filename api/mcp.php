<?php
/* "Aras Media Manager" MCP server (Streamable HTTP, JSON responses). URL: https://aras-tr.com/mcp
   POST JSON-RPC: initialize, notifications/*, ping, tools/list, tools/call. Bearer token from /oauth (scopes articles:read|write|publish).
   GET ?openapi=1 → OpenAPI description (public, no secrets). GET ?docs=1 → short docs. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/mcp.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
mcp_schema();

if (isset($_GET['openapi'])) { header('Content-Type: application/json; charset=utf-8'); header('Access-Control-Allow-Origin: *'); echo json_encode(mcp_openapi(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); exit; }
if (isset($_GET['docs'])) { header('Content-Type: text/plain; charset=utf-8'); echo "Aras Media Manager MCP server\nURL: " . mcp_resource() . "\nAuth: OAuth 2.1 (PKCE S256), metadata at " . mcp_base() . "/.well-known/oauth-protected-resource\nScopes: " . implode(', ', array_keys(MCP_SCOPES)) . "\nTools: " . implode(', ', array_column(mcp_tools(), 'name')) . "\nOpenAPI: " . mcp_resource() . "?openapi=1\n"; exit; }

$m = $_SERVER['REQUEST_METHOD'];
if ($m === 'OPTIONS') { header('Access-Control-Allow-Origin: *'); header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS'); header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Session-Id, MCP-Protocol-Version, Last-Event-ID'); header('Access-Control-Expose-Headers: Mcp-Session-Id, WWW-Authenticate'); http_response_code(204); exit; }
header('Access-Control-Allow-Origin: *'); header('Access-Control-Expose-Headers: Mcp-Session-Id, WWW-Authenticate');

/* ---------- auth ---------- */
function mcp_401(string $err = '', string $desc = ''): never {
    header('WWW-Authenticate: Bearer resource_metadata="' . mcp_base() . '/.well-known/oauth-protected-resource", scope="' . implode(' ', array_keys(MCP_SCOPES)) . '"' . ($err ? ', error="' . $err . '", error_description="' . addslashes($desc) . '"' : ''));
    http_response_code(401); header('Content-Type: application/json'); echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $desc ?: 'Authentication required']]); exit;
}
$auth = null;
$hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('~^Bearer\s+(\S+)$~i', trim($hdr), $bm)) mcp_401();
if (!rate_ok('mcp-bad:' . client_ip(), 30, 900)) { http_response_code(429); exit; }
$tk = q1("SELECT t.*, c.name AS client_name FROM oauth_tokens t LEFT JOIN oauth_clients c ON c.client_id = t.client_id WHERE t.token_hash = ? AND t.kind = 'access'", [mcp_hash($bm[1])]);
if (!$tk || (int)$tk['revoked'] || (int)$tk['exp'] < time()) mcp_401('invalid_token', 'The access token is invalid, expired or revoked');
if (rtrim((string)$tk['resource'], '/') !== mcp_resource()) mcp_401('invalid_token', 'The token was issued for another resource');
if (!mcp_on()) mcp_401('invalid_token', 'The connector is turned off in the site settings');
$user = q1('SELECT * FROM users WHERE id = ?', [(int)$tk['user_id']]);
if (!$user || !in_array('posts', user_perms($user), true)) mcp_401('invalid_token', 'The site user of this connection has no access to articles');
qexec('DELETE FROM rl WHERE k = ?', ['mcp-bad:' . client_ip()]);
if ((string)$tk['last_used'] < date('Y-m-d H:i:s', time() - 60)) qexec('UPDATE oauth_tokens SET last_used = ? WHERE id = ?', [now(), (int)$tk['id']]);
$auth = ['user' => $user, 'scopes' => mcp_scope_list((string)$tk['scope']), 'client_name' => (string)($tk['client_name'] ?: 'MCP client'), 'family' => (string)$tk['family']];

if ($m === 'GET') { http_response_code(405); header('Allow: POST, DELETE'); exit; } // no server-to-client stream
if ($m === 'DELETE') { http_response_code(204); exit; }
if ($m !== 'POST') { http_response_code(405); exit; }
if (!rate_ok('mcp:' . $auth['family'], 120, 60)) { http_response_code(429); header('Retry-After: 60'); header('Content-Type: application/json'); echo '{"jsonrpc":"2.0","id":null,"error":{"code":-32000,"message":"Too many requests, wait a minute"}}'; exit; }

$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 12 * 1024 * 1024) { http_response_code(413); exit; }
$in = json_decode($raw, true);
if (!is_array($in)) { header('Content-Type: application/json'); echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]); exit; }
$batch = array_is_list($in) && $in !== [];
$out = [];
foreach ($batch ? $in : [$in] as $msg) { $r = is_array($msg) ? mcp_handle($msg, $auth) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']]; if ($r !== null) $out[] = $r; }
if (!$out) { http_response_code(202); exit; }
header('Content-Type: application/json; charset=utf-8');
echo json_encode($batch ? $out : $out[0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
exit;

function mcp_handle(array $msg, array $auth): ?array {
    $id = $msg['id'] ?? null; $method = (string)($msg['method'] ?? ''); $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
    if (!array_key_exists('id', $msg)) return null; // notification (initialized, cancelled …)
    $ok = fn($res) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $res];
    $fail = fn(int $c, string $t) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $c, 'message' => $t]];
    switch ($method) {
        case 'initialize':
            $v = (string)($params['protocolVersion'] ?? ''); $v = in_array($v, MCP_PROTOCOLS, true) ? $v : MCP_PROTOCOLS[0];
            header('Mcp-Session-Id: ' . bin2hex(random_bytes(16)));
            mcp_log($auth, 'initialize', true, (string)($params['clientInfo']['name'] ?? '') . ' ' . $v);
            return $ok(['protocolVersion' => $v, 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'aras-media-manager', 'title' => 'Aras Media Manager', 'version' => '1.0.0'],
                'instructions' => mcp_instructions()]);
        case 'ping': return $ok((object)[]);
        case 'tools/list': return $ok(['tools' => array_map(fn($t) => array_diff_key($t, ['scope' => 1]), mcp_tools())]);
        case 'tools/call':
            $name = (string)($params['name'] ?? ''); $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $tool = null; foreach (mcp_tools() as $t) if ($t['name'] === $name) $tool = $t;
            if (!$tool) return $fail(-32602, "Unknown tool: $name");
            if (!in_array($tool['scope'], $auth['scopes'], true)) {
                mcp_log($auth, $name, false, 'missing permission ' . $tool['scope']);
                return $ok(mcp_result(['error' => 'permission_denied', 'message' => "This connection does not have the \"{$tool['scope']}\" permission. A site admin must disconnect and connect again with that permission ticked (admin → النشر من ChatGPT)."], true));
            }
            if ($tool['scope'] !== 'articles:read' && !rate_ok('mcpw:' . $auth['family'], 60, 3600)) return $ok(mcp_result(['error' => 'rate_limited', 'message' => 'Too many changes in one hour. Try again later.'], true));
            try {
                $res = ('tool_' . $name)($args, $auth);
                mcp_log($auth, $name, true, mcp_brief($args, $res));
                return $ok(mcp_result($res));
            } catch (McpErr $e) {
                mcp_log($auth, $name, false, $e->getMessage());
                return $ok(mcp_result(['error' => 'invalid_request', 'message' => $e->getMessage()], true));
            } catch (Throwable $e) {
                error_log('mcp ' . $name . ': ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
                mcp_log($auth, $name, false, 'server error');
                return $ok(mcp_result(['error' => 'server_error', 'message' => 'The server could not complete this request.'], true));
            }
        default:
            if (str_starts_with($method, 'resources/') || str_starts_with($method, 'prompts/')) return $ok([explode('/', $method)[0] => []]);
            return $fail(-32601, "Method not found: $method");
    }
}
function mcp_result(array $data, bool $err = false): array {
    return ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)]], 'structuredContent' => $data, 'isError' => $err];
}
function mcp_brief(array $a, array $r): string {
    $p = []; foreach (['id', 'title', 'query', 'name', 'key', 'url'] as $k) if (isset($a[$k]) && is_scalar($a[$k])) $p[] = $k . '=' . mb_substr((string)$a[$k], 0, 80);
    if (isset($r['id'])) $p[] = '→ #' . $r['id']; if (isset($r['status'])) $p[] = (string)$r['status'];
    return implode(' ', $p);
}
function mcp_instructions(): string {
    return "Aras Media Manager manages the blog of aras-tr.com (Aras Media, a digital-marketing and AI agency; articles are in Arabic).\n"
        . "Workflow: 1) getBlogInfo for rules, categories and permissions. 2) searchArticles to avoid writing a topic that already exists. 3) getSitePages for 2-5 internal links. "
        . "4) createArticle (always saved as a draft). 5) validateArticle and fix the errors/warnings with updateArticle/updateArticleSEO. "
        . "6) Only when the user explicitly asks to publish, call publishArticle with confirm=true.\n"
        . "Content: clean HTML with <h2>/<h3> sections, short paragraphs, lists, tables, <div class=\"note-box\"> for tips and <p class=\"cta-btn\"><a href=\"/contact/\">…</a></p> for a call to action. No <h1> (the title is the H1), no scripts or inline JS. "
        . "Put FAQ items in the faq field (they are shown on the page and become FAQPage schema). Every image needs alt text.";
}

/* ---------- tool definitions ---------- */
function mcp_tools(): array {
    $s = fn(string $d, array $x = []) => ['type' => 'string', 'description' => $d] + $x;
    $i = fn(string $d, array $x = []) => ['type' => 'integer', 'description' => $d] + $x;
    $arr = fn(string $d) => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $d];
    $faq = ['type' => 'array', 'description' => 'FAQ shown under the article and published as FAQPage structured data (max 20)', 'items' => ['type' => 'object', 'required' => ['question', 'answer'], 'properties' => ['question' => ['type' => 'string'], 'answer' => ['type' => 'string', 'description' => 'Plain text or simple HTML']]]];
    $seo = ['seo_title' => $s('SEO title, max 60 characters'), 'meta_description' => $s('Meta description, 120-160 characters'), 'focus_keyword' => $s('Main keyword (stored first in keywords)'), 'keywords' => $arr('Supporting keywords'),
        'canonical' => $s('Full https canonical URL; empty = the article\'s own address'), 'robots' => $s('Robots directive', ['enum' => MCP_ROBOTS]), 'schema_type' => $s('Article schema type', ['enum' => ['BlogPosting', 'Article', 'NewsArticle']]),
        'faq' => $faq, 'cover_alt' => $s('Alt text of the cover image')];
    $art = ['title' => $s('Article title (shown as H1), max 200 characters'), 'content' => $s('Article body. HTML (h2, h3, p, ul, ol, li, table, blockquote, strong, em, a, img, figure, div.note-box, p.cta-btn) or Markdown'),
        'content_format' => $s('Format of content', ['enum' => ['html', 'markdown']]), 'excerpt' => $s('1-2 sentence summary for cards and feeds'), 'category' => $s('Category key or name (getCategories)'),
        'tags' => $arr('3-8 tags'), 'slug' => $s('URL slug, e.g. تسويق-عقاري (becomes /slug/)'), 'cover_image' => $s('Cover: media id, /assets/uploads/… URL from uploadImage, or an https image link')] + $seo;
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    $rw = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    $T = fn($name, $title, $desc, $scope, $props, $req, $ann) => ['name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => ['type' => 'object', 'properties' => (object)$props, 'required' => $req, 'additionalProperties' => false], 'annotations' => ['title' => $title] + $ann, 'scope' => $scope];
    $page = ['page' => $i('Page number, from 1', ['minimum' => 1]), 'per_page' => $i('Items per page (max 50)', ['minimum' => 1, 'maximum' => 50])];
    return [
        $T('getBlogInfo', 'Blog info and rules', 'Site and blog overview: writing rules, allowed HTML, categories, article counts, publishing policy and this connection\'s permissions. Call first.', 'articles:read', [], [], $ro),
        $T('searchArticles', 'Search articles', 'Search blog articles by words in the title, text, keywords or tags, with filters and pagination. Returns summaries (no body).', 'articles:read',
            ['query' => $s('Words to search for (empty = all)'), 'status' => $s('Filter by status', ['enum' => ['any', 'published', 'draft', 'hidden']]), 'category' => $s('Category key'), 'tag' => $s('Tag'),
             'order' => $s('Sort order', ['enum' => ['newest', 'oldest', 'updated', 'title']])] + $page, [], $ro),
        $T('getArticle', 'Get article', 'Full article: HTML content, SEO fields, FAQ, cover, tags, status and any pending revision.', 'articles:read', ['id' => $i('Article id'), 'include_pending' => ['type' => 'boolean', 'description' => 'Return the pending (not yet approved) revision instead of the live text, if one exists']], ['id'], $ro),
        $T('createArticle', 'Create draft article', 'Create a new article. It is ALWAYS saved as a draft (never published). Refuses duplicates (same title or same text as an existing article).', 'articles:write', $art, ['title', 'content'], $rw),
        $T('updateArticle', 'Update article', 'Change an article. Drafts are updated directly. For a published article the change is saved as a pending revision and the live page does not change until publishArticle. Send only the fields to change.', 'articles:write', ['id' => $i('Article id')] + $art, ['id'], $rw + ['idempotentHint' => true]),
        $T('publishArticle', 'Publish article', 'Publish a draft, or apply the pending revision of a published article, so it goes live on aras-tr.com. Only call after the user explicitly asked to publish this article. Requires confirm=true.', 'articles:publish',
            ['id' => $i('Article id'), 'confirm' => ['type' => 'boolean', 'description' => 'Must be true: the user explicitly approved publishing'], 'date' => $s('Optional publish date YYYY-MM-DD (default today for a draft)')], ['id', 'confirm'], ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true]),
        $T('uploadImage', 'Upload image', 'Add an image to the media library from an https link or base64 data (JPG/PNG/WEBP/GIF, max 8 MB). Alt text is required. Can set it as an article cover.', 'articles:write',
            ['url' => $s('https link of the image'), 'data_base64' => $s('Image bytes in base64 (instead of url)'), 'alt' => $s('Alt text: describe the image, include the keyword naturally'), 'title' => $s('Image title'), 'caption' => $s('Caption / description'),
             'set_as_cover_for' => $i('Optional article id to use this image as its cover')], ['alt'], $rw),
        $T('getMedia', 'Get media', 'List or search the media library, or get one item by id or URL (with the articles that use it).', 'articles:read', ['id' => $i('Media id'), 'url' => $s('Media URL'), 'query' => $s('Search in alt, title, caption or file name')] + $page, [], $ro),
        $T('updateMedia', 'Update media', 'Change the alt text, title or caption of an image in the media library. Article images without alt get this alt on the page.', 'articles:write', ['id' => $i('Media id'), 'url' => $s('Media URL (instead of id)'), 'alt' => $s('Alt text'), 'title' => $s('Title'), 'caption' => $s('Caption')], [], $rw + ['idempotentHint' => true]),
        $T('getCategories', 'Get categories', 'Blog categories with key, name, URL, SEO texts and article counts.', 'articles:read', [], [], $ro),
        $T('createCategory', 'Create category', 'Create a new blog category (with its own page).', 'articles:write', ['name' => $s('Category name'), 'slug' => $s('URL slug'), 'seo_title' => $s('SEO title'), 'meta_description' => $s('Meta description'), 'intro' => $s('Intro text shown on the category page'), 'focus_keyword' => $s('Focus keyword')], ['name'], $rw),
        $T('updateCategory', 'Update category', 'Change a category\'s name or SEO texts (its URL is changed only from the admin panel).', 'articles:write', ['key' => $s('Category key'), 'name' => $s('Category name'), 'seo_title' => $s('SEO title'), 'meta_description' => $s('Meta description'), 'intro' => $s('Intro text'), 'focus_keyword' => $s('Focus keyword')], ['key'], $rw + ['idempotentHint' => true]),
        $T('getTags', 'Get tags', 'Tags used on articles with counts (and tags created for future use).', 'articles:read', ['query' => $s('Filter by text')] + $page, [], $ro),
        $T('createTag', 'Create tag', 'Register a tag so it is suggested for future articles. Tags are attached to articles with the tags field.', 'articles:write', ['name' => $s('Tag'), 'description' => $s('What the tag covers')], ['name'], $rw),
        $T('getSitePages', 'Get site pages', 'Pages of aras-tr.com (services, about, portfolio, offers, blog categories) with title, URL and description, to choose internal links.', 'articles:read',
            ['lang' => $s('Language', ['enum' => ['ar', 'en', 'tr', 'all']]), 'group' => $s('Group', ['enum' => ['main', 'services', 'about', 'portfolio', 'offers-legal', 'blog-category']]), 'query' => $s('Search in title or description')] + $page, [], $ro),
        $T('getArticleSEO', 'Get article SEO', 'SEO / GEO / AEO fields of an article and its live score: SEO title, meta description, keywords, canonical, robots, schema type, FAQ, cover alt, score per area and the issues to fix.', 'articles:read', ['id' => $i('Article id'), 'include_pending' => ['type' => 'boolean', 'description' => 'Check the pending revision if one exists (default true)']], ['id'], $ro),
        $T('updateArticleSEO', 'Update article SEO', 'Change SEO / GEO / AEO fields: SEO title, meta description, focus keyword, keywords, canonical, robots, schema type, FAQ (FAQPage schema) and cover alt. Published articles get a pending revision.', 'articles:write', ['id' => $i('Article id')] + $seo, ['id'], $rw + ['idempotentHint' => true]),
        $T('getArticleStatus', 'Get article status', 'Status of an article: draft / published / hidden, live URL, indexing, pending revision, last change and SEO score.', 'articles:read', ['id' => $i('Article id')], ['id'], $ro),
        $T('validateArticle', 'Validate article', 'Check an article before publishing: HTML, heading order, internal links that lead nowhere, images without alt, structured data (Article, BreadcrumbList, FAQPage) and the SEO/GEO score with issues. Give id, or title+content to check text that is not saved.', 'articles:read',
            ['id' => $i('Article id (checks the pending revision if one exists)'), 'title' => $s('Title (when checking unsaved text)'), 'content' => $s('HTML or Markdown to check'), 'content_format' => $s('Format', ['enum' => ['html', 'markdown']]), 'seo_title' => $s('SEO title'), 'meta_description' => $s('Meta description'), 'focus_keyword' => $s('Focus keyword'), 'faq' => $faq], [], $ro),
    ];
}

/* ---------- tools ---------- */
function mcp_page(array $a): array { $pp = max(1, min(50, (int)($a['per_page'] ?? 20))); $pg = max(1, (int)($a['page'] ?? 1)); return [$pg, $pp, ($pg - 1) * $pp]; }
function mcp_paged(array $items, int $total, int $pg, int $pp, string $key = 'items'): array { return [$key => $items, 'total' => $total, 'page' => $pg, 'per_page' => $pp, 'total_pages' => (int)ceil($total / $pp), 'has_more' => $pg * $pp < $total]; }
function mcp_effective(array $p, bool $pending = true): array { if ($pending && ($d = mcp_pending((int)$p['id']))) { unset($d['_saved'], $d['src'], $d['faq_text'], $d['status'], $d['slug']); $p = array_merge($p, array_filter($d, fn($v) => $v !== null)); } return $p; }

function tool_getBlogInfo(array $a, array $auth): array {
    $cnt = []; foreach (qall('SELECT status, COUNT(*) n FROM posts GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
    $cats = []; foreach (cats() as $k => $c) $cats[] = ['key' => $k, 'name' => $c['name']];
    return ['site' => ['name' => 'Aras Media (آراس ميديا)', 'url' => mcp_base() . '/', 'blog_url' => mcp_base() . enc_path(blog_path()), 'language' => 'ar', 'direction' => 'rtl',
            'about' => 'Digital marketing and AI agency in Istanbul: SEO and GEO, paid ads, social media, web design, CRM, content, medical tourism and real-estate marketing.'],
        'articles' => ['published' => $cnt['published'] ?? 0, 'drafts' => $cnt['draft'] ?? 0, 'hidden' => $cnt['hidden'] ?? 0], 'categories' => $cats,
        'your_permissions' => $auth['scopes'], 'connected_as' => (string)($auth['user']['name'] ?: 'site user'),
        'publishing_policy' => 'New articles are always drafts. Edits to published articles become a pending revision. publishArticle (needs articles:publish and confirm=true) is the only way to put content live; call it only after the user explicitly asks.',
        'writing_rules' => ['Arabic (Modern Standard), clear and practical, speak to business owners.', 'Title is the H1: do not add <h1> in content. Use <h2> sections and <h3> sub-sections.', '800-1800 words; short paragraphs; lists and a comparison table where useful.',
            'Start with a 2-3 sentence direct answer (good for AI answers / GEO).', '2-5 internal links to relevant services or articles (getSitePages) and 1-2 trusted external sources.', 'End with a CTA to contact Aras Media.', 'Add 3-6 FAQ items in the faq field.', 'Every image needs descriptive alt text.'],
        'allowed_html' => ['tags' => array_keys(MCP_TAGS), 'classes' => ['note-box' => '<div class="note-box"><p>tip</p></div>', 'cta-box' => '<div class="cta-box"><h3>…</h3><p>…</p><p class="cta-btn"><a href="/contact/">…</a></p></div>', 'cta-btn' => '<p class="cta-btn"><a href="/contact/">احجز استشارة مجانية</a></p>'],
            'removed' => 'script, style, iframe, forms, event handlers (on*), javascript: links, unknown tags'],
        'limits' => ['requests_per_minute' => 120, 'changes_per_hour' => 60, 'image_max_mb' => 8, 'content_max_kb' => 400]];
}
function tool_searchArticles(array $a): array {
    [$pg, $pp, $off] = mcp_page($a); $w = ['1=1']; $v = [];
    $st = (string)($a['status'] ?? 'any'); if (in_array($st, ['published', 'draft', 'hidden'], true)) { $w[] = 'status = ?'; $v[] = $st; }
    if (!empty($a['category'])) { $w[] = 'cat = ?'; $v[] = (string)$a['category']; }
    if (!empty($a['tag'])) { $w[] = "(',' || replace(tags, ', ', ',') || ',') LIKE ?"; $v[] = '%,' . trim((string)$a['tag']) . ',%'; }
    foreach (array_slice(preg_split('~\s+~u', trim((string)($a['query'] ?? ''))) ?: [], 0, 6) as $word) if ($word !== '') { $w[] = '(title LIKE ? OR excerpt LIKE ? OR keywords LIKE ? OR tags LIKE ? OR content LIKE ?)'; array_push($v, ...array_fill(0, 5, '%' . $word . '%')); }
    $order = ['oldest' => 'date ASC, id ASC', 'updated' => 'updated DESC', 'title' => 'title ASC'][(string)($a['order'] ?? '')] ?? 'date DESC, id DESC';
    $where = implode(' AND ', $w);
    $total = (int)qval("SELECT COUNT(*) FROM posts WHERE $where", $v);
    $rows = qall("SELECT * FROM posts WHERE $where ORDER BY $order LIMIT $pp OFFSET $off", $v);
    return mcp_paged(array_map(fn($p) => mcp_article($p, false), $rows), $total, $pg, $pp, 'articles');
}
function tool_getArticle(array $a): array { $p = mcp_post((int)($a['id'] ?? 0)); return mcp_article(!empty($a['include_pending']) ? mcp_effective($p) : $p); }
function tool_createArticle(array $a, array $auth): array {
    if (!rate_ok('mcp-create:' . $auth['family'], 30, 3600)) throw new McpErr('Too many new articles in one hour.');
    $f = mcp_fields($a, null);
    if (empty($f['title']) || empty($f['content'])) throw new McpErr('title and content are required.');
    if ($d = mcp_dupe($f['title'], $f['content'])) throw new McpErr("An article with the {$d['why']} already exists: #{$d['id']} \"{$d['title']}\" ({$d['status']}). Update it with updateArticle, or change the title/topic.");
    $slug = $f['slug'] ?? (trim(slugify($f['title']), '-') ?: 'post');
    if (!isset($f['slug']) && !url_free('/' . $slug . '/', '', 0)) $slug .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    $f['slug'] = $slug;
    $f += ['cat' => isset(cats()[setting('gpt_api_cat')]) ? setting('gpt_api_cat') : array_key_first(cats()), 'excerpt' => mb_substr(mcp_plain($f['content']), 0, 280)];
    $id = max(100000, (int)qval('SELECT MAX(id) FROM posts') + 1);
    $f = ['id' => $id, 'status' => 'draft', 'date' => date('Y-m-d'), 'created' => now(), 'updated' => now()] + $f;
    qexec('INSERT INTO posts(' . implode(', ', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
    notify('post', 'مسودة مقال جديدة من ' . $auth['client_name'] . ': ' . $f['title'], 'راجع المقال في اللوحة. لا يُنشر إلا بعد الموافقة.', '?p=post&id=' . $id, $auth['client_name']);
    $p = mcp_post($id);
    return ['id' => $id, 'status' => 'draft', 'message' => 'Saved as a draft. It is not public. Run validateArticle, then publishArticle only if the user asks to publish.',
        'preview_admin_url' => mcp_base() . '/admin/?p=post&id=' . $id, 'future_url' => mcp_url($p), 'cleaning' => $GLOBALS['__mcp_clean'] ?? null];
}
function mcp_change(array $a, array $auth, bool $seoOnly): array {
    $p = mcp_post((int)($a['id'] ?? 0)); unset($a['id']);
    if ($seoOnly) $a = array_intersect_key($a, array_flip(['seo_title', 'meta_description', 'focus_keyword', 'keywords', 'canonical', 'robots', 'schema_type', 'faq', 'cover_alt']));
    if (!$a) throw new McpErr('Send at least one field to change.');
    $live = in_array($p['status'], ['published', 'hidden'], true);
    $f = mcp_fields($a, $live ? mcp_effective($p) : $p);
    if (isset($f['title']) || isset($f['content'])) { $d = mcp_dupe($f['title'] ?? '', isset($f['content']) ? $f['content'] : '', (int)$p['id']); if ($d) throw new McpErr("Another article has the {$d['why']}: #{$d['id']} \"{$d['title']}\"."); }
    if ($live) {
        mcp_save_pending($p, $f, (int)$auth['user']['id']);
        notify('post', 'تعديل من ' . $auth['client_name'] . ' بانتظار الموافقة: ' . $p['title'], 'المقال المنشور لم يتغير. افتح المقال لمراجعة النسخة أو اطلب النشر.', '?p=post&id=' . $p['id'], $auth['client_name']);
        return ['id' => (int)$p['id'], 'status' => $p['status'], 'changed' => array_keys($f), 'pending_revision' => true,
            'message' => 'The article is live, so the change was saved as a pending revision and the public page did not change. publishArticle (after the user approves) applies it.', 'cleaning' => $GLOBALS['__mcp_clean'] ?? null];
    }
    mcp_write_post((int)$p['id'], $f);
    return ['id' => (int)$p['id'], 'status' => $p['status'], 'changed' => array_keys($f), 'pending_revision' => false, 'message' => 'Draft updated.', 'cleaning' => $GLOBALS['__mcp_clean'] ?? null];
}
function tool_updateArticle(array $a, array $auth): array { return mcp_change($a, $auth, false); }
function tool_updateArticleSEO(array $a, array $auth): array { return mcp_change($a, $auth, true); }
function tool_publishArticle(array $a, array $auth): array {
    if (($a['confirm'] ?? null) !== true) throw new McpErr('Publishing needs confirm=true, and only after the user explicitly asked to publish this article.');
    if (!rate_ok('mcp-pub:' . $auth['family'], 20, 3600)) throw new McpErr('Too many publications in one hour.');
    $p = mcp_post((int)($a['id'] ?? 0)); $pending = mcp_pending((int)$p['id']);
    if ($p['status'] === 'published' && !$pending) return ['id' => (int)$p['id'], 'status' => 'published', 'url' => mcp_url($p), 'message' => 'Already published; nothing pending.'];
    $v = mcp_validate(mcp_effective($p));
    if (mb_strlen(mcp_plain((string)mcp_effective($p)['content'])) < 200) throw new McpErr('The article is too short to publish.');
    if ($v['errors']) throw new McpErr('Not published: fix these first with updateArticle, then call publishArticle again. ' . implode(' ', $v['errors']));
    $applied = $pending ? mcp_apply_pending($p) : [];
    $date = (string)($a['date'] ?? ''); $f = ['status' => 'published'];
    if ($p['status'] === 'draft') $f['date'] = preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) ? $date : date('Y-m-d');
    mcp_write_post((int)$p['id'], $f);
    $p = mcp_post((int)$p['id']);
    notify('post', 'نُشر عبر ' . $auth['client_name'] . ': ' . $p['title'], $applied ? 'تم تطبيق التعديلات المعلقة على المقال المنشور.' : 'المقال منشور الآن على الموقع.', '?p=post&id=' . $p['id'], $auth['client_name']);
    return ['id' => (int)$p['id'], 'status' => 'published', 'url' => mcp_url($p), 'applied_pending_fields' => $applied, 'warnings' => array_merge($v['errors'], array_slice($v['warnings'], 0, 8)), 'seo_score' => $v['seo_score'],
        'message' => 'Published. The page is live.'];
}
function tool_uploadImage(array $a, array $auth): array {
    if (!rate_ok('mcp-img:' . $auth['family'], 40, 3600)) throw new McpErr('Too many uploads in one hour.');
    $alt = trim((string)($a['alt'] ?? '')); if (mb_strlen($alt) < 3) throw new McpErr('alt text is required (describe the image).');
    if (!empty($a['data_base64'])) { $b = preg_replace('~^data:[^,]*,~', '', (string)$a['data_base64']); $data = base64_decode((string)$b, true); if ($data === false) throw new McpErr('data_base64 is not valid base64.'); $src = 'upload'; }
    elseif (!empty($a['url'])) { $data = mcp_fetch((string)$a['url'], 8 * 1024 * 1024); if (is_array($data)) throw new McpErr('Image link: ' . $data['error']); $src = (string)$a['url']; }
    else throw new McpErr('Send url (https) or data_base64.');
    $m = mcp_media_save($data, $src, $alt, (string)($a['title'] ?? ''), (string)($a['caption'] ?? ''));
    $out = ['media' => mcp_media_row($m)];
    if (!empty($a['set_as_cover_for'])) $out['cover'] = mcp_change(['id' => (int)$a['set_as_cover_for'], 'cover_image' => (string)$m['id'], 'cover_alt' => $alt], $auth, false);
    $out['html'] = '<figure><img src="' . h($m['path']) . '" alt="' . h($alt) . '" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '" loading="lazy">' . (trim((string)($a['caption'] ?? '')) !== '' ? '<figcaption>' . h((string)$a['caption']) . '</figcaption>' : '') . '</figure>';
    return $out;
}
function tool_getMedia(array $a): array {
    if (!empty($a['id']) || !empty($a['url'])) {
        $m = mcp_media_find(!empty($a['id']) ? (int)$a['id'] : (string)$a['url']); if (!$m) throw new McpErr('Media item not found.');
        $used = array_map(fn($p) => ['id' => (int)$p['id'], 'title' => $p['title'], 'as' => $p['cover'] === $m['path'] ? 'cover' : 'content'], qall('SELECT id, title, cover FROM posts WHERE cover = ? OR content LIKE ? LIMIT 30', [$m['path'], '%' . $m['path'] . '%']));
        return ['media' => mcp_media_row($m), 'used_in' => $used];
    }
    [$pg, $pp, $off] = mcp_page($a); $q = trim((string)($a['query'] ?? '')); $w = '1=1'; $v = [];
    if ($q !== '') { $w = '(alt LIKE ? OR title LIKE ? OR caption LIKE ? OR path LIKE ?)'; $v = array_fill(0, 4, '%' . $q . '%'); }
    $total = (int)qval("SELECT COUNT(*) FROM media_lib WHERE $w", $v);
    return mcp_paged(array_map('mcp_media_row', qall("SELECT * FROM media_lib WHERE $w ORDER BY id DESC LIMIT $pp OFFSET $off", $v)), $total, $pg, $pp, 'media')
        + ['note' => 'Lists images added with uploadImage or updated with updateMedia. Other site images can be fetched by URL.'];
}
function tool_updateMedia(array $a): array {
    $m = mcp_media_find(!empty($a['id']) ? (int)$a['id'] : (string)($a['url'] ?? '')); if (!$m) throw new McpErr('Media item not found (give id, or a /assets/uploads/ URL).');
    $f = []; foreach (['alt' => 250, 'title' => 200, 'caption' => 500] as $k => $max) if (array_key_exists($k, $a)) $f[$k] = mb_substr(trim((string)$a[$k]), 0, $max);
    if (!$f) throw new McpErr('Send alt, title or caption.');
    $f['updated'] = now();
    qexec('UPDATE media_lib SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($f))) . ' WHERE id = ?', array_merge(array_values($f), [(int)$m['id']]));
    if (isset($f['alt']) && $f['alt'] !== '') qexec("UPDATE posts SET cover_alt = ? WHERE cover = ? AND (cover_alt IS NULL OR cover_alt = '')", [$f['alt'], $m['path']]);
    return ['media' => mcp_media_row(q1('SELECT * FROM media_lib WHERE id = ?', [(int)$m['id']])), 'message' => 'Saved. Article images with this address and no alt now use it.'];
}
function tool_getCategories(): array {
    $n = []; foreach (qall('SELECT cat, status, COUNT(*) c FROM posts GROUP BY cat, status') as $r) $n[$r['cat']][$r['status']] = (int)$r['c'];
    $out = []; foreach (cats_db() as $k => $c) $out[] = ['key' => $k, 'name' => $c['name'], 'url' => mcp_base() . enc_path($c['path']), 'slug' => trim($c['path'], '/'), 'seo_title' => (string)$c['seo_title'], 'meta_description' => (string)$c['seo_desc'],
        'intro' => (string)$c['intro'], 'focus_keyword' => (string)$c['focus_kw'], 'published_articles' => $n[$k]['published'] ?? 0, 'draft_articles' => $n[$k]['draft'] ?? 0];
    return ['categories' => $out];
}
function tool_createCategory(array $a, array $auth): array {
    $name = mb_substr(trim((string)($a['name'] ?? '')), 0, 80); if ($name === '') throw new McpErr('name is required.');
    foreach (cats_db() as $k => $c) if (ar_norm($c['name']) === ar_norm($name)) throw new McpErr("Category \"{$c['name']}\" already exists (key $k).");
    $path = '/' . slugify((string)($a['slug'] ?? '') ?: $name) . '/';
    if (!preg_match('~^/[^/\s?#]+/$~u', $path) || !url_free($path)) throw new McpErr("The address $path is already used. Choose another slug.");
    $key = 'c' . substr(md5($name . microtime()), 0, 6);
    qexec('INSERT INTO blog_cats(key, name, path, icon, svc, svn, svg, ids, seo_title, seo_desc, intro, focus_kw, sort, updated) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$key, $name, $path, 'layers', 'e-marketing', 'التسويق الإلكتروني', '', '[]', mb_substr((string)($a['seo_title'] ?? ''), 0, 120), mb_substr((string)($a['meta_description'] ?? ''), 0, 320), mb_substr((string)($a['intro'] ?? ''), 0, 3000), mb_substr((string)($a['focus_keyword'] ?? ''), 0, 60), (int)qval('SELECT coalesce(max(sort), 0) + 1 FROM blog_cats'), now()]);
    notify('post', 'تصنيف جديد من ' . $auth['client_name'] . ': ' . $name, '', '?p=bcat&k=' . $key, $auth['client_name']);
    return ['key' => $key, 'name' => $name, 'url' => mcp_base() . enc_path($path), 'message' => 'Category created. Its page appears when it has published articles.'];
}
function tool_updateCategory(array $a): array {
    $k = (string)($a['key'] ?? ''); $c = cats_db()[$k] ?? null; if (!$c) throw new McpErr("Unknown category key \"$k\".");
    $map = ['name' => ['name', 80], 'seo_title' => ['seo_title', 120], 'meta_description' => ['seo_desc', 320], 'intro' => ['intro', 3000], 'focus_keyword' => ['focus_kw', 60]]; $f = [];
    foreach ($map as $in => [$col, $max]) if (array_key_exists($in, $a)) $f[$col] = mb_substr(trim((string)$a[$in]), 0, $max);
    if (isset($f['name']) && $f['name'] === '') throw new McpErr('name cannot be empty.');
    if (!$f) throw new McpErr('Send at least one field to change.');
    $f['updated'] = now();
    qexec('UPDATE blog_cats SET ' . implode(', ', array_map(fn($x) => "$x = ?", array_keys($f))) . ' WHERE key = ?', array_merge(array_values($f), [$k]));
    return ['key' => $k, 'changed' => array_keys($f), 'message' => 'Category updated.'];
}
function tool_getTags(array $a): array {
    $n = []; foreach (qall("SELECT tags, status FROM posts WHERE tags IS NOT NULL AND tags != ''") as $r) foreach (split_list($r['tags']) as $t) { $n[$t] ??= ['published' => 0, 'all' => 0]; $n[$t]['all']++; if ($r['status'] === 'published') $n[$t]['published']++; }
    $desc = []; foreach (qall('SELECT name, description FROM mcp_tags') as $r) { $n[$r['name']] ??= ['published' => 0, 'all' => 0]; $desc[$r['name']] = (string)$r['description']; }
    $q = mb_strtolower(trim((string)($a['query'] ?? '')));
    $rows = []; foreach ($n as $t => $c) if ($q === '' || str_contains(mb_strtolower($t), $q)) $rows[] = ['name' => $t, 'articles' => $c['all'], 'published_articles' => $c['published'], 'url' => mcp_base() . enc_path('/tag/' . mb_strtolower(str_replace(' ', '-', $t)) . '/'), 'description' => $desc[$t] ?? ''];
    usort($rows, fn($x, $y) => [$y['articles'], $x['name']] <=> [$x['articles'], $y['name']]);
    [$pg, $pp, $off] = mcp_page($a);
    return mcp_paged(array_slice($rows, $off, $pp), count($rows), $pg, $pp, 'tags');
}
function tool_createTag(array $a): array {
    $t = split_list((string)($a['name'] ?? ''))[0] ?? ''; if ($t === '') throw new McpErr('name is required.');
    foreach (qall('SELECT name FROM mcp_tags') as $r) if (mb_strtolower($r['name']) === mb_strtolower($t)) return ['name' => $r['name'], 'created' => false, 'message' => 'Tag already exists.'];
    qexec('INSERT INTO mcp_tags(name, description, created) VALUES(?,?,?)', [$t, mb_substr(trim((string)($a['description'] ?? '')), 0, 300), now()]);
    return ['name' => $t, 'created' => true, 'message' => 'Tag registered. Add it to articles with the tags field.'];
}
function tool_getSitePages(array $a): array {
    $lang = (string)($a['lang'] ?? 'ar'); $g = (string)($a['group'] ?? ''); $q = mb_strtolower(trim((string)($a['query'] ?? '')));
    $rows = array_values(array_filter(mcp_site_pages(), fn($r) => ($lang === 'all' || $r['lang'] === $lang) && ($g === '' || $r['group'] === $g) && ($q === '' || str_contains(mb_strtolower($r['title'] . ' ' . $r['description'] . ' ' . rawurldecode($r['path'])), $q))));
    [$pg, $pp, $off] = mcp_page($a + ['per_page' => 50]);
    return mcp_paged(array_slice($rows, $off, $pp), count($rows), $pg, $pp, 'pages') + ['tip' => 'Link with the path, e.g. <a href="' . ($rows[0]['path'] ?? '/') . '">…</a>'];
}
function tool_getArticleSEO(array $a): array {
    $p = mcp_post((int)($a['id'] ?? 0)); $usePend = ($a['include_pending'] ?? true) !== false; $e = mcp_effective($p, $usePend); $au = mcp_audit($e);
    return ['id' => (int)$p['id'], 'from_pending_revision' => $usePend && mcp_pending((int)$p['id']) !== null, 'url' => mcp_url($p), 'fields' => mcp_seo_fields($e),
        'score' => $au['score'], 'score_parts' => ['google' => $au['parts']['google'] ?? null, 'technical' => $au['parts']['tech'] ?? null, 'ai_answers_geo' => $au['parts']['ai'] ?? null], 'issues' => $au['issues'],
        'structured_data' => array_values(array_filter([($e['schema_type'] ?? '') ?: 'BlogPosting', 'BreadcrumbList', mcp_faq_norm($e['faq'] ?? '') ? 'FAQPage' : null]))];
}
function tool_getArticleStatus(array $a): array {
    $p = mcp_post((int)($a['id'] ?? 0)); $pend = mcp_pending((int)$p['id']); $au = audit_cached('post:' . $p['id']);
    $rob = (string)($p['robots'] ?? '') ?: 'index,follow';
    return ['id' => (int)$p['id'], 'title' => $p['title'], 'status' => $p['status'], 'public' => in_array($p['status'], ['published', 'hidden'], true), 'listed_in_blog' => $p['status'] === 'published',
        'indexable' => $p['status'] === 'published' && str_starts_with($rob, 'index'), 'url' => mcp_url($p), 'date' => substr((string)$p['date'], 0, 10), 'created' => $p['created'], 'updated' => $p['updated'],
        'pending_revision' => $pend ? ['saved' => $pend['_saved']] : null, 'seo_score' => $au ? (int)$au['score'] : null];
}
function tool_validateArticle(array $a): array {
    if (!empty($a['id'])) { $p = mcp_effective(mcp_post((int)$a['id'])); return ['id' => (int)$p['id']] + mcp_validate($p); }
    if (empty($a['content'])) throw new McpErr('Give id, or content (+ title) to check.');
    $f = mcp_fields(array_intersect_key($a, array_flip(['title', 'content', 'content_format', 'seo_title', 'meta_description', 'focus_keyword', 'faq'])) + ['title' => (string)($a['title'] ?? 'Untitled')], null);
    $p = $f + ['id' => 999999999, 'slug' => trim(slugify($f['title']), '-'), 'cat' => array_key_first(cats()), 'date' => date('Y-m-d'), 'excerpt' => '', 'cover' => '', 'tags' => '', 'seo_title' => '', 'seo_desc' => '', 'keywords' => '', 'updated' => now(), 'created' => now(), 'wp_id' => null];
    $v = mcp_validate($p);
    if (($GLOBALS['__mcp_clean']['removed'] ?? [])) array_unshift($v['errors'], 'Not allowed and removed on save: ' . implode(', ', $GLOBALS['__mcp_clean']['removed']) . '.');
    $v['valid'] = !$v['errors'];
    return $v;
}

/* ---------- OpenAPI description of the MCP server (public: no secrets) ---------- */
function mcp_openapi(): array {
    $b = mcp_base(); $tools = mcp_tools();
    return ['openapi' => '3.1.0',
        'info' => ['title' => 'Aras Media Manager (MCP)', 'version' => '1.0.0', 'description' => "MCP server for the aras-tr.com blog. Transport: Streamable HTTP (JSON-RPC 2.0 over POST, JSON responses) at $b/mcp. Auth: OAuth 2.1 authorization code + PKCE (S256); access tokens 1 h, refresh tokens 30 days with rotation. Tool calls use the JSON-RPC method tools/call with {name, arguments}; the tool list and input schemas are below (x-mcp-tools) and from tools/list."],
        'servers' => [['url' => $b]],
        'paths' => ['/mcp' => ['post' => ['operationId' => 'mcpJsonRpc', 'summary' => 'MCP JSON-RPC endpoint (initialize, tools/list, tools/call, ping)', 'security' => [['oauth' => array_keys(MCP_SCOPES)]],
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['jsonrpc', 'method'], 'properties' => ['jsonrpc' => ['const' => '2.0'], 'id' => ['type' => ['integer', 'string']], 'method' => ['type' => 'string', 'enum' => ['initialize', 'notifications/initialized', 'ping', 'tools/list', 'tools/call']], 'params' => ['type' => 'object']]]]]],
            'responses' => ['200' => ['description' => 'JSON-RPC response'], '202' => ['description' => 'Notification accepted'], '401' => ['description' => 'Missing/invalid token. WWW-Authenticate points to the protected resource metadata.'], '429' => ['description' => 'Rate limited']]]],
            '/.well-known/oauth-protected-resource' => ['get' => ['operationId' => 'protectedResourceMetadata', 'summary' => 'RFC 9728 metadata', 'security' => [], 'responses' => ['200' => ['description' => 'JSON']]]],
            '/.well-known/oauth-authorization-server' => ['get' => ['operationId' => 'authorizationServerMetadata', 'summary' => 'RFC 8414 metadata', 'security' => [], 'responses' => ['200' => ['description' => 'JSON']]]],
            '/oauth/register' => ['post' => ['operationId' => 'registerClient', 'summary' => 'RFC 7591 dynamic client registration (redirect hosts limited to the allow-list in admin)', 'security' => [], 'responses' => ['201' => ['description' => 'Client created']]]]],
        'components' => ['securitySchemes' => ['oauth' => ['type' => 'oauth2', 'flows' => ['authorizationCode' => ['authorizationUrl' => "$b/oauth/authorize", 'tokenUrl' => "$b/oauth/token", 'refreshUrl' => "$b/oauth/token", 'scopes' => MCP_SCOPES]]]]],
        'x-mcp-tools' => array_map(fn($t) => ['name' => $t['name'], 'title' => $t['title'], 'description' => $t['description'], 'required_scope' => $t['scope'], 'annotations' => $t['annotations'], 'inputSchema' => $t['inputSchema']], $tools)];
}
