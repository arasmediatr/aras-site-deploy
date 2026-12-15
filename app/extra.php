<?php
/* Notifications, branded email (SMTP or mail()), WhatsApp Cloud API auto-replies, visit analytics. */
declare(strict_types=1);

function extra_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifs(id INTEGER PRIMARY KEY, kind TEXT, title TEXT, body TEXT, link TEXT, area TEXT, actor TEXT, created TEXT);
      CREATE TABLE IF NOT EXISTS visits(id INTEGER PRIMARY KEY, ts TEXT, day TEXT, path TEXT, lang TEXT, src TEXT, ref TEXT, utm TEXT, country TEXT, device TEXT, vid TEXT, entry INTEGER DEFAULT 0);
      CREATE TABLE IF NOT EXISTS page_titles(path TEXT PRIMARY KEY, title TEXT);
      CREATE INDEX IF NOT EXISTS visits_day ON visits(day);
      CREATE INDEX IF NOT EXISTS visits_path ON visits(path, day);
      CREATE INDEX IF NOT EXISTS visits_vid ON visits(vid, ts);");
    $cols = array_column($pdo->query('PRAGMA table_info(leads)')->fetchAll(), 'name');
    $fresh = !in_array('kind', $cols, true);
    foreach (['kind' => "TEXT DEFAULT 'lead'", 'archived' => 'INTEGER DEFAULT 0', 'lang' => 'TEXT', 'fid' => 'TEXT', 'ack' => 'TEXT'] as $c => $t)
        if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE leads ADD COLUMN $c $t");
    if ($fresh) {
        $pdo->exec("UPDATE leads SET kind = 'job' WHERE form LIKE '%توظيف%'");
        $pdo->exec("UPDATE leads SET kind = 'partner' WHERE form LIKE '%شراكة%'");
    }
    $uc = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if ($uc && !in_array('notif_seen', $uc, true)) $pdo->exec('ALTER TABLE users ADD COLUMN notif_seen INTEGER DEFAULT 0');
    $pc = array_column($pdo->query('PRAGMA table_info(posts)')->fetchAll(), 'name');
    foreach (['keywords' => 'TEXT', 'tags' => 'TEXT', 'canonical' => 'TEXT', 'robots' => 'TEXT', 'faq' => 'TEXT', 'cover_alt' => 'TEXT', 'schema_type' => 'TEXT'] as $c => $t) if ($pc && !in_array($c, $pc, true)) $pdo->exec("ALTER TABLE posts ADD COLUMN $c $t");
}
/* "a, b،c" -> ['a','b','c'] (unique, trimmed) */
function split_list(?string $s, int $max = 20): array {
    $out = [];
    foreach (preg_split('~[,،;\n]+~u', (string)$s) ?: [] as $x) { $x = trim(preg_replace('~\s+~u', ' ', $x) ?? ''); if ($x !== '' && !in_array(mb_strtolower($x), array_map('mb_strtolower', $out), true)) $out[] = mb_substr($x, 0, 60); }
    return array_slice($out, 0, $max);
}
/* search engines: the admin can block indexing of the whole site from Settings */
function search_blocked(): bool { return setting('block_search', '0') === '1'; }

/* ---------- notifications ---------- */
const NOTIF_KINDS = ['lead' => ['طلب جديد', '📥'], 'job' => ['طلب توظيف', '🧑‍💼'], 'partner' => ['طلب شراكة', '🤝'], 'client' => ['العملاء', '👤'],
    'message' => ['رسالة عميل', '💬'], 'payment' => ['دفعات', '💳'], 'quote' => ['عروض الأسعار', '📄'], 'approval' => ['اعتمادات', '✅'], 'file' => ['ملفات', '📎'],
    'task' => ['مهام', '🗂'], 'ticket' => ['تذاكر الدعم', '🎫'], 'post' => ['المقالات', '📝'], 'seo' => ['السيو', '🔎'], 'edit' => ['تعديل الموقع', '✎'], 'user' => ['الفريق', '👥'], 'system' => ['النظام', '⚙️'], 'social' => ['السوشيال ميديا', '📣'], 'mail' => ['البريد', '✉️'], 'whatsapp' => ['واتساب', '🟢'], 'acc' => ['المحاسبة', '📒']];
const NOTIF_AREA = ['security' => 'settings', 'lead' => 'leads', 'job' => 'hr', 'partner' => 'hr', 'client' => 'crm', 'message' => 'crm', 'payment' => 'finance', 'quote' => 'finance',
    'approval' => 'crm', 'file' => 'crm', 'task' => 'crm', 'ticket' => 'crm', 'post' => 'posts', 'seo' => 'seo', 'edit' => 'edit', 'user' => 'settings', 'system' => 'settings', 'social' => 'social', 'mail' => 'mail', 'whatsapp' => 'whatsapp', 'acc' => 'acc'];

const NOTIF_GROUPS = ['crm' => ['إشعارات CRM', ['client', 'message', 'payment', 'quote', 'approval', 'file', 'task', 'ticket', 'social', 'mail', 'whatsapp', 'acc']],
    'site' => ['إشعارات الموقع', ['lead', 'job', 'partner', 'post', 'seo', 'edit', 'user', 'system']]];
function notif_group(string $kind): string { return in_array($kind, NOTIF_GROUPS['crm'][1], true) ? 'crm' : 'site'; }
function notifs_unseen_by_group(array $u): array {
    $areas = user_perms($u);
    $in = implode(',', array_map(fn($a) => db()->quote($a), $areas ?: ['-']));
    $out = ['crm' => 0, 'site' => 0];
    foreach (db()->query("SELECT kind, COUNT(*) n FROM notifs WHERE (area IS NULL OR area IN ($in)) AND id > " . (int)($u['notif_seen'] ?? 0) . ' GROUP BY kind') as $r) $out[notif_group((string)$r['kind'])] += (int)$r['n'];
    return $out;
}
function notify(string $kind, string $title, string $body = '', string $link = '', string $actor = ''): void {
    try {
        db()->prepare('INSERT INTO notifs(kind, title, body, link, area, actor, created) VALUES(?,?,?,?,?,?,?)')
            ->execute([$kind, mb_substr($title, 0, 200), mb_substr($body, 0, 600), $link, NOTIF_AREA[$kind] ?? null, mb_substr($actor, 0, 80), now()]);
        if (mt_rand(1, 200) === 1) db()->exec("DELETE FROM notifs WHERE created < datetime('now', '-180 days')");
    } catch (Throwable $e) { /* never break the main action */ }
}
/* notifications a staff member may see (by permissions) */
function notifs_for(array $u, int $limit = 30, int $before = 0): array {
    $areas = user_perms($u);
    $in = implode(',', array_map(fn($a) => db()->quote($a), $areas ?: ['-']));
    $st = db()->prepare("SELECT * FROM notifs WHERE (area IS NULL OR area IN ($in))" . ($before ? ' AND id < ' . $before : '') . ' ORDER BY id DESC LIMIT ' . $limit);
    $st->execute(); return $st->fetchAll();
}
function notifs_unseen(array $u): int {
    $areas = user_perms($u);
    $in = implode(',', array_map(fn($a) => db()->quote($a), $areas ?: ['-']));
    $st = db()->prepare("SELECT COUNT(*) FROM notifs WHERE (area IS NULL OR area IN ($in)) AND id > ?"); $st->execute([(int)($u['notif_seen'] ?? 0)]);
    return (int)$st->fetchColumn();
}

/* ---------- email ---------- */
function mail_host(): string { return preg_replace('~^www\.~', '', (string)(parse_url(site_url(), PHP_URL_HOST) ?: 'localhost')) ?? 'localhost'; }
function mail_from(): array {
    $addr = setting('smtp_from') ?: (filter_var(setting('smtp_user'), FILTER_VALIDATE_EMAIL) ? setting('smtp_user') : 'no-reply@' . mail_host());
    return [$addr, setting('mail_from_name', 'Aras Media | آراس ميديا')];
}
function mime_hdr(string $s): string { return preg_match('~[^\x20-\x7E]~', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }

/* Branded HTML email. $paras: list of paragraphs (plain text); $cta: [label, url] */
function mail_layout(string $title, array $paras, array $cta = [], string $lang = 'ar'): string {
    $rtl = $lang === 'ar'; $dir = $rtl ? 'rtl' : 'ltr'; $al = $rtl ? 'right' : 'left';
    $logo = site_url() . '/assets/img/logo-white.png';
    $body = '';
    foreach ($paras as $p) $body .= '<p style="margin:0 0 14px;font-size:15px;line-height:1.85;color:#2b2f55">' . nl2br(h($p)) . '</p>';
    if ($cta) $body .= '<p style="margin:22px 0 6px"><a href="' . h($cta[1]) . '" style="display:inline-block;background:#3D8FE9;color:#fff;text-decoration:none;padding:12px 26px;border-radius:999px;font-weight:700;font-size:15px">' . h($cta[0]) . '</a></p>';
    $foot = ['ar' => 'آراس ميديا · إسطنبول، تركيا', 'en' => 'Aras Media · Istanbul, Türkiye', 'tr' => 'Aras Media · İstanbul, Türkiye'][$lang] ?? 'Aras Media';
    return '<!doctype html><html lang="' . $lang . '" dir="' . $dir . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . h($title) . '</title></head>'
        . '<body style="margin:0;background:#eef2fb;font-family:Tahoma,Arial,sans-serif"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef2fb;padding:28px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 8px 30px rgba(5,7,66,.08)">'
        . '<tr><td style="background:#050742;background:linear-gradient(135deg,#050742,#191B78);padding:26px 30px;text-align:' . $al . '"><img src="' . h($logo) . '" alt="Aras Media" height="38" style="height:38px;border:0"></td></tr>'
        . '<tr><td dir="' . $dir . '" style="padding:30px;text-align:' . $al . '"><h1 style="margin:0 0 16px;font-size:21px;color:#050742">' . h($title) . '</h1>' . $body . '</td></tr>'
        . '<tr><td dir="' . $dir . '" style="padding:18px 30px;background:#f6f8fe;color:#6b7095;font-size:13px;line-height:1.8;text-align:' . $al . '">' . $foot . '<br>'
        . '<a href="https://wa.me/905523334849" style="color:#3D8FE9;text-decoration:none">WhatsApp +90 552 333 48 49</a> · <a href="mailto:info@aras-tr.com" style="color:#3D8FE9;text-decoration:none">info@aras-tr.com</a></td></tr>'
        . '</table></td></tr></table></body></html>';
}

/* send through SMTP when configured (Hostinger mailbox: smtp.hostinger.com:465), else PHP mail() */
function mail_send(string $to, string $subject, string $html, string $text = '', string $replyTo = '', array $attach = []): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    [$from, $fromName] = mail_from();
    if ($text === '') $text = trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', "\n", $html) ?? ''), ENT_QUOTES, 'UTF-8'));
    $b = 'b' . bin2hex(random_bytes(8)); $a = 'a' . bin2hex(random_bytes(8));
    $alt = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
         . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
    if ($attach) {
        $ctype = "multipart/mixed; boundary=\"$a\"";
        $body = "--$a\r\nContent-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n" . $alt;
        foreach ($attach as [$name, $data, $mime]) $body .= "--$a\r\nContent-Type: $mime; name=\"" . mime_hdr($name) . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . mime_hdr($name) . "\"\r\n\r\n" . chunk_split(base64_encode($data));
        $body .= "--$a--\r\n";
    } else { $ctype = "multipart/alternative; boundary=\"$b\""; $body = $alt; }
    $hdr = ['MIME-Version: 1.0', "Content-Type: $ctype", 'From: ' . mime_hdr($fromName) . " <$from>", 'Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . mail_host() . '>'];
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $hdr[] = "Reply-To: $replyTo";
    if (setting('smtp_host') !== '' && setting('smtp_user') !== '') {
        $err = smtp_deliver($from, $to, array_merge($hdr, ["To: <$to>", 'Subject: ' . mime_hdr($subject)]), $body);
        if ($err === '') return true;
        set_setting('smtp_last_error', date('Y-m-d H:i') . ' ' . $err);
        return false;
    }
    return @mail($to, mime_hdr($subject), $body, implode("\r\n", $hdr), '-f' . $from);
}

function smtp_deliver(string $from, string|array $to, array $headers, string $body, array $cfg = []): string {
    $host = $cfg['host'] ?? setting('smtp_host'); $port = (int)($cfg['port'] ?? setting('smtp_port', '465'));
    $ssl = !in_array($port, [25, 587, 2525], true); // 465 = implicit TLS; 587/25 use STARTTLS
    $tv = getenv('ARAS_TEST_TLS_INSECURE') !== '1'; // local test servers only (env var, never a setting)
    $ctx = stream_context_create(['ssl' => ['verify_peer' => $tv, 'verify_peer_name' => $tv, 'allow_self_signed' => !$tv]]);
    $s = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) return "connect: $es";
    stream_set_timeout($s, 25);
    $read = function () use ($s): string { $r = ''; while (($l = fgets($s, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, array $ok) use ($s, $read): string { if ($c !== '') fwrite($s, $c . "\r\n"); $r = $read(); return in_array((int)substr($r, 0, 3), $ok, true) ? '' : (trim($r) ?: 'no reply'); };
    $ehlo = 'EHLO ' . mail_host();
    if ($e = $cmd('', [220])) return "greet: $e";
    if ($e = $cmd($ehlo, [250])) return "ehlo: $e";
    if (!$ssl) {
        if ($e = $cmd('STARTTLS', [220])) return "starttls: $e";
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'tls failed';
        if ($e = $cmd($ehlo, [250])) return "ehlo2: $e";
    }
    if ($e = $cmd('AUTH LOGIN', [334])) return "auth: $e";
    if ($e = $cmd(base64_encode($cfg['user'] ?? setting('smtp_user')), [334])) return "user: $e";
    if ($e = $cmd(base64_encode($cfg['pass'] ?? setting('smtp_pass')), [235])) return 'login rejected (check mailbox password)';
    if ($e = $cmd("MAIL FROM:<$from>", [250])) return "from: $e";
    foreach ((array)$to as $rc) if ($e = $cmd("RCPT TO:<$rc>", [250, 251])) return "rcpt: $e";
    if ($e = $cmd('DATA', [354])) return "data: $e";
    $msg = implode("\r\n", $headers) . "\r\n\r\n" . preg_replace('~^\.~m', '..', $body);
    if ($e = $cmd($msg . "\r\n.", [250])) return "send: $e";
    fwrite($s, "QUIT\r\n"); fclose($s);
    return '';
}

/* ---------- WhatsApp Cloud API (Meta) ---------- */
function wa_ready(): bool { return setting('wa_token') !== '' && setting('wa_phone_id') !== ''; }
function wa_number(string $p): string {
    $d = preg_replace('~\D~', '', strtr($p, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'])) ?? '';
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (strlen($d) === 11 && str_starts_with($d, '05')) $d = '90' . substr($d, 1); // Turkish mobile written locally
    if (strlen($d) === 10 && str_starts_with($d, '5')) $d = '90' . $d;
    return strlen($d) >= 10 ? $d : '';
}
/* template messages are required for the first message to a customer (Meta rule) */
function wa_send_template(string $phone, string $template, string $lang, array $params = []): string {
    $to = wa_number($phone); if ($to === '') return 'invalid number';
    if (!function_exists('curl_init')) return 'curl missing';
    $tpl = ['name' => $template, 'language' => ['code' => $lang]];
    if ($params) $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => mb_substr((string)$p, 0, 60)], $params)]];
    $ch = curl_init('https://graph.facebook.com/' . setting('wa_api_version', 'v23.0') . '/' . rawurlencode(setting('wa_phone_id')) . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . setting('wa_token'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $tpl], JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $ce = curl_error($ch); curl_close($ch);
    if ($r === false) return 'network: ' . $ce;
    if ($code >= 200 && $code < 300) return '';
    $j = json_decode((string)$r, true);
    return mb_substr((string)($j['error']['message'] ?? "HTTP $code"), 0, 200);
}

/* free-text reply; Meta accepts it only within 24 hours of the customer's last message */
function wa_send_text(string $phone, string $text): bool {
    $to = wa_number($phone); if ($to === '' || !function_exists('curl_init') || setting('wa_phone_id') === '') return false;
    $ch = curl_init('https://graph.facebook.com/' . setting('wa_api_version', 'v23.0') . '/' . rawurlencode(setting('wa_phone_id')) . '/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . setting('wa_token'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4000)]], JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $r !== false && $code >= 200 && $code < 300;
}

/* ---------- confirmation sent to the person who filled a form ---------- */
const ACK_TEXT = [
    'lead' => ['ar' => 'شكراً لاختيارك آراس ميديا. تم استلام طلبك بنجاح، وسيتابعه الفريق المختص ويتواصل معك قريباً لتنسيق الخطوات التالية.',
               'en' => 'Thank you for choosing Aras Media. We have received your request, and our specialist team will follow it up and contact you shortly to arrange the next steps.',
               'tr' => 'Aras Media\'yı tercih ettiğiniz için teşekkür ederiz. Talebiniz başarıyla alındı; uzman ekibimiz talebinizi takip edecek ve sonraki adımları planlamak için kısa süre içinde sizinle iletişime geçecek.'],
    'job' => ['ar' => 'شكراً لاهتمامك بالانضمام إلى فريق آراس ميديا. تم استلام طلب التوظيف بنجاح، وسيراجعه الفريق المختص ويتواصل معك في حال توافق ملفك مع الوظيفة.',
              'en' => 'Thank you for your interest in joining the Aras Media team. Your application has been received, and our team will review it and contact you if your profile matches the role.',
              'tr' => 'Aras Media ekibine katılmaya gösterdiğiniz ilgi için teşekkür ederiz. Başvurunuz alındı; ekibimiz inceleyecek ve profiliniz pozisyona uygunsa sizinle iletişime geçecek.'],
    'partner' => ['ar' => 'شكراً لاهتمامك بالشراكة مع آراس ميديا. تم استلام طلبك بنجاح، وسيتابعه الفريق المختص ويتواصل معك قريباً للتنسيق.',
                  'en' => 'Thank you for your interest in partnering with Aras Media. We have received your request, and our team will contact you shortly to coordinate.',
                  'tr' => 'Aras Media ile iş ortaklığına gösterdiğiniz ilgi için teşekkür ederiz. Talebiniz alındı; ekibimiz koordinasyon için kısa süre içinde sizinle iletişime geçecek.'],
];
const ACK_TITLE = ['ar' => 'تم استلام طلبك بنجاح', 'en' => 'We received your request', 'tr' => 'Talebiniz alındı'];

function ack_text(string $kind, string $lang): string {
    $lang = in_array($lang, ['ar', 'en', 'tr'], true) ? $lang : 'ar';
    $custom = setting('ack_' . $kind . '_' . $lang);
    return $custom !== '' ? $custom : (ACK_TEXT[$kind][$lang] ?? ACK_TEXT['lead'][$lang]);
}
function lead_ack(int $id): array {
    $l = db()->query('SELECT * FROM leads WHERE id = ' . $id)->fetch(); if (!$l) return [];
    $lang = in_array($l['lang'] ?? '', ['ar', 'en', 'tr'], true) ? $l['lang'] : 'ar';
    $kind = in_array($l['kind'] ?? '', ['job', 'partner'], true) ? $l['kind'] : 'lead';
    $name = trim((string)$l['name']);
    $hello = ['ar' => 'مرحباً ' . ($name ?: 'بك') . '،', 'en' => 'Hello' . ($name ? ' ' . $name : '') . ',', 'tr' => 'Merhaba' . ($name ? ' ' . $name : '') . ','][$lang];
    $ref = ['ar' => 'رقم الطلب: #', 'en' => 'Request number: #', 'tr' => 'Talep numarası: #'][$lang] . $id;
    $out = ['email' => 'skipped', 'wa' => 'skipped'];
    if ($l['email'] && setting('ack_email', '1') === '1') {
        $html = mail_layout(ACK_TITLE[$lang], [$hello, ack_text($kind, $lang), $ref], [['ar' => 'تواصل معنا عبر واتساب', 'en' => 'Chat with us on WhatsApp', 'tr' => 'WhatsApp\'tan yazın'][$lang], 'https://wa.me/905523334849'], $lang);
        $out['email'] = mail_send((string)$l['email'], ACK_TITLE[$lang] . ' | Aras Media', $html, '', setting('notify_email')) ? 'sent' : 'failed';
    }
    if ($l['phone'] && setting('ack_wa', '0') === '1' && wa_ready()) {
        $tpl = setting('wa_tpl_' . $lang) ?: setting('wa_tpl_ar');
        $err = $tpl === '' ? 'no template' : wa_send_template((string)$l['phone'], $tpl, ['ar' => 'ar', 'en' => 'en', 'tr' => 'tr'][$lang], setting('wa_tpl_param', '1') === '1' ? [$name ?: '-'] : []);
        $out['wa'] = $err === '' ? 'sent' : 'failed: ' . $err;
    }
    db()->prepare('UPDATE leads SET ack = ? WHERE id = ?')->execute([json_encode($out + ['at' => now()], JSON_UNESCAPED_UNICODE), $id]);
    return $out;
}

/* ---------- visit analytics (first-party, no cookies) ---------- */
const TZ_COUNTRY = ['Europe/Istanbul' => 'تركيا', 'Asia/Istanbul' => 'تركيا', 'Asia/Riyadh' => 'السعودية', 'Asia/Dubai' => 'الإمارات', 'Asia/Baghdad' => 'العراق', 'Asia/Damascus' => 'سوريا',
    'Asia/Amman' => 'الأردن', 'Asia/Beirut' => 'لبنان', 'Africa/Cairo' => 'مصر', 'Asia/Kuwait' => 'الكويت', 'Asia/Qatar' => 'قطر', 'Asia/Bahrain' => 'البحرين', 'Asia/Muscat' => 'عُمان',
    'Africa/Casablanca' => 'المغرب', 'Africa/Algiers' => 'الجزائر', 'Africa/Tunis' => 'تونس', 'Africa/Tripoli' => 'ليبيا', 'Asia/Aden' => 'اليمن', 'Africa/Khartoum' => 'السودان',
    'Asia/Gaza' => 'فلسطين', 'Asia/Hebron' => 'فلسطين', 'Africa/Nouakchott' => 'موريتانيا', 'Africa/Mogadishu' => 'الصومال', 'Asia/Tehran' => 'إيران', 'Asia/Baku' => 'أذربيجان',
    'Europe/Berlin' => 'ألمانيا', 'Europe/London' => 'بريطانيا', 'Europe/Paris' => 'فرنسا', 'Europe/Amsterdam' => 'هولندا', 'Europe/Brussels' => 'بلجيكا', 'Europe/Stockholm' => 'السويد',
    'Europe/Vienna' => 'النمسا', 'Europe/Rome' => 'إيطاليا', 'Europe/Madrid' => 'إسبانيا', 'Europe/Athens' => 'اليونان', 'Europe/Moscow' => 'روسيا', 'Europe/Kiev' => 'أوكرانيا', 'Europe/Kyiv' => 'أوكرانيا',
    'Europe/Zurich' => 'سويسرا', 'Europe/Copenhagen' => 'الدنمارك', 'Europe/Oslo' => 'النرويج', 'Europe/Nicosia' => 'قبرص', 'Asia/Famagusta' => 'قبرص',
    'America/New_York' => 'الولايات المتحدة', 'America/Chicago' => 'الولايات المتحدة', 'America/Denver' => 'الولايات المتحدة', 'America/Los_Angeles' => 'الولايات المتحدة', 'America/Toronto' => 'كندا',
    'Asia/Karachi' => 'باكستان', 'Asia/Kolkata' => 'الهند', 'Asia/Calcutta' => 'الهند', 'Australia/Sydney' => 'أستراليا', 'Asia/Shanghai' => 'الصين', 'Asia/Tokyo' => 'اليابان'];
const SOURCES_V = ['direct' => 'مباشر (كتابة الرابط/المفضلة)', 'google' => 'بحث Google', 'search' => 'محركات بحث أخرى', 'ai' => 'محركات الذكاء الاصطناعي (ChatGPT وغيره)',
    'instagram' => 'Instagram', 'facebook' => 'Facebook', 'whatsapp' => 'WhatsApp', 'tiktok' => 'TikTok', 'x' => 'X / Twitter', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube',
    'snapchat' => 'Snapchat', 'telegram' => 'Telegram', 'ads' => 'إعلانات ممولة', 'email' => 'البريد الإلكتروني', 'old' => 'الموقع القديم aras-tr.com', 'other' => 'مواقع أخرى'];

function visit_source(string $refHost, array $utm): string {
    $us = strtolower($utm['source'] ?? ''); $um = strtolower($utm['medium'] ?? '');
    if (in_array($um, ['cpc', 'ppc', 'paid', 'paidsocial', 'paid_social', 'ads', 'ad'], true) || isset($utm['gclid']) || isset($utm['fbclid_paid'])) return 'ads';
    $h = strtolower($refHost);
    $test = $us !== '' ? $us : $h;
    $map = ['ai' => '~chatgpt|openai|perplexity|gemini\.google|bard\.google|claude\.ai|copilot\.microsoft|bing\.com/chat|you\.com|deepseek|grok|meta\.ai|poe\.com~',
        'google' => '~(^|\.)google\.|^google$~', 'search' => '~bing\.|yandex\.|duckduckgo|yahoo\.|ecosia|baidu|naver|^bing$|^yandex$~',
        'instagram' => '~instagram|^ig$~', 'facebook' => '~facebook|fb\.|^fb$|^m\.facebook~', 'whatsapp' => '~whatsapp|wa\.me~', 'tiktok' => '~tiktok~',
        'x' => '~(^|\.)t\.co$|twitter|(^|\.)x\.com$|^x$~', 'linkedin' => '~linkedin|lnkd\.in~', 'youtube' => '~youtube|youtu\.be~', 'snapchat' => '~snapchat~',
        'telegram' => '~telegram|t\.me~', 'email' => '~mail\.|outlook|^email$|^newsletter$~', 'old' => '~aras-tr\.com~'];
    foreach ($map as $k => $re) if (preg_match($re, $test)) return $k;
    if ($test === '') return 'direct';
    return 'other';
}
function visit_device(string $ua): string {
    if (preg_match('~iPad|Tablet|Nexus 7|Nexus 10|SM-T|Kindle|Silk~i', $ua)) return 'tablet';
    if (preg_match('~Mobile|Android|iPhone|iPod|Opera Mini|IEMobile~i', $ua)) return 'mobile';
    return 'desktop';
}
function is_bot(string $ua): bool {
    return $ua === '' || (bool)preg_match('~bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|httpclient|java/|go-http|scrapy|semrush|ahrefs|mj12|dotbot|petal|bytespider|gptbot|claudebot|perplexitybot|ccbot~i', $ua);
}
function track_visit(array $in): void {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (is_bot($ua)) return;
    $path = (string)($in['p'] ?? '/');
    $path = '/' . ltrim(mb_substr(rawurldecode((string)(parse_url($path, PHP_URL_PATH) ?: '/')), 0, 200), '/');
    if (preg_match('~^/(admin|api|app|portal)/~', $path)) return;
    $path = preg_replace('~/index\.html$~', '/', $path) ?? $path;
    $ref = (string)($in['r'] ?? ''); $refHost = strtolower((string)(parse_url($ref, PHP_URL_HOST) ?: ''));
    $self = mail_host();
    if ($refHost !== '' && (preg_replace('~^www\.~', '', $refHost) === $self)) $refHost = '#self';
    parse_str((string)($in['q'] ?? ''), $qs);
    $utm = [];
    foreach (['utm_source' => 'source', 'utm_medium' => 'medium', 'utm_campaign' => 'campaign'] as $k => $n) if (!empty($qs[$k]) && is_string($qs[$k])) $utm[$n] = mb_substr($qs[$k], 0, 60);
    if (!empty($qs['gclid'])) $utm['gclid'] = 1;
    $lang = preg_match('~^/(en|tr)(/|$)~', $path, $m) ? $m[1] : 'ar';
    $tz = (string)($in['tz'] ?? '');
    $cc = strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? ''));
    $country = TZ_COUNTRY[$tz] ?? ($cc !== '' && $cc !== 'XX' ? $cc : ($tz !== '' ? $tz : 'غير معروف'));
    $day = date('Y-m-d');
    if (setting('visit_salt') === '') set_setting('visit_salt', bin2hex(random_bytes(16)));
    $vid = substr(hash('sha256', setting('visit_salt', 'aras') . '|' . client_ip() . '|' . $ua . '|' . $day), 0, 16);
    $pdo = db();
    $last = $pdo->prepare('SELECT ts FROM visits WHERE vid = ? ORDER BY id DESC LIMIT 1'); $last->execute([$vid]); $lt = $last->fetchColumn();
    $entry = (!$lt || strtotime((string)$lt) < time() - 1800 || ($refHost !== '' && $refHost !== '#self')) ? 1 : 0;
    $src = $refHost === '#self' ? 'internal' : visit_source($refHost, $utm);
    if ($src === 'internal' && $entry) $src = 'direct';
    $pdo->prepare('INSERT INTO visits(ts, day, path, lang, src, ref, utm, country, device, vid, entry) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([now(), $day, $path, $lang, $src, $refHost === '#self' ? '' : mb_substr($refHost, 0, 120), $utm ? json_encode($utm, JSON_UNESCAPED_UNICODE) : null, $country, visit_device($ua), $vid, $entry]);
    $t = trim(mb_substr((string)($in['t'] ?? ''), 0, 160));
    if ($t !== '') $pdo->prepare('INSERT INTO page_titles(path, title) VALUES(?, ?) ON CONFLICT(path) DO UPDATE SET title = excluded.title')->execute([$path, $t]);
    if (mt_rand(1, 500) === 1) $pdo->exec("DELETE FROM visits WHERE day < date('now', '-400 days')");
}

/* every successful change in the admin panel becomes a notification for the rest of the team */
const AUDIT = ['post_save' => ['post', 'حفظ مقال', 'title'], 'post_del' => ['post', 'حذف مقال', ''], 'seo_save' => ['seo', 'تحديث السيو لصفحة', 'path'], 'edit_del' => ['edit', 'إرجاع تعديل في نصوص الموقع', ''],
    'settings' => ['system', 'تحديث إعدادات الموقع', ''], 'notify_set' => ['system', 'تحديث إعدادات الإشعارات والرسائل التلقائية', ''], 'crmset' => ['system', 'تحديث إعدادات CRM', ''],
    'user_add' => ['user', 'إضافة عضو للفريق', 'email'], 'user_perms' => ['user', 'تعديل بيانات وصلاحيات عضو', 'name'], 'user_del' => ['user', 'حذف عضو من الفريق', ''],
    'client_save' => ['client', 'حفظ بيانات عميل', 'name'], 'client_del' => ['client', 'حذف عميل', ''], 'deal_save' => ['client', 'حفظ فرصة بيعية', 'title'], 'deal_stage' => ['client', 'نقل فرصة بيعية لمرحلة جديدة', ''],
    'deal_del' => ['client', 'حذف فرصة بيعية', ''], 'lead_convert' => ['client', 'تحويل طلب من الموقع إلى عميل في CRM', ''], 'project_save' => ['client', 'حفظ مشروع', 'name'],
    'project_stage' => ['client', 'تقدم مرحلة مشروع', ''], 'approval_add' => ['approval', 'إرسال طلب اعتماد للعميل', 'title'], 'file_add' => ['file', 'إرسال ملف للعميل', ''],
    'msg_send' => ['message', 'رد الفريق على عميل', ''], 'task_save' => ['task', 'حفظ مهمة', 'title'], 'task_toggle' => ['task', 'تحديث حالة مهمة', ''],
    'quote_new' => ['quote', 'إنشاء عرض سعر', ''], 'quote_status' => ['quote', 'تغيير حالة عرض سعر', 'status'], 'quote_email' => ['quote', 'إرسال عرض سعر إلى بريد العميل', 'to'],
    'invoice_new' => ['payment', 'إصدار فاتورة', ''], 'pay_add' => ['payment', 'تسجيل دفعة', 'amount'], 'pay_confirm' => ['payment', 'تأكيد دفعة', ''], 'pay_reject' => ['payment', 'رفض دفعة', ''],
    'catalog_save' => ['quote', 'تحديث الخدمات والأسعار', 'name'], 'portal_invite' => ['client', 'دعوة عميل إلى البوابة', ''], 'agent_apply' => ['client', 'حفظ بيانات من الوكيل الذكي', ''],
    'lead_save' => ['lead', 'تحديث حالة طلب', 'status'], 'lead_archive' => ['lead', 'أرشفة / استعادة طلب', ''], 'lead_del' => ['lead', 'حذف طلب', ''], 'lead_ack' => ['lead', 'إعادة إرسال رسالة التأكيد للعميل', ''],
    'act_add' => ['client', 'إضافة نشاط أو ملاحظة لعميل', ''], 'client_brief' => ['client', 'تحديث ملخص عميل', ''], 'dedupe_merge' => ['client', 'دمج بيانات عملاء مكررة', ''], 'normalize' => ['client', 'ترتيب وتوحيد بيانات العملاء', ''],
    'portal_revoke' => ['client', 'إيقاف دخول عميل إلى البوابة', ''], 'approval_del' => ['approval', 'حذف طلب اعتماد', ''], 'file_del' => ['file', 'حذف ملف عميل', ''], 'task_del' => ['task', 'حذف مهمة', ''],
    'quote_save' => ['quote', 'تعديل عرض سعر', 'title'], 'quote_dup' => ['quote', 'نسخ عرض سعر', ''], 'quote_del' => ['quote', 'حذف عرض سعر', ''], 'catalog_del' => ['quote', 'حذف خدمة من الأسعار', ''],
    'invoice_issue' => ['payment', 'إصدار فاتورة من مسودة', 'title'], 'invoice_void' => ['payment', 'إلغاء فاتورة', ''], 'password' => ['user', 'تغيير كلمة مرور', ''], 'user_role' => ['user', 'تغيير دور عضو', '']];
function admin_audit(string $a, array $me): void {
    if (!isset(AUDIT[$a])) return;
    register_shutdown_function(function () use ($a, $me) {
        $flash = (string)($_SESSION['flash'] ?? '');
        if ($flash !== '' && !preg_match('~^(تم|جاهز|أُرسل|أرسل)~u', $flash)) return; // action failed or was refused
        [$kind, $title, $f] = AUDIT[$a];
        if ($kind === 'lead') { $k = (string)(db()->query('SELECT kind FROM leads WHERE id = ' . (int)($_POST['id'] ?? 0))->fetchColumn() ?: 'lead'); $kind = in_array($k, ['job', 'partner'], true) ? $k : 'lead'; }
        $extra = $f !== '' ? trim(mb_substr((string)($_POST[$f] ?? ''), 0, 120)) : '';
        $link = '';
        foreach (headers_list() as $hd) if (stripos($hd, 'Location: ?') === 0) $link = trim(substr($hd, 10));
        notify($kind, $title . ($extra !== '' ? ': ' . $extra : ''), $flash, $link, (string)($me['name'] ?: $me['email']));
    });
}

/* send a quote to the client's email: branded summary + link to view / accept online */
function quote_send_email(array $q, array $c, string $to, string $note, array $me): string {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return 'بريد غير صحيح';
    $items = qall('SELECT * FROM quote_items WHERE quote_id = ? ORDER BY pos', [$q['id']]);
    if (!$items) return 'العرض لا يحتوي على بنود';
    $t = quote_totals($q, $items); $cur = (string)$q['currency'];
    $link = site_url() . '/portal/quote.php?t=' . $q['token'];
    $rows = '';
    foreach ($items as $i) $rows .= '<tr><td style="padding:9px 10px;border-bottom:1px solid #e8ecf6">' . h($i['name']) . '</td><td style="padding:9px 10px;border-bottom:1px solid #e8ecf6;text-align:center">' . (float)$i['qty'] . '</td><td style="padding:9px 10px;border-bottom:1px solid #e8ecf6;white-space:nowrap">' . h((float)$i['price'] > 0 ? money_fmt((float)$i['qty'] * (float)$i['price'], $cur) : 'حسب الطلب') . '</td></tr>';
    $sum = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;color:#2b2f55;margin:6px 0 14px">'
        . '<tr style="background:#f3f6fd"><th style="padding:9px 10px;text-align:right">البند</th><th style="padding:9px 10px">الكمية</th><th style="padding:9px 10px;text-align:right">المبلغ</th></tr>' . $rows
        . ($t['disc'] > 0 ? '<tr><td colspan="2" style="padding:8px 10px">الخصم</td><td style="padding:8px 10px">-' . h(money_fmt($t['disc'], $cur)) . '</td></tr>' : '')
        . ($t['vat'] > 0 ? '<tr><td colspan="2" style="padding:8px 10px">الضريبة</td><td style="padding:8px 10px">' . h(money_fmt($t['vat'], $cur)) . '</td></tr>' : '')
        . '<tr><td colspan="2" style="padding:10px;font-weight:700;color:#050742">الإجمالي</td><td style="padding:10px;font-weight:700;color:#050742;white-space:nowrap">' . h(money_fmt($t['total'], $cur)) . '</td></tr></table>';
    $name = trim((string)($c['name'] ?? ''));
    $paras = ['مرحباً ' . ($name ?: 'بك') . '،', 'يسعدنا في آراس ميديا أن نرسل لك عرض السعر رقم ' . $q['number'] . ($q['title'] ? ' (' . $q['title'] . ')' : '') . '.'];
    if (trim($note) !== '') $paras[] = trim($note);
    $paras[] = 'ملخص العرض:';
    $html = mail_layout('عرض سعر ' . $q['number'], $paras, ['عرض التفاصيل والموافقة على العرض', $link]);
    $tail = '<p style="margin:0 0 14px;font-size:14px;line-height:1.8;color:#5b6190">' . ($q['valid_until'] ? 'العرض صالح حتى ' . h((string)$q['valid_until']) . '. ' : '') . 'يمكنك مراجعة كل التفاصيل والشروط وطباعة العرض أو اعتماده مباشرة من الرابط. لأي استفسار يسعدنا تواصلك معنا.</p>';
    $html = preg_replace('~(<p[^>]*>ملخص العرض:</p>)~u', '$1' . str_replace('$', '\$', $sum) . $tail, $html, 1) ?? $html;
    $text = implode("\n\n", $paras) . "\n\nالإجمالي: " . money_fmt($t['total'], $cur) . "\nرابط العرض: $link";
    if (!mail_send($to, 'عرض سعر ' . $q['number'] . ' من آراس ميديا', $html, $text, (string)($me['email'] ?? ''))) return 'تعذر الإرسال من الخادم' . (setting('smtp_last_error') ? ' (' . setting('smtp_last_error') . ')' : '');
    if ($c && trim((string)($c['email'] ?? '')) === '') qexec('UPDATE clients SET email = ? WHERE id = ?', [$to, $c['id']]);
    if (in_array($q['status'], ['draft'], true)) qexec("UPDATE quotes SET status = 'sent', sent_at = ?, updated = ? WHERE id = ?", [now(), now(), $q['id']]);
    if ($q['deal_id']) { $d = q1('SELECT stage FROM deals WHERE id = ?', [$q['deal_id']]); if ($d && in_array($d['stage'], ['new', 'contacted', 'meeting'], true)) qexec("UPDATE deals SET stage = 'proposal', updated = ? WHERE id = ?", [now(), $q['deal_id']]); }
    log_act((int)$q['client_id'], $q['deal_id'] ? (int)$q['deal_id'] : null, null, 'email', 'أُرسل عرض السعر ' . $q['number'] . ' إلى البريد ' . $to, (int)($me['id'] ?? 0) ?: null);
    return '';
}

/* alt text from the media library for article images that have none (used when the article page is built) */
function media_fill_alts(string $html): string {
    if (!str_contains($html, '/assets/uploads/')) return $html;
    try { $map = []; foreach (db()->query("SELECT path, alt FROM media_lib WHERE alt != ''") as $r) $map[$r['path']] = $r['alt']; } catch (Throwable $e) { return $html; }
    if (!$map) return $html;
    return preg_replace_callback('~<img\b[^>]*>~i', function ($m) use ($map) {
        $t = $m[0];
        if (!preg_match('~\ssrc="([^"]+)"~i', $t, $s)) return $t;
        $alt = $map[(string)parse_url(html_entity_decode($s[1]), PHP_URL_PATH)] ?? null; if ($alt === null) return $t;
        if (preg_match('~\salt="[^"]+"~i', $t)) return $t;
        $t = preg_replace('~\salt="\s*"~i', '', $t) ?? $t;
        return preg_replace('~^<img\b~i', '<img alt="' . h($alt) . '"', $t) ?? $t;
    }, $html) ?? $html;
}
