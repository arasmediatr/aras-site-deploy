<?php
/* «النشر من ChatGPT»: key management + setup guide for the publishing API (api/posts.php). Included by admin/index.php. */
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with((string)($a ?? ''), 'gpt_')) {
    if ($a === 'gpt_key') {
        $key = 'aras_' . bin2hex(random_bytes(24));
        set_setting('gpt_api_hash', hash('sha256', $key)); set_setting('gpt_api_hint', substr($key, -4)); set_setting('gpt_api_made', now()); set_setting('gpt_api_used', '');
        $_SESSION['gpt_new_key'] = $key;
        notify('security', 'تم إنشاء مفتاح جديد للنشر من ChatGPT', 'أي مفتاح سابق توقف عن العمل.', '?p=gpt', (string)($me['name'] ?: $me['email']));
        go('p=gpt', 'تم إنشاء المفتاح. انسخه الآن، فلن يظهر مرة أخرى');
    }
    if ($a === 'gpt_revoke') { set_setting('gpt_api_hash', ''); set_setting('gpt_api_hint', ''); notify('security', 'تم إيقاف مفتاح النشر من ChatGPT', '', '?p=gpt', (string)($me['name'] ?: $me['email'])); go('p=gpt', 'تم إيقاف المفتاح، ولن يقبل الموقع أي نشر من ChatGPT'); }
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
