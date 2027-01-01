<?php
declare(strict_types=1);

// Task 03-B — bridge between the B2B commercial pricing module and the
// organization plan / subscription / entitlement tables from migration 048.
//
// b2b_pricing_quote() remains the only commercial calculation. This file only
// translates its output into values the existing tables already store:
// organization_plans defaults, the capacity snapshot columns of
// organization_subscriptions and the feature switches of
// organization_entitlements. No pricing rule is repeated here, no second
// entitlement engine is introduced and nothing touches the database.

require_once __DIR__.'/b2b_pricing.php';

// organization_plans column values a plan starts with. Free is a fixed plan, so
// its capacities come from the pricing plan. Pro's capacities are chosen per
// purchase and copied onto the subscription from the quote, so the catalogue
// keeps them NULL as 048 documents; only the execution quota is fixed.
function b2b_entitlement_plan_defaults(string $planKey): array {
    $plans=b2b_pricing_plans();
    if (!isset($plans[$planKey])) throw new B2BPricingError(['plan_key'=>'unknown_plan']);
    $plan=$plans[$planKey];
    $fixed=$planKey==='free';
    return [
        'employee_capacity'=>$fixed ? $plan['included_employees'] : null,
        'manager_capacity'=>$fixed ? $plan['included_managers'] : null,
        'storage_bytes'=>$fixed ? $plan['included_storage_bytes'] : null,
        'code_execution_limit'=>$plan['code_execution_limit'],
        'code_execution_window_minutes'=>$plan['code_execution_window_minutes'],
    ];
}

// Compares one organization_plans row with the pricing plan. Returns the
// columns that contradict the approved configuration; an empty list means the
// row is aligned. A NULL capacity column (Pro) is the documented "chosen at
// purchase" value and is not a conflict.
function b2b_entitlement_plan_mismatches(array $planRow): array {
    $planKey=(string)($planRow['plan_key'] ?? '');
    $defaults=b2b_entitlement_plan_defaults($planKey);
    $mismatches=[];
    foreach ($defaults as $column=>$expected) {
        if ($expected===null) continue;
        $actual=$planRow[$column] ?? null;
        if ($actual===null || (int)$actual!==(int)$expected) $mismatches[]=$column;
    }
    return $mismatches;
}

// organization_subscriptions capacity columns for one quote. Every number is
// read from the quote, so the subscription snapshot and the priced invoice
// cannot drift and a later catalogue edit never rewrites an existing row.
function b2b_entitlement_subscription_capacities(array $quote): array {
    foreach (['plan_key','employees','managers','storage_bytes','code_execution_limit','code_execution_window_minutes'] as $key) {
        if (!array_key_exists($key,$quote)) throw new InvalidArgumentException('quote is missing '.$key);
    }
    if (!is_string($quote['plan_key']) || !isset(b2b_pricing_plans()[$quote['plan_key']])) {
        throw new B2BPricingError(['plan_key'=>'unknown_plan']);
    }
    return [
        'plan_key'=>$quote['plan_key'],
        'employee_capacity'=>(int)$quote['employees'],
        'manager_capacity'=>(int)$quote['managers'],
        'storage_bytes'=>(int)$quote['storage_bytes'],
        'code_execution_limit'=>(int)$quote['code_execution_limit'],
        'code_execution_window_minutes'=>(int)$quote['code_execution_window_minutes'],
    ];
}

// Feature keys safe to write to organization_entitlements. AI Tutor and AI
// Debugger are excluded from every organization plan, so a request that carries
// them cannot enable them. Keys are trimmed, unique and sorted so the result is
// deterministic.
function b2b_entitlement_feature_keys(array $featureKeys): array {
    $excluded=b2b_pricing_excluded_features();
    $clean=[];
    foreach ($featureKeys as $key) {
        if (!is_string($key)) continue;
        $key=trim($key);
        if ($key==='' || in_array($key,$excluded,true)) continue;
        $clean[$key]=true;
    }
    $keys=array_keys($clean);
    sort($keys);
    return $keys;
}
