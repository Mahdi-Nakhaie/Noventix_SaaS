<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_pricing.php';

// Task 05-A — Organization Order Creation.
//
// Creates one pending organization order from the plan and capacities chosen
// in the pricing calculator. The price is never taken from the request: the
// selection is validated and re-priced by b2b_pricing_quote() and every money
// column is copied from that quote. An amount sent by the client is only
// compared against the quote — a different figure is rejected, never stored.
//
// The caller's permission (billing.manage), the organization context and the
// pending order row are checked/saved in one transaction together with the
// audit trail, so a failed audit insert rolls the order back.
//
// Idempotency: (organization_id, request_key) is unique. A repeated request
// with the same key and the same quote returns the existing order without
// writing a second row; the same key with a different selection is a 409.
//
// Out of scope (deliberately absent): payment request, Zarinpal, callback and
// verify, subscription activation and entitlement.

// Client-supplied amount fields and the quote value each must equal when it is
// present. The server value is always the quote's; these keys are never read
// into the stored row.
const B2B_ORDER_CLIENT_AMOUNT_FIELDS=[
    'amount_toman'=>'payable_toman',
    'payable_toman'=>'payable_toman',
    'amount_rial'=>'payable_rial',
    'payable_rial'=>'payable_rial',
];

// Same coercion as the public quote endpoint: plain decimal strings become
// integers, anything else is passed through so b2b_pricing_validate_selection()
// reports the field error code (no second copy of the rules lives here).
function b2b_order_parse_selection(array $input): array {
    $selection=[];
    foreach (['employees','managers','storage_gb'] as $field) {
        if (!array_key_exists($field,$input)) continue;
        $raw=$input[$field];
        $selection[$field]=(is_string($raw) && preg_match('/^[0-9]{1,6}$/D',$raw)===1) ? (int)$raw : $raw;
    }
    if (array_key_exists('billing_period',$input)) $selection['billing_period']=$input['billing_period'];
    return $selection;
}

// Rejects any client-sent amount that differs from the server quote. A field
// that is absent (or null/empty) is simply not a claim and is ignored.
function b2b_order_reject_tampered_amount(array $input,array $quote): void {
    $errors=[];
    foreach (B2B_ORDER_CLIENT_AMOUNT_FIELDS as $field=>$quoteField) {
        if (!array_key_exists($field,$input) || $input[$field]===null || $input[$field]==='') continue;
        $raw=$input[$field];
        $value=is_int($raw)
            ? $raw
            : ((is_string($raw) && preg_match('/^[0-9]{1,18}$/D',$raw)===1) ? (int)$raw : null);
        if ($value===null || $value!==(int)$quote[$quoteField]) {
            $errors[$field]='amount_mismatch';
        }
    }
    if ($errors) {
        throw new B2BError(422,'amount_mismatch','مبلغ ارسالی با مبلغ محاسبه‌شده در سرور مطابقت ندارد.',$errors);
    }
}

function b2b_order_fetch(int $organizationId,int $orderId): ?array {
    $row=q('SELECT * FROM organization_orders WHERE organization_id=? AND id=?',[$organizationId,$orderId])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

function b2b_order_fetch_by_request_key(int $organizationId,string $requestKey): ?array {
    $row=q('SELECT * FROM organization_orders WHERE organization_id=? AND request_key=?',[$organizationId,$requestKey])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

// Whether an already stored order was created from the same selection and
// therefore the same price. Used to accept an idempotent replay and to reject
// a reused request key that describes something else.
function b2b_order_matches_quote(array $row,array $quote): bool {
    $intOrNull=static fn(mixed $value): ?int => $value===null ? null : (int)$value;
    return (string)$row['plan_key']===(string)$quote['plan_key']
        && (int)$row['employee_capacity']===(int)$quote['employees']
        && (int)$row['manager_capacity']===(int)$quote['managers']
        && (int)$row['storage_bytes']===(int)$quote['storage_bytes']
        && (int)$row['amount_rial']===(int)$quote['payable_rial']
        && $intOrNull($row['amount_toman'] ?? null)===(int)$quote['payable_toman']
        && ($row['billing_period'] ?? null)===(string)$quote['billing_period']
        && $intOrNull($row['billing_months'] ?? null)===(int)$quote['months'];
}

function b2b_order_format(array $row): array {
    $intOrNull=static fn(mixed $value): ?int => $value===null ? null : (int)$value;
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'request_key'=>(string)$row['request_key'],
        'purchaser_user_id'=>(int)$row['purchaser_user_id'],
        'plan_key'=>(string)$row['plan_key'],
        'employee_capacity'=>(int)$row['employee_capacity'],
        'manager_capacity'=>(int)$row['manager_capacity'],
        'storage_bytes'=>(int)$row['storage_bytes'],
        'amount_rial'=>(int)$row['amount_rial'],
        'amount_toman'=>$intOrNull($row['amount_toman'] ?? null),
        'currency'=>(string)$row['currency'],
        'status'=>(string)$row['status'],
        'snapshot'=>[
            'billing_period'=>$row['billing_period'] ?? null,
            'billing_months'=>$intOrNull($row['billing_months'] ?? null),
            'base_amount_toman'=>$intOrNull($row['base_amount_toman'] ?? null),
            'extra_capacity_toman'=>$intOrNull($row['extra_capacity_toman'] ?? null),
            'storage_toman'=>$intOrNull($row['storage_toman'] ?? null),
            'discount_toman'=>$intOrNull($row['discount_toman'] ?? null),
        ],
        'subscription_id'=>$intOrNull($row['subscription_id'] ?? null),
        'paid_at'=>$row['paid_at'] ?? null,
        'cancelled_at'=>$row['cancelled_at'] ?? null,
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

// Returns ['order' => formatted order, 'created' => bool]. 'created' is false
// when an identical request was replayed with the same request key.
function b2b_order_create(array $context,array $input): array {
    b2b_authorization_require($context,'billing.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $purchaserUserId=(int)$context['user_id'];

    $requestKey=(string)b2b_field_string($input,'request_key',1,64,'کلید درخواست');
    $planKey=$input['plan_key'] ?? null;
    if (!is_string($planKey) || trim($planKey)==='') {
        throw new B2BError(422,'validation_error','پلن انتخاب‌شده معتبر نیست.',['plan_key'=>'این فیلد الزامی است.']);
    }
    $planKey=trim($planKey);

    $selection=b2b_order_parse_selection($input);
    try {
        $quote=b2b_pricing_quote($planKey,$selection);
    } catch (B2BPricingError $e) {
        throw new B2BError(422,'validation_error','پلن یا ظرفیت‌های انتخاب‌شده معتبر نیست.',$e->fields);
    }
    b2b_order_reject_tampered_amount($input,$quote);

    // The order row requires a positive amount; a zero-priced plan (free) is
    // not sold through an order at all.
    if ((int)$quote['payable_rial']<1) {
        throw new B2BError(422,'plan_not_purchasable','این پلن از طریق سفارش قابل خرید نیست.',['plan_key'=>'plan_not_purchasable']);
    }

    $billingPeriod=(string)$quote['billing_period'];
    $billingMonths=(int)$quote['months'];
    $baseToman=(int)$quote['monthly_breakdown']['base']['amount_toman'];
    $extraToman=(int)$quote['monthly_breakdown']['extra_employees']['amount_toman']
        +(int)$quote['monthly_breakdown']['extra_managers']['amount_toman'];
    $storageToman=(int)$quote['monthly_breakdown']['storage']['amount_toman'];
    $discountToman=(int)$quote['discount_toman'];
    $payableToman=(int)$quote['payable_toman'];
    $payableRial=(int)$quote['payable_rial'];
    $employees=(int)$quote['employees'];
    $managers=(int)$quote['managers'];
    $storageBytes=(int)$quote['storage_bytes'];

    return b2b_transaction(function(PDO $db) use ($context,$organizationId,$purchaserUserId,$requestKey,$planKey,$quote,$billingPeriod,$billingMonths,$baseToman,$extraToman,$storageToman,$discountToman,$payableToman,$payableRial,$employees,$managers,$storageBytes): array {
        $existing=b2b_order_fetch_by_request_key($organizationId,$requestKey);
        if ($existing!==null) {
            if (!b2b_order_matches_quote($existing,$quote)) {
                throw new B2BError(409,'request_key_conflict','این کلید درخواست قبلاً برای سفارش دیگری استفاده شده است.');
            }
            return ['order'=>b2b_order_format($existing),'created'=>false];
        }

        $now=b2b_now();
        try {
            q('INSERT INTO organization_orders(organization_id,request_key,purchaser_user_id,plan_key,employee_capacity,manager_capacity,storage_bytes,amount_rial,amount_toman,currency,status,created_at,updated_at,billing_period,billing_months,base_amount_toman,extra_capacity_toman,storage_toman,discount_toman) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$organizationId,$requestKey,$purchaserUserId,$planKey,$employees,$managers,$storageBytes,$payableRial,$payableToman,'IRR','pending',$now,$now,$billingPeriod,$billingMonths,$baseToman,$extraToman,$storageToman,$discountToman]);
        } catch (PDOException $e) {
            if (!b2b_is_constraint_violation($e)) throw $e;
            // A concurrent request inserted the same (organization_id,
            // request_key) first. Treat it as the replay path above.
            $existing=b2b_order_fetch_by_request_key($organizationId,$requestKey);
            if ($existing===null) {
                throw new B2BError(409,'order_conflict','ثبت سفارش با این درخواست ممکن نیست.');
            }
            if (!b2b_order_matches_quote($existing,$quote)) {
                throw new B2BError(409,'request_key_conflict','این کلید درخواست قبلاً برای سفارش دیگری استفاده شده است.');
            }
            return ['order'=>b2b_order_format($existing),'created'=>false];
        }
        $orderId=(int)$db->lastInsertId();
        b2b_audit_record($organizationId,'user',$purchaserUserId,'order.created','order',$orderId,[
            'plan_key'=>$planKey,
            'billing_period'=>$billingPeriod,
            'billing_months'=>$billingMonths,
            'employee_capacity'=>$employees,
            'manager_capacity'=>$managers,
            'storage_bytes'=>$storageBytes,
            'payable_toman'=>$payableToman,
            'payable_rial'=>$payableRial,
        ]);
        $row=b2b_order_fetch($organizationId,$orderId);
        if ($row===null) throw new B2BError(500,'order_not_found','سفارش ذخیره‌شده پیدا نشد.');
        return ['order'=>b2b_order_format($row),'created'=>true];
    });
}
