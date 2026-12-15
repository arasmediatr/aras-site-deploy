<?php
declare(strict_types=1);
require_once __DIR__ . '/engine.php';
$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare('SELECT * FROM posts WHERE id = ?'); $st->execute([$id]); $p = $st->fetch();
if (isset($GLOBALS['__post_override'])) $p = array_merge($p ?: [], $GLOBALS['__post_override']);
if (!$p || (!in_array($p['status'], ['published', 'hidden'], true) && !is_admin())) not_found(); // hidden = not listed, but its link works
$site = site_url();
$c = cats()[$p['cat']] ?? reset(cats());
$pretty = (string)($_GET['_pretty'] ?? post_path($p));
$url = abs_url(post_path($p));
$title = trim((string)$p['seo_title']) ?: $p['title'] . ' | مدونة آراس ميديا';
$desc = trim((string)$p['seo_desc']) ?: mb_substr(trim(preg_replace('~\s+~u', ' ', (string)$p['excerpt'])), 0, 160);
$img = !empty($p['cover']) ? $site . '/' . ltrim($p['cover'], '/') : (($wc = wp_cover($p, 1200)) ? $site . '/' . $wc : $site . '/assets/img/og-cover.jpg');
$html = file_get_contents(ROOT . '/blog/post.html');
$canon = preg_match('~^https://[^\s<>"]+$~', (string)($p['canonical'] ?? '')) ? (string)$p['canonical'] : $url;
$robots = $p['status'] !== 'published' ? 'noindex' : (in_array((string)($p['robots'] ?? ''), ['noindex,follow', 'index,nofollow', 'noindex,nofollow'], true) ? (string)$p['robots'] : 'index,follow,max-image-preview:large');
$imgAlt = trim((string)($p['cover_alt'] ?? '')) ?: $p['title'];
$faq = []; foreach (json_decode((string)($p['faq'] ?? ''), true) ?: [] as $f) if (is_array($f) && trim((string)($f['question'] ?? '')) !== '' && trim(strip_tags((string)($f['answer'] ?? ''))) !== '') $faq[] = $f;
$ld = ['@context' => 'https://schema.org', '@graph' => [
  ['@type' => in_array($p['schema_type'] ?? '', ['Article', 'NewsArticle'], true) ? $p['schema_type'] : 'BlogPosting', '@id' => $url . '#post', 'headline' => mb_substr($p['title'], 0, 110), 'description' => $desc, 'image' => ['@type' => 'ImageObject', 'url' => $img, 'caption' => $imgAlt], 'url' => $url, 'mainEntityOfPage' => $canon,
   'datePublished' => substr($p['date'], 0, 10), 'dateModified' => substr((string)$p['updated'], 0, 10) ?: substr($p['date'], 0, 10), 'inLanguage' => 'ar', 'articleSection' => $c['name'],
   'author' => ['@type' => 'Organization', 'name' => 'آراس ميديا', 'url' => $site . '/'], 'publisher' => ['@type' => 'Organization', 'name' => 'آراس ميديا', 'logo' => ['@type' => 'ImageObject', 'url' => $site . '/assets/img/logo-dark.png']]],
  ['@type' => 'BreadcrumbList', 'itemListElement' => [
    ['@type' => 'ListItem', 'position' => 1, 'name' => 'آراس ميديا', 'item' => $site . '/'],
    ['@type' => 'ListItem', 'position' => 2, 'name' => 'المدونة', 'item' => abs_url(blog_path())],
    ['@type' => 'ListItem', 'position' => 3, 'name' => $p['title'], 'item' => $url]]]]];
if ($faq) $ld['@graph'][] = ['@type' => 'FAQPage', '@id' => $url . '#faq', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => mb_substr(trim((string)$f['question']), 0, 300), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', (string)$f['answer'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '')]], $faq)];
$kws = split_list($p['keywords'] ?? ''); $tags = split_list($p['tags'] ?? '');
if ($kws || $tags) $ld['@graph'][0]['keywords'] = implode(', ', array_merge($kws, array_diff($tags, $kws)));
$seo = '<!--SEO-->' . "\n" . '<link rel="canonical" href="' . h($canon) . '">' . "\n" . '<meta name="robots" content="' . h($robots) . '">' . "\n"
  . '<meta property="og:type" content="article"><meta property="og:locale" content="ar_AR"><meta property="og:site_name" content="آراس ميديا Aras Media">' . "\n"
  . '<meta property="og:title" content="' . h($title) . '"><meta property="og:description" content="' . h($desc) . '"><meta property="og:url" content="' . h($url) . '"><meta property="og:image" content="' . h($img) . '"><meta property="og:image:alt" content="' . h($imgAlt) . '">' . "\n"
  . ($kws ? '<meta name="keywords" content="' . h(implode(', ', $kws)) . '">' . "\n" : '')
  . implode('', array_map(fn($t) => '<meta property="article:tag" content="' . h($t) . '">', $tags)) . ($tags ? "\n" : '')
  . '<meta property="article:published_time" content="' . h(substr($p['date'], 0, 10)) . '"><meta property="article:section" content="' . h($c['name']) . '">' . "\n"
  . '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="' . h($title) . '"><meta name="twitter:description" content="' . h($desc) . '"><meta name="twitter:image" content="' . h($img) . '"><meta name="twitter:image:alt" content="' . h($imgAlt) . '">' . "\n"
  . '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>' . "\n" . '<!--/SEO-->';
$html = preg_replace('~<!--SEO-->.*?<!--/SEO-->~s', str_replace(['\\', '$'], ['\\\\', '\\$'], $seo), $html, 1) ?? $html;
$html = preg_replace('~<title>.*?</title>~su', '<title>' . h($title) . '</title>', $html, 1) ?? $html;
$html = replace_meta($html, 'name', 'description', $desc);
$html = preg_replace('~<h1 id="atitle">.*?</h1>~su', '<h1 id="atitle">' . h($p['title']) . '</h1>', $html, 1) ?? $html;
$content = (string)$p['content'];
// links between articles were saved as post.html#<id>: point them at the article's real address
$content = preg_replace_callback('~href="(?:\.\./)*(?:blog/)?post\.html#(\d+)"~', function ($m) {
    static $q = null; $q = $q ?: db()->prepare('SELECT * FROM posts WHERE id = ?');
    $q->execute([(int)$m[1]]); $r = $q->fetch();
    return 'href="' . h($r && $r['status'] === 'published' ? abs_url(post_path($r)) : abs_url(blog_path())) . '"';
}, $content) ?? $content;
$content = media_fill_alts($content);
if ($faq) $content .= '<section class="afaq" id="faq"><h2>الأسئلة الشائعة</h2>' . implode('', array_map(fn($f) => '<details><summary>' . h(trim((string)$f['question'])) . '</summary><div>' . clean_article((string)$f['answer']) . '</div></details>', $faq)) . '</section>';
if ($tags) $content .= '<div class="atags" style="display:flex;flex-wrap:wrap;gap:8px;margin:28px 0 0;padding-top:18px;border-top:1px solid rgba(12,15,96,.12)"><b style="margin-inline-end:4px">الوسوم:</b>'
    . implode('', array_map(fn($t) => '<a href="' . h(abs_url('/tag/' . (mb_strtolower(str_replace(' ', '-', trim($t)))) . '/')) . '" rel="tag" style="background:#EEF4FD;color:#191B78;border-radius:999px;padding:4px 12px;font-size:14px;text-decoration:none">#' . h(str_replace(' ', '_', $t)) . '</a>', $tags)) . '</div>';
$html = str_replace('<div class="actn" id="actn"></div>', '<div class="actn" id="actn">' . $content . '</div>', $html);
$pre = '<script>window.SRV_ID=' . $id . ';window.SRV_PRE=' . json_encode([(string)$id => $content], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
$html = str_replace('<script src="index.js"></script>', $pre . '<script src="index.js"></script>', $html);
$out = finish_html($html, 'blog/' . $id . '.html', false, $pretty);
if (defined('ARAS_CAPTURE')) { $GLOBALS['__capture'] = $out; return; }
send_html($out);
