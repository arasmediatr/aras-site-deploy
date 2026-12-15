<?php
$root = dirname(__DIR__); $log = []; $base = [
  'app/extra.php' => '9df4ec348525ad3aecb8c8064043970581c48685',
  'app/post.php' => '95c96fa31d911f61a8a27564f9e42fa66c7f709d',
  'admin/index.php' => 'a861eca7134f48827cda1cf497d17d964c2c42a8',
  'admin/gpt.php' => 'cb7c69f5d738987382f9a7208dcbcee8a81a98ed',
  'admin/editor.js' => '957c268c290bd1a6429aaee30bfe14f7ee0efb7b',
  'admin/admin.css' => '7816879afff2995b5b4df4a2aa86521b995839ce',
  'assets/css/blog.css' => 'af0c71b45f16e226bb099281c5e50321200a7fff',
  'assets/css/blog.ltr.css' => 'b479525b9e17eabdbaff6f0fe09a7eb61b5ac7aa',
  '.htaccess' => 'a598ac466a1470d96b59f951b60e9e6e6dfdc511',
  'app/mcp.php' => 'NEW',
  'api/mcp.php' => 'NEW',
  'api/oauth.php' => 'NEW',
];
foreach ($base as $f => $hh) { $cur = is_file("$root/$f") ? sha1_file("$root/$f") : 'NEW'; if ($cur !== $hh) $log[] = "BASE MISMATCH $f $cur"; }
if (!$log) { $bk = dirname($root) . '/mcp_backup_20261215';
  foreach ($base as $f => $hh) { if ($hh !== 'NEW') { @mkdir(dirname("$bk/$f"), 0755, true); copy("$root/$f", "$bk/$f"); } @mkdir(dirname("$root/$f"), 0755, true); $t = "$root/$f.tmp"; copy(__DIR__ . "/" . ($f === ".htaccess" ? "site.htaccess" : $f), $t); rename($t, "$root/$f"); $log[] = "ok $f " . filesize("$root/$f"); }
  if (function_exists('opcache_reset')) opcache_reset(); }
file_put_contents(dirname($root) . '/mcp_deploy_log.txt', date('c') . "\n" . implode("\n", $log) . "\n");
if (strpos(implode('', $log), 'MISMATCH') === false) { $rm = function ($p) use (&$rm) { if (is_dir($p) && !is_link($p)) { foreach (scandir($p) as $x) if ($x !== '.' && $x !== '..') $rm("$p/$x"); @rmdir($p); } else @unlink($p); }; $rm(__DIR__); }
