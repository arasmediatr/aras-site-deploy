<?php
/* «النشر من ChatGPT»: key management + setup guide for the publishing API (api/posts.php). Included by admin/index.php. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/mcp.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (str_starts_with((string)($a ?? ''), 'gpt_') || str_starts_with((string)($a ?? ''), 'mcp_'))) {
    if ($a === 'gpt_key') {
        $key = 'aras_' . bin2hex(random_bytes(24));
        set_setting('gpt_api_hash', hash('sha256', $key)); set_setting('gpt_api_hint', substr($key, -4)); set_setting('gpt_api_made', now()); set_setting('gpt_api_used', '');
        $_SESSION['gpt_new_key'] = $key;
        notify('security', 'تم إنشاء مفتاح جديد للنشر من ChatGPT', 'أي مفتاح سابق توقف عن العمل.', '?p=gpt', (string)($me['name'] ?: $me['email']));
        go('p=gpt', 'تم إنشاء المفتاح. انسخه الآن، فلن يظهر مرة أخرى');
    }
    if ($a === 'gpt_revoke') { set_setting('gpt_api_hash', ''); set_setting('gpt_api_hint', ''); notify('security', 'تم إيقاف مفتاح النشر من ChatGPT', '', '?p=gpt', (string)($me['name'] ?: $me['email'])); go('p=gpt', 'تم إيقاف المفتاح، ولن يقبل الموقع أي نشر من ChatGPT'); }
    if ($a === 'mcp_set') {
        set_setting('mcp_enabled', field('on') === '1' ? '1' : '0');
        $hosts = implode(', ', array_slice(array_filter(array_map(fn($x) => strtolower(trim($x)), preg_split('~[,\s]+~', field('hosts')) ?: []), fn($x) => (bool)preg_match('~^[a-z0-9.-]+\.[a-z]{2,}$|^localhost$~', $x)), 0, 20));
        set_setting('mcp_hosts', $hosts ?: 'chatgpt.com, openai.com');
        go('p=gpt', 'تم حفظ إعدادات الاتصال');
    }
    if ($a === 'mcp_revoke' || $a === 'mcp_revoke_all') {
        mcp_schema();
        if ($a === 'mcp_revoke') qexec('UPDATE oauth_tokens SET revoked = 1 WHERE family = ?', [field('f')]); else qexec('UPDATE oauth_tokens SET revoked = 1');
        notify('security', $a === 'mcp_revoke' ? 'تم إلغاء اتصال Aras Media Manager' : 'تم إلغاء كل اتصالات Aras Media Manager', 'التطبيق يحتاج إلى ربط جديد وموافقة من اللوحة.', '?p=gpt', (string)($me['name'] ?: $me['email']));
        go('p=gpt', 'تم إلغاء الاتصال. لن يقبل الموقع رموزه بعد الآن');
    }
    if ($a === 'gpt_set') { set_setting('gpt_api_publish', field('publish') === '1' ? '1' : '0'); set_setting('gpt_api_cat', array_key_exists(field('cat'), cats()) ? field('cat') : ''); go('p=gpt', 'تم حفظ الإعدادات'); }
}

if ($p === 'gpt') {
    $base = site_url() ?: 'https://aras-tr.com';
    $on = setting('gpt_api_hash') !== ''; $newKey = (string)($_SESSION['gpt_new_key'] ?? ''); unset($_SESSION['gpt_new_key']);
    $n = (int)qval("SELECT COUNT(*) FROM notifs WHERE kind = 'post' AND actor = 'ChatGPT'");
    $instr = "أنت كاتب محتوى تسويقي لشركة آراس ميديا (Aras Media) للتسويق الرقمي والذكاء الاصطناعي، ومرجعك في معلومات الشركة وخدماتها هو موقع aras-tr.com.\n"
        . "- اكتب المقالات بالعربية الفصحى السهلة، بطول 900 إلى 1500 كلمة، بعناوين فرعية H2 وH3، وفقرات قصيرة وقوائم.\n"
        . "- قبل الكتابة استدعِ getBlogInfo لمعرفة التصنيفات وتجنّب تكرار عنوان موجود.\n"
        . "- عند الطلب أرسل المقال عبر createArticle بصيغة HTML مع: عنوان، ملخص قصير، التصنيف المناسب، 3-8 وسوم، كلمات مفتاحية (الأولى هي الكلمة الرئيسية)، عنوان سيو حتى 60 حرفاً، ووصف سيو بين 120 و160 حرفاً.\n"
        . "- لا تكرر العنوان كـ H1 داخل المحتوى، واختم بفقرة دعوة للتواصل مع آراس ميديا.\n"
        . "- اعرض المقال على المستخدم وانتظر موافقته قبل الإرسال، ثم أعطه رابط المقال ورابط المراجعة في اللوحة من الرد.\n"
        . "- الحالة الافتراضية draft. لا ترسل published إلا إذا طلب المستخدم النشر المباشر صراحة.";
    echo '<div class="ph"><div><h1>النشر من ChatGPT</h1><p class="muted">اربط GPT مخصصاً في ChatGPT بالموقع ليكتب المقالات ويرسلها إلى المدونة مباشرة.</p></div></div>';
    mcp_schema(); $mcpOn = mcp_on();
    $conns = qall("SELECT t.family, MAX(t.scope) scope, MIN(t.created) since, MAX(t.last_used) used, c.name cname, u.name uname, u.email uemail FROM oauth_tokens t LEFT JOIN oauth_clients c ON c.client_id = t.client_id LEFT JOIN users u ON u.id = t.user_id
        WHERE t.revoked = 0 AND t.exp > ? GROUP BY t.family HAVING SUM(t.kind = 'refresh') > 0 ORDER BY since DESC", [time()]);
    $logs = qall('SELECT * FROM mcp_log ORDER BY id DESC LIMIT 60');
    echo '<section class="card mcpc"><div class="ch"><h2>Aras Media Manager · موصل ChatGPT (MCP) <span class="pill ' . ($mcpOn ? 'g' : '') . '">' . ($mcpOn ? 'مفعّل' : 'متوقف') . '</span></h2><small class="muted">الطريقة الموصى بها: ChatGPT يقرأ المقالات وينشئ ويعدّل المسودات ويرفع الصور، والنشر بموافقتك فقط</small></div>
      <div class="grid2 wide"><div><p>عنوان الخادم (MCP Server URL):</p><div class="gptcopy"><code class="ltr" id="mu">' . h(mcp_resource()) . '</code><button type="button" class="btn sm" data-copy="mu">نسخ</button></div>
      <ol class="gptsteps"><li>في ChatGPT: <b>Settings</b> ← <b>Apps &amp; Connectors</b> ← <b>Advanced settings</b> وفعّل <b>Developer mode</b>.</li>
      <li>ثم <b>Create</b> (إنشاء موصل): الاسم <b>Aras Media Manager</b>، والصق العنوان أعلاه في <b>MCP Server URL</b>، واختر المصادقة <b>OAuth</b>، ثم <b>Create</b>.</li>
      <li>يفتح ChatGPT صفحة تسجيل الدخول للوحة آراس، ثم صفحة الموافقة: اختر الصلاحيات (القراءة والكتابة، و«النشر» إن أردت) واضغط «السماح بالاتصال».</li>
      <li>في المحادثة: اضغط <b>+</b> ← <b>Developer mode</b> وفعّل Aras Media Manager، واطلب مثلاً: «اكتب مقالاً عن إعلانات جوجل للعيادات واحفظه مسودة».</li></ol>
      <p class="muted">التوثيق الكامل وقائمة الأدوات: <a class="ltr" href="' . h(mcp_resource()) . '?docs=1" target="_blank">docs</a> · <a class="ltr" href="' . h(mcp_resource()) . '?openapi=1" target="_blank">OpenAPI</a></p></div>
      <div><form method="post">' . $csrf . '<input type="hidden" name="a" value="mcp_set"><label class="ro"><input type="checkbox" name="on" value="1"' . ($mcpOn ? ' checked' : '') . '> <span><b>السماح بالاتصال</b>: عند الإيقاف يرفض الموقع كل الطلبات فوراً.</span></label>
      <label>المواقع المسموح لها بالربط (عناوين العودة) <small class="muted">افصل بينها بفاصلة</small><input name="hosts" class="ltr" value="' . h(implode(', ', mcp_hosts())) . '"></label><button class="btn">حفظ</button></form>
      <h3 style="margin-top:18px">الاتصالات الحالية</h3>';
    if (!$conns) echo '<p class="muted">لا يوجد تطبيق متصل.</p>';
    foreach ($conns as $c) echo '<div class="mcpconn"><div><b>' . h($c['cname'] ?: 'تطبيق') . '</b> <small class="muted">باسم ' . h($c['uname'] ?: $c['uemail']) . ' · منذ ' . h(substr((string)$c['since'], 0, 16)) . ($c['used'] ? ' · آخر استخدام ' . h(substr((string)$c['used'], 0, 16)) : '') . '</small><br>'
        . implode(' ', array_map(fn($s) => '<span class="pill' . ($s === 'articles:publish' ? ' y' : '') . '">' . h(MCP_SCOPES[$s] ?? $s) . '</span>', mcp_scope_list((string)$c['scope']))) . '</div>'
        . '<form method="post" onsubmit="return confirm(\'إلغاء هذا الاتصال؟\')">' . $csrf . '<input type="hidden" name="a" value="mcp_revoke"><input type="hidden" name="f" value="' . h($c['family']) . '"><button class="btn sm r">إلغاء</button></form></div>';
    if (count($conns) > 1) echo '<form method="post" onsubmit="return confirm(\'إلغاء كل الاتصالات؟\')">' . $csrf . '<input type="hidden" name="a" value="mcp_revoke_all"><button class="btn sm r">إلغاء كل الاتصالات</button></form>';
    echo '</div></div><details class="mcplog"><summary>سجل العمليات (آخر ' . count($logs) . ')</summary><div class="tbl"><table><thead><tr><th>الوقت</th><th>التطبيق</th><th>العملية</th><th>النتيجة</th><th>التفاصيل</th></tr></thead><tbody>';
    if (!$logs) echo '<tr><td colspan="5" class="empty">لا توجد عمليات بعد.</td></tr>';
    foreach ($logs as $l) echo '<tr><td><small>' . h(substr((string)$l['at'], 5, 11)) . '</small></td><td>' . h((string)$l['client']) . '</td><td class="ltr">' . h((string)$l['tool']) . '</td><td>' . ($l['ok'] ? '<span class="pill g">تم</span>' : '<span class="pill r">مرفوض</span>') . '</td><td><small>' . h((string)$l['detail']) . '</small></td></tr>';
    echo '</tbody></table></div></details></section>';
    echo '<h2 style="margin:22px 0 10px">طريقة بديلة: GPT مخصص بمفتاح (إنشاء مسودات فقط)</h2>';
    echo '<div class="grid2 wide"><section class="card"><h2>1. مفتاح الربط</h2>';
    if ($newKey !== '') echo '<div class="gptkey"><p><b>المفتاح الجديد (انسخه الآن، لن يظهر مرة أخرى):</b></p><div class="gptcopy"><code class="ltr" id="gk">' . h($newKey) . '</code><button type="button" class="btn sm" data-copy="gk">نسخ</button></div></div>';
    echo '<p>الحالة: ' . ($on ? '<span class="pill g">مفعّل</span> ينتهي بـ <code class="ltr">…' . h(setting('gpt_api_hint')) . '</code> · أُنشئ ' . h(substr(setting('gpt_api_made'), 0, 16)) . (setting('gpt_api_used') ? ' · آخر استخدام ' . h(substr(setting('gpt_api_used'), 0, 16)) : ' · لم يُستخدم بعد') : '<span class="pill">متوقف</span> أنشئ مفتاحاً لتفعيل الربط.') . '</p>';
    echo '<div class="acts"><form method="post" onsubmit="return ' . ($on ? 'confirm(\'إنشاء مفتاح جديد يوقف المفتاح الحالي. متابعة؟\')' : 'true') . '">' . $csrf . '<input type="hidden" name="a" value="gpt_key"><button class="btn">' . ($on ? '↻ إنشاء مفتاح جديد' : '+ إنشاء مفتاح') . '</button></form>'
        . ($on ? '<form method="post" onsubmit="return confirm(\'إيقاف الربط؟ لن يقبل الموقع أي مقال من ChatGPT.\')">' . $csrf . '<input type="hidden" name="a" value="gpt_revoke"><button class="btn r">إيقاف المفتاح</button></form>' : '') . '</div>';
    $copts = '<option value="">التصنيف الأول</option>'; foreach (cats() as $k => $c) $copts .= '<option value="' . h($k) . '"' . (setting('gpt_api_cat') === $k ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '<h2 style="margin-top:22px">2. طريقة النشر</h2><form method="post">' . $csrf . '<input type="hidden" name="a" value="gpt_set">
      <label class="ro"><input type="radio" name="publish" value="0"' . (setting('gpt_api_publish') === '1' ? '' : ' checked') . '> <span><b>مسودة للمراجعة</b> (موصى به): يصل المقال إلى «المقالات» كمسودة مع إشعار، وتنشره أنت بعد المراجعة.</span></label>
      <label class="ro"><input type="radio" name="publish" value="1"' . (setting('gpt_api_publish') === '1' ? ' checked' : '') . '> <span><b>السماح بالنشر المباشر</b>: إذا طلبت من ChatGPT النشر يُنشر المقال فوراً على الموقع.</span></label>
      <label>التصنيف عند عدم تحديده<select name="cat">' . $copts . '</select></label><button class="btn">حفظ</button></form>';
    echo '<p class="muted" style="margin-top:14px">المقالات الواردة من ChatGPT حتى الآن: <b>' . $n . '</b> · <a href="?p=posts">عرض المقالات</a></p></section>';
    echo '<section class="card gptsteps"><h2>3. إنشاء GPT في ChatGPT</h2><ol>
      <li>افتح <b>chatgpt.com</b> ← <b>GPTs</b> ← <b>إنشاء</b> (Create)، ثم تبويب <b>Configure</b>. (يتطلب اشتراك Plus أو Team أو أعلى)</li>
      <li>الاسم: <b>كاتب مقالات آراس ميديا</b>، والصق في <b>Instructions</b> النص التالي:<div class="gptcopy blk"><pre id="gi">' . h($instr) . '</pre><button type="button" class="btn sm" data-copy="gi">نسخ التعليمات</button></div></li>
      <li>في أسفل الصفحة: <b>Create new action</b> ← <b>Import from URL</b> والصق:<div class="gptcopy"><code class="ltr" id="gu">' . h($base) . '/api/posts.php?openapi=1</code><button type="button" class="btn sm" data-copy="gu">نسخ</button></div></li>
      <li><b>Authentication</b> ← <b>API Key</b> ← Auth Type: <b>Custom</b>، Custom Header Name: <code class="ltr">X-Api-Key</code>، والصق المفتاح من الخطوة 1.</li>
      <li><b>Privacy policy</b>: <code class="ltr">' . h($base) . '/api/posts.php?privacy=1</code></li>
      <li>اضغط <b>Create</b> واختر «Only me» حتى لا يستخدمه غيرك. ثم جرّب: «اكتب مقالاً عن إعلانات جوجل للعيادات وأرسله مسودة».</li></ol>
      <p class="muted">المفتاح يعطي صلاحية إضافة مقالات فقط، ولا يستطيع حذف أو تعديل أي شيء آخر. إذا شككت في تسرّبه أنشئ مفتاحاً جديداً.</p></section></div>';
    echo '<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.addEventListener("click",function(){var t=document.getElementById(b.dataset.copy).textContent;navigator.clipboard.writeText(t).then(function(){var o=b.textContent;b.textContent="✓ تم النسخ";setTimeout(function(){b.textContent=o},1500)})})})</script>';
}
