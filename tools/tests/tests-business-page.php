<?php
declare(strict_types=1);

/* Acceptance checks for the B2B landing page (/business) — Task 02.
 *
 * The page is rendered from its real view (no browser, no HTTP): every
 * interactive block must be a wired ARIA tablist, every CTA must point at a
 * route that exists, every plan row must come from the shipped plan helpers,
 * every demo figure must be labelled, and the stylesheet/script must stay on
 * the existing token set with no new dependency.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('BUSINESS_DB') ?: '/tmp/nv-business/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$GLOBALS['me']=null;
$GLOBALS['path']='';

$html=render(static fn()=>page_business());
$css=(string)file_get_contents(ROOT.'/public/assets/business.css');
$js=(string)file_get_contents(ROOT.'/public/assets/business.js');
$views=(string)file_get_contents(ROOT.'/src/views.php');
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
$source=(string)file_get_contents(ROOT.'/src/business_views.php');

echo "\nthe page is one coherent document with the ten sections\n";
{
    ok(str_starts_with($html,'<main class="lp biz">')&&str_ends_with($html,'</main>'),'the page renders inside the landing shell');
    ok(substr_count($html,'<section ')==10,'ten sections are rendered');
    ok(substr_count($html,'<h1')===1,'exactly one h1');
    ok(preg_match('~<h1 class="lp-hero__title" id="bz-hero-title"~',$html)===1,'the h1 is the hero title');
    ok(strpos($html,'<h1')<strpos($html,'<h2'),'h1 comes before the first h2');
    foreach (['problem','journey','perspective','learning','workspace','progress','plans','faq','start'] as $id) {
        ok(str_contains($html,'id="'.$id.'"'),'section #'.$id.' exists');
    }
    ok(preg_match_all('~<section [^>]*aria-labelledby="([^"]+)"~',$html,$m)===10,'every section is labelled by a heading');
    $missing=0;
    foreach ($m[1] as $labelId) if (!str_contains($html,'id="'.$labelId.'"')) $missing++;
    ok($missing===0,'every aria-labelledby target exists');
}

echo "\nevery selector is a wired ARIA tablist\n";
{
    ok(substr_count($html,'data-biz-tabs')===5,'five tab groups');
    ok(substr_count($html,'role="tablist"')===5,'five tablists');
    ok(substr_count($html,'role="tab"')===19,'nineteen tabs across the page (4+5+2+4+4)');
    ok(substr_count($html,'role="tabpanel"')===19,'nineteen panels');
    ok(substr_count($html,'aria-selected="true"')===5,'one selected tab per tablist');
    ok(substr_count($html,'aria-selected="false"')===14,'the rest of the tabs are unselected');
    ok(substr_count($html,'tabindex="-1"')===14,'unselected tabs are out of the tab order');

    preg_match_all('~aria-controls="([^"]+)"~',$html,$controls);
    $broken=0;
    foreach ($controls[1] as $target) if (!str_contains($html,'id="'.$target.'"')) $broken++;
    ok($broken===0,'every aria-controls target exists');
    ok(count($controls[1])===19+6,'tabs and FAQ summaries all point at a target');

    preg_match_all('~<div class="bz-panel[^"]*" id="([^"]+)-panel" role="tabpanel"~',$html,$panelIds);
    ok(count($panelIds[1])===19,'all nineteen panels carry their own id');
    ok(substr_count($html,'role="tabpanel"')===19,'roles are set on all panels');
    $hiddenPanels=preg_match_all('~role="tabpanel"[^>]*hidden~',$html);
    ok($hiddenPanels===14,'fourteen panels start hidden; five are open');
    ok(preg_match_all('~role="tabpanel"[^>]*tabindex="0"~',$html)===19,'panels are focusable for keyboard reading');

    $ids=[];
    preg_match_all('~ id="([^"]+)"~',$html,$idMatches);
    $dupes=array_filter(array_count_values($idMatches[1]),fn($n)=>$n>1);
    ok($dupes===[],'no duplicate id in the document');

    ok(substr_count($html,'aria-orientation="vertical"')===3,'the three vertical tablists declare orientation');
    ok(substr_count($html,'role="tablist" aria-label="')===5,'every tablist has an accessible name');
}

echo "\nevery CTA points at a route that exists\n";
{
    preg_match_all('~href="([^"]*)"~',$html,$links);
    $allowed=['/contact','/courses','/courses#plans','/business/pricing','#journey'];
    $bad=array_values(array_diff(array_unique($links[1]),$allowed));
    ok($bad===[],'all links are real routes or the in-page anchor'.($bad?': '.implode(', ',$bad):''));
    ok(substr_count($html,'href="/contact"')>=4,'the contact form is the primary conversion route');
    ok(str_contains($html,'href="/business/pricing"'),'the full plan comparison links to the dedicated pricing page');
    ok(str_contains($html,'id="journey"'),'the secondary hero CTA anchor exists');
    ok(!str_contains($html,'href="#"')&&!str_contains($html,'javascript:'),'no dead links');
    ok(!str_contains($html,'/checkout')&&!str_contains($html,'/signup')&&!str_contains($html,'/register'),'no fabricated organisation sign-up route');
}

echo "\ncopy is honest: no unfinished feature, no fabricated figure\n";
{
    foreach (['AI Tutor','AI Debugger','Revit','AutoCAD'] as $word) ok(!str_contains($html,$word),'no mention of '.$word);
    ok(substr_count($html,'تومان')===0&&substr_count($html,'ریال')===0,'no price is printed on the overview');
    ok(str_contains($html,'preview__tag">نمونهٔ نمایش')||str_contains($html,'>نمونهٔ نمایش<'),'previews are tagged as demo');
    ok(substr_count($html,'نمونهٔ نمایش')>=8,'every illustrative frame carries the demo tag');
    ok(str_contains($html,'>دادهٔ نمونه · Demo<'),'the dashboard frame is tagged Demo');
    ok(str_contains($html,'داده‌های این داشبورد نمونه‌اند'),'the dashboard carries a visible demo notice');
    ok(str_contains($html,'پیش‌نمایش غیرفعال'),'the learning preview is labelled non-functional');
    ok(str_contains($html,'این نما برای معرفی تجربهٔ محصول است و ورودی نمی‌گیرد'),'the learning preview says it takes no input');

    ok(preg_match('~\b(q|db)\s*\(~',$source)===0,'the page reads no database row; every figure is static or from the plan helpers');
    ok(!str_contains($html,'<img'),'no stock image is used');
    ok(!str_contains($css,'url('),'the stylesheet loads no external image');
}

echo "\nplans come from the real plan helpers\n";
{
    $free=plan_limits('free'); $pro=plan_limits('pro');
    $rowsOk=true;
    foreach ($free as $i=>[$label,$freeValue]) {
        if (!str_contains($html,'<th scope="row">'.h($label).'</th><td>'.h($freeValue).'</td>')) $rowsOk=false;
        if (!str_contains($html,'<td class="bz-plans__pro">'.h($pro[$i][1]).'</td>')) $rowsOk=false;
    }
    ok($rowsOk,'all six quota rows match plan_limits() for free and pro');
    foreach (['terminal','project_history','project_categories'] as $feature) {
        ok(str_contains($html,h(plan_level_label('free',$feature)))&&str_contains($html,h(plan_level_label('pro',$feature))),'the '.$feature.' row uses plan_level_label()');
    }
    ok(str_contains($html,h(PLANS['free']['name']))&&str_contains($html,h(PLANS['pro']['name'])),'plan names come from PLANS');
    ok(str_contains($html,h(PLANS['free']['tag']))&&str_contains($html,h(PLANS['pro']['tag'])),'plan tags come from PLANS');
    ok(str_contains($html,h(PLANS['free']['summary']))&&str_contains($html,h(PLANS['pro']['summary'])),'plan summaries come from PLANS');
    ok(str_contains($html,plan_number((int)PLANS['pro']['quotas']['concurrent_runs']).' اجرا'),'concurrent runs come from the quota');
}

echo "\nthe FAQ is a real accordion with structured data\n";
{
    ok(substr_count($html,'<details class="lp-faq__item" name="biz-faq"')===6,'six FAQ items in one exclusive group');
    ok(str_contains($html,'<details class="lp-faq__item" name="biz-faq" open>'),'the first answer is open by default');
    ok(substr_count($html,'<summary aria-controls="bz-faq-panel-')===6,'each summary names its answer region');
    ok(preg_match('~<script type="application/ld\+json">(.*?)</script>~s',$html,$ld)===1,'FAQ structured data is emitted');
    $data=json_decode($ld[1],true);
    ok(is_array($data)&&($data['@type']??'')==='FAQPage','the JSON-LD parses as FAQPage');
    ok(count($data['mainEntity']??[])===6,'all six questions are in the JSON-LD');
}

echo "\nproduct previews are accessible and labelled\n";
{
    ok(substr_count($html,'role="img"')===2,'the hero and workspace frames are exposed as images with labels');
    preg_match_all('~role="img" aria-label="([^"]+)"~',$html,$imgLabels);
    ok(count($imgLabels[1])===2&&strlen($imgLabels[1][0])>30&&strlen($imgLabels[1][1])>30,'both image frames carry a descriptive label');
    ok(substr_count($html,'dir="ltr"')>=4,'code samples are marked left-to-right');
    ok(substr_count($html,'<table class="bz-dash__table">')===1,'the dashboard activity table is a real table');
    ok(substr_count($html,'<th scope="col">')===5,'the table headers are scoped');
    ok(substr_count($html,'<th scope="row">')===10,'the ten plan row headers are scoped');
    ok(str_contains($html,'<caption class="sr-only">'),'the plan comparison table has a caption');
    ok(preg_match('~class="bz-plans__scroll" role="region" tabindex="0" aria-label="[^"]+"~',$html)===1,'the scrollable comparison is a labelled keyboard region');
    foreach (['bar','side','code','dock'] as $region) ok(str_contains($html,'data-biz-region="'.$region.'"'),'the workspace ring for '.$region.' exists');
    ok(substr_count($html,'data-biz-region=')===4,'four region rings');
    ok(substr_count($html,'<li><span class="bz-dash__bar-wrap"')===5,'five chart bars');
    ok(substr_count($html,'<tr><td>')===4,'four sample employee rows');
}

echo "\nthe stylesheet stays on the existing design system\n";
{
    ok(preg_match('~:root\s*\{~',$css)===0,'no new design tokens are declared');
    ok(preg_match('~--[a-z0-9-]+\s*:~',$css)===0,'the sheet only consumes existing tokens');
    ok(substr_count($css,'var(--text-')>=20,'typography uses the shared scale');
    ok(preg_match('~@media \(max-width: 1023px\)~',$css)===1,'tablet breakpoint');
    ok(preg_match('~@media \(max-width: 780px\)~',$css)===1,'small-tablet breakpoint');
    ok(preg_match('~@media \(max-width: 560px\)~',$css)===1,'phone breakpoint');
    ok(preg_match('~@media \(prefers-reduced-motion: reduce\)~',$css)===1,'reduced motion is honoured');
    ok(preg_match('~\.bz-panel\[hidden\]\s*\{\s*display:\s*none~',$css)===1,'hidden panels stay hidden');
    ok(str_contains($css,'.bz-tab:focus-visible'),'tabs have a visible focus ring');
    ok(str_contains($css,'.bz-plans__scroll:focus-visible'),'the scroll region has a visible focus ring');
    ok(str_contains($css,'.biz--motion .bz-reveal'),'the reveal animation is opt-in');
    ok(preg_match('~\.biz section\[id\]\s*\{[^}]*scroll-margin-block-start~',$css)===1,'anchors clear the sticky header');
    $must=['bz-hero__grid','bz-problem__grid','bz-journey__grid','bz-path','bz-persp__view','bz-lesson','bz-editor','bz-eval','bz-wssec__grid','bz-ws__ring','bz-dash__bars','bz-plans__table','bz-faq__grid','bz-final__grid','bz-tab','bz-panel','bz-chain','bz-preview','bz-frame'];
    $missingCss=[];
    foreach ($must as $class) if (!str_contains($css,'.'.$class)) $missingCss[]=$class;
    ok($missingCss===[],'each layout block has its own rule'.($missingCss?': '.implode(', ',$missingCss):''));
    ok(!str_contains($css,'!important'),'no !important overrides');
    // The dark band overrides reuse the same names rather than inventing a
    // second component.
    ok(str_contains($css,'.bz-wssec .bz-tab[aria-selected="true"]'),'the dark workspace band only re-themes the shared tab');
    preg_match_all('~grid-template-columns:\s*([^;]+);~',$css,$gridTracks);
    // Every grid track is shrinkable (minmax) or sized to its content (`auto`
    // for the narrow status column), except the fixed pixel columns of the
    // workspace IDE (icon rail 2.8rem, file tree 11rem), which collapse to 0
    // at the 560px breakpoint.
    $allowedFixedTracks = ['0', 'auto', '2.8rem', '11rem'];
    $rigidTrackLists = [];
    foreach ($gridTracks[1] as $trackList) {
        $withoutShrinkable = preg_replace('~minmax\([^)]*\)~', '', $trackList);
        $withoutShrinkable = preg_replace('~repeat\(\d+,~', '', $withoutShrinkable);
        $tokens = preg_split('~[\s)]+~', trim($withoutShrinkable));
        foreach ($tokens as $token) {
            if ($token !== '' && !in_array($token, $allowedFixedTracks, true)) $rigidTrackLists[] = $trackList;
        }
    }
    ok($rigidTrackLists === [], 'every grid track is shrinkable except the workspace rail and file tree'.($rigidTrackLists ? ': '.implode(' | ', $rigidTrackLists) : ''));
    ok(str_contains($css, '.bz-ws__ide { grid-template-columns: 0 minmax(0, 1fr);'), 'the workspace rail collapses to zero on phones');
    ok(preg_match('~\.bz-plans__scroll \{[^}]*overflow-x: auto~',$css)===1&&preg_match('~\.bz-dash__table-wrap \{[^}]*overflow-x: auto~',$css)===1,'both wide tables scroll inside their own wrapper instead of widening the page');
}

echo "\nthe script drives the tablists with the keyboard\n";
{
    ok(str_contains($js,'role="tab"'),'tabs are found by role');
    ok(str_contains($js,'aria-controls'),'panels are resolved by aria-controls');
    ok(str_contains($js,'aria-selected'),'selection is mirrored to aria-selected');
    ok(str_contains($js,'tabIndex'),'roving tabindex is maintained');
    foreach (['ArrowDown','ArrowUp','ArrowLeft','ArrowRight','Home','End'] as $key) ok(str_contains($js,'"'.$key.'"'),$key.' is handled');
    ok(str_contains($js,'prefers-reduced-motion'),'reveal respects reduced motion');
    ok(str_contains($js,'IntersectionObserver'),'reveal uses the native observer');
    ok(str_contains($js,'dataset')===false,'no dependency on a framework');
    ok(str_contains($js,'classList.toggle("is-on"'),'workspace rings follow the selected tab');
    ok(str_contains($js,'querySelector(".biz")'),'the script is scoped to the business page');
}

echo "\nthe route, assets and metadata are wired\n";
{
    ok(str_contains($app,"require_once __DIR__.'/business_views.php'"),'the view file is loaded from app.php');
    ok(str_contains($router,"if (\$path==='business')"),'the /business route is dispatched');
    ok(str_contains($router,'page_business()'),'the route renders page_business()');
    $assetLine='';
    if (preg_match('~if \(\$path===\'business\'\) echo \'[^\n]+~',$views,$lm)) $assetLine=$lm[0];
    ok(str_contains($assetLine,'/assets/landing.css?v='),'the business page reuses landing.css');
    ok(str_contains($assetLine,'/assets/business.css?v='),'the business page loads business.css with a cache-busted version');
    ok(str_contains($assetLine,'/assets/business.js?v='),'the business page loads business.js with a cache-busted version');
    ok(str_contains($assetLine,"\$assetVer('business.css')")&&str_contains($assetLine,"\$assetVer('business.js')"),'both new assets key their version on the file mtime');
    ok(!str_contains($assetLine,'three.min.js')&&!str_contains($assetLine,'landing.js'),'the business page does not load the WebGL scene or landing.js');
    ok(seo_public_path('business'),'the page is indexable');
    ok(in_array('business',seo_routes(),true),'the page is in the sitemap');
    ok(substr_count($views,"'business'=>'سازمانی'")===2,'both header nav arrays point at the page');
    $trail=breadcrumb_trail('business');
    ok(count($trail)===2&&str_contains((string)end($trail)['label'],'Business'),'the breadcrumb trail has a Business crumb');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
