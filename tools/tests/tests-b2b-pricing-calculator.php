<?php
declare(strict_types=1);

/* Acceptance checks for the Task 04 interactive organization pricing
 * calculator (/business/pricing #calculator and GET /api/pricing/quote).
 *
 * No browser and no HTTP: the pure response builder and the rendered view are
 * exercised directly. Every figure the endpoint returns must equal the value
 * produced by the pricing engine (src/b2b_pricing.php); invalid selections
 * must be refused with the engine's field codes and never carry a price; the
 * view must render the calculator from the engine's default quote; and the
 * script and styles must carry no price rule of their own.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('BUSINESS_DB') ?: '/tmp/nv-b2b-pricing-calculator/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$GLOBALS['me']=null;
$GLOBALS['path']='';

$js=(string)file_get_contents(ROOT.'/public/assets/business-pricing.js');
$css=(string)file_get_contents(ROOT.'/public/assets/business.css');
$html=render(static fn()=>page_b2b_pricing());

echo "\nthe quote endpoint returns the engine's quote for valid selections\n";
{
    $cases=[
        ['employees'=>'6','managers'=>'1','storage_gb'=>'1','billing_period'=>'monthly'],
        ['employees'=>'7','managers'=>'2','storage_gb'=>'2','billing_period'=>'monthly'],
        ['employees'=>'20','managers'=>'4','storage_gb'=>'5','billing_period'=>'quarterly'],
        ['employees'=>'100','managers'=>'10','storage_gb'=>'10','billing_period'=>'annual'],
        ['employees'=>'10','managers'=>'1','storage_gb'=>'1','billing_period'=>'annual'],
        ['employees'=>'6','managers'=>'1','storage_gb'=>'10','billing_period'=>'monthly'],
    ];
    foreach ($cases as $query) {
        $label=$query['employees'].' employees / '.$query['managers'].' managers / '.$query['storage_gb'].' GB / '.$query['billing_period'];
        [$status,$body]=b2b_pricing_quote_response($query);
        $expected=b2b_pricing_quote('pro',[
            'employees'=>(int)$query['employees'],
            'managers'=>(int)$query['managers'],
            'storage_gb'=>(int)$query['storage_gb'],
            'billing_period'=>$query['billing_period'],
        ]);
        ok($status===200&&($body['ok']??null)===true,'status 200 and ok=true for '.$label);
        $same=true;
        foreach (['months','employees','managers','storage_gb','included_employees','included_managers','extra_employees','extra_managers','monthly_toman','subtotal_toman','discount_percent','discount_toman','payable_toman','monthly_equivalent_toman'] as $key) {
            if (($body['quote'][$key]??null)!==$expected[$key]) $same=false;
        }
        ok($same,'every scalar quote figure matches b2b_pricing_quote() for '.$label);
        ok(($body['quote']['monthly_breakdown']??null)===$expected['monthly_breakdown'],'monthly_breakdown matches the engine for '.$label);
        ok(is_array($body['quote']??null)&&!array_key_exists('payable_rial',$body['quote']),'the payload omits the rial duplicate for '.$label);
    }

    [$status,$body]=b2b_pricing_quote_response([]);
    $base=b2b_pricing_quote('pro');
    ok($status===200&&($body['quote']['payable_toman']??null)===$base['payable_toman'],'an empty query prices the base Pro plan from the engine');

    [$status,$body]=b2b_pricing_quote_response(['employees'=>'7','managers'=>'2','storage_gb'=>'2','billing_period'=>'annual']);
    ok(($body['quote']['monthly_toman']??null)===8399000,'7 employees, 2 managers, 2 GB costs 8,399,000 a month');
    ok(($body['quote']['subtotal_toman']??null)===100788000,'the annual subtotal is 12 monthly payments');
    ok(($body['quote']['discount_toman']??null)===10078800,'the annual discount is 10% of the subtotal');
    ok(($body['quote']['payable_toman']??null)===90709200,'the annual payable is the discounted amount');
    ok(($body['quote']['monthly_equivalent_toman']??null)===7559100,'the monthly equivalent spreads the payable over 12 months');
}

echo "\ninvalid selections are refused with the engine's field codes\n";
{
    $invalid=[
        ['employees'=>'5','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'101','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'0','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>' ','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'abc','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'7.5','field'=>'employees','code'=>'invalid_employees'],
        ['employees'=>'-1','field'=>'employees','code'=>'invalid_employees'],
        ['managers'=>'0','field'=>'managers','code'=>'invalid_managers'],
        ['managers'=>'11','field'=>'managers','code'=>'invalid_managers'],
        ['managers'=>'x','field'=>'managers','code'=>'invalid_managers'],
        ['storage_gb'=>'3','field'=>'storage_gb','code'=>'invalid_storage_package'],
        ['storage_gb'=>'0','field'=>'storage_gb','code'=>'invalid_storage_package'],
        ['storage_gb'=>'1gb','field'=>'storage_gb','code'=>'invalid_storage_package'],
        ['billing_period'=>'weekly','field'=>'billing_period','code'=>'unknown_billing_period'],
        ['billing_period'=>'','field'=>'billing_period','code'=>'unknown_billing_period'],
    ];
    foreach ($invalid as $case) {
        $query=$case;
        unset($query['field'],$query['code']);
        [$status,$body]=b2b_pricing_quote_response($query);
        $label=key($query).'='.var_export(reset($query),true);
        ok($status===422&&($body['ok']??null)===false,'status 422 and ok=false for '.$label);
        ok(($body['error']['code']??null)==='invalid_selection','error code invalid_selection for '.$label);
        ok(($body['error']['fields'][$case['field']]??null)===$case['code'],'field '.$case['field'].' reports '.$case['code'].' for '.$label);
        ok(!array_key_exists('quote',$body),'no price is returned for '.$label);
    }

    [$status,$body]=b2b_pricing_quote_response(['employees'=>'5','managers'=>'11','storage_gb'=>'3','billing_period'=>'weekly']);
    $fields=$body['error']['fields']??[];
    ok($status===422&&count($fields)===4,'every invalid field is reported together');
    ok(($fields['employees']??'')==='invalid_employees'&&($fields['managers']??'')==='invalid_managers'&&($fields['storage_gb']??'')==='invalid_storage_package'&&($fields['billing_period']??'')==='unknown_billing_period','all four field codes are the engine codes');

    [$status,$body]=b2b_pricing_quote_response(['employees'=>'999999999999999999999','managers'=>'1','storage_gb'=>'1','billing_period'=>'monthly']);
    ok($status===422&&($body['error']['fields']['employees']??null)==='invalid_employees','an overlong integer is rejected, not cast');

    [$status,$body]=b2b_pricing_quote_response(['employees'=>['7'],'managers'=>'1','storage_gb'=>'1','billing_period'=>'monthly']);
    ok($status===422&&($body['error']['fields']['employees']??null)==='invalid_employees','a non-scalar query value is rejected without a fatal error');

    [$status,$body]=b2b_pricing_quote_response(['employees'=>'7','managers'=>'1','storage_gb'=>'1','billing_period'=>'monthly']);
    ok($status===200&&($body['quote']['extra_employees']??null)===1&&($body['quote']['monthly_breakdown']['extra_employees']['quantity']??null)===1&&($body['quote']['monthly_breakdown']['extra_employees']['unit_toman']??null)===750000&&($body['quote']['monthly_breakdown']['extra_employees']['amount_toman']??null)===750000,'the engine prices one extra employee at 750,000');
}

echo "\nthe page renders the calculator from the engine's default quote\n";
{
    ok(str_contains($html,'id="calculator"'),'the calculator section exists');
    $calc=substr($html,(int)strpos($html,'id="calculator"'));
    $calc=substr($calc,0,(int)strpos($calc,'</section>'));
    $base=b2b_pricing_quote('pro');
    $pro=b2b_pricing_plans()['pro'];
    ok(preg_match('~data-bz-calc-out="payable">'.preg_quote(h(plan_toman((int)$base['payable_toman'])),'~').'<~u',$calc)===1,'the rendered payable equals the default Pro quote');
    ok(preg_match('~data-bz-calc-out="monthly_equivalent">'.preg_quote(h(plan_toman((int)$base['monthly_equivalent_toman'])),'~').'<~u',$calc)===1,'the rendered monthly equivalent equals the default Pro quote');
    ok(preg_match('~data-bz-calc-out="subtotal">'.preg_quote(h(plan_toman((int)$base['subtotal_toman'])),'~').'<~u',$calc)===1,'the rendered subtotal equals the default Pro quote');
    ok(preg_match('~data-bz-calc-out="base">'.preg_quote(h(plan_toman((int)$base['monthly_breakdown']['base']['amount_toman'])),'~').'<~u',$calc)===1,'the rendered base price equals the default Pro quote');
    ok(str_contains($calc,'data-bz-calc-out="extra_employees"')&&str_contains($calc,'data-bz-calc-out="extra_managers"')&&str_contains($calc,'data-bz-calc-out="storage"')&&str_contains($calc,'data-bz-calc-out="discount"'),'every breakdown row has an output slot');
    ok(str_contains($calc,'value="'.(int)$base['employees'].'"')&&str_contains($calc,'value="'.(int)$base['managers'].'"'),'the number inputs start at the plan included capacity');
    ok(str_contains($calc,'min="'.(int)$pro['min_employees'].'"')&&str_contains($calc,'max="'.(int)$pro['max_employees'].'"'),'the employee input carries the plan limits');
    ok(str_contains($calc,'min="'.(int)$pro['min_managers'].'"')&&str_contains($calc,'max="'.(int)$pro['max_managers'].'"'),'the manager input carries the plan limits');
    foreach (b2b_pricing_storage_packages() as $gb=>$amount) ok(str_contains($calc,'name="storage_gb" value="'.$gb.'"'),'storage radio '.$gb.' GB is rendered');
    foreach (b2b_pricing_billing_periods() as $key=>$period) ok(str_contains($calc,'name="billing_period" value="'.$key.'"'),'period radio '.$key.' is rendered');
    ok(str_contains($calc,'value="monthly" data-bz-calc-input data-bz-calc-period-label="ماهانه" checked'),'the monthly period is selected by default');
    ok(str_contains($calc,'data-bz-calc-error="employees"')&&str_contains($calc,'data-bz-calc-error="managers"'),'error slots exist for the number inputs');
    ok(str_contains($calc,'aria-describedby="bz-calc-employees-hint bz-calc-employees-error"')&&str_contains($calc,'aria-describedby="bz-calc-managers-hint bz-calc-managers-error"'),'inputs point to their hint and error text');
    ok(str_contains($calc,'role="alert"')&&str_contains($calc,'aria-live="polite"'),'errors and the total are announced to assistive technology');
    ok(!preg_match('~<[^>]+\sstyle="~',$calc),'the calculator adds no inline style');
}

echo "\nthe calculator script only transports and prints\n";
{
    ok(str_contains($js,'[data-bz-calc-form]'),'the script binds to the calculator form');
    ok(str_contains($js,'/api/pricing/quote')||str_contains($js,'form.getAttribute("action")'),'the script calls the quote endpoint');
    ok(str_contains($js,'AbortController')&&str_contains($js,'abort'),'stale requests are aborted');
    ok(str_contains($js,'textContent')&&!str_contains($js,'innerHTML'),'outputs are written with textContent only');
    ok(!str_contains($js,'5999000')&&!str_contains($js,'750000')&&!str_contains($js,'1100000')&&!str_contains($js,'550000')&&!str_contains($js,'1250000')&&!str_contains($js,'2300000'),'the script carries no plan price constant');
    ok(!preg_match('~\b(0\.05|0\.10?|0\.9)\b~',$js),'the script carries no discount factor');
    ok(!str_contains($js,'invalid_employees')&&!str_contains($js,'invalid_managers')&&!str_contains($js,'invalid_storage_package')&&!str_contains($js,'unknown_billing_period'),'the script checks no engine error code of its own');
    ok(str_contains($js,'data-bz-calc-out')||str_contains($js,'[data-bz-calc-out]'),'the script updates the output slots by their data attribute');
    ok(str_contains($js,'—'),'an unconfirmed amount is replaced with a dash');
    ok(str_contains($js,'"use strict"'),'the script runs in strict mode');
}

echo "\nthe calculator styles reuse the Design System tokens\n";
{
    $pos=strpos($css,'Calculator (#calculator on /business/pricing)');
    ok($pos!==false,'the calculator CSS block is present');
    $block=$pos===false ? '' : substr($css,$pos);
    ok(str_contains($block,'.bz-calc__grid'),'the calculator grid is styled');
    ok(str_contains($block,'.bz-calc__option:has(input:checked)'),'the selected option is highlighted');
    ok(str_contains($block,'.bz-calc__error')&&str_contains($block,'var(--err)'),'input errors use the error token');
    ok(str_contains($block,'.bz-calc__alert'),'the calculator alert is styled');
    ok(preg_match('~@media \(max-width: 960px\) \{(?:(?!@media).)*?\.bz-calc__grid(?:(?!@media).)*?~s',$block)===1,'the calculator stacks on tablet widths');
    ok(preg_match('~@media \(max-width: 560px\) \{(?:(?!@media).)*?\.bz-calc__options(?:(?!@media).)*?~s',$block)===1,'the option list is single-column on phones');
    ok(!str_contains($block,'!important')&&!str_contains($block,':root')&&!str_contains($block,'@font-face'),'the calculator adds no token layer, font or forced rule');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
