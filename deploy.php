<?php
$root = dirname(__DIR__); $log = [];
$base = ['admin/index.php' => '6b482ff6d94f3b3f5ab5485ae6f3760404029305', 'admin/admin.css' => 'c9082863fdca5c070403f978736f45013b9bf762', 'admin/admin.js' => 'fb8321445155a07a75c0759caa8ed7cbd1be37a0'];
foreach ($base as $f => $h) { $cur = @sha1_file("$root/$f"); if ($cur !== $h) { $log[] = "BASE MISMATCH $f $cur"; } }
if (!$log) { @mkdir(dirname($root) . '/nav_backup_20261215/admin', 0755, true);
  foreach ($base as $f => $h) { copy("$root/$f", dirname($root) . "/nav_backup_20261215/$f"); $t = "$root/$f.tmp"; copy(__DIR__ . "/$f", $t); rename($t, "$root/$f"); $log[] = "ok $f " . filesize("$root/$f"); }
  if (function_exists('opcache_reset')) opcache_reset(); }
file_put_contents(dirname($root) . '/nav_deploy_log.txt', date('c') . "\n" . implode("\n", $log) . "\n");
if (strpos(implode('', $log), 'MISMATCH') === false) { $rm = function ($p) use (&$rm) { if (is_dir($p) && !is_link($p)) { foreach (scandir($p) as $x) if ($x !== '.' && $x !== '..') $rm("$p/$x"); @rmdir($p); } else @unlink($p); }; $rm(__DIR__); }
