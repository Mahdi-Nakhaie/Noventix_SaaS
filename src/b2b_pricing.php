<?php
declare(strict_types=1);

// Task 03 — Noventix Business commercial pricing rules.
//
// The approved commercial values for the organization plans live here as the
// single source of truth, in Toman per month unless stated otherwise. The file
// is pure data and integer arithmetic: it reads no database and prints
// nothing, so the quote service, the public pricing page and the tests all
// read the same numbers.
//
// The technical plan catalogue (organization_plans) keeps the capacities and
// code-execution limits; the money rules — seat add-ons, storage packages and
// billing-period discounts — are defined below and exposed through
// b2b_pricing_quote().
//
// Approved commercial decisions (do not change):
//   Pro Base        5,999,000 Toman/month; 6 employees and 1 manager included;
//                   1 GB storage included; 2,000 code executions per 3 hours.
//   Extra employee  750,000 Toman/month each.
//   Extra manager   1,100,000 Toman/month each.
//   Maximum         100 employees and 10 managers.
//   Storage         1 GB included; 2 GB 550,000; 5 GB 1,250,000;
//                   10 GB 2,300,000 Toman/month.
//   Billing         monthly 0%, quarterly 5%, annual 10%.
//   Free            3 employees; 200 MB storage; 50 code executions per 3 hours.
//   AI Tutor and AI Debugger are excluded from the organization plans.
//
// Amounts are whole Toman; the Rial amount is the Toman amount times ten, the
// same convention payment_toman_to_rial() uses for B2C orders.

const B2B_PRICING_BYTES_PER_MB = 1048576;
const B2B_PRICING_BYTES_PER_GB = 1073741824;

const B2B_PRICING_WINDOW_MINUTES = 180;

// Thrown for a selection the rules do not allow. `fields` maps each invalid
// input to a stable error code, so a future HTTP layer can report them without
// re-parsing the message.
final class B2BPricingError extends InvalidArgumentException {
    public array $fields;

    public function __construct(array $fields) {
        $pairs=[];
        foreach ($fields as $field=>$code) $pairs[]=$field.':'.$code;
        parent::__construct('invalid pricing selection ('.implode(', ',$pairs).')');
        $this->fields=$fields;
    }
}

// The catalogue. A plan's `included_*` numbers are what its monthly base price
// covers; `min_*` and `max_*` bound the purchasable capacity. Free is the
// fixed entry plan (price zero, no paid add-ons); Pro is the configurable plan.
function b2b_pricing_plans(): array {
    return [
        'free'=>[
            'key'=>'free',
            'monthly_price_toman'=>0,
            'min_employees'=>1,
            'included_employees'=>3,
            'max_employees'=>3,
            'min_managers'=>0,
            'included_managers'=>0,
            'max_managers'=>0,
            'extra_employee_monthly_toman'=>0,
            'extra_manager_monthly_toman'=>0,
            'included_storage_bytes'=>200*B2B_PRICING_BYTES_PER_MB,
            'code_execution_limit'=>50,
            'code_execution_window_minutes'=>B2B_PRICING_WINDOW_MINUTES,
        ],
        'pro'=>[
            'key'=>'pro',
            'monthly_price_toman'=>5999000,
            'min_employees'=>6,
            'included_employees'=>6,
            'max_employees'=>100,
            'min_managers'=>1,
            'included_managers'=>1,
            'max_managers'=>10,
            'extra_employee_monthly_toman'=>750000,
            'extra_manager_monthly_toman'=>1100000,
            'included_storage_bytes'=>B2B_PRICING_BYTES_PER_GB,
            'code_execution_limit'=>2000,
            'code_execution_window_minutes'=>B2B_PRICING_WINDOW_MINUTES,
        ],
    ];
}

// Storage options by capacity in gigabytes, priced per month. The 1 GB option
// is the Pro Base allowance and costs nothing extra; the larger packages are
// the purchasable upgrades. Free does not use this list (it has a fixed
// 200 MB allowance).
function b2b_pricing_storage_packages(): array {
    return [
        1=>0,
        2=>550000,
        5=>1250000,
        10=>2300000,
    ];
}

// Billing periods: months covered by one payment and the discount applied to
// the whole period subtotal. Monthly applies no discount.
function b2b_pricing_billing_periods(): array {
    return [
        'monthly'=>['months'=>1,'discount_percent'=>0],
        'quarterly'=>['months'=>3,'discount_percent'=>5],
        'annual'=>['months'=>12,'discount_percent'=>10],
    ];
}

// Feature keys that are intentionally not part of any organization plan.
function b2b_pricing_excluded_features(): array {
    return ['ai_tutor','ai_debugger'];
}

// Returns field => error code for every invalid input, or an empty array for a
// valid selection. Missing fields fall back to the plan's included capacity.
function b2b_pricing_validate_selection(string $planKey,array $selection=[]): array {
    $plans=b2b_pricing_plans();
    if (!isset($plans[$planKey])) return ['plan_key'=>'unknown_plan'];
    $plan=$plans[$planKey];

    $employees=$selection['employees'] ?? $plan['included_employees'];
    $managers=$selection['managers'] ?? $plan['included_managers'];
    $storageGb=$selection['storage_gb'] ?? ($planKey==='pro' ? 1 : 0);
    $period=$selection['billing_period'] ?? 'monthly';

    $errors=[];
    if (!is_int($employees) || $employees<$plan['min_employees'] || $employees>$plan['max_employees']) {
        $errors['employees']='invalid_employees';
    }
    if (!is_int($managers) || $managers<$plan['min_managers'] || $managers>$plan['max_managers']) {
        $errors['managers']='invalid_managers';
    }
    if ($planKey==='pro') {
        if (!is_int($storageGb) || !array_key_exists($storageGb,b2b_pricing_storage_packages())) {
            $errors['storage_gb']='invalid_storage_package';
        }
    } elseif ($storageGb!==0) {
        $errors['storage_gb']='invalid_storage_package';
    }
    if (!is_string($period) || !isset(b2b_pricing_billing_periods()[$period])) {
        $errors['billing_period']='unknown_billing_period';
    }
    return $errors;
}

// Prices one configuration. The monthly subtotal is the base price plus each
// extra seat at its unit price plus the storage package; the period subtotal
// multiplies that by the period's month count, the discount is that percentage
// of the period subtotal, and the payable amount is the difference. All
// arithmetic is integer Toman.
function b2b_pricing_quote(string $planKey,array $selection=[]): array {
    $errors=b2b_pricing_validate_selection($planKey,$selection);
    if ($errors) throw new B2BPricingError($errors);

    $plans=b2b_pricing_plans();
    $plan=$plans[$planKey];
    $periods=b2b_pricing_billing_periods();

    $periodKey=(string)($selection['billing_period'] ?? 'monthly');
    $period=$periods[$periodKey];
    $employees=(int)($selection['employees'] ?? $plan['included_employees']);
    $managers=(int)($selection['managers'] ?? $plan['included_managers']);
    $storageGb=$planKey==='pro' ? (int)($selection['storage_gb'] ?? 1) : 0;

    $extraEmployees=max(0,$employees-$plan['included_employees']);
    $extraManagers=max(0,$managers-$plan['included_managers']);
    $extraEmployeeAmount=$extraEmployees*$plan['extra_employee_monthly_toman'];
    $extraManagerAmount=$extraManagers*$plan['extra_manager_monthly_toman'];
    $storageAmount=$planKey==='pro' ? (int)b2b_pricing_storage_packages()[$storageGb] : 0;

    $monthly=$plan['monthly_price_toman']+$extraEmployeeAmount+$extraManagerAmount+$storageAmount;
    $months=(int)$period['months'];
    $discountPercent=(int)$period['discount_percent'];
    $subtotal=$monthly*$months;
    $discount=intdiv($subtotal*$discountPercent,100);
    $payable=$subtotal-$discount;

    return [
        'plan_key'=>$planKey,
        'billing_period'=>$periodKey,
        'months'=>$months,
        'employees'=>$employees,
        'managers'=>$managers,
        'storage_gb'=>$storageGb,
        'storage_bytes'=>$planKey==='pro' ? $storageGb*B2B_PRICING_BYTES_PER_GB : $plan['included_storage_bytes'],
        'included_employees'=>$plan['included_employees'],
        'included_managers'=>$plan['included_managers'],
        'included_storage_bytes'=>$plan['included_storage_bytes'],
        'extra_employees'=>$extraEmployees,
        'extra_managers'=>$extraManagers,
        'monthly_breakdown'=>[
            'base'=>[
                'amount_toman'=>$plan['monthly_price_toman'],
            ],
            'extra_employees'=>[
                'quantity'=>$extraEmployees,
                'unit_toman'=>$plan['extra_employee_monthly_toman'],
                'amount_toman'=>$extraEmployeeAmount,
            ],
            'extra_managers'=>[
                'quantity'=>$extraManagers,
                'unit_toman'=>$plan['extra_manager_monthly_toman'],
                'amount_toman'=>$extraManagerAmount,
            ],
            'storage'=>[
                'storage_gb'=>$storageGb,
                'amount_toman'=>$storageAmount,
            ],
        ],
        'monthly_toman'=>$monthly,
        'subtotal_toman'=>$subtotal,
        'discount_percent'=>$discountPercent,
        'discount_toman'=>$discount,
        'payable_toman'=>$payable,
        'payable_rial'=>$payable*10,
        // The discounted price spread over the months of one billing period.
        // Exact for the approved values; integer floor otherwise.
        'monthly_equivalent_toman'=>intdiv($payable,$months),
        'code_execution_limit'=>$plan['code_execution_limit'],
        'code_execution_window_minutes'=>$plan['code_execution_window_minutes'],
    ];
}
