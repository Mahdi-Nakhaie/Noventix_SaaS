<?php
declare(strict_types=1);

/* The panel greets the learner by their full stored name. Splitting the name
 * with the byte-based strpos and trimming with mb_substr used to cut Persian
 * names mid-word: «پیمان دواتگران» rendered as «پیمان دوات». */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('GREETING_DB') ?: '/tmp/nv-greeting/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }

$me=['name'=>'پیمان دواتگران','role'=>'student'];
$greeting=greeting_for('student',$me);
ok(str_contains($greeting['before'],'پیمان دواتگران'),'greeting keeps the full Persian name');
ok(!str_contains($greeting['before'],'پیمان دوات<'),'greeting is not cut mid-word');
ok(str_starts_with($greeting['before'],'سلام '),'greeting still starts with سلام');

$single=['name'=>'مریم','role'=>'student'];
ok(greeting_for('student',$single)['before']==='سلام مریم','single-word name is kept as-is');

$empty=['name'=>'  ','role'=>'student'];
ok(greeting_for('student',$empty)['before']==='سلام','empty name has no trailing space');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
