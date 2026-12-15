<?php
/* "Aras Media Manager": MCP server for ChatGPT (and other MCP clients) + its OAuth 2.1 data.
   Endpoints: /mcp (api/mcp.php), /oauth/* and /.well-known/* (api/oauth.php). Admin: p=gpt.
   Tokens are random strings stored only as SHA-256 hashes; nothing secret lives in code or URLs. */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/crm.php';

const MCP_SCOPES = ['articles:read' => 'قراءة المقالات والتصنيفات والوسائط وصفحات الموقع', 'articles:write' => 'إنشاء وتعديل المسودات ورفع الصور (بدون نشر)', 'articles:publish' => 'نشر المقالات وتطبيق التعديلات على المقالات المنشورة'];
const MCP_PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const MCP_ACCESS_TTL = 3600;
const MCP_REFRESH_TTL = 2592000; // 30 days, renewed on every refresh

function mcp_base(): string { return rtrim(site_url() ?: 'https://aras-tr.com', '/'); }
function mcp_resource(): string { return mcp_base() . '/mcp'; }

function mcp_schema(): void {
    static $done = false; if ($done) return; $done = true;
    db()->exec('CREATE TABLE IF NOT EXISTS oauth_clients(client_id TEXT PRIMARY KEY, name TEXT, redirect_uris TEXT, kind TEXT, secret_hash TEXT, auth_method TEXT, fetched INTEGER, created TEXT);
      CREATE TABLE IF NOT EXISTS oauth_codes(code_hash TEXT PRIMARY KEY, client_id TEXT, user_id INTEGER, redirect_uri TEXT, challenge TEXT, scope TEXT, resource TEXT, exp INTEGER);
      CREATE TABLE IF NOT EXISTS oauth_tokens(id INTEGER PRIMARY KEY, token_hash TEXT UNIQUE, kind TEXT, client_id TEXT, user_id INTEGER, scope TEXT, resource TEXT, family TEXT, exp INTEGER, revoked INTEGER DEFAULT 0, created TEXT, last_used TEXT);
      CREATE INDEX IF NOT EXISTS oauth_tokens_family ON oauth_tokens(family);
      CREATE TABLE IF NOT EXISTS mcp_log(id INTEGER PRIMARY KEY, at TEXT, user_id INTEGER, client TEXT, tool TEXT, ok INTEGER, detail TEXT, ip TEXT);
      CREATE TABLE IF NOT EXISTS media_lib(id INTEGER PRIMARY KEY, path TEXT UNIQUE, alt TEXT, title TEXT, caption TEXT, w INTEGER, h INTEGER, size INTEGER, mime TEXT, source TEXT, created TEXT, updated TEXT);
      CREATE TABLE IF NOT EXISTS mcp_tags(name TEXT PRIMARY KEY, description TEXT, created TEXT);
      CREATE TABLE IF NOT EXISTS post_autosaves(post_id INTEGER PRIMARY KEY, user_id INTEGER, data TEXT, saved TEXT);');
}
function mcp_on(): bool { return setting('mcp_enabled', '1') === '1'; }
function mcp_hosts(): array { return array_values(array_filter(array_map(fn($h) => strtolower(trim($h)), explode(',', setting('mcp_hosts', 'chatgpt.com, openai.com, claude.ai, claude.com'))))); }
/* a redirect address is accepted only on an allowed host (or its sub-domain), over https (http only for localhost) */
function mcp_redirect_ok(string $uri): bool {
    $u = parse_url($uri); $host = strtolower((string)($u['host'] ?? '')); $sch = strtolower((string)($u['scheme'] ?? ''));
    if ($host === '' || isset($u['user']) || isset($u['fragment'])) return false;
    $local = in_array($host, ['localhost', '127.0.0.1'], true);
    if ($sch !== 'https' && !($sch === 'http' && $local)) return false;
    foreach (mcp_hosts() as $a) if ($host === $a || str_ends_with($host, '.' . $a)) return true;
    return false;
}
function mcp_rand(string $prefix, int $bytes = 32): string { return $prefix . rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
function mcp_hash(string $t): string { return hash('sha256', $t); }
function mcp_scope_list(string $s): array { return array_values(array_intersect(array_keys(MCP_SCOPES), preg_split('~\s+~', trim($s)) ?: [])); }

/* ---------- safe outbound https fetch (images, client metadata documents) ---------- */
function mcp_fetch(string $url, int $max): string|array {
    $u = parse_url($url);
    if (($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user'])) return ['error' => 'only https links are accepted'];
    $ips = @gethostbynamel($u['host']) ?: [];
    if (!$ips) return ['error' => 'host not found'];
    foreach ($ips as $a) if (!filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return ['error' => 'host not allowed'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$u['host'] . ':' . ($u['port'] ?? 443) . ':' . $ips[0]], CURLOPT_USERAGENT => 'ArasMediaManager/1.0', CURLOPT_MAXFILESIZE => $max]);
    $data = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if (!is_string($data) || $code !== 200) return ['error' => 'download failed (HTTP ' . $code . ')'];
    if (strlen($data) > $max) return ['error' => 'file too large'];
    return $data;
}

/* ---------- HTML allow-list cleaner for articles that come from outside ---------- */
const MCP_TAGS = ['h2' => [], 'h3' => [], 'h4' => [], 'p' => [], 'br' => [], 'hr' => [], 'ul' => [], 'ol' => ['start', 'type', 'reversed'], 'li' => ['value'], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [], 'mark' => [],
    'small' => [], 'sub' => [], 'sup' => [], 'a' => ['href', 'target', 'rel'], 'blockquote' => ['cite'], 'q' => ['cite'], 'cite' => [], 'code' => [], 'pre' => [], 'kbd' => [], 'abbr' => [], 'time' => ['datetime'],
    'table' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [], 'th' => ['colspan', 'rowspan', 'scope'], 'td' => ['colspan', 'rowspan'], 'caption' => [], 'colgroup' => ['span'], 'col' => ['span'],
    'figure' => [], 'figcaption' => [], 'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding'], 'div' => [], 'span' => [], 'section' => [], 'details' => ['open'], 'summary' => [], 'dl' => [], 'dt' => [], 'dd' => []];
const MCP_DROP = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'option', 'link', 'meta', 'base', 'svg', 'math', 'template', 'noscript', 'frame', 'frameset', 'applet', 'audio', 'video', 'source', 'canvas', 'title', 'head'];
const MCP_CSS = ['color', 'background-color', 'text-align', 'font-weight', 'font-style', 'font-size', 'text-decoration', 'line-height', 'margin', 'margin-top', 'margin-bottom', 'padding', 'border', 'border-radius', 'width', 'max-width', 'vertical-align', 'list-style-type', 'direction'];
function mcp_clean_html(string $html, ?array &$rep = null): string {
    $rep = ['removed' => [], 'unwrapped' => [], 'fixed' => []];
    if (trim($html) === '') return '';
    $doc = new DOMDocument('1.0', 'UTF-8'); libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="__r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    $root = $doc->getElementById('__r'); if (!$root) return h(strip_tags($html));
    $host = parse_url(mcp_base(), PHP_URL_HOST);
    $walk = function (DOMNode $n) use (&$walk, $doc, &$rep, $host) {
        foreach (iterator_to_array($n->childNodes) as $c) {
            if ($c->nodeType === XML_COMMENT_NODE || $c->nodeType === XML_PI_NODE || $c->nodeType === XML_CDATA_SECTION_NODE) { $n->removeChild($c); continue; }
            if (!$c instanceof DOMElement) continue;
            $tag = strtolower($c->tagName);
            if (in_array($tag, MCP_DROP, true)) { $rep['removed'][] = $tag; $n->removeChild($c); continue; }
            $to = ['h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4', 'center' => 'div', 'article' => 'section', 'aside' => 'div', 'big' => 'strong', 'tt' => 'code'][$tag] ?? null;
            if ($to) { $e = $doc->createElement($to); foreach (iterator_to_array($c->attributes) as $a) $e->setAttribute($a->name, $a->value); while ($c->firstChild) $e->appendChild($c->firstChild); $n->replaceChild($e, $c); $rep['fixed'][] = "$tag→$to"; $c = $e; $tag = $to; }
            if (!isset(MCP_TAGS[$tag])) { $rep['unwrapped'][] = $tag; $walk($c); while ($c->firstChild) $n->insertBefore($c->firstChild, $c); $n->removeChild($c); continue; }
            foreach (iterator_to_array($c->attributes) as $a) {
                $an = strtolower($a->name); $v = trim($a->value); $keep = false;
                if ($an === 'class') { $cl = array_slice(array_filter(preg_split('~\s+~', $v) ?: [], fn($x) => preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,39}$~', $x)), 0, 6); if ($cl) { $c->setAttribute('class', implode(' ', $cl)); continue; } }
                elseif ($an === 'id') $keep = (bool)preg_match('~^[\p{L}\p{N}_-]{1,60}$~u', $v);
                elseif (in_array($an, ['dir', 'lang', 'title'], true)) $keep = mb_strlen($v) < 200 && ($an !== 'dir' || in_array($v, ['rtl', 'ltr', 'auto'], true));
                elseif ($an === 'style') { $ok = []; foreach (explode(';', $v) as $d) { [$pn, $pv] = array_map('trim', explode(':', $d, 2) + [1 => '']); $pn = strtolower($pn);
                        if (in_array($pn, MCP_CSS, true) && $pv !== '' && strlen($pv) < 80 && !preg_match('~url\s*\(|expression|javascript|@import|behavior|[<>\\\\]~i', $pv)) $ok[] = "$pn:$pv"; }
                    if ($ok) { $c->setAttribute('style', implode(';', $ok)); continue; } }
                elseif (in_array($an, MCP_TAGS[$tag], true)) {
                    if ($an === 'href') $keep = (bool)preg_match('~^(https?://|/(?!/)|#|mailto:|tel:)~i', $v);
                    elseif ($an === 'src') $keep = (bool)preg_match('~^(https://|/assets/|/wp-content/)~i', $v);
                    elseif ($an === 'target') $keep = in_array($v, ['_blank', '_self'], true);
                    elseif (in_array($an, ['width', 'height', 'colspan', 'rowspan', 'start', 'span', 'value'], true)) $keep = (bool)preg_match('~^\d{1,4}%?$~', $v);
                    else $keep = mb_strlen($v) < 300 && !preg_match('~^\s*(javascript|data|vbscript):~i', $v);
                }
                if (!$keep) { $c->removeAttribute($a->name); if (in_array($an, ['href', 'src']) || str_starts_with($an, 'on')) $rep['removed'][] = "$tag@$an"; }
            }
            if ($tag === 'img' && !$c->hasAttribute('src')) { $n->removeChild($c); $rep['removed'][] = 'img (bad src)'; continue; }
            if ($tag === 'img' && !$c->hasAttribute('loading')) $c->setAttribute('loading', 'lazy');
            if ($tag === 'a' && $c->hasAttribute('href')) {
                $hh = parse_url($c->getAttribute('href'), PHP_URL_HOST);
                $ext = $hh && strtolower($hh) !== strtolower((string)$host);
                $rel = array_filter(preg_split('~\s+~', strtolower($c->getAttribute('rel'))) ?: [], fn($x) => in_array($x, ['nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer', 'external'], true));
                if ($c->getAttribute('target') === '_blank') $rel = array_merge($rel, ['noopener']);
                if ($rel) $c->setAttribute('rel', implode(' ', array_unique($rel))); else $c->removeAttribute('rel');
                if ($ext && !$c->hasAttribute('target')) { $c->setAttribute('target', '_blank'); $c->setAttribute('rel', trim($c->getAttribute('rel') . ' noopener')); }
            }
            $walk($c);
        }
    };
    $walk($root);
    // tables scroll sideways on phones
    foreach (iterator_to_array($doc->getElementsByTagName('table')) as $t) {
        $p = $t->parentNode;
        if ($p instanceof DOMElement && str_contains(' ' . $p->getAttribute('class') . ' ', ' table-wrap ')) continue;
        $w = $doc->createElement('div'); $w->setAttribute('class', 'table-wrap'); $p->replaceChild($w, $t); $w->appendChild($t);
    }
    $out = ''; foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    $rep = array_map(fn($x) => array_values(array_unique($x)), $rep);
    return trim($out);
}

/* small Markdown → HTML (headings, lists, tables, quotes, code, bold/italic, links) */
function mcp_md(string $md): string {
    $inline = function (string $t): string {
        $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
        $t = preg_replace('~`([^`]+)`~u', '<code>$1</code>', $t) ?? $t;
        $t = preg_replace('~!\[([^\]]*)\]\((https://[^\s)]+|/assets/[^\s)]+)\)~u', '<img src="$2" alt="$1">', $t) ?? $t;
        $t = preg_replace('~\[([^\]]+)\]\((https?://[^\s)]+|/[^\s)]*|#[^\s)]*)\)~u', '<a href="$2">$1</a>', $t) ?? $t;
        $t = preg_replace('~\*\*(.+?)\*\*~u', '<strong>$1</strong>', $t) ?? $t;
        $t = preg_replace('~(?<![\*\w])\*(?!\s)(.+?)(?<!\s)\*(?!\*)~u', '<em>$1</em>', $t) ?? $t;
        return $t;
    };
    $md = preg_replace('~<(script|style|iframe|object|embed)\b[^>]*>.*?</\1>~is', '', $md) ?? $md;
    $lines = preg_split('~\R~u', str_replace("\t", '    ', $md)) ?: []; $out = []; $para = []; $list = null; $n = count($lines);
    $flushP = function () use (&$para, &$out, $inline) { if ($para) { $out[] = '<p>' . $inline(implode(' ', $para)) . '</p>'; $para = []; } };
    $flushL = function () use (&$list, &$out) { if ($list) { $out[] = '<' . $list[0] . '>' . implode('', $list[1]) . '</' . $list[0] . '>'; $list = null; } };
    $cells = fn(string $l) => array_map('trim', explode('|', trim(trim($l), '|')));
    for ($i = 0; $i < $n; $i++) {
        $l = rtrim($lines[$i]);
        if (preg_match('~^```~', trim($l))) { $flushP(); $flushL(); $code = []; for ($i++; $i < $n && !preg_match('~^```~', trim($lines[$i])); $i++) $code[] = $lines[$i]; $out[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES, 'UTF-8') . '</code></pre>'; continue; }
        if (trim($l) === '') { $flushP(); $flushL(); continue; }
        if (str_contains($l, '|') && $i + 1 < $n && preg_match('~^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$~', $lines[$i + 1])) {
            $flushP(); $flushL(); $t = '<table><thead><tr>' . implode('', array_map(fn($c) => '<th>' . $inline($c) . '</th>', $cells($l))) . '</tr></thead><tbody>';
            for ($i += 2; $i < $n && str_contains($lines[$i], '|') && trim($lines[$i]) !== ''; $i++) $t .= '<tr>' . implode('', array_map(fn($c) => '<td>' . $inline($c) . '</td>', $cells($lines[$i]))) . '</tr>';
            $i--; $out[] = $t . '</tbody></table>'; continue;
        }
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
function mcp_plain(string $html): string { return trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''); }

/* ---------- media library ---------- */
function mcp_media_row(array $r): array {
    return ['id' => (int)$r['id'], 'url' => mcp_base() . $r['path'], 'path' => $r['path'], 'alt' => (string)$r['alt'], 'title' => (string)$r['title'], 'caption' => (string)$r['caption'],
        'width' => (int)$r['w'], 'height' => (int)$r['h'], 'size_bytes' => (int)$r['size'], 'mime' => (string)$r['mime'], 'created' => $r['created']];
}
/* find a media item by id, full URL or /assets/uploads/... path; files already in the uploads folder are registered on first use */
function mcp_media_find($ref): ?array {
    mcp_schema();
    if (is_int($ref) || ctype_digit((string)$ref)) return q1('SELECT * FROM media_lib WHERE id = ?', [(int)$ref]) ?: null;
    $path = (string)parse_url((string)$ref, PHP_URL_PATH);
    if (!preg_match('~^/assets/uploads/([\w/.-]+)$~', $path, $m) || str_contains($m[1], '..')) return null;
    $r = q1('SELECT * FROM media_lib WHERE path = ?', [$path]); if ($r) return $r;
    $f = MEDIA_DIR . '/' . $m[1]; if (!is_file($f)) return null;
    $info = @getimagesize($f); if (!$info) return null;
    qexec('INSERT INTO media_lib(path, alt, title, caption, w, h, size, mime, source, created, updated) VALUES(?,?,?,?,?,?,?,?,?,?,?)', [$path, '', '', '', $info[0], $info[1], filesize($f), $info['mime'], 'site', now(), now()]);
    return q1('SELECT * FROM media_lib WHERE path = ?', [$path]);
}
function mcp_media_save(string $data, string $source, string $alt, string $title, string $caption): array {
    if (strlen($data) < 200) throw new McpErr('The image is empty or too small.');
    if (strlen($data) > 8 * 1024 * 1024) throw new McpErr('The image is larger than 8 MB.');
    $info = @getimagesizefromstring($data);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
    if (!$ext) throw new McpErr('Only JPG, PNG, WEBP or GIF images are accepted.');
    if ($info[0] > 8000 || $info[1] > 8000) throw new McpErr('The image is larger than 8000 px.');
    $sub = date('Y/m'); if (!is_dir(MEDIA_DIR . "/$sub")) mkdir(MEDIA_DIR . "/$sub", 0750, true);
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    if (file_put_contents(MEDIA_DIR . "/$sub/$name", $data) === false) throw new McpErr('The image could not be saved on the server.');
    $path = '/assets/uploads/' . $sub . '/' . $name;
    qexec('INSERT INTO media_lib(path, alt, title, caption, w, h, size, mime, source, created, updated) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
        [$path, mb_substr($alt, 0, 250), mb_substr($title, 0, 200), mb_substr($caption, 0, 500), $info[0], $info[1], strlen($data), $info['mime'], mb_substr($source, 0, 300), now(), now()]);
    return q1('SELECT * FROM media_lib WHERE path = ?', [$path]);
}
/* ---------- posts ---------- */
class McpErr extends RuntimeException {}
function mcp_faq_norm($faq): array {
    if (is_string($faq)) $faq = json_decode($faq, true);
    $out = [];
    foreach (is_array($faq) ? $faq : [] as $f) {
        $q = trim(mb_substr((string)($f['question'] ?? $f['q'] ?? ''), 0, 300)); $a = trim((string)($f['answer'] ?? $f['a'] ?? ''));
        $a = mcp_clean_html(preg_match('~<\w~', $a) ? $a : '<p>' . nl2br(h($a), false) . '</p>');
        if ($q !== '' && mcp_plain($a) !== '') $out[] = ['question' => $q, 'answer' => mb_substr($a, 0, 3000)];
    }
    return array_slice($out, 0, 20);
}
function mcp_faq_text(array $faq): string { return implode("\n\n", array_map(fn($f) => $f['question'] . "\n" . mcp_plain($f['answer']), $faq)); }
const MCP_ROBOTS = ['index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow'];
function mcp_post(int $id): array { $p = q1('SELECT * FROM posts WHERE id = ?', [$id]); if (!$p) throw new McpErr("Article $id was not found."); return $p; }
function mcp_pending(int $id): ?array { mcp_schema(); $r = q1('SELECT data, saved FROM post_autosaves WHERE post_id = ?', [$id]); if (!$r) return null; $d = json_decode((string)$r['data'], true); return is_array($d) ? $d + ['_saved' => $r['saved']] : null; }
function mcp_url(array $p): string { return mcp_base() . enc_path(post_path($p)); }
function mcp_article(array $p, bool $content = true): array {
    $cats = cats(); $pend = mcp_pending((int)$p['id']);
    $a = ['id' => (int)$p['id'], 'title' => $p['title'], 'slug' => $p['slug'], 'status' => $p['status'], 'url' => mcp_url($p), 'admin_url' => mcp_base() . '/admin/?p=post&id=' . $p['id'],
        'category' => ['key' => $p['cat'], 'name' => $cats[$p['cat']]['name'] ?? $p['cat']], 'date' => substr((string)$p['date'], 0, 10), 'updated' => $p['updated'], 'excerpt' => (string)$p['excerpt'],
        'cover' => $p['cover'] ? ['url' => mcp_base() . '/' . ltrim((string)$p['cover'], '/'), 'alt' => (string)($p['cover_alt'] ?? '')] : null,
        'tags' => split_list($p['tags'] ?? ''), 'words' => word_count(mcp_plain((string)$p['content'])),
        'pending_revision' => $pend ? ['saved' => $pend['_saved'], 'note' => 'Edits waiting for approval: publishArticle applies them to the live article.'] : null];
    if ($content) { $a['content'] = (string)$p['content']; $a['seo'] = mcp_seo_fields($p); }
    return $a;
}
function mcp_seo_fields(array $p): array {
    $kw = split_list($p['keywords'] ?? '');
    return ['seo_title' => (string)$p['seo_title'], 'meta_description' => (string)$p['seo_desc'], 'focus_keyword' => $kw[0] ?? '', 'keywords' => $kw, 'canonical' => (string)($p['canonical'] ?? '') ?: mcp_url($p),
        'canonical_custom' => (string)($p['canonical'] ?? '') !== '', 'robots' => (string)($p['robots'] ?? '') ?: 'index,follow', 'schema_type' => (string)($p['schema_type'] ?? '') ?: 'BlogPosting',
        'faq' => mcp_faq_norm($p['faq'] ?? ''), 'cover_alt' => (string)($p['cover_alt'] ?? '')];
}
/* turn tool arguments into post columns (only the fields that were sent) */
function mcp_fields(array $in, ?array $old): array {
    $f = []; $str = fn($k, $max) => mb_substr(trim((string)$in[$k]), 0, $max);
    if (array_key_exists('title', $in)) { $f['title'] = $str('title', 200); if ($f['title'] === '') throw new McpErr('title cannot be empty.'); }
    if (array_key_exists('content', $in)) {
        $c = (string)$in['content']; if (strlen($c) > 400000) throw new McpErr('content is too long (max 400 KB).');
        $fmt = strtolower((string)($in['content_format'] ?? ''));
        if ($fmt === 'markdown' || ($fmt !== 'html' && !preg_match('~<(p|h[1-6]|ul|ol|div|br|table)\b~i', $c))) $c = mcp_md($c);
        $f['content'] = mcp_clean_html($c, $rep); $GLOBALS['__mcp_clean'] = $rep;
        if (mb_strlen(mcp_plain($f['content'])) < 50) throw new McpErr('content must have at least 50 characters of text.');
        $f['mins'] = max(1, (int)round(word_count(mcp_plain($f['content'])) / 200));
    }
    if (array_key_exists('excerpt', $in)) $f['excerpt'] = $str('excerpt', 400);
    if (array_key_exists('category', $in)) {
        $cats = cats(); $c = trim((string)$in['category']);
        if (!isset($cats[$c])) { $hit = null; foreach ($cats as $k => $x) if (mb_strtolower($x['name']) === mb_strtolower($c)) $hit = $k; if (!$hit) throw new McpErr("Unknown category \"$c\". Call getCategories for the keys."); $c = $hit; }
        $f['cat'] = $c;
    }
    $list = fn($v) => implode(', ', split_list(is_array($v) ? implode(',', array_map('strval', $v)) : (string)$v));
    if (array_key_exists('tags', $in)) $f['tags'] = $list($in['tags']);
    if (array_key_exists('keywords', $in) || array_key_exists('focus_keyword', $in)) {
        $kw = split_list(is_array($in['keywords'] ?? null) ? implode(',', array_map('strval', $in['keywords'])) : (string)($in['keywords'] ?? ($old['keywords'] ?? '')));
        if (trim((string)($in['focus_keyword'] ?? '')) !== '') { $fk = mb_substr(trim((string)$in['focus_keyword']), 0, 60); $kw = array_values(array_filter($kw, fn($k) => mb_strtolower($k) !== mb_strtolower($fk))); array_unshift($kw, $fk); }
        $f['keywords'] = implode(', ', array_slice($kw, 0, 20));
    }
    if (array_key_exists('seo_title', $in)) $f['seo_title'] = $str('seo_title', 120);
    if (array_key_exists('meta_description', $in)) $f['seo_desc'] = $str('meta_description', 320);
    if (array_key_exists('canonical', $in)) {
        $c = trim((string)$in['canonical']);
        if ($c !== '' && (!preg_match('~^https://[^\s<>"]+$~', $c) || strlen($c) > 500)) throw new McpErr('canonical must be a full https:// address (or empty for the article\'s own address).');
        $f['canonical'] = $c;
    }
    if (array_key_exists('robots', $in)) { $r = strtolower(str_replace(' ', '', (string)$in['robots'])); if ($r !== '' && !in_array($r, MCP_ROBOTS, true)) throw new McpErr('robots must be one of: ' . implode(' | ', MCP_ROBOTS)); $f['robots'] = $r === 'index,follow' ? '' : $r; }
    if (array_key_exists('schema_type', $in)) { $s = (string)$in['schema_type']; if (!in_array($s, ['BlogPosting', 'Article', 'NewsArticle'], true)) throw new McpErr('schema_type must be BlogPosting, Article or NewsArticle.'); $f['schema_type'] = $s; }
    if (array_key_exists('faq', $in)) { $faq = mcp_faq_norm($in['faq']); $f['faq'] = $faq ? json_encode($faq, JSON_UNESCAPED_UNICODE) : ''; }
    if (array_key_exists('cover_alt', $in)) $f['cover_alt'] = $str('cover_alt', 250);
    if (array_key_exists('cover_image', $in)) {
        $ref = trim((string)$in['cover_image']);
        if ($ref === '') $f['cover'] = '';
        else {
            $m = mcp_media_find($ref);
            if (!$m && preg_match('~^https://~', $ref) && !str_starts_with($ref, mcp_base())) { $d = mcp_fetch($ref, 8 * 1024 * 1024); if (is_array($d)) throw new McpErr('cover_image: ' . $d['error']); $m = mcp_media_save($d, $ref, (string)($in['cover_alt'] ?? ''), '', ''); }
            if (!$m) throw new McpErr('cover_image must be a media id, a /assets/uploads/ address from uploadImage, or an https image link.');
            $f['cover'] = $m['path'];
            if (!array_key_exists('cover_alt', $in) && $m['alt'] !== '') $f['cover_alt'] = $m['alt'];
        }
    }
    if (array_key_exists('slug', $in)) {
        $s = trim(slugify(rawurldecode(trim((string)$in['slug'], '/ '))), '-');
        if ($s === '') throw new McpErr('slug is empty after cleaning.');
        if (!url_free('/' . $s . '/', '', (int)($old['id'] ?? 0))) throw new McpErr("The address /$s/ is already used by another page or article. Choose another slug.");
        $f['slug'] = $s;
    }
    return $f;
}
function mcp_dupe(string $title, string $content, int $self = 0): ?array {
    $nt = ar_norm($title); $nc = $content !== '' ? sha1(ar_norm(mb_substr(mcp_plain($content), 0, 3000))) : '';
    foreach (qall('SELECT id, title, status, slug, content FROM posts WHERE id != ?', [$self]) as $r) {
        if ($nt !== '' && ar_norm((string)$r['title']) === $nt) return ['id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'], 'why' => 'same title'];
        if ($nc !== '' && sha1(ar_norm(mb_substr(mcp_plain((string)$r['content']), 0, 3000))) === $nc) return ['id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'], 'why' => 'same content'];
    }
    return null;
}
function mcp_write_post(int $id, array $f): void {
    if (!$f) return;
    $f['updated'] = now(); $cols = array_keys($f);
    qexec('UPDATE posts SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?', array_merge(array_values($f), [$id]));
}
/* keep edits of a live article as a pending revision (same store as the editor autosave) */
function mcp_save_pending(array $p, array $f, int $uid): array {
    $prev = mcp_pending((int)$p['id']); unset($prev['_saved']);
    $base = $prev ?: ['title' => $p['title'], 'cat' => $p['cat'], 'date' => $p['date'], 'excerpt' => $p['excerpt'], 'content' => $p['content'], 'cover' => $p['cover'], 'seo_title' => $p['seo_title'], 'seo_desc' => $p['seo_desc'],
        'keywords' => $p['keywords'], 'tags' => $p['tags'], 'slug' => $p['slug'], 'status' => $p['status'], 'canonical' => $p['canonical'] ?? '', 'robots' => $p['robots'] ?? '', 'faq' => $p['faq'] ?? '', 'cover_alt' => $p['cover_alt'] ?? '', 'schema_type' => $p['schema_type'] ?? ''];
    unset($f['mins']); $d = array_merge($base, $f); $d['src'] = 'mcp';
    $d['faq_text'] = mcp_faq_text(mcp_faq_norm($d['faq'] ?? ''));
    qexec('INSERT OR REPLACE INTO post_autosaves(post_id, user_id, data, saved) VALUES(?,?,?,?)', [(int)$p['id'], $uid, json_encode($d, JSON_UNESCAPED_UNICODE), now()]);
    return $d;
}
function mcp_apply_pending(array $p): array {
    $d = mcp_pending((int)$p['id']); if (!$d) return [];
    $f = [];
    foreach (['title', 'cat', 'excerpt', 'content', 'cover', 'seo_title', 'seo_desc', 'keywords', 'tags', 'canonical', 'robots', 'faq', 'cover_alt', 'schema_type'] as $k) if (array_key_exists($k, $d)) $f[$k] = (string)$d[$k];
    if (isset($f['content'])) $f['mins'] = max(1, (int)round(word_count(mcp_plain($f['content'])) / 200));
    if (!empty($d['slug']) && $d['slug'] !== $p['slug'] && url_free('/' . $d['slug'] . '/', '', (int)$p['id'])) { $f['slug'] = (string)$d['slug']; if ($p['slug']) url_redirect_add('/' . $p['slug'] . '/', '/' . $f['slug'] . '/'); }
    mcp_write_post((int)$p['id'], $f);
    qexec('DELETE FROM post_autosaves WHERE post_id = ?', [(int)$p['id']]);
    return array_keys($f);
}
/* build the real article page in memory (with optional unsaved fields) for checks */
function mcp_render(array $p): string {
    $GLOBALS['__post_override'] = $p + ['status' => 'published']; $GLOBALS['__post_override']['status'] = 'published';
    $GLOBALS['__capture'] = null; $_GET['id'] = (string)$p['id']; $_GET['_pretty'] = post_path($p);
    if (!defined('ARAS_CAPTURE')) define('ARAS_CAPTURE', 1);
    try { (function () { include ROOT . '/app/post.php'; })(); } catch (Throwable $e) { return ''; } finally { unset($GLOBALS['__post_override']); }
    return (string)$GLOBALS['__capture'];
}
function mcp_audit(array $p): array {
    $html = mcp_render($p);
    if ($html === '') return ['score' => null, 'parts' => [], 'issues' => []];
    $au = seo_audit($html, ['kind' => 'post', 'kw' => split_list($p['keywords'] ?? '')[0] ?? '', 'url' => post_path($p)]);
    $issues = []; foreach ($au['checks'] as $c) if ($c['s'] !== 'ok') $issues[] = ['level' => $c['s'] === 'bad' ? 'error' : 'warning', 'group' => $c['g'] ?? '', 'check' => strip_tags((string)($c['l'] ?? '')), 'now' => strip_tags((string)($c['got'] ?? '')), 'how_to_fix' => strip_tags((string)($c['tip'] ?? ''))];
    return ['score' => $au['score'], 'parts' => $au['sub'], 'issues' => $issues, '_html' => $html];
}
/* checks a post (or unsaved fields) before publishing: HTML, headings, links, images, structured data, SEO */
function mcp_validate(array $p): array {
    $err = []; $warn = []; $html = (string)$p['content'];
    libxml_use_internal_errors(true); $doc = new DOMDocument('1.0', 'UTF-8');
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="__r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    $xmlErr = count(array_filter(libxml_get_errors(), fn($e) => $e->level >= LIBXML_ERR_ERROR && !str_contains($e->message, 'Tag ') )); libxml_clear_errors();
    if ($xmlErr) $warn[] = "HTML has $xmlErr structure problems (unclosed or misplaced tags); the cleaner fixes most of them on save.";
    $clean = mcp_clean_html($html, $rep); if ($rep['removed']) $err[] = 'Not allowed and removed on save: ' . implode(', ', $rep['removed']) . '.';
    if ($rep['unwrapped']) $warn[] = 'Tags without effect (kept as text): ' . implode(', ', $rep['unwrapped']) . '.';
    $x = new DOMXPath($doc);
    if ($x->query('//h1')->length) $warn[] = 'The article body has an H1; the page already uses the title as H1, so it becomes H2.';
    $prev = 1; $hs = [];
    foreach ($x->query('//h2|//h3|//h4') as $hn) { $lv = (int)substr($hn->nodeName, 1); if ($lv > $prev + 1) $warn[] = 'Heading level jumps from H' . $prev . ' to H' . $lv . ': "' . mb_substr(trim($hn->textContent), 0, 60) . '".'; $prev = $lv; $hs[] = $lv; }
    if (!in_array(2, $hs, true)) $warn[] = 'No H2 headings: split the article into sections.';
    $words = word_count(mcp_plain($html)); if ($words < 300) $warn[] = "Only $words words: aim for 800+ for a full article.";
    $int = 0; $ext = 0; $broken = []; $host = strtolower((string)parse_url(mcp_base(), PHP_URL_HOST));
    foreach ($x->query('//a') as $a) {
        $href = trim($a->getAttribute('href')); if ($href === '' || $href[0] === '#') continue;
        if (preg_match('~^(mailto|tel):~i', $href)) continue;
        $u = parse_url($href); $h = strtolower((string)($u['host'] ?? ''));
        if ($h !== '' && $h !== $host && $h !== 'www.' . $host) { $ext++; if (($u['scheme'] ?? '') !== 'https') $warn[] = 'External link without https: ' . $href; continue; }
        $int++; $path = rawurldecode((string)($u['path'] ?? '/')) ?: '/';
        if (!mcp_path_exists($path)) $broken[] = $href;
        if (trim($a->textContent) === '') $warn[] = 'A link has no text: ' . $href;
    }
    if ($broken) $err[] = 'Internal links that lead nowhere: ' . implode(', ', array_slice($broken, 0, 10));
    if ($int < 2) $warn[] = 'Add 2-5 internal links to related services or articles (getSitePages lists them).';
    $noalt = 0; foreach ($x->query('//img') as $im) if (trim($im->getAttribute('alt')) === '') $noalt++;
    if ($noalt) $warn[] = "$noalt image(s) without alt text (uploadImage/updateMedia can set it).";
    if (empty($p['cover'])) $warn[] = 'No cover image: the default Aras cover is used.'; elseif (trim((string)($p['cover_alt'] ?? '')) === '') $warn[] = 'The cover image has no alt text (cover_alt).';
    $faq = mcp_faq_norm($p['faq'] ?? '');
    foreach ($faq as $i => $f) if (mb_strlen(mcp_plain($f['answer'])) < 20) $warn[] = 'FAQ answer ' . ($i + 1) . ' is very short.';
    $canon = (string)($p['canonical'] ?? ''); if ($canon !== '' && !preg_match('~^https://~', $canon)) $err[] = 'canonical must start with https://';
    $title = (string)$p['title']; if (mb_strlen($title) > 110) $warn[] = 'Title is longer than 110 characters.';
    $st = (string)($p['seo_title'] ?? ''); if ($st !== '' && mb_strlen($st) > 65) $warn[] = 'SEO title is longer than 60-65 characters.';
    $sd = (string)($p['seo_desc'] ?? ''); if ($sd === '') $warn[] = 'No meta description.'; elseif (mb_strlen($sd) < 110 || mb_strlen($sd) > 170) $warn[] = 'Meta description should be 120-160 characters (now ' . mb_strlen($sd) . ').';
    if (!split_list($p['keywords'] ?? '')) $warn[] = 'No focus keyword.';
    $au = mcp_audit($p);
    $ldOk = true;
    if (!empty($au['_html']) && preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $au['_html'], $lm)) foreach ($lm[1] as $j) if (json_decode($j) === null) $ldOk = false;
    if (!$ldOk) $err[] = 'Structured data (JSON-LD) on the page is not valid JSON.';
    $types = []; if (!empty($au['_html']) && preg_match_all('~"@type":"(\w+)"~', $au['_html'], $tm)) $types = array_values(array_unique($tm[1]));
    return ['valid' => !$err, 'errors' => $err, 'warnings' => array_values(array_unique($warn)),
        'stats' => ['words' => $words, 'h2' => count(array_filter($hs, fn($l) => $l === 2)), 'h3' => count(array_filter($hs, fn($l) => $l === 3)), 'internal_links' => $int, 'external_links' => $ext, 'images' => $x->query('//img')->length, 'tables' => $x->query('//table')->length, 'faq_items' => count($faq)],
        'structured_data' => ['valid_json' => $ldOk, 'types' => $types],
        'seo_score' => $au['score'], 'seo_parts' => $au['parts'], 'seo_issues' => array_slice($au['issues'], 0, 25)];
}
function mcp_path_exists(string $path): bool {
    if ($path === '/' || $path === '') return true;
    if (preg_match('~^/(assets|wp-content)/~', $path)) return is_file(ROOT . $path) || (preg_match('~^/assets/uploads/(.+)$~', $path, $m) && is_file(MEDIA_DIR . '/' . $m[1])) || str_starts_with($path, '/wp-content/');
    if (preg_match('~^/(admin|portal|api)/~', $path)) return true;
    if (!url_free($path)) return true; // a page, category, article or old address that redirects
    $p2 = str_ends_with($path, '/') ? $path : $path . '/'; if (!url_free($p2)) return true;
    try { if (q1('SELECT 1 FROM url_redirects WHERE src = ?', [$path]) || q1('SELECT 1 FROM url_redirects WHERE src = ?', [$p2])) return true; } catch (Throwable $e) {}
    if (preg_match('~^/tag/~u', $path)) return true;
    return is_file(ROOT . $path);
}

/* ---------- site pages (for internal links) ---------- */
function mcp_site_pages(): array {
    $R = routes(); $out = [];
    foreach ($R['internal'] ?? [] as $file => $pretty) {
        if (!str_ends_with($file, '.html') || preg_match('~(^|/)(404|blog/post)\.html$~', $file) || page_deleted($file) || !is_file(ROOT . '/' . $file)) continue;
        $s = (string)file_get_contents(ROOT . '/' . $file, false, null, 0, 20000);
        if (str_contains($s, 'http-equiv="refresh"')) continue;
        preg_match('~<title>(.*?)</title>~su', $s, $t); preg_match('~<meta name="description" content="([^"]*)"~', $s, $d);
        $lang = preg_match('~^(en|tr)/~', $file, $lm) ? $lm[1] : 'ar'; $r = $lang === 'ar' ? $file : substr($file, 3);
        $group = str_starts_with($r, 'services/') ? 'services' : (str_starts_with($r, 'about/') ? 'about' : (str_starts_with($r, 'work/') ? 'portfolio' : (str_starts_with($r, 'pages/') ? 'offers-legal' : 'main')));
        $out[] = ['title' => html_entity_decode($t[1] ?? '', ENT_QUOTES, 'UTF-8'), 'url' => mcp_base() . enc_path($pretty), 'path' => $pretty, 'lang' => $lang, 'group' => $group, 'description' => html_entity_decode($d[1] ?? '', ENT_QUOTES, 'UTF-8')];
    }
    foreach (cats_db() as $k => $c) $out[] = ['title' => $c['name'], 'url' => mcp_base() . enc_path($c['path']), 'path' => $c['path'], 'lang' => 'ar', 'group' => 'blog-category', 'description' => (string)$c['seo_desc']];
    return $out;
}

/* ---------- log ---------- */
function mcp_log(?array $auth, string $tool, bool $ok, string $detail): void {
    try {
        mcp_schema();
        qexec('INSERT INTO mcp_log(at, user_id, client, tool, ok, detail, ip) VALUES(?,?,?,?,?,?,?)', [now(), (int)($auth['user']['id'] ?? 0), mb_substr((string)($auth['client_name'] ?? ''), 0, 80), $tool, $ok ? 1 : 0, mb_substr($detail, 0, 500), client_ip()]);
        if (random_int(1, 50) === 1) qexec('DELETE FROM mcp_log WHERE id < (SELECT MAX(id) - 5000 FROM mcp_log)');
    } catch (Throwable $e) {}
}
