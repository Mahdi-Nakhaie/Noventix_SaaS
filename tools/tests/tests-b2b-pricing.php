<?php
declare(strict_types=1);

/* Acceptance checks for the Task 03 commercial pricing rules.
 *
 * Pure checks against the approved values: the plan catalogue, seat add-ons,
 * storage packages, billing-period discounts, the excluded features and the
 * quote arithmetic (integer Toman, Rial = Toman × 10). No database is used.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require_once ROOT.'/src/b2b_pricing.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function same($got,$want,string $l): void { ok($got===$want,$l.($got===$want ? '' : ' (got '.var_export($got,true).', expected '.var_export($want,true).')')); }

function quote_error_code(string $plan,array $selection): ?string {
    try { b2b_pricing_quote($plan,$selection); return null; }
    catch (B2BPricingError $e) { return implode(',',array_keys($e->fields)); }
}

echo "the approved plan catalogue\n";
{
    $plans=b2b_pricing_plans();
    same(array_keys($plans),['free','pro'],'exactly the free and pro plans are priced');
    $free=$plans['free'];
    same($free['monthly_price_toman'],0,'free costs nothing');
    same($free['included_employees'],3,'free includes 3 employees');
    same($free['max_employees'],3,'free cannot add employees');
    same($free['included_managers'],0,'free includes no managers');
    same($free['included_storage_bytes'],200*1048576,'free includes 200 MB of storage');
    same($free['code_execution_limit'],50,'free allows 50 code executions per 3 hours');
    same($free['code_execution_window_minutes'],180,'free execution window is 3 hours');

    $pro=$plans['pro'];
    same($pro['monthly_price_toman'],5999000,'Pro Base costs 5,999,000 Toman/month');
    same($pro['included_employees'],6,'Pro Base includes 6 employees');
    same($pro['included_managers'],1,'Pro Base includes 1 manager');
    same($pro['included_storage_bytes'],1073741824,'Pro Base includes 1 GB of storage');
    same($pro['code_execution_limit'],2000,'Pro allows 2,000 code executions per 3 hours');
    same($pro['code_execution_window_minutes'],180,'Pro execution window is 3 hours');
    same($pro['extra_employee_monthly_toman'],750000,'extra employee costs 750,000 Toman/month');
    same($pro['extra_manager_monthly_toman'],1100000,'extra manager costs 1,100,000 Toman/month');
    same($pro['max_employees'],100,'maximum capacity is 100 employees');
    same($pro['max_managers'],10,'maximum capacity is 10 managers');
    same($pro['min_employees'],6,'a Pro configuration starts at the 6 included employees');
    same($pro['min_managers'],1,'a Pro configuration starts at the 1 included manager');
}

echo "\nstorage packages\n";
{
    same(b2b_pricing_storage_packages(),[1=>0,2=>550000,5=>1250000,10=>2300000],'1 GB is included; 2/5/10 GB cost 550,000 / 1,250,000 / 2,300,000 Toman');
}

echo "\nbilling periods\n";
{
    same(b2b_pricing_billing_periods(),[
        'monthly'=>['months'=>1,'discount_percent'=>0],
        'quarterly'=>['months'=>3,'discount_percent'=>5],
        'annual'=>['months'=>12,'discount_percent'=>10],
    ],'monthly 0%, quarterly 5% (3 months), annual 10% (12 months)');
}

echo "\nexcluded features\n";
{
    $excluded=b2b_pricing_excluded_features();
    ok(in_array('ai_tutor',$excluded,true),'AI Tutor is excluded');
    ok(in_array('ai_debugger',$excluded,true),'AI Debugger is excluded');
}

echo "\nPro Base quote\n";
{
    $q=b2b_pricing_quote('pro');
    same($q['monthly_toman'],5999000,'the default Pro quote is the 5,999,000 base');
    same($q['billing_period'],'monthly','monthly is the default billing period');
    same($q['months'],1,'monthly covers one month');
    same($q['employees'],6,'default selection uses the 6 included employees');
    same($q['managers'],1,'default selection uses the 1 included manager');
    same($q['storage_gb'],1,'default selection uses the 1 GB allowance');
    same($q['storage_bytes'],1073741824,'the quoted storage is 1 GB in bytes');
    same($q['extra_employees'],0,'the base includes no paid extra employee');
    same($q['extra_managers'],0,'the base includes no paid extra manager');
    same($q['discount_percent'],0,'monthly has no discount');
    same($q['discount_toman'],0,'monthly discount is zero');
    same($q['subtotal_toman'],5999000,'the monthly subtotal equals the base');
    same($q['payable_toman'],5999000,'the payable amount equals the base');
    same($q['payable_rial'],59990000,'Rial is Toman times ten');
    same($q['monthly_equivalent_toman'],5999000,'monthly equivalent equals the base');
    same($q['code_execution_limit'],2000,'the quote carries the 2,000 execution limit');
}

echo "\nseat add-ons\n";
{
    $q=b2b_pricing_quote('pro',['employees'=>10,'managers'=>2]);
    same($q['extra_employees'],4,'10 employees means 4 extra employees');
    same($q['extra_managers'],1,'2 managers means 1 extra manager');
    same($q['monthly_breakdown']['extra_employees']['unit_toman'],750000,'extra employee unit price is 750,000');
    same($q['monthly_breakdown']['extra_employees']['amount_toman'],3000000,'4 extra employees cost 3,000,000');
    same($q['monthly_breakdown']['extra_managers']['unit_toman'],1100000,'extra manager unit price is 1,100,000');
    same($q['monthly_breakdown']['extra_managers']['amount_toman'],1100000,'1 extra manager costs 1,100,000');
    same($q['monthly_toman'],5999000+3000000+1100000,'the monthly total adds base and both add-ons');

    $max=b2b_pricing_quote('pro',['employees'=>100,'managers'=>10,'storage_gb'=>10]);
    same($max['extra_employees'],94,'100 employees is 94 extra');
    same($max['extra_managers'],9,'10 managers is 9 extra');
    same($max['monthly_toman'],5999000+94*750000+9*1100000+2300000,'the maximum configuration prices correctly');
}

echo "\nstorage packages in a quote\n";
{
    $q=b2b_pricing_quote('pro',['storage_gb'=>5]);
    same($q['monthly_breakdown']['storage']['amount_toman'],1250000,'the 5 GB package adds 1,250,000');
    same($q['storage_bytes'],5*1073741824,'the quoted storage is 5 GB in bytes');
    same($q['monthly_toman'],5999000+1250000,'the monthly total adds base and the storage package');

    $q2=b2b_pricing_quote('pro',['storage_gb'=>2]);
    same($q2['monthly_breakdown']['storage']['amount_toman'],550000,'the 2 GB package adds 550,000');
    $q10=b2b_pricing_quote('pro',['storage_gb'=>10]);
    same($q10['monthly_breakdown']['storage']['amount_toman'],2300000,'the 10 GB package adds 2,300,000');
    $q1=b2b_pricing_quote('pro',['storage_gb'=>1]);
    same($q1['monthly_breakdown']['storage']['amount_toman'],0,'the included 1 GB adds nothing');
}

echo "\nbilling-period discounts\n";
{
    $quarterly=b2b_pricing_quote('pro',['billing_period'=>'quarterly']);
    same($quarterly['months'],3,'quarterly covers three months');
    same($quarterly['subtotal_toman'],5999000*3,'quarterly subtotal is three monthly bases');
    same($quarterly['discount_percent'],5,'quarterly discount is 5%');
    same($quarterly['discount_toman'],899850,'quarterly discount on the base is 899,850');
    same($quarterly['payable_toman'],5999000*3-899850,'quarterly payable subtracts the discount');
    same($quarterly['payable_rial'],(5999000*3-899850)*10,'quarterly Rial is payable Toman times ten');
    same($quarterly['monthly_equivalent_toman'],5699050,'quarterly monthly equivalent is exact');

    $annual=b2b_pricing_quote('pro',['billing_period'=>'annual']);
    same($annual['months'],12,'annual covers twelve months');
    same($annual['subtotal_toman'],5999000*12,'annual subtotal is twelve monthly bases');
    same($annual['discount_percent'],10,'annual discount is 10%');
    same($annual['discount_toman'],7198800,'annual discount on the base is 7,198,800');
    same($annual['payable_toman'],5999000*12-7198800,'annual payable subtracts the discount');
    same($annual['monthly_equivalent_toman'],5399100,'annual monthly equivalent is exact');

    // A full configuration across one year: the discount applies to the whole
    // subtotal (base + add-ons + storage), not only to the base price.
    $full=b2b_pricing_quote('pro',['employees'=>10,'managers'=>2,'storage_gb'=>5,'billing_period'=>'quarterly']);
    $monthly=5999000+4*750000+1*1100000+1250000;
    same($full['monthly_toman'],$monthly,'full configuration monthly total is 11,349,000');
    same($full['subtotal_toman'],$monthly*3,'full configuration quarterly subtotal is 34,047,000');
    same($full['discount_toman'],1702350,'full configuration quarterly discount is 1,702,350');
    same($full['payable_toman'],34047000-1702350,'full configuration quarterly payable is 32,344,650');
    same($full['payable_rial'],323446500,'full configuration quarterly Rial is 323,446,500');
}

echo "\nfree plan quote\n";
{
    $q=b2b_pricing_quote('free');
    same($q['monthly_toman'],0,'free prices to zero');
    same($q['payable_toman'],0,'free payable is zero');
    same($q['payable_rial'],0,'free Rial payable is zero');
    same($q['storage_bytes'],200*1048576,'free storage stays 200 MB');
    same($q['code_execution_limit'],50,'free keeps the 50 execution limit');
    $q2=b2b_pricing_quote('free',['employees'=>2,'billing_period'=>'annual']);
    same($q2['employees'],2,'free accepts fewer than its 3 employees');
    same($q2['payable_toman'],0,'a free annual quote is still zero');
}

echo "\ninvalid selections are rejected with stable field codes\n";
{
    same(quote_error_code('pro',['employees'=>5]),'employees','fewer than the 6 included employees is rejected');
    same(quote_error_code('pro',['employees'=>101]),'employees','more than 100 employees is rejected');
    same(quote_error_code('pro',['employees'=>'10']),'employees','a non-integer employee count is rejected');
    same(quote_error_code('pro',['managers'=>0]),'managers','fewer than the 1 included manager is rejected');
    same(quote_error_code('pro',['managers'=>11]),'managers','more than 10 managers is rejected');
    same(quote_error_code('pro',['storage_gb'=>3]),'storage_gb','a storage size that is not a package is rejected');
    same(quote_error_code('pro',['storage_gb'=>0]),'storage_gb','0 GB is not a Pro package');
    same(quote_error_code('pro',['billing_period'=>'weekly']),'billing_period','an unknown billing period is rejected');
    same(quote_error_code('free',['employees'=>4]),'employees','free cannot exceed 3 employees');
    same(quote_error_code('free',['managers'=>1]),'managers','free includes no managers');
    same(quote_error_code('free',['storage_gb'=>2]),'storage_gb','free cannot buy a storage package');
    same(quote_error_code('enterprise',[]),'plan_key','an unknown plan is rejected');

    try {
        b2b_pricing_quote('pro',['employees'=>101,'managers'=>11]);
        ok(false,'an invalid quote throws B2BPricingError');
    } catch (B2BPricingError $e) {
        same(array_keys($e->fields),['employees','managers'],'the error carries every invalid field');
        ok($e instanceof InvalidArgumentException,'B2BPricingError is an InvalidArgumentException');
    }

    ok(b2b_pricing_validate_selection('pro',['employees'=>6,'managers'=>1,'storage_gb'=>1,'billing_period'=>'annual'])===[],
        'a valid selection has no validation errors');
}

echo "\nwiring\n";
{
    $app=(string)file_get_contents(ROOT.'/src/app.php');
    ok(str_contains($app,"require_once __DIR__.'/b2b_pricing.php'"),'app.php loads the pricing rules');
    $plans=(string)file_get_contents(ROOT.'/src/b2b_pricing.php');
    ok(str_contains($plans,'5999000')&&str_contains($plans,'750000')&&str_contains($plans,'1100000'),'the approved seat prices are in the module');
    ok(!str_contains($plans,'floatval')&&!str_contains($plans,'round(')&&!str_contains($plans,'float '),'the module uses integer arithmetic only');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
