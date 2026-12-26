<?php
declare(strict_types=1);

/* Acceptance checks for the site-wide three-colour backdrop.
 *
 * One gradient lives on the root canvas — Noventix violet, an indigo bridge
 * and warm gold — and every shell that used to paint a flat page surface
 * steps aside so the same surface runs from the header to the footer. The
 * sheet loads last, after every page stylesheet, so it can only decide the
 * canvas and never a component.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require ROOT.'/src/app.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }

$css=(string)file_get_contents(ROOT.'/public/assets/gradient-backdrop.css');
$views=(string)file_get_contents(ROOT.'/src/views.php');
$admin=(string)file_get_contents(ROOT.'/src/admin_layout.php');

echo "the canvas carries one three-colour gradient\n";
{
    ok(str_contains($css,'--site-grad-violet: #6A0DAD') && str_contains($css,'--site-grad-indigo: #4F46E5') && str_contains($css,'--site-grad-gold: #C08A1E'),'the three brand colours are named as tokens');
    ok(preg_match('~^html \{[^}]*linear-gradient\(148deg, #FCFAFE 0%, #F3ECFC 30%, #EEEBFB 54%, #FBF2E1 100%\)~ms',$css)===1,'the root canvas has the three-stop wash');
    ok(preg_match('~^html \{[^}]*background-attachment: fixed~ms',$css)===1,'the backdrop stays fixed behind the scroll');
    ok(substr_count($css,'radial-gradient')>=3,'three soft light pools give the wash depth');
    ok(str_contains($css,'@media print') && str_contains($css,'background-image: none'),'print falls back to white');
    ok(str_contains($css,'@media (prefers-reduced-motion: reduce)') && str_contains($css,'background-attachment: scroll'),'reduced motion keeps the gradient without a fixed canvas');
}

echo "\nevery flat shell steps aside for the canvas\n";
{
    foreach ([':root body:not(.nv-admin)',':root body.is-community-surface',':root body.is-panel:not(.is-admin)',':root body.is-admin',':root body.adm',':root .lp',':root .courses-page',':root .course-page',':root .learners-page',':root .glossary-page',':root .free-course'] as $shell) {
        ok(str_contains($css,$shell),'the backdrop covers '.$shell);
    }
    ok(preg_match('~:root \.lp,[^{]*\{[^}]*background: transparent~s',$css)===1,'the covered shells hand the page to the canvas');
    ok(!str_contains($css,'body.nv-admin') && str_contains($css,':not(.nv-admin)'),'the dark admin gate keeps its own gradient');
    ok(str_contains($css,'.lp__section--tinted') && str_contains($css,'rgba(255, 255, 255, 0.58)'),'tinted bands let the light through while keeping their dots');
}

echo "\nthe sheet loads last, after every page sheet\n";
{
    ok(str_contains($views,"/assets/gradient-backdrop.css?v='.\$assetVer('gradient-backdrop.css')"),'head_page builds a versioned link for the backdrop');
    ok(preg_match('~\$gradientAssets=\'<link rel="stylesheet" href="/assets/gradient-backdrop\.css~',$views)===1,'the link is built once, next to the other shared assets');
    ok(preg_match('~\$gradientAssets\.\'</head><body~',$views)===1,'the backdrop link closes the head, after the dialog sheet');
    ok(str_contains($admin,"/assets/gradient-backdrop.css?v='.admin_asset_version('gradient-backdrop.css')"),'the admin shell loads the same backdrop');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
