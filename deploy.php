<?php
/* One-shot installer run by composer (post-install-cmd) after Hostinger git deploy into public_html/zz-up-notes.
   Copies the notes module into ../admin only if the live admin/index.php is the expected base version. */
$dst = dirname(__DIR__) . '/admin';
$base = 'ac865ba9499ab09ffe9dd115cbd971dc9352fbfa';
$new = '0c5f2ed79e26931e7e1322fe227174b8c676bfd5';
if (!is_file($dst . '/index.php')) { echo "NO-ADMIN $dst\n"; exit(0); }
$cur = sha1_file($dst . '/index.php');
echo "live index.php sha1: $cur\n";
if ($cur !== $base && $cur !== $new) { echo "ABORT: live index.php differs from expected base, nothing copied\n"; exit(0); }
foreach (['notes.php', 'notes.js', 'notes.css', 'index.php'] as $f) {
    $ok = copy(__DIR__ . '/admin/' . $f, $dst . '/' . $f . '.tmp') && rename($dst . '/' . $f . '.tmp', $dst . '/' . $f);
    echo ($ok ? 'OK ' : 'FAIL ') . $f . ' ' . sha1_file($dst . '/' . $f) . "\n";
}
if (function_exists('opcache_reset')) @opcache_reset();
echo "DONE\n";
/* remove this one-shot installer folder */
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir(__DIR__);
echo "CLEANED\n";
