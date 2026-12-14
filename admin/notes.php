<?php
/* Notes & note cards: personal or team-shared notes with rich text (bold, lists, checklists, highlight),
   resizable cards on a board (p=notes) and floating, resizable popups reachable from every admin page.
   Included from admin/index.php for POST note_* (JSON) and for p=notes. UI in notes.js / notes.css. */
declare(strict_types=1);

const NOTE_COLORS = ['white' => 'أبيض', 'yellow' => 'أصفر', 'blue' => 'أزرق', 'green' => 'أخضر', 'pink' => 'وردي', 'purple' => 'بنفسجي', 'orange' => 'برتقالي', 'navy' => 'كحلي'];

function notes_schema(): void {
    static $done = false; if ($done) return; $done = true;
    db()->exec('CREATE TABLE IF NOT EXISTS notes(id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, body TEXT, color TEXT DEFAULT \'yellow\', cat TEXT, pinned INTEGER DEFAULT 0, shared INTEGER DEFAULT 0, w INTEGER DEFAULT 280, h INTEGER DEFAULT 240, sort INTEGER DEFAULT 0, archived INTEGER DEFAULT 0, created TEXT, updated TEXT, updated_by INTEGER)');
    db()->exec('CREATE INDEX IF NOT EXISTS notes_user ON notes(user_id, archived)');
}

/* allow-list HTML cleaner for the editor output */
function note_clean(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    $html = mb_substr($html, 0, 120000);
    $ok = ['b' => 1, 'strong' => 1, 'i' => 1, 'em' => 1, 'u' => 1, 's' => 1, 'strike' => 1, 'del' => 1, 'ul' => 1, 'ol' => 1, 'li' => 1, 'br' => 1, 'p' => 1, 'div' => 1,
        'h2' => 1, 'h3' => 1, 'h4' => 1, 'blockquote' => 1, 'a' => 1, 'span' => 1, 'mark' => 1, 'hr' => 1, 'code' => 1, 'font' => 1];
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="nroot">' . $html . '</div>', LIBXML_NONET);
    libxml_clear_errors();
    $root = $doc->getElementById('nroot');
    if (!$root) return '';
    $walk = function (DOMNode $n) use (&$walk, $ok, $doc) {
        for ($c = $n->firstChild; $c; $c = $next) {
            $next = $c->nextSibling;
            if ($c instanceof DOMText) continue;
            if (!$c instanceof DOMElement) { $n->removeChild($c); continue; }
            $tag = strtolower($c->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'form', 'input', 'textarea', 'select', 'button', 'img', 'video', 'audio', 'link', 'meta'], true)) { $n->removeChild($c); continue; }
            $walk($c);
            if (!isset($ok[$tag])) { while ($c->firstChild) $n->insertBefore($c->firstChild, $c); $n->removeChild($c); continue; }
            $keep = [];
            if ($tag === 'a') { $href = trim($c->getAttribute('href')); if (preg_match('~^(https?://|mailto:|tel:)~i', $href)) $keep = ['href' => $href, 'target' => '_blank', 'rel' => 'noopener noreferrer']; }
            if ($tag === 'ul' && $c->getAttribute('class') === 'chk') $keep['class'] = 'chk';
            if ($tag === 'li' && $c->getAttribute('data-c') === '1') $keep['data-c'] = '1';
            if ($tag === 'font' && preg_match('~^#[0-9a-f]{3,8}$~i', $c->getAttribute('color'))) $keep['color'] = $c->getAttribute('color');
            $st = $c->getAttribute('style');
            if ($st !== '' && in_array($tag, ['span', 'mark', 'font', 'p', 'div', 'li'], true)) {
                $s = [];
                if (preg_match('~(?:^|;)\s*color\s*:\s*(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]+\))~i', $st, $m)) $s[] = 'color:' . $m[1];
                if (preg_match('~background(?:-color)?\s*:\s*(#[0-9a-f]{3,8}|rgba?\([\d\s.,%]+\))~i', $st, $m)) $s[] = 'background-color:' . $m[1];
                if (preg_match('~text-align\s*:\s*(right|left|center|justify)~i', $st, $m)) $s[] = 'text-align:' . strtolower($m[1]);
                if ($s) $keep['style'] = implode(';', $s);
            }
            foreach (iterator_to_array($c->attributes) as $at) $c->removeAttribute($at->name);
            foreach ($keep as $k => $v) $c->setAttribute($k, $v);
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    return trim($out);
}

function note_can(array $n, array $me, bool $own = false): bool {
    if ((int)$n['user_id'] === (int)$me['id']) return true;
    if ($own) return ($me['role'] ?? 'admin') === 'admin';
    return (int)$n['shared'] === 1;
}

function note_row(array $n, array $UM, int $uid): array {
    return ['id' => (int)$n['id'], 'title' => (string)$n['title'], 'body' => (string)$n['body'], 'color' => (string)($n['color'] ?: 'yellow'), 'cat' => (string)$n['cat'],
        'pinned' => (int)$n['pinned'], 'shared' => (int)$n['shared'], 'w' => (int)$n['w'], 'h' => (int)$n['h'], 'archived' => (int)$n['archived'],
        'mine' => (int)$n['user_id'] === $uid, 'owner' => $UM[(int)$n['user_id']] ?? '', 'by' => $UM[(int)$n['updated_by']] ?? '',
        'created' => (string)$n['created'], 'updated' => (string)$n['updated']];
}

function notes_visible(array $me, bool $arch = false): array {
    notes_schema();
    $UM = users_map();
    return array_map(fn($n) => note_row($n, $UM, (int)$me['id']), qall('SELECT * FROM notes WHERE (user_id = ? OR shared = 1) AND archived = ? ORDER BY pinned DESC, sort ASC, updated DESC LIMIT 1000', [(int)$me['id'], $arch ? 1 : 0]));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($a) && str_starts_with((string)$a, 'note_')) {
    notes_schema();
    $UM = users_map();
    $id = (int)field('id');
    $n = $id ? q1('SELECT * FROM notes WHERE id = ?', [$id]) : null;
    if ($id && (!$n || !note_can($n, $me))) json_out(['ok' => false, 'error' => 'الملاحظة غير موجودة أو ليست لديك صلاحية'], 404);
    $back = function (int $nid) use ($UM, $me) { json_out(['ok' => true, 'note' => note_row(q1('SELECT * FROM notes WHERE id = ?', [$nid]), $UM, (int)$me['id'])]); };
    if ($a === 'note_list') json_out(['ok' => true, 'notes' => notes_visible($me, field('arch') === '1')]);
    if ($a === 'note_save') {
        $color = isset(NOTE_COLORS[field('color')]) ? field('color') : ($n['color'] ?? 'yellow');
        $v = [mb_substr(field('title'), 0, 200), note_clean((string)($_POST['body'] ?? '')), $color, mb_substr(field('cat'), 0, 40)];
        if ($n) {
            $sh = isset($_POST['shared']) && (int)$n['user_id'] === (int)$me['id'] ? (field('shared') === '1' ? 1 : 0) : (int)$n['shared'];
            qexec('UPDATE notes SET title = ?, body = ?, color = ?, cat = ?, shared = ?, updated = ?, updated_by = ? WHERE id = ?', [...$v, $sh, now(), (int)$me['id'], $id]);
            $back($id);
        }
        $min = (int)qval('SELECT coalesce(min(sort), 0) FROM notes WHERE user_id = ?', [(int)$me['id']]);
        $nid = qexec('INSERT INTO notes(user_id, title, body, color, cat, shared, sort, created, updated, updated_by) VALUES(?,?,?,?,?,?,?,?,?,?)', [(int)$me['id'], ...$v, field('shared') === '1' ? 1 : 0, $min - 1, now(), now(), (int)$me['id']]);
        $back($nid);
    }
    if (!$n) json_out(['ok' => false, 'error' => 'لم تُحدد الملاحظة'], 400);
    if ($a === 'note_size') { qexec('UPDATE notes SET w = ?, h = ? WHERE id = ?', [max(180, min(1400, (int)field('w'))), max(120, min(1200, (int)field('h'))), $id]); json_out(['ok' => true]); }
    if ($a === 'note_pin') { qexec('UPDATE notes SET pinned = 1 - pinned WHERE id = ?', [$id]); $back($id); }
    if ($a === 'note_color' && isset(NOTE_COLORS[field('color')])) { qexec('UPDATE notes SET color = ? WHERE id = ?', [field('color'), $id]); $back($id); }
    if ($a === 'note_arch') { qexec('UPDATE notes SET archived = 1 - archived, pinned = 0 WHERE id = ?', [$id]); $back($id); }
    if ($a === 'note_dup') {
        $nid = qexec('INSERT INTO notes(user_id, title, body, color, cat, shared, w, h, sort, created, updated, updated_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)', [(int)$me['id'], mb_substr('نسخة من ' . $n['title'], 0, 200), $n['body'], $n['color'], $n['cat'], 0, $n['w'], $n['h'], (int)$n['sort'], now(), now(), (int)$me['id']]);
        $back($nid);
    }
    if ($a === 'note_order') {
        $i = 0; foreach (array_slice(array_map('intval', explode(',', field('ids'))), 0, 1000) as $oid) { $o = q1('SELECT * FROM notes WHERE id = ?', [$oid]); if ($o && note_can($o, $me)) qexec('UPDATE notes SET sort = ? WHERE id = ?', [$i++, $oid]); }
        json_out(['ok' => true]);
    }
    if ($a === 'note_del') {
        if (!note_can($n, $me, true)) json_out(['ok' => false, 'error' => 'يمكن لصاحب الملاحظة فقط حذفها نهائياً'], 403);
        qexec('DELETE FROM notes WHERE id = ?', [$id]); json_out(['ok' => true]);
    }
    json_out(['ok' => false, 'error' => 'إجراء غير معروف'], 400);
}

if ($p === 'notes') {
    notes_schema();
    $mine = (int)qval('SELECT COUNT(*) FROM notes WHERE user_id = ? AND archived = 0', [(int)$me['id']]);
    $sh = (int)qval('SELECT COUNT(*) FROM notes WHERE shared = 1 AND archived = 0 AND user_id != ?', [(int)$me['id']]);
    echo '<div class="ph nph"><div><h1>📝 الملاحظات</h1><p class="muted">بطاقات ملاحظات بنص منسق (عريض، نقاط، ترقيم، قائمة مهام، تظليل). اسحب زاوية البطاقة لتغيير طولها وعرضها، واسحب البطاقة لترتيبها، واضغطها لتفتح في نافذة منبثقة تبقى معك في كل صفحات اللوحة.</p></div>'
       . '<button type="button" class="btn" data-nnew>+ ملاحظة جديدة</button></div>'
       . '<div class="nbar"><input type="search" id="nq" placeholder="ابحث في الملاحظات…" aria-label="بحث"><div class="ntabs" id="ntabs"><button type="button" data-v="all" class="on">الكل</button><button type="button" data-v="pin">📌 المثبتة</button><button type="button" data-v="mine">ملاحظاتي <b>' . $mine . '</b></button><button type="button" data-v="shared">المشتركة <b>' . $sh . '</b></button><button type="button" data-v="arch">🗄 الأرشيف</button></div>'
       . '<div class="nsz" title="حجم كل البطاقات"><span>الحجم:</span><button type="button" data-all="s">صغير</button><button type="button" data-all="m">متوسط</button><button type="button" data-all="l">كبير</button></div></div>'
       . '<div class="ncats" id="ncats"></div><div class="nboard" id="nboard" aria-live="polite"><p class="empty">جارٍ التحميل…</p></div>';
}
