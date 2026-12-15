<?php
/* Aras Media admin panel */
declare(strict_types=1);
require dirname(__DIR__) . '/app/engine.php';
require dirname(__DIR__) . '/app/quote_doc.php';
start_session();
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$pdo = cdb();
$p = (string)($_GET['p'] ?? 'crm');
if ($p === 'seo') $p = 'pages';
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
function go(string $q, string $msg = ''): never { if ($msg) $_SESSION['flash'] = $msg; header('Location: ' . ($q ? '?' . $q : './')); exit; }
function post_ok(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST' && check_csrf($_POST['csrf'] ?? null); }
function field(string $k): string { return trim((string)($_POST[$k] ?? '')); }
$hasUser = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;

/* ---------- setup & auth ---------- */
if (!$hasUser) {
    $err = '';
    if (post_ok()) {
        $email = field('email'); $pass = (string)($_POST['pass'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'البريد غير صحيح';
        elseif (mb_strlen($pass) < 10) $err = 'كلمة المرور يجب أن تكون 10 أحرف على الأقل';
        else {
            $pdo->prepare('INSERT INTO users(email, name, pass, created) VALUES(?,?,?,?)')->execute([$email, field('name') ?: 'مدير الموقع', password_hash($pass, PASSWORD_DEFAULT), now()]);
            set_setting('notify_email', field('notify') ?: $email);
            if (field('site_url')) set_setting('site_url', rtrim(field('site_url'), '/'));
            session_regenerate_id(true); $_SESSION['uid'] = (int)$pdo->lastInsertId();
            go('', 'تم إنشاء حساب المدير. أهلاً بك!');
        }
    }
    auth_page('إعداد لوحة الإدارة', '<p class="muted">أول مرة: أنشئ حساب المدير. لا يمكن فتح هذه الصفحة بعد إنشاء الحساب.</p>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '
      <label>الاسم<input name="name" value="' . h(field('name')) . '"></label>
      <label>البريد الإلكتروني (اسم الدخول)<input name="email" type="email" required value="' . h(field('email')) . '"></label>
      <label>كلمة المرور (10 أحرف على الأقل)<input name="pass" type="password" required minlength="10" autocomplete="new-password"></label>
      <label>بريد استقبال الطلبات<input name="notify" type="email" placeholder="info@aras-tr.com" value="' . h(field('notify')) . '"></label>
      <label>رابط الموقع<input name="site_url" placeholder="' . h(site_url()) . '" value="' . h(field('site_url')) . '"></label>
      <button class="btn">إنشاء الحساب</button>');
}
if ($p === 'logout') { device_end(); $_SESSION = []; session_destroy(); header('Location: ./'); exit; }
/* forgot password: link by email */
if ($p === 'forgot' && empty($_SESSION['uid'])) {
    $sent = false;
    if (post_ok()) {
        if (rate_ok('forgot:' . client_ip(), 5, 3600) && filter_var(field('email'), FILTER_VALIDATE_EMAIL)) start_reset(field('email'));
        $sent = true;
    }
    auth_page('استعادة كلمة المرور', $sent ? '<div class="ok">إذا كان البريد مسجلاً لدينا فستصلك رسالة فيها رابط لإعادة تعيين كلمة المرور خلال دقائق (تفقد البريد المزعج أيضاً). الرابط صالح لمدة ساعة.</div><a class="btn" href="./">العودة لتسجيل الدخول</a>' : '
      <p class="muted">اكتب بريد حسابك وسنرسل لك رابطاً لتعيين كلمة مرور جديدة.</p>
      <label>البريد الإلكتروني<input name="email" type="email" required autocomplete="username"></label>
      <button class="btn">إرسال رابط الاستعادة</button><p class="alink"><a href="./">← العودة لتسجيل الدخول</a></p>');
}
if ($p === 'reset') {
    $ru = reset_user((string)($_GET['t'] ?? ''));
    if (!$ru) auth_page('الرابط غير صالح', '<p class="muted">انتهت صلاحية الرابط أو تم استخدامه.</p><a class="btn" href="?p=forgot">اطلب رابطاً جديداً</a>');
    $err = '';
    if (post_ok()) {
        $n = (string)($_POST['new'] ?? '');
        if (mb_strlen($n) < 10) $err = 'كلمة المرور يجب أن تكون 10 أحرف على الأقل';
        elseif ($n !== (string)($_POST['new2'] ?? '')) $err = 'كلمتا المرور غير متطابقتين';
        else {
            $pdo->prepare('UPDATE users SET pass = ?, reset_token = NULL, reset_exp = NULL WHERE id = ?')->execute([password_hash($n, PASSWORD_DEFAULT), $ru['id']]);
            staff_session($ru); go('', 'تم تعيين كلمة المرور الجديدة');
        }
    }
    auth_page('كلمة مرور جديدة', ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<p class="muted">الحساب: <b dir="ltr">' . h($ru['email']) . '</b></p>
      <label>كلمة المرور الجديدة (10 أحرف على الأقل)<input name="new" type="password" required minlength="10" autocomplete="new-password"></label>
      <label>تأكيد كلمة المرور<input name="new2" type="password" required minlength="10" autocomplete="new-password"></label>
      <button class="btn">حفظ والدخول</button>');
}
/* second sign-in step: 6-digit code from the authenticator app */
if ($p === 'tfa' && empty($_SESSION['uid']) && !empty($_SESSION['tfa'])) {
    $tf = $_SESSION['tfa']; $err = '';
    if (time() - (int)$tf['t'] > 300 || (int)$tf['n'] >= 5) { unset($_SESSION['tfa']); go('', 'انتهت مهلة رمز التحقق، سجّل الدخول من جديد'); }
    if (post_ok()) {
        $tu = q1('SELECT * FROM users WHERE id = ?', [(int)$tf['uid']]);
        $step = $tu ? totp_check((string)$tu['totp_secret'], field('code'), (int)($tu['totp_last'] ?? 0)) : 0;
        if ($tu && $step) { qexec('UPDATE users SET totp_last = ? WHERE id = ?', [$step, $tu['id']]); unset($_SESSION['tfa']); staff_session($tu); go(''); }
        $_SESSION['tfa']['n'] = (int)$tf['n'] + 1; $err = 'الرمز غير صحيح أو انتهت صلاحيته. اكتب الرمز الظاهر الآن في التطبيق.';
    }
    auth_page('التحقق بخطوتين', ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<p class="muted">افتح تطبيق المصادقة (Google Authenticator أو Microsoft Authenticator) واكتب الرمز المكوّن من 6 أرقام لحساب Aras Media.</p>
      <label>رمز التحقق<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" required autofocus dir="ltr" style="text-align:center;letter-spacing:6px;font-size:22px"></label>
      <button class="btn">تحقق ودخول</button><p class="alink"><a href="?p=logout">← إلغاء</a></p>');
}
if (empty($_SESSION['uid'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !post_ok()) $err = 'انتهت صلاحية الصفحة. أعد كتابة كلمة المرور واضغط دخول.';
    elseif (post_ok()) {
        if (!rate_ok('login:' . client_ip(), 8, 900) || !rate_ok('login-acct:' . mb_strtolower(trim(field('email'))), 12, 3600)) $err = 'محاولات كثيرة. انتظر 15 دقيقة ثم حاول مجدداً، أو استخدم «نسيت كلمة المرور».';
        elseif ($u = login_user(field('email'), (string)($_POST['pass'] ?? ''))) { if ((int)($u['totp_on'] ?? 0) === 1) { $_SESSION['tfa'] = ['uid' => (int)$u['id'], 't' => time(), 'n' => 0]; go('p=tfa'); } staff_session($u); go((string)($_GET['p'] ?? '') === 'seo' ? 'p=seo&path=' . urlencode((string)($_GET['path'] ?? '')) : ''); }
        else $err = 'البريد أو كلمة المرور غير صحيحة. تأكد من البريد المستخدم عند إنشاء الحساب، أو اضغط «نسيت كلمة المرور».';
    }
    auth_page('دخول لوحة الإدارة', ($err ? '<div class="err">' . h($err) . '</div>' : '') . '
      <label>البريد الإلكتروني<input name="email" type="email" required autocomplete="username" autocapitalize="none" spellcheck="false" value="' . h(field('email')) . '"></label>
      <label>كلمة المرور<span class="pw"><input name="pass" id="pw" type="password" required autocomplete="current-password"><button type="button" class="eye" onclick="var i=document.getElementById(\'pw\');i.type=i.type===\'password\'?\'text\':\'password\'" aria-label="إظهار كلمة المرور">👁</button></span></label>
      <button class="btn">دخول</button><p class="alink"><a href="?p=forgot">نسيت كلمة المرور؟</a></p>');
}
$me = $pdo->query('SELECT * FROM users WHERE id = ' . (int)$_SESSION['uid'])->fetch();
if (!$me) { $_SESSION = []; go(''); }
if (!empty($_SESSION['oauth_back']) && $_SERVER['REQUEST_METHOD'] === 'GET') { $ob = (string)$_SESSION['oauth_back']; unset($_SESSION['oauth_back']); if (str_starts_with($ob, '/oauth/authorize?')) { header('Location: ' . $ob); exit; } } // finish connecting ChatGPT after sign-in

/* ---------- permissions ---------- */
$PAGE_AREA = ['crm' => 'crm', 'deals' => 'crm', 'deal' => 'crm', 'clients' => 'crm', 'client' => 'crm', 'dupes' => 'crm', 'projects' => 'crm', 'project' => 'crm',
    'tasks' => 'crm', 'agent' => 'crm', 'crmset' => 'settings', 'catalog' => 'finance', 'catalog_xlsx' => 'finance', 'catalog_tpl' => 'finance', 'cfile' => 'crm', 'quotes' => 'finance', 'quote' => 'finance', 'qprint' => 'finance',
    'invoices' => 'finance', 'invoice' => 'finance', 'iprint' => 'finance', 'home' => 'leads', 'leads' => 'leads', 'lead' => null, 'file' => null, 'csv' => null,
    'jobs' => 'hr', 'partners' => 'hr', 'stats' => 'stats', 'notifs' => null, 'assistant' => 'crm', 'assist_api' => 'crm',
    'posts' => 'posts', 'post' => 'posts', 'seo' => 'seo', 'pages' => 'seo', 'works' => 'edit', 'work' => 'edit', 'cats' => 'posts', 'bcat' => 'posts', 'audit' => null, 'edits' => 'edit', 'settings' => null, 'backup' => 'settings',
    'board' => 'crm', 'task' => 'crm', 'tickets' => 'crm', 'ticket' => 'crm', 'inbox' => 'crm', 'retainers' => 'finance', 'reports' => 'crm', 'report' => 'crm', 'time' => null,
    'contracts' => 'crm', 'contract' => 'crm', 'kpis' => 'finance', 'alerts' => null, 'tfa' => null, 'journey' => 'crm', 'calendar' => 'crm', 'notes' => null,
    'seoreport' => 'seo', 'gpt' => 'settings', 'members' => 'settings', 'member' => 'settings', 'messages' => 'settings',
    'mail' => 'mail', 'mailmsg' => 'mail', 'mailatt' => 'mail', 'social' => 'social', 'clients_xlsx' => 'crm', 'clients_tpl' => 'crm', 'wa' => 'whatsapp', 'wamedia' => 'whatsapp', 'acc' => 'acc', 'consult' => 'crm'];
$my = user_perms($me);
$can = fn(string $area) => in_array($area, $my, true);
$first = ['crm' => 'crm', 'leads' => 'leads', 'hr' => 'jobs', 'posts' => 'posts', 'seo' => 'pages', 'edit' => 'edits', 'finance' => 'quotes', 'stats' => 'stats', 'mail' => 'mail', 'social' => 'social', 'whatsapp' => 'wa', 'acc' => 'acc'];
$KIND_AREA = ['lead' => 'leads', 'job' => 'hr', 'partner' => 'hr'];
$canLead = fn(?array $l) => $l && $can($KIND_AREA[$l['kind'] ?? 'lead'] ?? 'leads');
$home = 'settings'; foreach ($first as $ar => $pg) if ($can($ar)) { $home = $pg; break; }
if (!isset($_GET['p']) && $_SERVER['REQUEST_METHOD'] !== 'POST') $p = $home;
$need = array_key_exists($p, $PAGE_AREA) ? $PAGE_AREA[$p] : 'crm';
if ($need !== null && !$can($need) && $_SERVER['REQUEST_METHOD'] !== 'POST') go('p=' . $home, 'ليست لديك صلاحية لهذا القسم');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['a'] ?? '');
    $aa = match (true) {
        in_array($act, ['password', 'notif_seen', 'tfa_start', 'tfa_on', 'tfa_off', 'timer_start', 'timer_stop', 'time_add', 'time_del', 'task_snooze', 'task_postpone'], true) => null,
        str_starts_with($act, 'note_') => null,
        str_starts_with($act, 'acc_') => 'acc', str_starts_with($act, 'gpt_'), str_starts_with($act, 'mcp_') => 'settings', str_starts_with($act, 'consult_') => 'crm',
        in_array($act, ['tfa_reset', 'user_cost', 'auto_save', 'notify_set', 'user_status'], true) => 'settings', in_array($act, ['dev_revoke', 'dev_revoke_all'], true) => null, str_starts_with($act, 'expense_') || str_starts_with($act, 'retainer_') => 'finance',
        str_starts_with($act, 'lead_') && $act !== 'lead_convert' => null, // checked per request kind below
        str_starts_with($act, 'post_') => 'posts', $act === 'seo_save' || $act === 'seo_bulk' => 'seo', str_starts_with($act, 'work_') => 'edit', str_starts_with($act, 'bcat_') => 'posts', $act === 'edit_del' => 'edit',
        in_array($act, ['settings', 'user_add', 'user_role', 'user_del', 'user_perms', 'crmset', 'mail_set', 'social_set'], true) => 'settings',
        str_starts_with($act, 'mail_') && $act !== 'mail_to_client' => 'mail', str_starts_with($act, 'social_') => 'social',
        $act === 'wa_set' => 'settings', str_starts_with($act, 'wa_') => 'whatsapp',
        str_starts_with($act, 'quote_') || str_starts_with($act, 'invoice_') || str_starts_with($act, 'pay_') || str_starts_with($act, 'catalog_') => 'finance',
        default => 'crm',
    };
    if ($aa !== null && !$can($aa)) go('p=' . $home, 'ليست لديك صلاحية لهذا الإجراء');
}

function auth_page(string $title, string $body): never {
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title><link rel="stylesheet" href="admin.css?v=' . @filemtime(__DIR__ . '/admin.css') . '"></head>
    <body class="auth"><form method="post" class="authbox"><img src="../assets/img/logo-dark.png" alt="Aras Media" class="alogo"><h1>' . h($title) . '</h1><input type="hidden" name="csrf" value="' . h(csrf()) . '">' . $body . '</form></body></html>';
    exit;
}

/* advanced SEO fields of the article form: canonical, robots, FAQ (text → JSON), cover alt, schema type */
function post_adv_vals(): array {
    $c = trim(field('canonical')); $c = preg_match('~^https://[^\s<>"]+$~', $c) ? mb_substr($c, 0, 500) : '';
    $r = in_array(field('robots'), ['noindex,follow', 'index,nofollow', 'noindex,nofollow'], true) ? field('robots') : '';
    $faq = [];
    foreach (preg_split('~\R\s*\R~u', trim((string)($_POST['faq_text'] ?? ''))) ?: [] as $blk) {
        $ln = preg_split('~\R~u', trim($blk)) ?: []; $q = trim((string)array_shift($ln)); $a = trim(implode("\n", $ln));
        if ($q !== '' && $a !== '') $faq[] = ['question' => mb_substr($q, 0, 300), 'answer' => '<p>' . nl2br(h(mb_substr($a, 0, 3000)), false) . '</p>'];
    }
    return [$c, $r, $faq ? json_encode(array_slice($faq, 0, 20), JSON_UNESCAPED_UNICODE) : '', mb_substr(field('cover_alt'), 0, 250), in_array(field('schema_type'), ['Article', 'NewsArticle'], true) ? field('schema_type') : ''];
}
function post_faq_text(string $json): string {
    return implode("\n\n", array_map(fn($f) => trim((string)($f['question'] ?? '')) . "\n" . trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p><p>'], ["\n", "\n"], (string)($f['answer'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8')), json_decode($json, true) ?: []));
}

/* ---------- pages list for SEO ---------- */
function site_pages(): array {
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->getExtension() !== 'html') continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(ROOT) + 1));
        if (preg_match('~^(admin|api|app|data|vendor|portal|assets)/~', $rel) || preg_match('~(^|/)blog/post\.html$~', $rel)) continue;
        $s = (string)file_get_contents($f->getPathname(), false, null, 0, 20000);
        if (str_contains($s, 'http-equiv="refresh"')) continue;
        preg_match('~<title>(.*?)</title>~su', $s, $t); preg_match('~<meta name="description" content="([^"]*)"~', $s, $d);
        $lang = preg_match('~^(en|tr)/~', $rel, $lm) ? $lm[1] : 'ar';
        $r = $lang === 'ar' ? $rel : substr($rel, 3);
        $group = str_starts_with($r, 'services/') ? 'الخدمات' : (str_starts_with($r, 'about/') ? 'حول آراس' : (str_starts_with($r, 'work/') ? 'أعمالنا' : (str_starts_with($r, 'blog/') ? 'المقالات' : (str_starts_with($r, 'pages/') ? 'صفحات العروض والقانونية' : 'الصفحات الرئيسية'))));
        $out[$rel] = ['path' => $rel, 'lang' => $lang, 'title' => html_entity_decode($t[1] ?? '', ENT_QUOTES, 'UTF-8'), 'desc' => html_entity_decode($d[1] ?? '', ENT_QUOTES, 'UTF-8'), 'group' => $group];
    }
    $order = ['الصفحات الرئيسية' => 0, 'الخدمات' => 1, 'حول آراس' => 2, 'أعمالنا' => 3, 'صفحات العروض والقانونية' => 4, 'المقالات' => 5];
    uasort($out, fn($a, $b) => [$a['lang'] !== 'ar', $a['lang'], $order[$a['group']], substr_count($a['path'], '/'), $a['path']] <=> [$b['lang'] !== 'ar', $b['lang'], $order[$b['group']], substr_count($b['path'], '/'), $b['path']]);
    return $out;
}

/* ---------- actions ---------- */
if ($p === 'audit') {
    $k = (string)($_GET['k'] ?? ''); $t = explode(':', $k, 2)[0];
    $ok = match ($t) { 'page' => $can('seo') || $can('edit'), 'post', 'cat' => $can('posts'), default => false };
    if (!$ok) json_out(['ok' => false], 403);
    if (!empty($_GET['lazy']) && ($c = audit_cached($k)) && $c['fresh']) json_out(['ok' => true, 'score' => (int)$c['score'], 'cls' => score_class((int)$c['score']), 'cached' => true]);
    $r = audit_run($k);
    json_out($r ? ['ok' => true, 'score' => $r['score'], 'cls' => score_class($r['score'])] : ['ok' => false]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $p === 'assist_api') { if (!$can('crm')) json_out(['ok' => false, 'reply' => 'ليست لديك صلاحية'], 403); require __DIR__ . '/extra_pages.php'; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!post_ok()) { if (in_array(field('a'), ['notif_seen', 'post_autosave', 'post_audit'], true)) json_out(['ok' => false, 'error' => 'انتهت صلاحية الجلسة، حدّث الصفحة'], 403); go('p=' . urlencode($p), 'انتهت صلاحية الجلسة، أعد المحاولة'); }
    $a = field('a');
    if (str_starts_with($a, 'lead_') && $a !== 'lead_convert') { $lk = q1('SELECT id, kind FROM leads WHERE id = ?', [(int)field('id')]); if (!$canLead($lk)) go('p=' . $home, 'ليست لديك صلاحية لهذا الإجراء'); }
    admin_audit($a, $me);
    register_shutdown_function(function () { try { acc_sync(true); } catch (Throwable $e) { error_log('acc sync: ' . $e->getMessage()); } });
    require __DIR__ . '/extra_actions.php';
    require __DIR__ . '/cms_actions.php';
    require __DIR__ . '/site_actions.php';
    if ($a === 'lead_save') {
        $pdo->prepare('UPDATE leads SET status = ?, note = ? WHERE id = ?')->execute([in_array(field('status'), ['new','progress','done','spam'], true) ? field('status') : 'new', field('note'), (int)field('id')]);
        go('p=lead&id=' . (int)field('id'), 'تم حفظ الطلب');
    }
    if ($a === 'lead_del') {
        $st = $pdo->prepare('SELECT files FROM leads WHERE id = ?'); $st->execute([(int)field('id')]);
        foreach (json_decode((string)$st->fetchColumn(), true) ?: [] as $f) @unlink(UPLOAD_DIR . '/' . $f['file']);
        $pdo->prepare('DELETE FROM leads WHERE id = ?')->execute([(int)field('id')]);
        go('p=leads', 'تم حذف الطلب');
    }
    /* live SEO/GEO check of the unsaved form + draft autosave (both JSON, used by the article editor) */
    if ($a === 'post_audit' || $a === 'post_autosave') {
        $pid = (int)field('id'); $content = clean_article((string)($_POST['content'] ?? '')); $title = field('title');
        $plainTx = trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $content)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $row = ['title' => $title, 'cat' => array_key_exists(field('cat'), cats()) ? field('cat') : array_key_first(cats()), 'date' => preg_match('~^\d{4}-\d{2}-\d{2}$~', field('date')) ? field('date') : date('Y-m-d'),
                'mins' => max(1, (int)round(count(preg_split('~\s+~u', $plainTx) ?: []) / 200)), 'excerpt' => field('excerpt') ?: mb_substr($plainTx, 0, 280), 'content' => $content, 'cover' => field('cover'),
                'seo_title' => field('seo_title'), 'seo_desc' => field('seo_desc'), 'keywords' => implode(', ', split_list(field('keywords'))), 'tags' => implode(', ', split_list(field('tags')))];
        if ($a === 'post_audit') {
            $old = $pid ? q1('SELECT * FROM posts WHERE id = ?', [$pid]) : null;
            $slugA = field('slug') !== '' ? trim(slugify(trim(rawurldecode(field('slug')), '/ ')), '-') : ($old['slug'] ?? '' ?: slugify($title ?: 'post'));
            [$row['canonical'], $row['robots'], $row['faq'], $row['cover_alt'], $row['schema_type']] = post_adv_vals();
            $GLOBALS['__post_override'] = $row + ['id' => $pid ?: 999999999, 'slug' => $slugA, 'status' => 'published', 'wp_id' => $old['wp_id'] ?? null, 'created' => $old['created'] ?? now(), 'updated' => now()];
            $GLOBALS['__capture'] = null; $_GET['id'] = (string)($pid ?: 999999999); $_GET['_pretty'] = '/' . $slugA . '/';
            if (!defined('ARAS_CAPTURE')) define('ARAS_CAPTURE', 1);
            try { (function () { include ROOT . '/app/post.php'; })(); } catch (Throwable $e) { json_out(['ok' => false, 'error' => 'تعذّر التحليل']); }
            $au = seo_audit((string)$GLOBALS['__capture'], ['kind' => 'post', 'kw' => split_list($row['keywords'])[0] ?? '', 'url' => '/' . $slugA . '/']);
            $fails = []; foreach ($au['checks'] as $c) if ($c['s'] !== 'ok') $fails[] = $c;
            json_out(['ok' => true, 'score' => $au['score'], 'sub' => $au['sub'], 'cls' => score_class($au['score']), 'html' => audit_panel($au), 'issues' => count($fails)]);
        }
        // autosave: new or draft posts are saved in place as drafts; a published post keeps its live version and the edit goes to post_autosaves
        $pdo->exec('CREATE TABLE IF NOT EXISTS post_autosaves(post_id INTEGER PRIMARY KEY, user_id INTEGER, data TEXT, saved TEXT)');
        if ($title === '' && mb_strlen($plainTx) < 20) json_out(['ok' => false, 'error' => 'empty']);
        $cur0 = $pid ? q1('SELECT id, status, slug FROM posts WHERE id = ?', [$pid]) : null;
        if ($pid && !$cur0) json_out(['ok' => false, 'error' => 'missing']);
        if (!$cur0) {
            $new = max(100000, (int)$pdo->query('SELECT MAX(id) FROM posts')->fetchColumn() + 1);
            $slugN = slugify($title ?: 'post'); if (!url_free('/' . $slugN . '/', '', 0)) $slugN .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);
            $pdo->prepare('INSERT INTO posts(id, title, slug, cat, date, mins, excerpt, content, cover, status, seo_title, seo_desc, keywords, tags, updated, created) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$new, $title ?: 'مسودة بدون عنوان', $slugN, $row['cat'], $row['date'], $row['mins'], field('excerpt'), $content, $row['cover'], 'draft', $row['seo_title'], $row['seo_desc'], $row['keywords'], $row['tags'], now(), now()]);
            $pdo->prepare('UPDATE posts SET canonical=?, robots=?, faq=?, cover_alt=?, schema_type=? WHERE id=?')->execute(post_adv_vals() + [5 => $new]);
            json_out(['ok' => true, 'id' => $new, 'mode' => 'draft', 'at' => date('H:i')]);
        }
        if ($cur0['status'] === 'draft') {
            $pdo->prepare('UPDATE posts SET title=?, cat=?, date=?, mins=?, excerpt=?, content=?, cover=?, seo_title=?, seo_desc=?, keywords=?, tags=?, updated=? WHERE id=?')
                ->execute([$title ?: 'مسودة بدون عنوان', $row['cat'], $row['date'], $row['mins'], field('excerpt'), $content, $row['cover'], $row['seo_title'], $row['seo_desc'], $row['keywords'], $row['tags'], now(), $pid]);
            $pdo->prepare('UPDATE posts SET canonical=?, robots=?, faq=?, cover_alt=?, schema_type=? WHERE id=?')->execute(post_adv_vals() + [5 => $pid]);
            json_out(['ok' => true, 'id' => $pid, 'mode' => 'draft', 'at' => date('H:i')]);
        }
        $data = $row; $data['excerpt'] = field('excerpt'); $data['slug'] = field('slug'); $data['status'] = field('status');
        [$data['canonical'], $data['robots'], $data['faq'], $data['cover_alt'], $data['schema_type']] = post_adv_vals(); $data['faq_text'] = field('faq_text');
        qexec('INSERT OR REPLACE INTO post_autosaves(post_id, user_id, data, saved) VALUES(?,?,?,?)', [$pid, (int)$me['id'], json_encode($data, JSON_UNESCAPED_UNICODE), now()]);
        json_out(['ok' => true, 'id' => $pid, 'mode' => 'copy', 'at' => date('H:i')]);
    }
    if ($a === 'post_save') {
        $id = (int)field('id');
        $title = field('title'); if ($title === '') go('p=post&id=' . $id, 'العنوان مطلوب');
        $content = clean_article((string)($_POST['content'] ?? ''));
        $words = count(preg_split('~\s+~u', trim(strip_tags(str_replace("<", " <", $content)))) ?: []);
        $excerpt = field('excerpt') ?: mb_substr(trim(preg_replace('~\s+~u', ' ', strip_tags(str_replace("<", " <", $content))) ?? ''), 0, 280);
        $oldPost = $id ? q1('SELECT slug, status FROM posts WHERE id = ?', [$id]) : null;
        $vals = [$title, field('slug') !== '' ? trim(slugify(trim(rawurldecode(field('slug')), '/ ')), '-') : ($oldPost['slug'] ?? '' ?: slugify($title)), array_key_exists(field('cat'), cats()) ? field('cat') : array_key_first(cats()), preg_match('~^\d{4}-\d{2}-\d{2}$~', field('date')) ? field('date') : date('Y-m-d'),
                 max(1, (int)round($words / 200)), $excerpt, $content, field('cover'), in_array(field('status'), ['draft', 'hidden'], true) ? field('status') : 'published', field('seo_title'), field('seo_desc'), implode(', ', split_list(field('keywords'))), implode(', ', split_list(field('tags'))), now()];
        // the article URL is /<slug>/: keep it unique and away from page URLs
        $slug = $vals[1]; $chk = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE slug = ? AND id != ?');
        $chk->execute([$slug, $id]);
        if ($slug === '' || !url_free('/' . $slug . '/', '', $id)) $vals[1] = ($slug ?: 'post') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        if ($oldPost && (string)$oldPost['slug'] !== '' && $oldPost['slug'] !== $vals[1]) url_redirect_add('/' . $oldPost['slug'] . '/', '/' . $vals[1] . '/'); // the old article link keeps working
        else qexec('DELETE FROM url_redirects WHERE src = ?', ['/' . $vals[1] . '/']);
        try { $pdo->prepare('DELETE FROM post_autosaves WHERE post_id = ?')->execute([$id]); } catch (Throwable $e) {}
        if ($id) { $vals[] = $id; $pdo->prepare('UPDATE posts SET title=?, slug=?, cat=?, date=?, mins=?, excerpt=?, content=?, cover=?, status=?, seo_title=?, seo_desc=?, keywords=?, tags=?, updated=? WHERE id=?')->execute($vals); }
        else { $new = max(100000, (int)$pdo->query('SELECT MAX(id) FROM posts')->fetchColumn() + 1); array_unshift($vals, $new); $vals[] = now();
               $pdo->prepare('INSERT INTO posts(id, title, slug, cat, date, mins, excerpt, content, cover, status, seo_title, seo_desc, keywords, tags, updated, created) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($vals); $id = $new; }
        $pdo->prepare('UPDATE posts SET canonical=?, robots=?, faq=?, cover_alt=?, schema_type=? WHERE id=?')->execute(post_adv_vals() + [5 => $id]);
        go('p=post&id=' . $id, $oldPost && $oldPost['slug'] !== $vals[1] && (string)$oldPost['slug'] !== '' ? 'تم حفظ المقال. تغيّر رابطه، والرابط القديم يحوّل تلقائياً للجديد' : 'تم حفظ المقال');
    }
    if ($a === 'post_del') { $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([(int)field('id')]); go('p=posts', 'تم حذف المقال'); }
    if ($a === 'seo_save') {
        $path = field('path');
        if (!isset(site_pages()[$path])) go('p=pages', 'صفحة غير معروفة');
        $pdo->prepare('INSERT INTO seo(path, title, description, keywords, og_image, noindex, h1, canonical, focus_kw, updated) VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(path) DO UPDATE SET title=excluded.title, description=excluded.description, keywords=excluded.keywords, og_image=excluded.og_image, noindex=excluded.noindex, h1=excluded.h1, canonical=excluded.canonical, focus_kw=excluded.focus_kw, updated=excluded.updated')
            ->execute([$path, field('title'), field('description'), field('keywords'), field('og_image'), isset($_POST['noindex']) ? 1 : 0, field('h1'), field('canonical'), field('focus_kw'), now()]);
        $back = field('back');
        go(preg_match('~^p=work&k=[\w-]+$~', $back) ? $back : 'p=pages&path=' . urlencode($path), 'تم حفظ إعدادات السيو');
    }
    if ($a === 'edit_del') { $pdo->prepare('DELETE FROM edits WHERE id = ?')->execute([(int)field('id')]); go('p=edits', 'تم إرجاع النص الأصلي'); }
    if ($a === 'settings') {
        foreach (['site_url', 'notify_email', 'whatsapp', 'ga_id', 'gsc_code', 'bing_code', 'head_code'] as $k) set_setting($k, $k === 'site_url' ? rtrim(field($k), '/') : field($k));
        $was = search_blocked(); $now = field('block_search') === '1'; set_setting('block_search', $now ? '1' : '0');
        if ($was !== $now) notify('seo', $now ? 'تم منع محركات البحث من أرشفة الموقع' : 'تم السماح لمحركات البحث بأرشفة الموقع', '', '?p=settings#idx', (string)($me['name'] ?: $me['email']));
        go('p=settings', 'تم حفظ الإعدادات');
    }
    if ($a === 'password') {
        if (!password_verify((string)($_POST['old'] ?? ''), $me['pass']) && !password_verify(trim((string)($_POST['old'] ?? '')), $me['pass'])) go('p=settings', 'كلمة المرور الحالية غير صحيحة');
        if (mb_strlen((string)($_POST['new'] ?? '')) < 10) go('p=settings', 'كلمة المرور الجديدة قصيرة (10 أحرف على الأقل)');
        $pdo->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash((string)$_POST['new'], PASSWORD_DEFAULT), $me['id']]);
        go('p=settings', 'تم تغيير كلمة المرور');
    }
    if ($a === 'user_add') {
        if (!filter_var(field('email'), FILTER_VALIDATE_EMAIL) || mb_strlen((string)($_POST['pass'] ?? '')) < 10) go('p=settings', 'بريد صحيح وكلمة مرور 10 أحرف مطلوبان');
        try { $pdo->prepare('INSERT INTO users(email, name, pass, role, created) VALUES(?,?,?,?,?)')->execute([mb_strtolower(field('email')), field('name'), password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), array_key_exists(field('role'), ROLES) && (field('role') !== 'admin' || ($me['role'] ?? 'admin') === 'admin') ? field('role') : 'team', now()]); } catch (Throwable $e) { go('p=settings', 'البريد مستخدم'); }
        go('p=settings', 'تمت إضافة المستخدم');
    }
    if ($a === 'user_perms') {
        $u = q1('SELECT * FROM users WHERE id = ?', [(int)field('id')]); if (!$u) go('p=settings');
        $role = array_key_exists(field('role'), ROLES) ? field('role') : 'team';
        if ($role === 'admin' && ($me['role'] ?? 'admin') !== 'admin') $role = $u['role'] ?? 'team';
        if ((int)$u['id'] === (int)$me['id'] && $role !== 'admin' && ($me['role'] ?? 'admin') === 'admin' && (int)qval("SELECT COUNT(*) FROM users WHERE role = 'admin' OR role IS NULL") < 2) go('p=settings', 'يجب أن يبقى مدير واحد على الأقل');
        $perms = array_values(array_intersect(array_keys(AREAS), (array)($_POST['perms'] ?? [])));
        $permStr = $perms === (ROLE_PERMS[$role] ?? []) ? null : implode(',', $perms);
        qexec('UPDATE users SET name = ?, role = ?, perms = ? WHERE id = ?', [field('name'), $role, $role === 'admin' ? null : $permStr, $u['id']]);
        if ((string)($_POST['pass'] ?? '') !== '') {
            if (mb_strlen((string)$_POST['pass']) < 10) go('p=settings', 'كلمة المرور يجب أن تكون 10 أحرف على الأقل');
            qexec('UPDATE users SET pass = ? WHERE id = ?', [password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), $u['id']]);
        }
        go('p=settings', 'تم حفظ بيانات العضو');
    }
    if ($a === 'user_role' && ($me['role'] ?? 'admin') === 'admin') { qexec('UPDATE users SET role = ? WHERE id = ?', [array_key_exists(field('role'), ROLES) ? field('role') : 'team', (int)field('id')]); go('p=settings', 'تم تحديث الدور'); }
    if (str_starts_with((string)$a, 'catalog_')) require __DIR__ . '/catalog.php';
    if (str_starts_with((string)$a, 'acc_')) require __DIR__ . '/acc.php';
    if (str_starts_with((string)$a, 'gpt_') || str_starts_with((string)$a, 'mcp_')) require __DIR__ . '/gpt.php';
    if (str_starts_with((string)$a, 'consult_')) require __DIR__ . '/consult.php';
    require __DIR__ . '/cal.php';
    require __DIR__ . '/notes.php';
    require __DIR__ . '/crm5_actions.php';
    require __DIR__ . '/crm4_actions.php';
    require __DIR__ . '/crm2_actions.php';
    require __DIR__ . '/crm_actions.php';
    if ($a === 'user_del' && (int)field('id') !== (int)$me['id']) { $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int)field('id')]); go('p=settings', 'تم حذف المستخدم'); }
    go('');
}

/* ---------- downloads ---------- */
if ($p === 'file' && !$canLead(q1('SELECT id, kind FROM leads WHERE id = ?', [(int)($_GET['id'] ?? 0)]))) go('p=' . $home, 'ليست لديك صلاحية');
if ($p === 'csv' && !$can($KIND_AREA[$_GET['k'] ?? 'lead'] ?? 'leads')) go('p=' . $home, 'ليست لديك صلاحية');
if ($p === 'lead' && !$canLead(q1('SELECT id, kind FROM leads WHERE id = ?', [(int)($_GET['id'] ?? 0)]))) go('p=' . $home, 'ليست لديك صلاحية لهذا الطلب');
if ($p === 'alerts') json_out(['ok' => true, 'alerts' => task_alerts_for((int)$me['id']), 'timer' => ($tr = timer_running((int)$me['id'])) ? ['since' => strtotime((string)$tr['started']), 'task' => $tr['task_id'] ? (string)qval('SELECT title FROM tasks WHERE id = ?', [$tr['task_id']]) : ''] : null]);
try { run_automations(); } catch (Throwable $e) { error_log('automation: ' . $e->getMessage()); }
try { social_run_queue(); } catch (Throwable $e) { error_log('social queue: ' . $e->getMessage()); }
try { mbox_poll(); } catch (Throwable $e) { error_log('mail poll: ' . $e->getMessage()); }
try { acc_daily(); } catch (Throwable $e) { error_log('acc daily: ' . $e->getMessage()); }
if ($p === 'wamedia') require __DIR__ . '/crm5_actions.php';
if (in_array($p, ['catalog_xlsx', 'catalog_tpl'], true)) require __DIR__ . '/catalog.php';
if (in_array($p, ['mailatt', 'clients_xlsx', 'clients_tpl'], true)) require __DIR__ . '/crm4_actions.php';
require __DIR__ . '/extra_pages.php'; // json endpoints + pages: notifications, stats, jobs, partners, assistant
if ($p === 'file') {
    $st = $pdo->prepare('SELECT files FROM leads WHERE id = ?'); $st->execute([(int)($_GET['id'] ?? 0)]);
    $files = json_decode((string)$st->fetchColumn(), true) ?: [];
    $f = $files[(int)($_GET['n'] ?? -1)] ?? null;
    if (!$f || !is_file(UPLOAD_DIR . '/' . $f['file'])) { http_response_code(404); exit('not found'); }
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($f['name']));
    header('Content-Length: ' . filesize(UPLOAD_DIR . '/' . $f['file']));
    readfile(UPLOAD_DIR . '/' . $f['file']); exit;
}
if ($p === 'cfile') { $f = q1('SELECT * FROM cfiles WHERE id = ?', [(int)($_GET['id'] ?? 0)]); if (!$f) { http_response_code(404); exit('not found'); } send_cfile($f); }
if ($p === 'qprint') { $q = q1('SELECT * FROM quotes WHERE id = ?', [(int)($_GET['id'] ?? 0)]); if (!$q) go('p=quotes');
    doc_page('عرض سعر ' . $q['number'], quote_doc($q), '<button class="p" onclick="print()">🖨 طباعة / حفظ PDF</button><a href="?p=quote&id=' . $q['id'] . '">✎ تعديل العرض</a><a href="' . h(site_url() . '/portal/quote.php?t=' . $q['token']) . '" target="_blank">رابط العميل ↗</a>'); }
if ($p === 'iprint') { $i = q1('SELECT * FROM invoices WHERE id = ?', [(int)($_GET['id'] ?? 0)]); if (!$i) go('p=invoices');
    doc_page('فاتورة ' . $i['number'], invoice_doc($i), '<button class="p" onclick="print()">🖨 طباعة / حفظ PDF</button><a href="?p=invoice&id=' . $i['id'] . '">← الفاتورة</a>'); }
if ($p === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $ck = in_array($_GET['k'] ?? '', ['job', 'partner'], true) ? $_GET['k'] : 'lead';
    header('Content-Disposition: attachment; filename="aras-' . ['lead' => 'leads', 'job' => 'jobs', 'partner' => 'partners'][$ck] . '-' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['id', 'التاريخ', 'النموذج', 'الاسم', 'الهاتف', 'البريد', 'الحالة', 'التفاصيل', 'ملاحظة', 'الصفحة']);
    $cs = $pdo->prepare('SELECT * FROM leads WHERE coalesce(kind, \'lead\') = ? ORDER BY id DESC'); $cs->execute([$ck]);
    foreach ($cs as $l) {
        $d = json_decode((string)$l['data'], true) ?: [];
        fputcsv($o, [$l['id'], $l['created'], $l['form'], $l['name'], $l['phone'], $l['email'], $l['status'], implode(' | ', array_map(fn($k, $v) => "$k: $v", array_keys($d), $d)), $l['note'], $l['page']]);
    }
    exit;
}
if ($p === 'backup') {
    $tmp = DATA . '/backup-' . bin2hex(random_bytes(4)) . '.db';
    $pdo->exec('VACUUM INTO ' . $pdo->quote($tmp));
    header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="aras-site-' . date('Y-m-d') . '.db"');
    readfile($tmp); @unlink($tmp); exit;
}

/* ---------- layout ---------- */
$newLeads = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE status = 'new' AND coalesce(kind, 'lead') = 'lead' AND coalesce(archived, 0) = 0")->fetchColumn();
$newJobs = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE status = 'new' AND kind = 'job' AND coalesce(archived, 0) = 0")->fetchColumn();
$newPartners = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE status = 'new' AND kind = 'partner' AND coalesce(archived, 0) = 0")->fetchColumn();
$unseen = notifs_unseen($me);
$APPS = [
    'crm' => ['Aras CRM', 'لوحة العملاء والمبيعات', 'M4 13h6V4H4zM14 20h6V11h-6zM4 20h6v-4H4zM14 4v4h6V4z', '#3B5BFF', [['crm', 'لوحة CRM', 'M4 13h6V4H4zM14 20h6V11h-6zM4 20h6v-4H4zM14 4v4h6V4z'], ['calendar', 'التقويم', 'M4 5h16v15H4zM4 10h16M9 3v4M15 3v4M8 14h2M12 14h2M16 14h2M8 17h2'], ['notes', 'الملاحظات', 'M5 3h14v12l-6 6H5zM13 21v-6h6M8 8h8M8 12h5'], '#العملاء والمبيعات', ['clients', 'العملاء', 'M16 11a4 4 0 10-8 0M4 21c0-4 4-6 8-6s8 2 8 6'], ['deals', 'المبيعات', 'M3 17l5-5 4 4 8-8M15 8h5v5'], ['journey', 'رحلة العملاء', 'M4 12h4l3-7 3 14 3-7h3'], ['quotes', 'عروض الأسعار', 'M6 2h9l5 5v15H6zM14 2v6h6M9 13h6M9 17h6'], ['catalog', 'الخدمات والأسعار', 'M4 6h16M4 12h16M4 18h10'], '#الفواتير والعقود', ['invoices', 'الفواتير', 'M4 4h16v16l-3-2-3 2-2-2-2 2-3-2-3 2zM8 9h8M8 13h5'], ['retainers', 'الاشتراكات الشهرية', 'M4 5h16v15H4zM4 10h16M9 3v4M15 3v4'], ['contracts', 'العقود', 'M6 2h9l5 5v15H6zM9 17c2-3 3 1 5-1M9 9h4'], ['consult', 'الخدمات الاستشارية', 'M12 3a7 7 0 00-4 12.7V19h8v-3.3A7 7 0 0012 3zM9 22h6M10 9h4M12 7v4'], '#التواصل', ['inbox', 'رسائل العملاء', 'M3 13l3-8h12l3 8v6H3zM3 13h5l1 3h6l1-3h5'], ['wa', 'واتساب', 'M12 3a9 9 0 00-7.8 13.5L3 21l4.6-1.2A9 9 0 1012 3zM9 8.5c0 3.5 3 6.5 6.5 6.5l1-1.5-2-1-1 1a5 5 0 01-3-3l1-1-1-2z'], ['notifs&g=crm', 'إشعارات CRM', 'M6 8a6 6 0 1112 0c0 7 3 8 3 8H3s3-1 3-8M10 20a2 2 0 004 0'], '#الذكاء الاصطناعي', ['assistant', 'المساعد الذكي', 'M12 3l2 5 5 2-5 2-2 5-2-5-5-2 5-2z'], ['agent', 'إدخال ذكي من نص', 'M4 6h16M4 12h10M4 18h7']]],
    'mail' => ['البريد', 'صندوق بريد الشركة والرسائل', 'M4 6h16v12H4zM4 7l8 6 8-6', '#E5484D', [['mail', 'صندوق البريد', 'M4 6h16v12H4zM4 7l8 6 8-6'], ['inbox', 'رسائل العملاء', 'M3 13l3-8h12l3 8v6H3zM3 13h5l1 3h6l1-3h5'], ['wa', 'واتساب', 'M12 3a9 9 0 00-7.8 13.5L3 21l4.6-1.2A9 9 0 1012 3zM9 8.5c0 3.5 3 6.5 6.5 6.5l1-1.5-2-1-1 1a5 5 0 01-3-3l1-1-1-2z']]],
    'social' => ['السوشيال ميديا', 'فيسبوك وإنستغرام', 'M18 8a3 3 0 100-6 3 3 0 000 6zM6 15a3 3 0 100-6 3 3 0 000 6zM18 22a3 3 0 100-6 3 3 0 000 6zM8.6 13.5l6.8 4M15.4 6.5l-6.8 4', '#D6409F', [['social&t=overview', 'الإحصائيات', 'M4 20h16M7 16V10M12 16V5M17 16v-8'], ['social&t=publish', 'النشر والجدولة', 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4'], ['social&t=posts', 'المنشورات', 'M4 4h16v16H4zM4 15l5-5 4 4 3-3 4 4'], ['social&t=comments', 'التعليقات', 'M4 5h16v11H9l-5 4z'], ['social&t=messages', 'الرسائل', 'M4 6h16v12H4zM4 7l8 6 8-6'], ['social&t=settings', 'الربط والإعدادات', 'M12 8a4 4 0 100 8 4 4 0 000-8zM3 12h2M19 12h2M12 3v2M12 19v2']]],
    'acc' => ['المحاسبة', 'القيود والتقارير المالية', 'M4 4h16v16H4zM4 9h16M9 9v11M14 13h3M14 16h3', '#12A66A', [['acc', 'لوحة المحاسبة', 'M4 4h16v16H4zM4 9h16M9 9v11M14 13h3M14 16h3'], ['acc&t=chart', 'شجرة الحسابات', 'M12 3v6M12 9H6v4M12 9h6v4M4 13h4v4H4zM16 13h4v4h-4zM10 17h4v4h-4zM12 13v4'], ['acc&t=journal', 'القيود والسندات', 'M5 3h14v18H5zM8 7h8M8 11h8M8 15h5'], ['acc&t=expense', 'المصروفات', 'M3 6h18v12H3zM16 12h2M3 10h18'], '#التقارير المالية', ['acc&t=reports', 'التقارير المالية', 'M4 20h16M7 16V10M12 16V5M17 16v-8'], ['acc&t=tb', 'ميزان المراجعة', 'M12 3v18M5 7h14M3 13l2-6 2 6a2 2 0 01-4 0zM17 13l2-6 2 6a2 2 0 01-4 0z'], ['acc&t=pl', 'الأرباح والخسائر', 'M3 3v18h18M7 14l4-4 3 3 5-6'], ['acc&t=bs', 'الميزانية العمومية', 'M4 4h16v16H4zM12 4v16M4 12h16'], ['acc&t=aging', 'أعمار الديون', 'M12 7v5l3 2M12 3a9 9 0 100 18 9 9 0 000-18z'], '#الإعدادات', ['acc&t=set', 'إعدادات المحاسبة', 'M12 8a4 4 0 100 8 4 4 0 000-8zM3 12h2M19 12h2M12 3v2M12 19v2']]],
    'projects' => ['المشاريع', 'المشاريع والمهام والدعم', 'M3 7h18v13H3zM8 7V4h8v3', '#F2994A', [['projects', 'المشاريع', 'M3 7h18v13H3zM8 7V4h8v3'], ['tasks', 'المهام', 'M9 11l3 3 8-8M20 12v8H4V4h11'], ['board', 'لوحة المهام', 'M3 4h5v16H3zM10 4h5v10h-5zM17 4h4v7h-4z'], ['tickets', 'تذاكر الدعم', 'M4 7a2 2 0 002-2h12a2 2 0 002 2v3a2 2 0 000 4v3a2 2 0 00-2 2H6a2 2 0 00-2-2v-3a2 2 0 000-4zM10 5v14'], ['time', 'تتبع الوقت', 'M12 7v5l3 2M12 3a9 9 0 100 18 9 9 0 000-18z']]],
    'reports' => ['التقارير', 'تقارير العملاء والأداء', 'M4 20h16M7 16V9M12 16V5M17 16v-4', '#7C5CFF', [['reports', 'تقارير العملاء', 'M4 20h16M7 16V9M12 16V5M17 16v-4'], ['kpis', 'الأداء والأرباح', 'M3 3v18h18M7 14l4-4 3 3 5-6'], ['acc&t=reports', 'التقارير المالية', 'M4 20h16M7 16V10M12 16V5M17 16v-8'], ['stats', 'إحصائيات الزيارات', 'M4 20V10M10 20V4M16 20v-7M22 20H2'], ['seoreport', 'تحليل السيو', 'M11 4a7 7 0 100 14 7 7 0 000-14zM21 21l-5-5M8 12l2-2 2 2 2-3']]],
    'site' => ['الموقع الإلكتروني', 'الطلبات والمحتوى والسيو', 'M12 3a9 9 0 100 18 9 9 0 000-18zM3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18', '#0EA5E9', [['home', 'الموقع: نظرة عامة', 'M3 11l9-8 9 8v10H3z'], '#طلبات الموقع والنماذج', ['leads', 'طلبات الموقع', 'M4 4h16v12H5l-1 4z'], ['jobs', 'طلبات التوظيف', 'M4 8h16v12H4zM9 8V5h6v3M4 13h16'], ['partners', 'طلبات الشراكة', 'M8 12l3 3 5-6M3 12l4-4 4 2 4-2 6 4-7 7z'], '#المحتوى والصفحات', ['pages', 'الصفحات', 'M6 2h9l5 5v15H6zM14 2v6h6M9 14l2 2 4-4'], ['posts', 'المقالات', 'M5 3h14v18H5zM8 8h8M8 12h8M8 16h5'], ['cats', 'تصنيفات المقالات', 'M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v6H4zM13 14h7v6h-7z'], ['works', 'الأعمال', 'M3 7h18v13H3zM8 7V4h8v3M3 12h18'], ['edits', 'تعديلات الموقع', 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4'], ['gpt', 'النشر من ChatGPT', 'M4 5h16v11H9l-5 4zM9 9.5h6M9 12.5h4'], '#السيو والإحصائيات', ['seoreport', 'تحليل السيو', 'M11 4a7 7 0 100 14 7 7 0 000-14zM21 21l-5-5M8 12l2-2 2 2 2-3'], ['stats', 'إحصائيات الزيارات', 'M4 20V10M10 20V4M16 20v-7M22 20H2'], '#الإدارة والإعدادات', ['notifs&g=site', 'إشعارات الموقع', 'M6 8a6 6 0 1112 0c0 7 3 8 3 8H3s3-1 3-8M10 20a2 2 0 004 0'], ['members', 'الأعضاء', 'M9 11a4 4 0 100-8 4 4 0 000 8zM2 21c0-4 3-6 7-6s7 2 7 6M17 11a3 3 0 000-6M22 21c0-3-2-5-5-5'], ['settings', 'الإعدادات', 'M12 8a4 4 0 100 8 4 4 0 000-8zM3 12h2M19 12h2M12 3v2M12 19v2']]],
];
$crmBadges = ['tasks' => (int)qval('SELECT COUNT(*) FROM tasks WHERE status != \'done\' AND due <= ? AND (assignee_id = ? OR assignee_id IS NULL)', [date('Y-m-d'), $me['id']]),
    'crm' => (int)qval('SELECT COUNT(*) FROM messages WHERE from_client = 1 AND seen = 0') + (int)qval('SELECT COUNT(*) FROM payments WHERE status = \'pending\'') , 'leads' => $newLeads, 'jobs' => $newJobs, 'partners' => $newPartners];
$crmBadges['tickets'] = (int)qval("SELECT COUNT(*) FROM tickets WHERE status IN ('open','progress') AND (team_seen = 0 OR (first_reply IS NULL AND sla_reply < ?))", [now()]);
$crmBadges['inbox'] = (int)qval('SELECT COUNT(*) FROM inbox WHERE seen = 0 AND direction = \'in\'') + (int)qval('SELECT COUNT(*) FROM messages WHERE from_client = 1 AND seen = 0');
$crmBadges['wa'] = (int)qval("SELECT COUNT(*) FROM inbox WHERE channel = 'whatsapp' AND direction = 'in' AND seen = 0");
$crmBadges['mail'] = (int)qval("SELECT COUNT(*) FROM mail_msgs WHERE folder = 'inbox' AND seen = 0");
$crmBadges['acc'] = $can('acc') ? (int)qval("SELECT COUNT(*) FROM invoices WHERE status IN ('unpaid','partial') AND due < ?", [date('Y-m-d')]) : 0;
$crmBadges['consult'] = (int)qval("SELECT COUNT(*) FROM consult_ses WHERE status = 'scheduled' AND date <= ?", [date('Y-m-d')]);
$crmBadges['board'] = (int)qval("SELECT COUNT(*) FROM tasks WHERE status != 'done' AND assignee_id = ? AND due = ?", [$me['id'], date('Y-m-d')]);
$ADMV = max(@filemtime(__DIR__ . '/admin.css'), @filemtime(__DIR__ . '/admin.js'));
$ngu = notifs_unseen_by_group($me); $crmBadges['notifs&g=crm'] = $ngu['crm']; $crmBadges['notifs&g=site'] = $ngu['site'];
$cur = ['lead' => ['job' => 'jobs', 'partner' => 'partners'][(string)qval('SELECT kind FROM leads WHERE id = ?', [(int)($_GET['id'] ?? 0)])] ?? 'leads', 'post' => 'posts', 'work' => 'works', 'bcat' => 'cats', 'client' => 'clients', 'deal' => 'deals', 'project' => 'projects', 'quote' => 'quotes', 'invoice' => 'invoices', 'dupes' => 'clients', 'crmset' => 'agent', 'task' => 'board', 'ticket' => 'tickets', 'report' => 'reports', 'contract' => 'contracts', 'journey' => 'journey', 'member' => 'members', 'messages' => 'mail', 'mailmsg' => 'mail'][$p] ?? $p;
if ($p === 'notifs' && isset(NOTIF_GROUPS[$_GET['g'] ?? ''])) $cur = 'notifs&g=' . $_GET['g'];
if ($p === 'acc') { $at = (string)($_GET['t'] ?? 'dash'); $at = ['entry' => 'journal', 'new' => 'journal', 'voucher' => 'journal'][$at] ?? (in_array($at, ['ledger', 'tb', 'pl', 'bs', 'cf', 'aging', 'stmt', 'vat', 'rev'], true) ? 'reports' : $at); $tr = (string)($_GET['t'] ?? ''); $cur = in_array($tr, ['tb', 'pl', 'bs', 'aging', 'set'], true) ? 'acc&t=' . $tr : (in_array($at, ['chart', 'journal', 'expense', 'reports'], true) ? 'acc&t=' . $at : 'acc'); }
ob_start();
?><!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>لوحة إدارة آراس ميديا</title><link rel="icon" href="../assets/img/icon.svg"><link rel="stylesheet" href="admin.css?v=<?= $ADMV ?>"><link rel="stylesheet" href="notes.css?v=<?= @filemtime(__DIR__ . '/notes.css') ?>"></head>
<?php
/* apps (Zoho-style launcher): each app has its own sidebar; '#title' starts a collapsible group */
if ($p === 'social') { $st4 = (string)($_GET['t'] ?? 'overview'); $cur = 'social&t=' . ($st4 === 'post' ? 'posts' : $st4); }
$itemOk = function (string $k) use ($PAGE_AREA, $can): bool { $pk = explode('&', $k)[0]; return ($PAGE_AREA[$pk] ?? null) === null || $can($PAGE_AREA[$pk]); };
$appKeys = []; $appVis = [];
foreach ($APPS as $ak => $ap) { foreach ($ap[4] as $n) if (is_array($n)) { $appKeys[$ak][] = $n[0]; if ($itemOk($n[0])) $appVis[$ak] = true; } }
$multi = []; foreach ($appKeys as $ak => $ks) foreach ($ks as $k) $multi[$k] = ($multi[$k] ?? 0) + 1;
$APP = null; $ga = (string)($_GET['app'] ?? '');
if (isset($appKeys[$ga]) && in_array($cur, $appKeys[$ga], true)) $APP = $ga;
if ($APP === null) foreach ($appKeys as $ak => $ks) if (in_array($cur, $ks, true)) { $APP = $ak; break; }
if ($APP === null) $APP = in_array($p, ['acc'], true) ? 'acc' : (in_array($p, ['lead', 'post', 'work', 'bcat', 'member'], true) ? 'site' : 'crm');
if (empty($appVis[$APP])) foreach ($APPS as $ak => $_) if (!empty($appVis[$ak])) { $APP = $ak; break; }
$appBadge = []; foreach ($appKeys as $ak => $ks) { $appBadge[$ak] = 0; foreach (array_unique($ks) as $k) if ($itemOk($k)) $appBadge[$ak] += (int)($crmBadges[$k] ?? 0); }
?><body><aside class="side"><a href="./" class="brand"><img src="../assets/img/logo-white.png" alt="Aras Media"></a>
<button type="button" class="apph" data-apps><span class="api" style="--ac:<?= $APPS[$APP][3] ?>"><svg viewBox="0 0 24 24"><path d="<?= $APPS[$APP][2] ?>"/></svg></span><b><?= h($APPS[$APP][0]) ?></b><i>▾</i></button><nav>
<?php
$navHtml = ''; $grp = null; $gItems = ''; $gOn = false; $gBadge = 0;
$flush = function () use (&$navHtml, &$grp, &$gItems, &$gOn, &$gBadge) {
    if ($gItems !== '') $navHtml .= $grp === null ? $gItems : '<div class="ngrp' . ($gOn ? ' cur' : '') . '" data-g="' . h($grp) . '"><button type="button" class="ngh"><span>' . h($grp) . '</span>' . ($gBadge ? '<b>' . $gBadge . '</b>' : '') . '<i></i></button><div class="ngi">' . $gItems . '</div></div>';
    $gItems = ''; $gOn = false; $gBadge = 0;
};
foreach ($APPS[$APP][4] as $n) {
    if (is_string($n) && $n[0] === '#') { $flush(); $grp = substr($n, 1); continue; }
    [$k, $t, $d] = $n;
    if (!$itemOk($k)) continue;
    if ($cur === $k) $gOn = true; $gBadge += (int)($crmBadges[$k] ?? 0);
    $gItems .= '<a href="?p=' . $k . (($multi[$k] ?? 0) > 1 ? '&app=' . $APP : '') . '" class="' . ($cur === $k ? 'on' : '') . '"><svg viewBox="0 0 24 24"><path d="' . $d . '"/></svg>' . $t . (!empty($crmBadges[$k]) ? '<b>' . $crmBadges[$k] . '</b>' : '') . '</a>';
}
$flush(); echo $navHtml; ?>
</nav><div class="sfoot"><?php if ($can('edit')) { ?><a href="../?edit=1" target="_blank">✎ تعديل الموقع مباشرة</a><?php } ?><a href="../" target="_blank">عرض الموقع ↗</a><a href="?p=logout">تسجيل الخروج</a><small><?= h($me['name'] ?: $me['email']) ?> · <?= h(ROLES[$me['role'] ?? 'admin'] ?? '') ?></small></div></aside>
<main class="main"><div class="topbar"><button type="button" class="mnav" onclick="document.body.classList.toggle('navopen')" aria-label="القائمة">☰</button><span class="tbt"><?= h($APPS[$APP][0]) ?></span><span class="tbsp"></span>
<a class="tbi tb-ai" href="?p=assistant" title="المساعد الذكي" aria-label="المساعد الذكي"><svg viewBox="0 0 24 24"><path d="M12 3l2 5 5 2-5 2-2 5-2-5-5-2 5-2zM19 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/></svg></a>
<button type="button" class="tbi tb-notes" data-npanel aria-label="الملاحظات" title="الملاحظات (Alt+N)"><svg viewBox="0 0 24 24"><path d="M5 3h14v12l-6 6H5zM13 21v-6h6M8 8h8M8 12h5"/></svg></button>
<?php if ($can('mail')) { ?><a class="tbi" href="?p=mail" title="البريد" aria-label="البريد"><svg viewBox="0 0 24 24"><path d="M4 6h16v12H4zM4 7l8 6 8-6"/></svg><?= !empty($crmBadges['mail']) ? '<b>' . min(99, $crmBadges['mail']) . '</b>' : '' ?></a><?php } ?>
<div class="bell" id="bell"><button type="button" id="bellBtn" aria-label="الإشعارات"><svg viewBox="0 0 24 24"><path d="M6 8a6 6 0 1112 0c0 7 3 8 3 8H3s3-1 3-8M10 20a2 2 0 004 0"/></svg><b id="bellN"<?= $unseen ? '' : ' hidden' ?>><?= $unseen > 99 ? '99+' : $unseen ?></b></button><div class="bpanel" id="bpanel" hidden><div class="bph"><b>الإشعارات</b><a href="?p=notifs">عرض الكل</a></div><div class="btabs" id="btabs"><button type="button" data-g="" class="on">الكل</button><button type="button" data-g="crm">CRM <i></i></button><button type="button" data-g="site">الموقع <i></i></button></div><div class="blist" id="blist"><p class="empty">جارٍ التحميل…</p></div><button type="button" class="bdesk" id="bdesk" hidden>🔔 تفعيل تنبيهات المتصفح</button></div></div>
<div class="aplw"><button type="button" class="tbi" id="aplBtn" data-apps aria-label="التطبيقات" title="التطبيقات"><svg viewBox="0 0 24 24" class="dots"><path d="M5 5h.01M12 5h.01M19 5h.01M5 12h.01M12 12h.01M19 12h.01M5 19h.01M12 19h.01M19 19h.01"/></svg></button>
<div class="appl" id="appl" hidden><div class="aplh"><b>تطبيقات آراس</b><small>انتقل بين أقسام اللوحة</small></div><div class="aplg"><?php
$APPHOME = ['social' => 'social&t=overview', 'acc' => 'acc', 'site' => 'home'];
foreach ($APPS as $ak => $ap) { if (empty($appVis[$ak])) continue; $hk = $APPHOME[$ak] ?? null; if ($hk === null || !$itemOk($hk)) foreach ($ap[4] as $n) if (is_array($n) && $itemOk($n[0])) { $hk = $n[0]; break; }
    echo '<a href="?p=' . $hk . '&app=' . $ak . '" class="' . ($ak === $APP ? 'on' : '') . '"><span class="api" style="--ac:' . $ap[3] . '"><svg viewBox="0 0 24 24"><path d="' . $ap[2] . '"/></svg>' . (!empty($appBadge[$ak]) ? '<b>' . min(99, $appBadge[$ak]) . '</b>' : '') . '</span><strong>' . h($ap[0]) . '</strong><small>' . h($ap[1]) . '</small></a>'; } ?></div></div></div></div>
<?php if ($flash) echo '<div class="flash">' . h($flash) . '</div>'; ?>
<?php
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';
$LBL = ['name' => 'الاسم', 'phone' => 'الهاتف', 'email' => 'البريد الإلكتروني', 'services' => 'الخدمات', 'service' => 'الخدمة', 'notes' => 'ملاحظات', 'country' => 'الدولة', 'company' => 'الشركة', 'work' => 'أعمال سابقة', 'type' => 'النوع', 'time' => 'الوقت المناسب', 'study' => 'الدراسة', 'skills' => 'المهارات', 'role' => 'الوظيفة المطلوبة', 'nationality' => 'الجنسية', 'msg' => 'الرسالة', 'links' => 'روابط', 'linkedin' => 'لينكدإن', 'details' => 'التفاصيل', 'date' => 'التاريخ', 'gender' => 'الجنس', 'city' => 'المدينة', 'biz' => 'النشاط التجاري', 'budget' => 'الميزانية'];
$STATUS = ['new' => ['جديد', 'b'], 'progress' => ['قيد المتابعة', 'y'], 'done' => ['مكتمل', 'g'], 'spam' => ['مزعج', 'r']];

if (in_array($p, ['home', 'seoreport', 'members', 'member', 'messages', 'settings'], true)) require __DIR__ . '/site_views.php';
if (in_array($p, ['mail', 'mailmsg', 'social'], true)) require __DIR__ . '/crm4_pages.php';
if ($p === 'wa') require __DIR__ . '/crm5_pages.php';
if ($p === 'calendar') require __DIR__ . '/cal.php';
if ($p === 'notes') require __DIR__ . '/notes.php';
if ($p === 'acc') require __DIR__ . '/acc.php';
if ($p === 'consult') require __DIR__ . '/consult.php';
if ($p === 'gpt') require __DIR__ . '/gpt.php';

if (in_array($p, ['leads', 'jobs', 'partners'], true)) {
    $LK = ['leads' => 'lead', 'jobs' => 'job', 'partners' => 'partner'][$p];
    $TT = ['lead' => ['طلبات الموقع', 'كل طلبات العملاء من نماذج الموقع (عربي، إنجليزي، تركي) مع اسم النموذج والصفحة.'], 'job' => ['طلبات التوظيف', 'كل طلبات «انضم لفريقنا» مع السيرة الذاتية ونماذج الأعمال. الطلبات المؤرشفة تبقى محفوظة في تبويب الأرشيف.'],
           'partner' => ['طلبات الشراكة', 'كل طلبات «كن شريكاً» من الموقع. الطلبات المؤرشفة تبقى محفوظة في تبويب الأرشيف.']][$LK];
    $s = (string)($_GET['s'] ?? ''); $q = trim((string)($_GET['q'] ?? '')); $fm = (string)($_GET['f'] ?? ''); $arch = (int)($_GET['arch'] ?? 0) === 1;
    $w = ["coalesce(kind, 'lead') = ?", 'coalesce(archived, 0) = ' . ($arch ? 1 : 0)]; $args = [$LK];
    if (isset($STATUS[$s])) { $w[] = 'status = ?'; $args[] = $s; }
    if ($fm !== '') { $w[] = 'form = ?'; $args[] = $fm; }
    if ($q !== '') { $w[] = '(name LIKE ? OR phone LIKE ? OR email LIKE ? OR data LIKE ? OR text LIKE ?)'; array_push($args, ...array_fill(0, 5, "%$q%")); }
    $st = $pdo->prepare('SELECT * FROM leads WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT 500'); $st->execute($args); $rows = $st->fetchAll();
    $fs = $pdo->prepare("SELECT form, COUNT(*) n FROM leads WHERE coalesce(kind, 'lead') = ? GROUP BY form ORDER BY n DESC"); $fs->execute([$LK]); $forms = $fs->fetchAll();
    $na = (int)qval("SELECT COUNT(*) FROM leads WHERE coalesce(kind, 'lead') = ? AND coalesce(archived, 0) = 0", [$LK]); $nr = (int)qval("SELECT COUNT(*) FROM leads WHERE coalesce(kind, 'lead') = ? AND archived = 1", [$LK]);
    echo '<div class="ph"><div><h1>' . $TT[0] . '</h1><p class="muted">' . $TT[1] . '</p></div><a class="btn l" href="?p=csv&k=' . $LK . '">تصدير CSV</a></div>';
    echo '<div class="tabs"><a href="?p=' . $p . '"' . (!$arch ? ' class="on"' : '') . '>الحالية <b>' . $na . '</b></a><a href="?p=' . $p . '&arch=1"' . ($arch ? ' class="on"' : '') . '>🗄 الأرشيف <b>' . $nr . '</b></a></div>';
    echo '<form class="filters"><input type="hidden" name="p" value="' . $p . '">' . ($arch ? '<input type="hidden" name="arch" value="1">' : '') . '<input name="q" placeholder="بحث بالاسم أو الهاتف أو المحتوى" value="' . h($q) . '"><select name="s"><option value="">كل الحالات</option>';
    foreach ($STATUS as $k => [$t]) echo '<option value="' . $k . '"' . ($s === $k ? ' selected' : '') . '>' . $t . '</option>';
    echo '</select><select name="f"><option value="">كل النماذج</option>';
    foreach ($forms as $f) echo '<option' . ($fm === $f['form'] ? ' selected' : '') . ' value="' . h($f['form']) . '">' . h($f['form']) . ' (' . $f['n'] . ')</option>';
    $COLS = ['lead' => ['البلد', 'الخدمة المطلوبة', 'الصفحة'], 'job' => ['الوظيفة', 'الجنس', 'البلد', 'الجنسية'], 'partner' => ['نوع الشراكة', 'البلد', 'الصفحة']][$LK];
    $pageCell = function (array $l) { [$pn, $pp] = page_label((string)$l['page']); return '<td class="pgc"><span>' . h(mb_substr($pn, 0, 40)) . '</span>' . ($l['page'] ? ' <a href="' . h(enc_path($pp)) . '" target="_blank" onclick="event.stopPropagation()" title="فتح الصفحة" class="pgo">↗</a>' : '') . ($l['form'] ? '<small>' . h($l['form']) . '</small>' : '') . '</td>'; };
    $ctry = function (array $d, array $l) { [$c, $guess] = lead_country($d, (string)$l['phone']); return '<td>' . ($c === '' ? '<span class="muted">—</span>' : h($c) . ($guess ? ' <small class="muted" title="تقدير من مقدمة رقم الهاتف">(من الرقم)</small>' : '')) . '</td>'; };
    echo '</select><button class="btn">تصفية</button></form><div class="card tbl"><table><thead><tr><th>#</th><th>الاسم</th><th>التواصل</th>' . implode('', array_map(fn($c) => '<th>' . $c . '</th>', $COLS)) . '<th>ملفات</th><th>الحالة</th><th>التاريخ</th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="' . (6 + count($COLS)) . '" class="empty">' . ($arch ? 'الأرشيف فارغ.' : 'لا توجد طلبات مطابقة.') . '</td></tr>';
    foreach ($rows as $l) { $nf = count(json_decode((string)$l['files'], true) ?: []); $d = json_decode((string)$l['data'], true) ?: [];
        $lg = $l['lang'] && $l['lang'] !== 'ar' ? ' <span class="pill b">' . strtoupper((string)$l['lang']) . '</span>' : '';
        if ($LK === 'lead') { $svc = lead_field($d, ['services', 'service', 'الخدمة', 'الخدمات', 'type']); $cells = $ctry($d, $l) . '<td class="svc">' . ($svc !== '' ? h(mb_substr($svc, 0, 90)) : '<span class="muted">' . h($l['form']) . '</span>') . '</td>' . $pageCell($l); }
        elseif ($LK === 'job') { $g = lead_field($d, ['gender', 'sex', 'الجنس', 'Gender']); $cells = '<td>' . h(lead_field($d, ['role', 'job', 'الوظيفة', 'position'])) . '</td><td>' . h(GENDER_AR[$g] ?? $g) . '</td>' . $ctry($d, $l) . '<td>' . h(lead_field($d, ['nationality', 'الجنسية'])) . '</td>'; }
        else $cells = '<td>' . h(lead_field($d, ['type'])) . '</td>' . $ctry($d, $l) . $pageCell($l);
        echo '<tr onclick="location=\'?p=lead&id=' . $l['id'] . '\'"><td>' . $l['id'] . '</td><td><b>' . h($l['name'] ?: '—') . '</b>' . $lg . '</td><td class="ltr">' . h($l['phone']) . '<br><small>' . h($l['email']) . '</small></td>' . $cells . '<td>' . ($nf ? '📎 ' . $nf : '') . '</td><td><span class="pill ' . $STATUS[$l['status']][1] . '">' . $STATUS[$l['status']][0] . '</span></td><td><small>' . h(substr($l['created'], 0, 16)) . '</small></td></tr>'; }
    echo '</tbody></table></div>';
}

if ($p === 'lead') {
    $st = $pdo->prepare('SELECT * FROM leads WHERE id = ?'); $st->execute([(int)($_GET['id'] ?? 0)]); $l = $st->fetch();
    if (!$l) { echo '<p>الطلب غير موجود.</p>'; } else {
        $d = json_decode((string)$l['data'], true) ?: []; $files = json_decode((string)$l['files'], true) ?: [];
        $wa = preg_replace('~\D~', '', (string)$l['phone']);
        $bk = ['lead' => ['leads', 'كل الطلبات'], 'job' => ['jobs', 'طلبات التوظيف'], 'partner' => ['partners', 'طلبات الشراكة']][$l['kind'] ?? 'lead'] ?? ['leads', 'كل الطلبات'];
        echo '<div class="ph"><h1>' . h($l['name'] ?: 'طلب #' . $l['id']) . ((int)$l['archived'] ? ' <span class="pill y">مؤرشف</span>' : '') . '</h1><a class="btn l" href="?p=' . $bk[0] . '">→ ' . $bk[1] . '</a></div><div class="grid2 wide"><section class="card"><div class="ch"><h2>' . h($l['form']) . '</h2><small>' . h($l['created']) . '</small></div><dl class="dl">';
        foreach ($d as $k => $v) echo '<dt>' . h($LBL[$k] ?? $k) . '</dt><dd>' . nl2br(h($k === 'gender' ? (GENDER_AR[$v] ?? $v) : $v)) . '</dd>';
        echo '<dt>الصفحة</dt><dd class="ltr">' . h($l['page']) . '</dd></dl>';
        if ($l['text']) echo '<h3>نص الرسالة</h3><pre class="msg">' . h($l['text']) . '</pre>';
        if ($files) { echo '<h3>الملفات المرفقة</h3><div class="files">'; foreach ($files as $i => $f) echo '<a href="?p=file&id=' . $l['id'] . '&n=' . $i . '">📎 ' . h($f['name']) . ' <small>' . round($f['size'] / 1024) . ' KB</small></a>'; echo '</div>'; }
        $ack = json_decode((string)$l['ack'], true) ?: [];
        $ackLbl = fn($v) => $v === 'sent' ? '<span class="pill g">أُرسلت ✓</span>' : ($v === 'skipped' || $v === null ? '<span class="pill">لم تُرسل</span>' : '<span class="pill r" title="' . h((string)$v) . '">فشل الإرسال</span>');
        $ackTxt = ack_text(in_array($l['kind'], ['job', 'partner'], true) ? $l['kind'] : 'lead', $l['lang'] ?: 'ar');
        echo '<div class="ackbox"><h3>رسالة التأكيد للعميل</h3><p>البريد: ' . ($l['email'] ? $ackLbl($ack['email'] ?? null) : '<span class="pill">لا يوجد بريد</span>') . ' · واتساب: ' . ($l['phone'] ? $ackLbl($ack['wa'] ?? null) : '<span class="pill">لا يوجد رقم</span>') . '</p>'
           . ($wa ? '<a class="btn g sm" target="_blank" href="https://wa.me/' . h(wa_number((string)$l['phone']) ?: $wa) . '?text=' . rawurlencode(($l['name'] ? (($l['lang'] ?? 'ar') === 'ar' ? 'مرحباً ' : 'Hello ') . $l['name'] . "\n" : '') . $ackTxt) . '">إرسال رسالة الشكر عبر واتساب يدوياً</a> ' : '')
           . '<form method="post" style="display:inline">' . $csrf . '<input type="hidden" name="a" value="lead_ack"><input type="hidden" name="id" value="' . $l['id'] . '"><button class="btn l sm">إعادة الإرسال التلقائي</button></form></div>';
        echo '</section><section class="card"><h2>المتابعة</h2>' . ($l['kind'] === 'lead' ? '' : '<!--') . '<form method="post" class="conv">' . $csrf . '<input type="hidden" name="a" value="lead_convert"><input type="hidden" name="id" value="' . $l['id'] . '"><button class="btn big">➜ تحويل إلى عميل وفرصة في CRM</button></form>' . ($l['kind'] === 'lead' ? '' : '-->') . '<div class="acts">' . ($wa ? '<a class="btn" target="_blank" href="https://wa.me/' . h($wa) . '">واتساب</a>' : '') . ($l['phone'] ? '<a class="btn l" href="tel:' . h($l['phone']) . '">اتصال</a>' : '') . ($l['email'] ? '<a class="btn l" href="mailto:' . h($l['email']) . '">بريد</a>' : '') . '</div>
          <form method="post">' . $csrf . '<input type="hidden" name="a" value="lead_save"><input type="hidden" name="id" value="' . $l['id'] . '"><label>الحالة<select name="status">';
        foreach ($STATUS as $k => [$t]) echo '<option value="' . $k . '"' . ($l['status'] === $k ? ' selected' : '') . '>' . $t . '</option>';
        echo '</select></label><label>ملاحظات داخلية<textarea name="note" rows="5">' . h($l['note']) . '</textarea></label><button class="btn">حفظ</button></form>
          <form method="post" class="del">' . $csrf . '<input type="hidden" name="a" value="lead_archive"><input type="hidden" name="id" value="' . $l['id'] . '"><button class="btn l">' . ((int)$l['archived'] ? '↩ استعادة من الأرشيف' : '🗄 نقل إلى الأرشيف') . '</button></form>
          <form method="post" onsubmit="return confirm(\'حذف الطلب وملفاته نهائياً؟\')" class="del">' . $csrf . '<input type="hidden" name="a" value="lead_del"><input type="hidden" name="id" value="' . $l['id'] . '"><button class="btn r">حذف الطلب</button></form></section></div>';
    }
}

if ($p === 'posts') {
    $q = trim((string)($_GET['q'] ?? '')); $cf = (string)($_GET['c'] ?? ''); $sf = (string)($_GET['s'] ?? ''); $pg = max(1, (int)($_GET['pg'] ?? 1)); $per = 20;
    $w = []; $args = [];
    if ($q !== '') { $w[] = '(title LIKE ? OR slug LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
    if (isset(cats()[$cf])) { $w[] = 'cat = ?'; $args[] = $cf; }
    if (in_array($sf, ['published', 'draft', 'hidden'], true)) { $w[] = 'status = ?'; $args[] = $sf; }
    $W = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $total = (int)qval('SELECT COUNT(*) FROM posts' . $W, $args); $pages = max(1, (int)ceil($total / $per)); $pg = min($pg, $pages);
    $rows = qall('SELECT id, slug, title, cat, date, status, mins FROM posts' . $W . ' ORDER BY date DESC, id DESC LIMIT ' . $per . ' OFFSET ' . (($pg - 1) * $per), $args);
    $cnt = []; foreach (qall('SELECT status, COUNT(*) n FROM posts GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
    $qs = fn(array $o) => '?' . http_build_query(array_filter(array_merge(['p' => 'posts', 'q' => $q, 'c' => $cf, 's' => $sf, 'pg' => $pg], $o), fn($v) => $v !== '' && $v !== null && $v !== 1));
    $SL = ['published' => ['منشور', 'g'], 'draft' => ['مسودة', 'y'], 'hidden' => ['مخفي', 'r']];
    echo '<div class="ph"><h1>المقالات</h1><a class="btn" href="?p=post">+ مقال جديد</a></div><div class="tabs"><a href="' . h($qs(['s' => '', 'pg' => 1])) . '"' . ($sf === '' ? ' class="on"' : '') . '>الكل <i>' . array_sum($cnt) . '</i></a>';
    foreach ($SL as $k => [$t]) echo '<a href="' . h($qs(['s' => $k, 'pg' => 1])) . '"' . ($sf === $k ? ' class="on"' : '') . '>' . $t . ' <i>' . ($cnt[$k] ?? 0) . '</i></a>';
    echo '</div><form class="filters"><input type="hidden" name="p" value="posts"><input type="hidden" name="s" value="' . h($sf) . '"><input name="q" placeholder="ابحث في العناوين أو الروابط" value="' . h($q) . '"><select name="c"><option value="">كل التصنيفات</option>';
    foreach (cats() as $k => $c) echo '<option value="' . $k . '"' . ($cf === $k ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select><button class="btn">تصفية</button></form>';
    $catOpts = ''; foreach (cats() as $k => $c) $catOpts .= '<option value="' . $k . '">' . h($c['name']) . '</option>';
    echo '<form method="post" class="bulk" data-bulk>' . $csrf . '<input type="hidden" name="a" value="post_bulk"><input type="hidden" name="back" value="' . h(ltrim($qs([]), '?')) . '"><div class="bulkbar" hidden><b><span data-n>0</span> محدد</b>
      <select name="op" data-op><option value="">اختر إجراءً…</option><option value="published">نشر</option><option value="draft">تحويل إلى مسودة</option><option value="hidden">إخفاء (الرابط يعمل لكنه لا يظهر في المدونة)</option><option value="cat">نقل إلى تصنيف…</option><option value="delete">حذف نهائي</option></select>
      <select name="cat" data-cat hidden>' . $catOpts . '</select><button class="btn sm">تطبيق</button><button type="button" class="btn l sm" data-clear>إلغاء التحديد</button></div>
      <div class="card tbl"><table><thead><tr><th class="ck"><input type="checkbox" data-all aria-label="تحديد الكل"></th><th>العنوان</th><th>التصنيف</th><th>التاريخ</th><th>تقييم السيو</th><th>الحالة</th><th></th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="7" class="empty">لا توجد مقالات مطابقة.</td></tr>';
    foreach ($rows as $r) echo '<tr><td class="ck"><input type="checkbox" name="ids[]" value="' . $r['id'] . '"></td><td><a href="?p=post&id=' . $r['id'] . '"><b>' . h($r['title']) . '</b></a><small class="ltr slug">' . h(rawurldecode(post_path($r))) . '</small></td><td>' . h(cats()[$r['cat']]['name'] ?? $r['cat']) . '</td><td><small>' . h($r['date']) . '</small></td><td>' . ($r['status'] === 'published' ? score_badge('post:' . $r['id']) : '') . '</td><td><span class="pill ' . ($SL[$r['status']][1] ?? 'y') . '">' . ($SL[$r['status']][0] ?? h($r['status'])) . '</span></td><td><a target="_blank" href="' . h(enc_path(post_path($r))) . '">عرض ↗</a></td></tr>';
    echo '</tbody></table></div></form>';
    if ($pages > 1) {
        echo '<nav class="pager"><span>' . $total . ' مقال · صفحة ' . $pg . ' من ' . $pages . '</span>';
        if ($pg > 1) echo '<a href="' . h($qs(['pg' => $pg - 1])) . '">→ السابق</a>';
        $shown = []; foreach ([1, $pg - 2, $pg - 1, $pg, $pg + 1, $pg + 2, $pages] as $x) if ($x >= 1 && $x <= $pages) $shown[$x] = true; ksort($shown); $prev = 0;
        foreach (array_keys($shown) as $x) { if ($x - $prev > 1) echo '<i>…</i>'; echo '<a href="' . h($qs(['pg' => $x])) . '"' . ($x === $pg ? ' class="on"' : '') . '>' . $x . '</a>'; $prev = $x; }
        if ($pg < $pages) echo '<a href="' . h($qs(['pg' => $pg + 1])) . '">التالي ←</a>';
        echo '</nav>';
    }
}

if ($p === 'post') {
    $id = (int)($_GET['id'] ?? 0); $r = ['id' => 0, 'title' => '', 'slug' => '', 'cat' => array_key_first(cats()), 'date' => date('Y-m-d'), 'excerpt' => '', 'content' => '<h2>عنوان فرعي</h2><p>اكتب المقال هنا…</p>', 'cover' => '', 'status' => 'draft', 'seo_title' => '', 'seo_desc' => '', 'keywords' => '', 'tags' => ''];
    if ($id) { $st = $pdo->prepare('SELECT * FROM posts WHERE id = ?'); $st->execute([$id]); $r = $st->fetch() ?: $r; }
    $content = str_replace(['src="../', "src='../"], ['src="/', "src='/"], (string)$r['content']);
    echo '<div class="ph"><h1>' . ($id ? 'تعديل مقال' : 'مقال جديد') . '</h1><div>' . ($id ? '<a class="btn l" target="_blank" href="' . h(enc_path(post_path($r))) . '">معاينة ↗</a> ' : '') . '<a class="btn l" href="?p=posts">→ المقالات</a></div></div>
      <form method="post" class="post-form" id="pf">' . $csrf . '<input type="hidden" name="a" value="post_save"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><div class="grid2 wide"><section class="card">
      <label>العنوان<input name="title" id="ptitle" required value="' . h($r['title']) . '"></label>
      <div class="slugbar"><span class="ltr">' . h(parse_url(site_url(), PHP_URL_HOST)) . '/</span><input name="slug" id="pslug" value="' . h(rawurldecode((string)$r['slug'])) . '" placeholder="يُنشأ تلقائياً من العنوان" aria-label="رابط المقال"><span>/</span>' . ($id ? '<a class="btn sm l" target="_blank" href="' . h(enc_path(post_path($r))) . '">فتح ↗</a>' : '') . '</div>
      <p class="muted sm slugnote">' . ($id ? 'رابط المقال قابل للتعديل. عند تغييره يتحوّل الرابط القديم تلقائياً (301) إلى الجديد حتى لا تضيع زيارات جوجل والروابط المنشورة.' : 'اتركه فارغاً ليُنشأ من العنوان، أو اكتب رابطاً مختصراً بالكلمة المفتاحية.') . '</p>
      <div class="ed" id="ed"><div class="tb wptb" id="tb">
        <div class="tbr"><select data-x="block" title="نوع الفقرة"><option value="p">فقرة</option><option value="h2">عنوان 2</option><option value="h3">عنوان 3</option><option value="h4">عنوان 4</option><option value="blockquote">اقتباس</option><option value="pre">كود</option></select>
        <span class="sep"></span><button type="button" data-c="bold" title="عريض (Ctrl+B)"><b>B</b></button><button type="button" data-c="italic" title="مائل (Ctrl+I)"><i>I</i></button><button type="button" data-x="underline" title="تسطير (Ctrl+U)"><u>U</u></button><button type="button" data-x="strikeThrough" title="يتوسطه خط"><s>S</s></button>
        <span class="sep"></span><button type="button" data-c="insertUnorderedList" title="قائمة نقطية"><svg viewBox="0 0 24 24"><path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/></svg></button><button type="button" data-c="insertOrderedList" title="قائمة مرقمة"><svg viewBox="0 0 24 24"><path d="M10 6h10M10 12h10M10 18h10M4 5h1v4M4 9h2M4 14.5a1.2 1.2 0 012 .8L4 18h2.2"/></svg></button><button type="button" data-x="outdent" title="إنقاص المسافة"><svg viewBox="0 0 24 24"><path d="M20 6H4M20 18H4M20 12h-9M7 9l-3 3 3 3"/></svg></button><button type="button" data-x="indent" title="زيادة المسافة"><svg viewBox="0 0 24 24"><path d="M20 6H4M20 18H4M20 12h-9M4 9l3 3-3 3"/></svg></button>
        <span class="sep"></span><button type="button" data-x="justifyRight" title="محاذاة لليمين"><svg viewBox="0 0 24 24"><path d="M20 6H4M20 12H9M20 18H6"/></svg></button><button type="button" data-x="justifyCenter" title="توسيط"><svg viewBox="0 0 24 24"><path d="M20 6H4M17 12H7M19 18H5"/></svg></button><button type="button" data-x="justifyLeft" title="محاذاة لليسار"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h11M4 18h14"/></svg></button><button type="button" data-x="justifyFull" title="ضبط"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg></button>
        <span class="sep"></span><button type="button" data-c="link" title="إدراج رابط (Ctrl+K)"><svg viewBox="0 0 24 24"><path d="M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1 1M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1-1"/></svg></button><button type="button" data-x="unlink" title="إزالة الرابط"><svg viewBox="0 0 24 24"><path d="M10 14a4 4 0 005.7 0l1-1M14 10a4 4 0 00-5.7 0l-1 1M4 4l16 16"/></svg></button><button type="button" data-c="image" title="إدراج صورة"><svg viewBox="0 0 24 24"><path d="M4 5h16v14H4zM4 15l4-4 4 4 3-3 5 5M15 9h.01"/></svg></button><button type="button" data-x="table" title="إدراج جدول"><svg viewBox="0 0 24 24"><path d="M4 5h16v14H4zM4 10h16M4 15h16M10 5v14"/></svg></button><button type="button" data-x="hr" title="خط فاصل"><svg viewBox="0 0 24 24"><path d="M4 12h16"/></svg></button>
        <button type="button" data-x="more" class="end" title="شريط الأدوات الكامل"><svg viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button></div>
        <div class="tbr tb2"><select data-x="font" title="نوع الخط"><option value="">الخط الافتراضي</option><option value="Tajawal">Tajawal</option><option value="Cairo">Cairo</option><option value="Almarai">Almarai</option><option value="Arial">Arial</option><option value="Tahoma">Tahoma</option><option value="Times New Roman">Times New Roman</option><option value="Courier New">Courier New</option></select>
        <select data-x="size" title="حجم الخط"><option value="">الحجم</option><option>12</option><option>14</option><option>16</option><option>18</option><option>20</option><option>24</option><option>28</option><option>32</option><option>40</option></select>
        <label class="clr" title="لون النص"><span style="border-color:#E5484D">A</span><input type="color" data-x="foreColor" value="#e5484d"></label><label class="clr hl" title="لون التظليل"><span>ab</span><input type="color" data-x="hiliteColor" value="#fff3a3"></label>
        <span class="sep"></span><button type="button" data-x="superscript" title="مرتفع">x²</button><button type="button" data-x="subscript" title="منخفض">x₂</button><button type="button" data-x="cta" title="زر دعوة لاتخاذ إجراء">زر</button><button type="button" data-x="box" title="صندوق ملاحظة">ملاحظة</button>
        <span class="sep"></span><button type="button" data-x="undo" title="تراجع (Ctrl+Z)"><svg viewBox="0 0 24 24"><path d="M9 14L4 9l5-5M4 9h11a5 5 0 010 10h-3"/></svg></button><button type="button" data-x="redo" title="إعادة (Ctrl+Y)"><svg viewBox="0 0 24 24"><path d="M15 14l5-5-5-5M20 9H9a5 5 0 000 10h3"/></svg></button><button type="button" data-c="removeFormat" title="مسح التنسيق"><svg viewBox="0 0 24 24"><path d="M6 5h12M12 5l-4 14M4 20l16-16"/></svg></button>
        <button type="button" data-x="full" title="ملء الشاشة"><svg viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button><button type="button" data-c="html" class="end">HTML</button></div></div>
        <div class="area actn" id="area" contenteditable="true">' . $content . '</div><textarea id="src" class="src" hidden></textarea><input type="hidden" name="content" id="content"><div class="edst"><span id="wc">0 كلمة</span><span id="asv" class="muted"></span></div></div>
      </section><section class="card side-f">
      <div class="lseo" id="lseo"><div class="lsr"><svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="15.9" class="bg"/><circle cx="18" cy="18" r="15.9" class="fg" id="lsfg" stroke-dasharray="0 100"/></svg><b id="lsn">…</b></div><div class="lsb"><b>تقييم السيو والجيو</b><div id="lssub"><small class="muted">يُحسب أثناء الكتابة</small></div><a href="#lsd">عرض التفاصيل والأخطاء ↓</a></div></div>
      <label>الحالة<select name="status"><option value="published"' . ($r['status'] === 'published' ? ' selected' : '') . '>منشور</option><option value="draft"' . ($r['status'] === 'draft' ? ' selected' : '') . '>مسودة</option><option value="hidden"' . ($r['status'] === 'hidden' ? ' selected' : '') . '>مخفي</option></select><small class="muted">مخفي: لا يظهر في المدونة ولا في محركات البحث، لكن رابطه يعمل لمن يملكه. مسودة: غير متاح للزوار.</small></label>
      <label>التصنيف<select name="cat">';
    foreach (cats() as $k => $c) echo '<option value="' . $k . '"' . ($r['cat'] === $k ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select></label><label>تاريخ النشر<input type="date" name="date" value="' . h(substr((string)$r['date'], 0, 10)) . '"></label>
      <label>صورة الغلاف (اختياري)<div class="row"><input name="cover" id="cover" value="' . h($r['cover']) . '" placeholder="بدونها يظهر غلاف آراس التلقائي"><button type="button" class="btn l" id="coverup">رفع</button></div></label>
      <label>النص البديل لصورة الغلاف (Alt)<input name="cover_alt" value="' . h((string)($r['cover_alt'] ?? '')) . '" placeholder="وصف قصير للصورة يتضمن الكلمة الرئيسية"></label>
      <label>المقتطف<textarea name="excerpt" rows="3" placeholder="يُؤخذ من أول المقال تلقائياً">' . h($r['excerpt']) . '</textarea></label>
      <label>الوسوم (تظهر أسفل المقال) <small class="muted">افصل بينها بفاصلة</small><input name="tags" class="chips" value="' . h((string)($r['tags'] ?? '')) . '" placeholder="تسويق رقمي، إنستغرام، إعلانات ممولة"></label>
      <h3>السيو</h3><label>عنوان السيو <small class="cnt" data-for="seo_title" data-max="60"></small><input name="seo_title" id="seo_title" value="' . h($r['seo_title']) . '" placeholder="' . h($r['title']) . ' | مدونة آراس ميديا"></label>
      <label>وصف السيو <small class="cnt" data-for="seo_desc" data-max="160"></small><textarea name="seo_desc" id="seo_desc" rows="3">' . h($r['seo_desc']) . '</textarea></label>
      <label>الكلمات المفتاحية <small class="muted">الكلمة الرئيسية أولاً، ثم الكلمات الداعمة، وافصل بينها بفاصلة</small><input name="keywords" id="kw" class="chips" value="' . h((string)($r['keywords'] ?? '')) . '" placeholder="شركة تسويق في إسطنبول، إدارة حسابات التواصل"></label>
      <div class="kwcheck" id="kwcheck"></div>
      <details class="seoadv"' . (($r['canonical'] ?? '') . ($r['robots'] ?? '') . ($r['faq'] ?? '') !== '' ? ' open' : '') . '><summary>سيو متقدم: Canonical وRobots والأسئلة الشائعة (Schema)</summary>
      <label>الرابط الأساسي Canonical <small class="muted">اتركه فارغاً ليكون رابط المقال نفسه</small><input name="canonical" class="ltr" value="' . h((string)($r['canonical'] ?? '')) . '" placeholder="https://…"></label>
      <label>الفهرسة Robots<select name="robots">' . implode('', array_map(fn($o) => '<option value="' . ($o === 'index,follow' ? '' : $o) . '"' . (((string)($r['robots'] ?? '') ?: 'index,follow') === $o ? ' selected' : '') . '>' . $o . '</option>', ['index,follow', 'noindex,follow', 'index,nofollow', 'noindex,nofollow'])) . '</select></label>
      <label>نوع الـ Schema<select name="schema_type">' . implode('', array_map(fn($o) => '<option' . (((string)($r['schema_type'] ?? '') ?: 'BlogPosting') === $o ? ' selected' : '') . '>' . $o . '</option>', ['BlogPosting', 'Article', 'NewsArticle'])) . '</select></label>
      <label>الأسئلة الشائعة (تظهر أسفل المقال وتُضاف كـ FAQPage Schema) <small class="muted">السطر الأول السؤال، وما بعده الجواب، واترك سطراً فارغاً بين كل سؤال والتالي</small><textarea name="faq_text" rows="6">' . h(post_faq_text((string)($r['faq'] ?? ''))) . '</textarea></label></details>
      <div class="serp"><span class="u">' . h(parse_url(site_url(), PHP_URL_HOST) . ' › blog') . '</span><b id="serp_t"></b><p id="serp_d"></p></div>
      <button class="btn big">حفظ المقال</button><p class="muted sm" id="asv2">الحفظ التلقائي يعمل كل 20 ثانية أثناء الكتابة.</p></section></div></form>';
    $pa = $id ? audit_run('post:' . $id) : null;
    echo '<section class="card" id="lsd"><div class="ch"><h2>تحليل السيو والظهور في الذكاء الاصطناعي (مباشر)</h2><small class="muted">يتحدث تلقائياً أثناء الكتابة · الكلمة الرئيسية = أول كلمة في حقل الكلمات المفتاحية</small></div><div id="lsdb">' . ($pa ? audit_panel($pa) : '<p class="muted">ابدأ الكتابة ليظهر التحليل.</p>') . '</div></section>';
    $pdo->exec('CREATE TABLE IF NOT EXISTS post_autosaves(post_id INTEGER PRIMARY KEY, user_id INTEGER, data TEXT, saved TEXT)');
    $asv = $id ? q1('SELECT data, saved FROM post_autosaves WHERE post_id = ? AND saved >= ?', [$id, (string)($r['updated'] ?? '')]) : null;
    echo '<script>window.ED={id:' . (int)$id . ',status:' . json_encode((string)$r['status']) . ',auto:' . ($asv ? json_encode(['saved' => $asv['saved'], 'data' => json_decode((string)$asv['data'], true)], JSON_UNESCAPED_UNICODE) : 'null') . '}</script><script src="editor.js?v=' . @filemtime(__DIR__ . '/editor.js') . '"></script>';
    if ($id) echo '<form method="post" onsubmit="return confirm(\'حذف المقال نهائياً؟\')" class="del">' . $csrf . '<input type="hidden" name="a" value="post_del"><input type="hidden" name="id" value="' . $id . '"><button class="btn r">حذف المقال</button></form>';
}

if (in_array($p, ['pages', 'works', 'work', 'cats', 'bcat'], true)) require __DIR__ . '/cms_views.php';

if ($p === 'edits') {
    $rows = $pdo->query('SELECT * FROM edits ORDER BY updated DESC')->fetchAll();
    echo '<div class="ph"><h1>تعديلات الموقع المباشرة</h1><a class="btn" href="../?edit=1" target="_blank">✎ افتح الموقع بوضع التعديل</a></div><p class="muted">افتح أي صفحة وأنت مسجّل الدخول، اضغط "تعديل الصفحة" في الشريط السفلي، ثم اضغط على أي نص لتعديله أو على صورة لتبديلها. التعديل يُنشر فوراً.</p><div class="card tbl"><table><thead><tr><th>الصفحة</th><th>المحتوى الجديد</th><th>آخر تحديث</th><th></th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="4" class="empty">لا توجد تعديلات بعد.</td></tr>';
    foreach ($rows as $e) echo '<tr><td class="ltr"><a target="_blank" href="../' . h($e['path']) . '">' . h($e['path']) . '</a></td><td>' . ($e['img'] ? '<img class="thumb" src="' . h($e['img']) . '" alt=""> ' : '') . h(mb_substr(strip_tags((string)$e['html']), 0, 120)) . '</td><td><small>' . h($e['updated']) . '</small></td><td><form method="post" onsubmit="return confirm(\'إرجاع النص الأصلي؟\')">' . $csrf . '<input type="hidden" name="a" value="edit_del"><input type="hidden" name="id" value="' . $e['id'] . '"><button class="btn sm l">إرجاع الأصل</button></form></td></tr>';
    echo '</tbody></table></div>';
}

if (in_array($p, ['crm', 'clients', 'client', 'deals', 'deal', 'projects', 'project', 'tasks', 'quotes', 'quote', 'invoices', 'invoice', 'catalog', 'agent', 'dupes', 'crmset',
    'board', 'task', 'tickets', 'ticket', 'inbox', 'retainers', 'reports', 'report', 'time', 'contracts', 'contract', 'kpis', 'journey'], true)) require __DIR__ . '/crm_pages.php';
if (in_array($p, ['notifs', 'stats', 'assistant'], true)) require __DIR__ . '/extra_views.php';
if ($p === 'settings') {
    $v = fn($k, $d = '') => h(setting($k, $d));
    $pwcard = '<form method="post" class="card">' . $csrf . '<input type="hidden" name="a" value="password"><h2>تغيير كلمة المرور</h2><label>الحالية<input type="password" name="old" required></label><label>الجديدة (10 أحرف على الأقل)<input type="password" name="new" minlength="10" required></label><button class="btn">تغيير</button></form>';
    if (!$can('settings')) { echo '<h1>حسابي</h1><div class="grid2 wide"><section class="card"><h2>' . h($me['name'] ?: $me['email']) . '</h2><p class="muted" dir="ltr">' . h($me['email']) . '</p><p>الدور: <b>' . h(ROLES[$me['role'] ?? 'team'] ?? '') . '</b></p><p class="muted">صلاحياتك: ' . h(implode('، ', array_map(fn($a) => AREAS[$a], $my))) . '</p></section>' . $pwcard . '</div>'; }
    else {
    echo '<h1>الإعدادات</h1><div class="grid2 wide"><form method="post" class="card">' . $csrf . '<input type="hidden" name="a" value="settings"><h2>عام</h2>
      <label>رابط الموقع<input name="site_url" value="' . $v('site_url') . '" placeholder="' . h(site_url()) . '"></label>
      <label>بريد استقبال الطلبات<input name="notify_email" type="email" value="' . $v('notify_email') . '"></label>
      <label>رقم واتساب (بالصيغة الدولية)<input name="whatsapp" value="' . $v('whatsapp', '905523334849') . '"></label>
      <h2>التتبع ومحركات البحث</h2>
      <div class="idxopt" id="idx"><b>أرشفة الموقع في محركات البحث</b>
        <label class="ro"><input type="radio" name="block_search" value="0"' . (search_blocked() ? '' : ' checked') . '> <span><b>السماح بالأرشفة</b> (موصى به) يظهر الموقع في Google وBing ومحركات الذكاء الاصطناعي.</span></label>
        <label class="ro"><input type="radio" name="block_search" value="1"' . (search_blocked() ? ' checked' : '') . '> <span><b>منع الأرشفة</b> يُضاف noindex لكل الصفحات ويمنع ملف robots.txt الزواحف. مناسب أثناء التطوير فقط.</span></label>
        ' . (search_blocked() ? '<p class="warnl">⚠️ الموقع الآن محجوب عن محركات البحث.</p>' : '') . '</div>
      <label>Google Analytics 4 (Measurement ID)<input name="ga_id" class="ltr" value="' . $v('ga_id') . '" placeholder="G-XXXXXXXXXX"></label>
      <label>Google Search Console (رمز التحقق)<input name="gsc_code" class="ltr" value="' . $v('gsc_code') . '" placeholder="content من وسم google-site-verification"></label>
      <label>Bing Webmaster (رمز التحقق)<input name="bing_code" class="ltr" value="' . $v('bing_code') . '"></label>
      <label>أكواد إضافية داخل &lt;head&gt; (مثل Meta Pixel)<textarea name="head_code" class="ltr" rows="4">' . $v('head_code') . '</textarea></label>
      <button class="btn big">حفظ الإعدادات</button></form><div>' . $pwcard . '
      <section class="card"><h2>الأعضاء والرسائل</h2><p class="muted">إدارة فريق آراس ميديا وصلاحياتهم انتقلت إلى قسم «الأعضاء»، ورسائل الشكر التلقائية (البريد وواتساب) إلى قسم «الرسائل» في القائمة الجانبية.</p><a class="btn l" href="?p=members">الأعضاء ←</a> <a class="btn l" href="?p=messages">الرسائل ←</a></section>
      <section class="card"><h2>نسخة احتياطية</h2><p class="muted">تنزيل قاعدة البيانات كاملة (الطلبات، المقالات، السيو، التعديلات).</p><a class="btn l" href="?p=backup">تنزيل النسخة الاحتياطية</a></section></div></div>';
    }
}
if ($p === 'settings') { echo '<section class="card" id="devices"><h2>💻 الأجهزة</h2><p class="muted">الأجهزة المسجّلة الدخول إلى اللوحة الآن: عنوان IP واسم الجهاز والمتصفح والدولة. إن رأيت جهازاً لا تعرفه سجّل خروجه فوراً ثم غيّر كلمة المرور.</p>' . $devices_card((int)$me['id'], $can('settings')) . '</section>'; require __DIR__ . '/tfa_view.php'; }
?>
</main><button type="button" class="ntab" data-npanel title="الملاحظات (Alt+N)"><svg viewBox="0 0 24 24"><path d="M5 3h14v12l-6 6H5zM13 21v-6h6M8 8h8"/></svg><span>ملاحظات</span></button><script>window.ADM={csrf:<?= json_encode(csrf()) ?>,uid:<?= (int)$me['id'] ?>,notesPage:<?= $p === 'notes' ? 'true' : 'false' ?>};</script><script src="admin.js?v=<?= $ADMV ?>"></script><script src="notes.js?v=<?= @filemtime(__DIR__ . '/notes.js') ?>"></script></body></html>
<?php echo ob_get_clean();
