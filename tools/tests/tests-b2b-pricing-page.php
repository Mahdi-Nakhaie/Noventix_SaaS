<?php
declare(strict_types=1);

/* Acceptance checks for the public B2B pricing page (/business/pricing) — Task 03-C,
 * extended for the Task 04 pricing calculator.
 *
 * The page is rendered from its real view (no browser, no HTTP). Every
 * commercial figure printed on the page must equal the value produced by the
 * pricing rules (src/b2b_pricing.php), every link must resolve to a real route
 * or an in-page anchor, checkout must stay absent, the calculator form is wired
 * to the read-only /api/pricing/quote endpoint, and the route/SEO/breadcrumb/
 * asset wiring must exist. The view adds no token and ships no inline script.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('BUSINESS_DB') ?: '/tmp/nv-b2b-pricing-page/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$GLOBALS['me']=null;
$GLOBALS['path']='';

$html=render(static fn()=>page_b2b_pricing());
$css=(string)file_get_contents(ROOT.'/public/assets/business.css');
$landing=(string)file_get_contents(ROOT.'/public/assets/landing.css');
$typography=(string)file_get_contents(ROOT.'/public/assets/typography.css');
$base=(string)file_get_contents(ROOT.'/public/assets/style.css');
$views=(string)file_get_contents(ROOT.'/src/views.php');
$router=(string)file_get_contents(ROOT.'/src/router.php');
$seo=(string)file_get_contents(ROOT.'/src/seo.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
$source=(string)file_get_contents(ROOT.'/src/b2b_pricing_views.php');

$free=b2b_pricing_quote('free');
$pro=b2b_pricing_quote('pro');
$plans=b2b_pricing_plans();
$periods=b2b_pricing_billing_periods();
$storage=b2b_pricing_storage_packages();
$excluded=b2b_pricing_excluded_features();

echo "\nthe page is one coherent, labelled document\n";
{
    ok(str_starts_with($html,'<main class="lp biz bz-price">')&&str_ends_with($html,'</main>'),'the page renders inside the landing/business shell with its own scope class');
    ok(substr_count($html,'<section ')==7,'seven sections: hero, plans, capacity, calculator, billing, excluded, closing band');
    ok(substr_count($html,'<h1')===1,'exactly one h1');
    ok(preg_match('~<h1 class="lp-hero__title" id="bz-price-title"~',$html)===1,'the h1 is the hero title');
    ok(strpos($html,'<h1')<strpos($html,'<h2'),'h1 comes before the first h2');
    foreach (['plans','capacity','calculator','billing','excluded','start'] as $id) ok(str_contains($html,'id="'.$id.'"'),'section #'.$id.' exists');
    preg_match_all('~<section [^>]*aria-labelledby="([^"]+)"~',$html,$m);
    ok(count($m[1])===7,'every section is labelled by a heading');
    $missing=0;
    foreach ($m[1] as $labelId) if (!str_contains($html,'id="'.$labelId.'"')) $missing++;
    ok($missing===0,'every aria-labelledby target exists');
    $ids=[];
    preg_match_all('~ id="([^"]+)"~',$html,$idMatches);
    $dupes=array_filter(array_count_values($idMatches[1]),fn($n)=>$n>1);
    ok($dupes===[],'no duplicate id in the document');
}

echo "\nevery printed price equals the approved commercial rules\n";
{
    $printed=[];
    preg_match_all('~[۰-۹٬]+ تومان~u',$html,$amounts);
    foreach ($amounts[0] as $token) $printed[$token]=true;
    ok($printed!==[],'the page prints Toman figures');

    $allowed=[];
    $allow=static function (int $amount) use (&$allowed): void { $allowed[plan_toman($amount)]=true; };
    $allow((int)$free['monthly_toman']);
    $allow((int)$pro['monthly_toman']);
    $allow((int)$plans['pro']['extra_employee_monthly_toman']);
    $allow((int)$plans['pro']['extra_manager_monthly_toman']);
    foreach ($storage as $gb=>$amount) if ($gb!==1) $allow((int)$amount);
    foreach ($periods as $key=>$period) {
        $quote=b2b_pricing_quote('pro',['billing_period'=>$key]);
        $allow((int)$quote['subtotal_toman']);
        if ((int)$quote['discount_toman']>0) $allow((int)$quote['discount_toman']);
        $allow((int)$quote['payable_toman']);
        $allow((int)$quote['monthly_equivalent_toman']);
    }
    $bad=array_keys(array_filter($printed,fn($k)=>!isset($allowed[$k]),ARRAY_FILTER_USE_KEY));
    ok($bad===[],'every Toman amount on the page comes from b2b_pricing_quote() or the plan catalogue'.($bad?': '.implode(', ',$bad):''));

    ok(substr_count($html,h(plan_toman((int)$free['monthly_toman'])))>=1,'the Free monthly price is the Free quote');
    ok(substr_count($html,h(plan_toman((int)$pro['monthly_toman'])))>=1,'the Pro monthly price is the Pro base quote');
    foreach ($periods as $key=>$period) {
        $quote=b2b_pricing_quote('pro',['billing_period'=>$key]);
        $name=['monthly'=>'ماهانه','quarterly'=>'سه‌ماهه','annual'=>'سالانه'][$key];
        ok(str_contains($html,'<h3>'.$name.'</h3>'),'the '.$key.' period card exists');
        ok(str_contains($html,h(plan_toman((int)$quote['subtotal_toman']))),'the '.$key.' subtotal matches the quote');
        ok(str_contains($html,h(plan_toman((int)$quote['payable_toman']))),'the '.$key.' payable matches the quote');
        ok(str_contains($html,h(plan_toman((int)$quote['monthly_equivalent_toman']))),'the '.$key.' monthly equivalent matches the quote');
        if ((int)$period['discount_percent']>0) {
            ok(str_contains($html,h(plan_toman((int)$quote['discount_toman']))),'the '.$key.' discount amount matches the quote');
            ok(str_contains($html,plan_number((int)$period['discount_percent']).'٪ تخفیف'),'the '.$key.' discount percent matches the rules');
        } else {
            ok(str_contains($html,'بدون تخفیف'),'monthly is shown without a discount');
        }
    }
    ok(substr_count($html,'class="bz-price-period"')===3,'exactly three billing-period cards');
    ok(substr_count($html,'class="bz-plans__table"')===3,'exactly three capacity/add-on/storage tables');
}

echo "\ncapacities, add-ons and exclusions read the same rules\n";
{
    ok(str_contains($html,plan_number((int)$free['included_employees']).' کارمند'),'the Free employee capacity is printed');
    ok(str_contains($html,b2b_price_bytes_to_size((int)$free['storage_bytes'])),'the Free storage size is printed from the quote');
    ok(str_contains($html,b2b_price_count((int)$free['code_execution_limit'])),'the Free code-execution limit is printed');
    ok(str_contains($html,b2b_price_count((int)$pro['code_execution_limit'])),'the Pro code-execution limit is printed');
    ok(str_contains($html,plan_number((int)$pro['included_employees']).' کارمند')&&str_contains($html,plan_number((int)$pro['included_managers']).' مدیر'),'the Pro included employees and managers are printed');
    ok(str_contains($html,plan_toman((int)$plans['pro']['extra_employee_monthly_toman']).' در ماه'),'the extra-employee monthly price matches the catalogue');
    ok(str_contains($html,plan_toman((int)$plans['pro']['extra_manager_monthly_toman']).' در ماه'),'the extra-manager monthly price matches the catalogue');
    ok(str_contains($html,plan_number((int)$plans['pro']['max_employees'])),'the employee ceiling is printed');
    ok(str_contains($html,plan_number((int)$plans['pro']['max_managers'])),'the manager ceiling is printed');
    foreach ($storage as $gb=>$amount) {
        ok(str_contains($html,plan_number((int)$gb).' گیگابایت'),'the '.$gb.' GB storage option exists');
        if ($gb===1) ok(str_contains($html,'شامل ظرفیت پایهٔ پلن پرو'),'the included 1 GB storage is marked as included, not priced');
        else ok(str_contains($html,h(plan_toman((int)$amount)).' در ماه'),'the '.$gb.' GB storage price matches the packages');
    }
    ok(in_array('ai_tutor',$excluded,true)&&str_contains($html,'دستیار هوش مصنوعی (AI Tutor)'),'AI Tutor is listed as excluded');
    ok(in_array('ai_debugger',$excluded,true)&&str_contains($html,'اشکال‌زن کد (AI Debugger)'),'AI Debugger is listed as excluded');
    ok(substr_count($html,'class="bz-price-excluded__list"')===1&&substr_count($html,'<li>',strpos($html,'bz-price-excluded__list'))>0,'the excluded features render as a list');
}

echo "\nthe page carries only the pricing calculator, no checkout\n";
{
    ok(substr_count($html,'<form ')==1&&str_contains($html,'data-bz-calc-form'),'exactly one form: the pricing calculator');
    ok(!str_contains($html,'<select')&&!str_contains($html,'<button'),'no capacity select or checkout button exists');
    ok(str_contains($html,'action="/api/pricing/quote"')&&str_contains($html,'method="get"'),'the calculator submits to the read-only quote endpoint');
    ok(str_contains($html,'name="employees"')&&str_contains($html,'name="managers"'),'employee and manager number inputs exist');
    ok(preg_match('~name="employees"[^>]*min="'.(int)$plans['pro']['min_employees'].'"[^>]*max="'.(int)$plans['pro']['max_employees'].'"~',$html)===1,'the employee input limits come from the plan catalogue');
    ok(preg_match('~name="managers"[^>]*min="'.(int)$plans['pro']['min_managers'].'"[^>]*max="'.(int)$plans['pro']['max_managers'].'"~',$html)===1,'the manager input limits come from the plan catalogue');
    foreach ($storage as $gb=>$amount) ok(str_contains($html,'name="storage_gb" value="'.$gb.'"'),'the '.$gb.' GB storage radio exists');
    foreach (array_keys($periods) as $key) ok(str_contains($html,'name="billing_period" value="'.$key.'"'),'the '.$key.' period radio exists');
    $calcHtml=substr($html,(int)strpos($html,'id="calculator"'));
    ok(str_contains($calcHtml,'data-bz-calc-out="payable"'),'the calculator renders a payable figure');
    ok(str_contains($calcHtml,'data-bz-calc-out="monthly_equivalent"'),'the calculator renders a monthly-equivalent figure');
    ok(str_contains($calcHtml,'data-bz-calc-alert'),'the calculator has an error alert slot');
    ok(!str_contains($html,'<script'),'the view ships no inline script');
    ok(!str_contains($html,'role="tablist"')&&!str_contains($html,'aria-controls='),'the page has no tab panels');
    ok(!str_contains($html,'/checkout')&&!str_contains($html,'/cart')&&!str_contains($html,'/payment'),'no checkout, cart or payment route is linked');
    ok(!str_contains($html,'href="#"')&&!str_contains($html,'javascript:'),'no dead links');
    preg_match_all('~href="([^"]*)"~',$html,$links);
    $allowedLinks=['#plans','/contact','/business#plans'];
    $bad=array_values(array_diff(array_unique($links[1]),$allowedLinks));
    ok($bad===[],'every link is a real route or an in-page anchor'.($bad?': '.implode(', ',$bad):''));
    ok(substr_count($html,'href="/contact"')>=4,'the contact form is the only conversion route');
    ok(str_contains($html,'href="#plans"'),'hero CTA anchor #plans exists');
    ok(!str_contains($html,'<img'),'no stock image is used');
    ok(preg_match('~\b(q|db)\s*\(~',$source)===0,'the view reads no database row; every figure comes from the pricing rules');
    ok(!str_contains($source,'b2b_pricing_validate_selection'),'the view does not duplicate input validation');
    ok(!str_contains($source,'750000')&&!str_contains($source,'1100000')&&!str_contains($source,'550000')&&!str_contains($source,'1250000')&&!str_contains($source,'2300000'),'the view repeats no price rule; every amount is read from the engine');
}

echo "\nroute, assets, SEO, breadcrumb and bootstrap are wired\n";
{
    ok(str_contains($router,"if (\$path==='business/pricing')"),'the /business/pricing route exists');
    ok(str_contains($router,'page_b2b_pricing()'),'the route renders the pricing view');
    ok(str_contains($app,"require_once __DIR__.'/b2b_pricing_views.php'"),'app.php loads the pricing view');

    $assetLine='';
    foreach (explode("\n",$views) as $line) if (str_contains($line,"if (\$path==='business/pricing')")) $assetLine=$line;
    ok($assetLine!=='', 'views.php has an asset line for the pricing page');
    ok(str_contains($assetLine,'/assets/landing.css?v=')&&str_contains($assetLine,'/assets/business.css?v='),'the pricing page loads landing.css and business.css');
    ok(str_contains($assetLine,"\$assetVer('landing.css')")&&str_contains($assetLine,"\$assetVer('business.css')"),'both assets key their version on the file mtime');
    ok(!str_contains($assetLine,'business.js'),'the pricing page does not load business.js');
    ok(str_contains($assetLine,'/assets/business-pricing.js?v=')&&str_contains($assetLine,"\$assetVer('business-pricing.js')"),'the pricing page loads the calculator script keyed on its mtime');
    ok(str_contains($router,"if (\$path==='api/pricing/quote')"),'the read-only quote endpoint route exists');
    ok(str_contains($app,"require_once __DIR__.'/b2b_pricing_api.php'"),'app.php loads the calculator quote module');

    ok(seo_public_path('business/pricing'),'the pricing page is indexable');
    ok(in_array('business/pricing',seo_routes(),true),'the pricing page is in the sitemap');
    $trail=breadcrumb_trail('business/pricing');
    ok(count($trail)===3,'the breadcrumb trail has three crumbs');
    ok(($trail[1]['href'] ?? null)==='business','the middle crumb links back to the Business page');
    ok(str_contains((string)end($trail)['label'],'قیمت‌گذاری'),'the last crumb names the pricing page');
}

echo "\nstyles reuse the existing Design System\n";
{
    $pos=strpos($css,'Public B2B pricing page (/business/pricing)');
    ok($pos!==false,'the page-local CSS block is present');
    $block=$pos===false ? '' : substr($css,$pos);
    ok(!str_contains($block,':root'),'no new :root token layer is declared');
    ok(!str_contains($block,'!important'),'no rule is forced with !important');
    ok(preg_match('~(^|\s)--[a-z0-9-]+\s*:~i',$block)===0,'the block defines no new custom property');
    ok(!str_contains($block,'@font-face'),'no new font is introduced');
    preg_match_all('~var\((--[a-z0-9-]+)\)~i',$block,$used);
    $unknown=[];
    foreach (array_unique($used[1]) as $token) {
        if (!str_contains($landing,$token.':')&&!str_contains($css,$token.':')&&!str_contains($typography,$token.':')&&!str_contains($base,$token.':')) $unknown[]=$token;
    }
    ok($unknown===[],'every variable used by the block exists in landing.css or business.css'.($unknown?': '.implode(', ',$unknown):''));

    foreach (['lp-plan','lp-plan--featured','lp__btn lp__btn--primary','lp__btn lp__btn--ghost','lp__section--tinted','lp__section--dark','lp__head lp__head--center','lp__title','lp__lede','lp-hero','bz-hero__grid','bz-frame','bz-final','bz-plans__table','bz-plans__shell','bz-plans__scroll','bz-plans__pro'] as $component) {
        ok(str_contains($html,$component),'reuses the existing component '.$component);
    }
    ok(substr_count($html,'<article class="lp-plan"')===1&&substr_count($html,'<article class="lp-plan lp-plan--featured"')===1,'both plan cards use the shared .lp-plan component');
    ok(!str_contains($html,'<style'),'the view adds no inline style block');
    ok(preg_match('~<[^>]+\sstyle="~',$html)===0,'no inline style attribute is written');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
