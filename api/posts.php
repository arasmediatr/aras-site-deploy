<?php
/* Publishing API for an external assistant (Custom GPT in ChatGPT).
   GET  /api/posts.php            -> categories + recent posts (needs key)
   POST /api/posts.php            -> create an article (needs key; JSON body)
   GET  /api/posts.php?openapi=1  -> OpenAPI schema for the GPT Action (public, holds no secret)
   Key: header X-Api-Key: <key>  (or Authorization: Bearer <key>), managed in admin Settings. */
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';
require_once dirname(__DIR__) . '/app/engine.php';
require_once dirname(__DIR__) . '/app/crm.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (isset($_GET['openapi'])) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(gpt_openapi(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); exit; }
if (isset($_GET['privacy'])) { header('Content-Type: text/html; charset=utf-8'); echo '<!doctype html><meta charset="utf-8"><title>Privacy</title><body style="font-family:sans-serif;max-width:640px;margin:40px auto;line-height:1.7" dir="rtl"><h1>سياسة الخصوصية لواجهة النشر</h1><p>تستقبل هذه الواجهة فقط محتوى المقالات الذي يرسله فريق آراس ميديا لنشره على موقع aras-tr.com، ولا تجمع أي بيانات شخصية من المستخدمين.</p></body>'; exit; }

$ip = client_ip();
if (!rate_ok('gptapi-fail:' . $ip, 20, 900)) json_out(['ok' => false, 'error' => 'Too many failed attempts. Try again later.'], 429);
$hash = setting('gpt_api_hash');
$key = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
if ($key === '') { $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''); if (preg_match('~^Bearer\s+(\S+)~i', $auth, $m)) $key = $m[1]; }
if ($hash === '' || $key === '' || !hash_equals($hash, hash('sha256', $key))) {
    json_out(['ok' => false, 'error' => $hash === '' ? 'Publishing API is disabled. Create a key in the admin Settings.' : 'Invalid API key.'], 401);
}
qexec('DELETE FROM rl WHERE k = ?', ['gptapi-fail:' . $ip]);
set_setting('gpt_api_used', now());

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $cats = []; foreach (cats() as $k => $c) $cats[] = ['key' => $k, 'name' => $c['name']];
    $recent = array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'], 'date' => $r['date'], 'url' => site_url() . enc_path(post_path($r))],
        qall('SELECT id, slug, title, status, date FROM posts ORDER BY id DESC LIMIT 30'));
    json_out(['ok' => true, 'categories' => $cats, 'default_status' => gpt_can_publish() ? 'published' : 'draft', 'recent_posts' => $recent]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
if (!rate_ok('gptapi-post', 30, 3600)) json_out(['ok' => false, 'error' => 'Too many articles in one hour.'], 429);

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) json_out(['ok' => false, 'error' => 'Send a JSON body.'], 400);
$str = fn(string $k, int $max) => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
$list = fn(string $k) => implode(', ', array_slice(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 60), is_array($in[$k] ?? null) ? $in[$k] : split_list((string)($in[$k] ?? '')))), 0, 20));

$title = $str('title', 200);
$content = (string)($in['content'] ?? '');
if ($title === '' || mb_strlen(trim(strip_tags($content))) < 50) json_out(['ok' => false, 'error' => 'title and content (at least 50 characters) are required.'], 422);
if (strlen($content) > 400000) json_out(['ok' => false, 'error' => 'content is too long.'], 413);
$fmt = strtolower($str('content_format', 10));
if ($fmt === 'markdown' || ($fmt !== 'html' && !preg_match('~<(p|h[1-6]|ul|ol|div|br)\b~i', $content))) $content = md_to_html($content);
$content = clean_article($content);
$plain = trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $content)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
$words = count(preg_split('~\s+~u', $plain) ?: []);

$cats = cats(); $cat = $str('category', 80);
if (!isset($cats[$cat])) { $found = null; foreach ($cats as $k => $c) if (mb_strtolower($c['name']) === mb_strtolower($cat)) $found = $k; $cat = $found ?? (isset($cats[setting('gpt_api_cat')]) ? setting('gpt_api_cat') : array_key_first($cats)); }

$want = $str('status', 12) === 'published' ? 'published' : 'draft';
$status = $want === 'published' && gpt_can_publish() ? 'published' : 'draft';

$slug = trim(slugify($str('slug', 120) !== '' ? rawurldecode($str('slug', 120)) : $title), '-') ?: 'post';
if (!url_free('/' . $slug . '/', '', 0)) $slug .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);

$cover = ''; $coverErr = '';
$img = $str('cover_image_url', 2000);
if ($img !== '') { $r = gpt_fetch_image($img); if (is_string($r)) $cover = $r; else $coverErr = $r['error']; }

$id = max(100000, (int)qval('SELECT MAX(id) FROM posts') + 1); $now = now();
$excerpt = $str('excerpt', 400) ?: mb_substr($plain, 0, 280);
qexec('INSERT INTO posts(id, title, slug, cat, date, mins, excerpt, content, cover, status, seo_title, seo_desc, keywords, tags, updated, created) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
    [$id, $title, $slug, $cat, date('Y-m-d'), max(1, (int)round($words / 200)), $excerpt, $content, $cover, $status, $str('seo_title', 120), $str('seo_description', 320), $list('keywords'), $list('tags'), $now, $now]);
$post = ['id' => $id, 'slug' => $slug];
$url = site_url() . enc_path(post_path($post));
if (function_exists('notify')) notify('post', $status === 'published' ? 'نُشر مقال من ChatGPT: ' . $title : 'مسودة مقال جديدة من ChatGPT: ' . $title, $status === 'published' ? 'المقال منشور الآن على الموقع.' : 'راجع المقال في اللوحة ثم اضغط نشر.', '?p=post&id=' . $id, 'ChatGPT');
json_out(['ok' => true, 'id' => $id, 'status' => $status, 'url' => $url, 'admin_url' => site_url() . '/admin/?p=post&id=' . $id, 'category' => $cats[$cat]['name'] ?? $cat,
    'cover' => $cover !== '' ? site_url() . $cover : null,
    'note' => trim(($status !== $want ? 'Saved as a draft: direct publishing is turned off in the admin settings, a team member will review and publish it. ' : '') . ($coverErr !== '' ? 'Cover image not saved: ' . $coverErr : ''))], 201);

function gpt_can_publish(): bool { return setting('gpt_api_publish') === '1'; }

/* download a cover image over https into the media folder; refuses private addresses */
function gpt_fetch_image(string $url): string|array {
    $u = parse_url($url);
    if (($u['scheme'] ?? '') !== 'https' || empty($u['host'])) return ['error' => 'only https image links are accepted'];
    $ips = @gethostbynamel($u['host']) ?: [];
    if (!$ips) return ['error' => 'image host not found'];
    foreach ($ips as $a) if (!filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return ['error' => 'image host not allowed'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$u['host'] . ':' . ($u['port'] ?? 443) . ':' . $ips[0]], CURLOPT_USERAGENT => 'ArasMedia-Publisher/1.0', CURLOPT_MAXFILESIZE => 8 * 1024 * 1024]);
    $data = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if (!is_string($data) || $code !== 200 || strlen($data) < 500 || strlen($data) > 8 * 1024 * 1024) return ['error' => 'image could not be downloaded'];
    $info = @getimagesizefromstring($data);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
    if (!$ext) return ['error' => 'not a JPG/PNG/WEBP/GIF image'];
    $sub = date('Y/m'); if (!is_dir(MEDIA_DIR . "/$sub")) mkdir(MEDIA_DIR . "/$sub", 0750, true);
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    if (file_put_contents(MEDIA_DIR . "/$sub/$name", $data) === false) return ['error' => 'image could not be saved'];
    return '/assets/uploads/' . $sub . '/' . $name;
}

/* small Markdown → HTML for articles (headings, lists, bold/italic, links, quotes, paragraphs) */
function md_to_html(string $md): string {
    $inline = function (string $t): string {
        $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $t = preg_replace('~\[([^\]]+)\]\((https?://[^\s)]+|/[^\s)]*)\)~u', '<a href="$2">$1</a>', $t) ?? $t;
        $t = preg_replace('~\*\*(.+?)\*\*~u', '<strong>$1</strong>', $t) ?? $t;
        $t = preg_replace('~(?<![\*\w])\*(?!\s)(.+?)(?<!\s)\*(?!\*)~u', '<em>$1</em>', $t) ?? $t;
        return $t;
    };
    $out = []; $para = []; $list = null;
    $flushP = function () use (&$para, &$out, $inline) { if ($para) { $out[] = '<p>' . $inline(implode(' ', $para)) . '</p>'; $para = []; } };
    $flushL = function () use (&$list, &$out) { if ($list) { $out[] = '<' . $list[0] . '>' . implode('', $list[1]) . '</' . $list[0] . '>'; $list = null; } };
    foreach (preg_split('~\R~u', str_replace("\t", '    ', $md)) ?: [] as $line) {
        $l = rtrim($line);
        if (trim($l) === '') { $flushP(); $flushL(); continue; }
        if (preg_match('~^(#{1,6})\s+(.*)$~u', $l, $m)) { $flushP(); $flushL(); $lv = max(2, min(4, strlen($m[1]))); $out[] = "<h$lv>" . $inline(trim($m[2], ' #')) . "</h$lv>"; continue; }
        $tag = preg_match('~^\s*\d+[.)]\s+(.*)$~u', $l, $m) ? 'ol' : (preg_match('~^\s*[-*+]\s+(.*)$~u', $l, $m) ? 'ul' : null);
        if ($tag) { $flushP(); if ($list && $list[0] !== $tag) $flushL(); $list ??= [$tag, []]; $list[1][] = '<li>' . $inline($m[1]) . '</li>'; continue; }
        if (preg_match('~^>\s?(.*)$~u', $l, $m)) { $flushP(); $flushL(); $out[] = '<blockquote><p>' . $inline($m[1]) . '</p></blockquote>'; continue; }
        if (preg_match('~^(-{3,}|\*{3,})$~', trim($l))) { $flushP(); $flushL(); $out[] = '<hr>'; continue; }
        $flushL(); $para[] = trim($l);
    }
    $flushP(); $flushL();
    return implode("\n", $out);
}

function gpt_openapi(): array {
    $s = site_url() ?: 'https://aras-tr.com';
    $catKeys = array_keys(cats());
    return ['openapi' => '3.1.0',
        'info' => ['title' => 'Aras Media blog publishing', 'version' => '1.0.0', 'description' => 'Create blog articles on the Aras Media website (Arabic). Call getBlogInfo first to see categories and recent titles.'],
        'servers' => [['url' => $s]],
        'paths' => ['/api/posts.php' => [
            'get' => ['operationId' => 'getBlogInfo', 'summary' => 'List blog categories and the 30 most recent articles', 'responses' => ['200' => ['description' => 'Categories and recent posts', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                'categories' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'name' => ['type' => 'string']]]],
                'default_status' => ['type' => 'string'], 'recent_posts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'status' => ['type' => 'string'], 'url' => ['type' => 'string']]]]]]]]]]],
            'post' => ['operationId' => 'createArticle', 'summary' => 'Create a blog article (saved as draft unless direct publishing is enabled)', 'x-openai-isConsequential' => true,
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['title', 'content'], 'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Article title (H1), Arabic, max 200 chars'],
                    'content' => ['type' => 'string', 'description' => 'Full article body in HTML using <h2>, <h3>, <p>, <ul>, <ol>, <li>, <strong>, <a>, <blockquote>. Do not repeat the title as H1.'],
                    'content_format' => ['type' => 'string', 'enum' => ['html', 'markdown'], 'description' => 'Format of content; default html'],
                    'excerpt' => ['type' => 'string', 'description' => 'Short summary, 1-2 sentences'],
                    'category' => ['type' => 'string', 'description' => 'Category key from getBlogInfo', 'enum' => $catKeys],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3-8 tags'],
                    'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'SEO keywords, first one is the focus keyword'],
                    'seo_title' => ['type' => 'string', 'description' => 'SEO title, max 60 chars'],
                    'seo_description' => ['type' => 'string', 'description' => 'Meta description, 120-160 chars'],
                    'slug' => ['type' => 'string', 'description' => 'Optional URL slug (Arabic words joined with -)'],
                    'cover_image_url' => ['type' => 'string', 'description' => 'Optional https link to a JPG/PNG/WEBP cover image'],
                    'status' => ['type' => 'string', 'enum' => ['draft', 'published'], 'description' => 'draft (default) or published']]]]]],
                'responses' => ['201' => ['description' => 'Created', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'status' => ['type' => 'string'], 'url' => ['type' => 'string'], 'admin_url' => ['type' => 'string'], 'note' => ['type' => 'string']]]]]]]]]],
        'components' => ['schemas' => (object)[], 'securitySchemes' => ['apiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key']]],
        'security' => [['apiKey' => []]]];
}
