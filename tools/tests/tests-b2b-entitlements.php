<?php
declare(strict_types=1);

/* Acceptance checks for the Task 03-B pricing → organization entitlement
 * mapping. Pure checks against the approved commercial values: the plan
 * catalogue defaults, the subscription capacity snapshot, the plan-row
 * consistency check and the excluded-feature guard. No database is used.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require_once ROOT.'/src/b2b_entitlements.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function same($got,$want,string $l): void { ok($got===$want,$l.($got===$want ? '' : ' (got '.var_export($got,true).', expected '.var_export($want,true).')')); }

function throws(string $class,callable $fn,string $l): void {
    try { $fn(); } catch (Throwable $e) { ok($e instanceof $class,$l); return; }
    ok(false,$l.' (nothing was thrown)');
}

echo "plan catalogue defaults\n";
{
    same(b2b_entitlement_plan_defaults('free'),[
        'employee_capacity'=>3,
        'manager_capacity'=>0,
        'storage_bytes'=>200*1048576,
        'code_execution_limit'=>50,
        'code_execution_window_minutes'=>180,
    ],'Free is fixed: 3 employees, 0 managers, 200 MB, 50 executions per 180 minutes');
    same(b2b_entitlement_plan_defaults('pro'),[
        'employee_capacity'=>null,
        'manager_capacity'=>null,
        'storage_bytes'=>null,
        'code_execution_limit'=>2000,
        'code_execution_window_minutes'=>180,
    ],'Pro capacities stay chosen at purchase (NULL); only the execution quota is fixed');
    throws(B2BPricingError::class,fn()=>b2b_entitlement_plan_defaults('gold'),'an unknown plan is refused');
}

echo "subscription capacity snapshot\n";
{
    $free=b2b_entitlement_subscription_capacities(b2b_pricing_quote('free'));
    same($free,[
        'plan_key'=>'free',
        'employee_capacity'=>3,
        'manager_capacity'=>0,
        'storage_bytes'=>200*1048576,
        'code_execution_limit'=>50,
        'code_execution_window_minutes'=>180,
    ],'a Free quote snapshots the approved Free capacities');

    $pro=b2b_entitlement_subscription_capacities(b2b_pricing_quote('pro'));
    same($pro,[
        'plan_key'=>'pro',
        'employee_capacity'=>6,
        'manager_capacity'=>1,
        'storage_bytes'=>1073741824,
        'code_execution_limit'=>2000,
        'code_execution_window_minutes'=>180,
    ],'a Pro Base quote snapshots 6 employees, 1 manager, 1 GB and 2,000 executions');

    $big=b2b_entitlement_subscription_capacities(b2b_pricing_quote('pro',[
        'employees'=>100,'managers'=>10,'storage_gb'=>10,'billing_period'=>'annual',
    ]));
    same($big['employee_capacity'],100,'the maximum 100 employees are snapshotted');
    same($big['manager_capacity'],10,'the maximum 10 managers are snapshotted');
    same($big['storage_bytes'],10*1073741824,'the 10 GB package is snapshotted');
    same($big['code_execution_limit'],2000,'the execution quota does not change with seats or storage');
    same($big['code_execution_window_minutes'],180,'the execution window stays 180 minutes');

    $two=b2b_entitlement_subscription_capacities(b2b_pricing_quote('pro',['storage_gb'=>2]));
    same($two['storage_bytes'],2*1073741824,'the 2 GB package is snapshotted');

    throws(B2BPricingError::class,fn()=>b2b_pricing_quote('pro',['employees'=>5]),'Pro below its 6 included employees is refused by the pricing module');
    throws(B2BPricingError::class,fn()=>b2b_pricing_quote('pro',['employees'=>101]),'Pro above 100 employees is refused by the pricing module');
    throws(B2BPricingError::class,fn()=>b2b_pricing_quote('pro',['managers'=>11]),'Pro above 10 managers is refused by the pricing module');
    throws(B2BPricingError::class,fn()=>b2b_pricing_quote('pro',['storage_gb'=>3]),'an unsupported storage package is refused by the pricing module');
    throws(InvalidArgumentException::class,fn()=>b2b_entitlement_subscription_capacities(['plan_key'=>'pro']),'an incomplete quote is refused');
    throws(B2BPricingError::class,fn()=>b2b_entitlement_subscription_capacities([
        'plan_key'=>'gold','employees'=>1,'managers'=>0,'storage_bytes'=>0,
        'code_execution_limit'=>1,'code_execution_window_minutes'=>180,
    ]),'a quote for an unknown plan is refused');
}

echo "plan row consistency\n";
{
    same(b2b_entitlement_plan_mismatches([
        'plan_key'=>'free','employee_capacity'=>3,'manager_capacity'=>0,
        'storage_bytes'=>0,'code_execution_limit'=>50,'code_execution_window_minutes'=>180,
    ]),['storage_bytes'],'the 048 Free placeholder (0 bytes) is reported as a storage mismatch');
    same(b2b_entitlement_plan_mismatches([
        'plan_key'=>'free','employee_capacity'=>3,'manager_capacity'=>0,
        'storage_bytes'=>200*1048576,'code_execution_limit'=>50,'code_execution_window_minutes'=>180,
    ]),[],'an aligned Free row has no mismatch');
    same(b2b_entitlement_plan_mismatches([
        'plan_key'=>'pro','employee_capacity'=>null,'manager_capacity'=>null,
        'storage_bytes'=>null,'code_execution_limit'=>2000,'code_execution_window_minutes'=>180,
    ]),[],'the 048 Pro row (NULL capacities) has no mismatch');
    same(b2b_entitlement_plan_mismatches([
        'plan_key'=>'pro','employee_capacity'=>null,'manager_capacity'=>null,
        'storage_bytes'=>null,'code_execution_limit'=>100,'code_execution_window_minutes'=>180,
    ]),['code_execution_limit'],'a Pro row with a wrong execution limit is reported');
    $freeWrong=b2b_entitlement_plan_mismatches([
        'plan_key'=>'free','employee_capacity'=>5,'manager_capacity'=>1,
        'storage_bytes'=>200*1048576,'code_execution_limit'=>50,'code_execution_window_minutes'=>180,
    ]);
    same($freeWrong,['employee_capacity','manager_capacity'],'Free capacity changes are reported as mismatches');
}

echo "excluded features\n";
{
    same(b2b_entitlement_feature_keys(['data_tools','ai_tutor','chart_tools','ai_debugger','automation']),
        ['automation','chart_tools','data_tools'],'AI Tutor and AI Debugger can never be enabled');
    same(b2b_entitlement_feature_keys([' data_tools ','data_tools','',null,42,'chart_tools']),
        ['chart_tools','data_tools'],'keys are trimmed, unique and non-strings are dropped');
    same(b2b_entitlement_feature_keys(['ai_tutor','ai_debugger']),[],'a list of only excluded features enables nothing');
    same(b2b_entitlement_feature_keys([]),[],'an empty list stays empty');
}

echo "\n$pass passed, $fail failed\n";
exit($fail===0 ? 0 : 1);
