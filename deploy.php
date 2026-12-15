<?php
$root = dirname(__DIR__); $log = []; $base = [
  'admin/index.php' => '5ca7f84743c25b3227bce35cdf445146d1ed4640',
  'admin/admin.css' => '75c4be560eea1841053802c0cab430d69edbdadb',
  'admin/admin.js' => '483c0da3a493358709b4b4016cea065bd9ea297b',
  'app/post.php' => '8f3b5f047a36d38de3434cc6da3e0930b16902cd',
  'assets/css/blog.css' => '6008d8e40d42593dea5bfcf8fb6326caa561447a',
  'assets/css/blog.ltr.css' => 'd02c01ffe9dc461b3adeca50ab33470d666e2443',
  'admin/editor.js' => 'NEW',
  'admin/gpt.php' => 'NEW',
  'api/posts.php' => 'NEW',
];
foreach ($base as $f => $hh) { $cur = is_file("$root/$f") ? sha1_file("$root/$f") : 'NEW'; if ($cur !== $hh) $log[] = "BASE MISMATCH $f $cur"; }
if (!$log) { $bk = dirname($root) . '/gpt_backup_20261215';
  foreach ($base as $f => $hh) { if ($hh !== 'NEW') { @mkdir(dirname("$bk/$f"), 0755, true); copy("$root/$f", "$bk/$f"); } $t = "$root/$f.tmp"; copy(__DIR__ . "/$f", $t); rename($t, "$root/$f"); $log[] = "ok $f " . filesize("$root/$f"); }
  if (function_exists('opcache_reset')) opcache_reset(); }
file_put_contents(dirname($root) . '/gpt_deploy_log.txt', date('c') . "\n" . implode("\n", $log) . "\n");
if (strpos(implode('', $log), 'MISMATCH') === false) { $rm = function ($p) use (&$rm) { if (is_dir($p) && !is_link($p)) { foreach (scandir($p) as $x) if ($x !== '.' && $x !== '..') $rm("$p/$x"); @rmdir($p); } else @unlink($p); }; $rm(__DIR__); }
