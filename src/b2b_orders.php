<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_pricing.php';
require_once __DIR__.'/b2b_entitlements.php';
require_once __DIR__.'/payments.php';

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

// Task 05-B — Organization Payment Request.
//
// Opens a ZarinPal payment for an existing pending organization order using
// the payment infrastructure already in src/payments.php. The amount and
// currency always come from the stored order row; no value from the client is
// read. An active payment (requesting/pending) is never duplicated: a repeated
// request while a pending payment carries an Authority returns that same
// payment and its gateway URL, and a genuinely concurrent request is refused
// instead of opening a second one. Only the payment request is created here —
// callback, verify, subscription activation and entitlement are out of scope.

// A 'requesting' row older than this is treated as abandoned (the process
// that opened it stopped before the gateway answered) and may be closed.
const B2B_PAYMENT_REQUESTING_TIMEOUT_SECONDS=120;

function b2b_order_payment_fetch(int $organizationId,int $paymentId): ?array {
    $row=q('SELECT * FROM organization_payments WHERE organization_id=? AND id=?',[$organizationId,$paymentId])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

function b2b_order_payment_active(int $organizationId,int $orderId): ?array {
    $row=q("SELECT * FROM organization_payments WHERE organization_id=? AND order_id=? AND status IN ('requesting','pending') ORDER BY id DESC LIMIT 1",[$organizationId,$orderId])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

function b2b_order_payment_format(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'order_id'=>(int)$row['order_id'],
        'provider'=>(string)$row['provider'],
        'authority'=>$row['authority'] ?? null,
        'amount_rial'=>(int)$row['amount_rial'],
        'currency'=>(string)$row['currency'],
        'status'=>(string)$row['status'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

// Returns ['payment' => formatted payment, 'checkout_url' => string,
// 'created' => bool]. 'created' is false when an existing pending payment for
// the same order was returned instead of opening a new one.
function b2b_order_start_payment(array $context,int $orderId): array {
    b2b_authorization_require($context,'billing.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $userId=(int)$context['user_id'];

    // Validate the order and claim a 'requesting' row in one short
    // transaction. The gateway call runs after the commit so a slow network
    // round-trip never holds the database lock.
    $prepared=b2b_transaction(function(PDO $db) use ($organizationId,$orderId): array {
        $order=b2b_order_fetch($organizationId,$orderId);
        if ($order===null) throw new B2BError(404,'order_not_found','سفارش پیدا نشد.');
        if ((string)$order['status']!=='pending' || (int)$order['amount_rial']<1) {
            throw new B2BError(409,'order_not_payable','این سفارش در وضعیت فعلی قابل پرداخت نیست.');
        }
        $paid=(bool)q("SELECT 1 FROM organization_payments WHERE organization_id=? AND order_id=? AND status='paid' LIMIT 1",[$organizationId,$orderId])->fetchColumn();
        if ($paid) throw new B2BError(409,'order_already_paid','این سفارش قبلاً پرداخت شده است.');

        $active=b2b_order_payment_active($organizationId,$orderId);
        if ($active!==null) {
            $authority=(string)($active['authority'] ?? '');
            if ((string)$active['status']==='pending' && payment_authority($authority)) {
                if ((int)$active['amount_rial']!==(int)$order['amount_rial'] || (string)$active['currency']!==(string)$order['currency']) {
                    throw new B2BError(409,'payment_conflict','پرداخت فعال این سفارش با مبلغ سفارش مطابقت ندارد.');
                }
                return ['action'=>'reuse','payment'=>$active,'order'=>$order];
            }
            if ((string)$active['status']==='requesting') {
                $createdAt=(int)strtotime((string)$active['created_at'].' UTC');
                if ($createdAt>0 && time()-$createdAt<B2B_PAYMENT_REQUESTING_TIMEOUT_SECONDS) {
                    throw new B2BError(409,'payment_in_progress','درخواست پرداخت این سفارش در حال انجام است. کمی بعد دوباره تلاش کنید.');
                }
                q("UPDATE organization_payments SET status='request_failed',updated_at=? WHERE organization_id=? AND id=? AND status='requesting'",[b2b_now(),$organizationId,(int)$active['id']]);
            } elseif ((string)$active['status']==='pending') {
                // A pending row without a usable Authority can never be resumed.
                q("UPDATE organization_payments SET status='request_failed',updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[b2b_now(),$organizationId,(int)$active['id']]);
            }
        }
        // The B2B payment is only opened when the real gateway is configured:
        // the self-hosted sandbox page settles B2C payment_orders only, so a
        // sandbox authority could never complete an organization payment.
        if (!payment_ready()) {
            throw new B2BError(503,'payment_unavailable','درگاه پرداخت در دسترس نیست.');
        }
        $now=b2b_now();
        q('INSERT INTO organization_payments(organization_id,order_id,provider,amount_rial,currency,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
            [$organizationId,$orderId,'zarinpal',(int)$order['amount_rial'],(string)$order['currency'],'requesting',$now,$now]);
        $paymentId=(int)$db->lastInsertId();
        $row=b2b_order_payment_fetch($organizationId,$paymentId);
        if ($row===null) throw new B2BError(500,'payment_not_found','پرداخت ذخیره‌شده پیدا نشد.');
        return ['action'=>'create','payment'=>$row,'order'=>$order];
    });

    if ($prepared['action']==='reuse') {
        $payment=$prepared['payment'];
        return [
            'payment'=>b2b_order_payment_format($payment),
            'checkout_url'=>payment_checkout_url((string)$payment['authority']),
            'created'=>false,
        ];
    }

    $order=$prepared['order'];
    $paymentId=(int)$prepared['payment']['id'];

    $userRow=q('SELECT id,phone FROM users WHERE id=?',[$userId])->fetch(PDO::FETCH_ASSOC);
    $user=is_array($userRow) ? $userRow : ['id'=>$userId];
    $payload=[
        'amount'=>(int)$order['amount_rial'],
        'currency'=>(string)$order['currency'],
        'description'=>'پرداخت سفارش سازمانی '.(int)$order['id'],
        'callback_url'=>payment_callback_url(),
        'order_id'=>(string)$paymentId,
    ];
    $metadata=payment_metadata($user);
    if ($metadata) $payload['metadata']=$metadata;

    try {
        $result=payment_api('request',$payload);
        $data=is_array($result['data'] ?? null) ? $result['data'] : [];
        $code=payment_response_code($result);
        $authority=(string)($data['authority'] ?? '');
        if ($code!==100 || !payment_authority($authority)) throw new PaymentError('ساخت پرداخت در زرین‌پال موفق نبود.',$code);
    } catch (PaymentError $e) {
        b2b_transaction(function(PDO $db) use ($organizationId,$paymentId,$orderId,$e): void {
            q("UPDATE organization_payments SET status='request_failed',verify_code=?,updated_at=? WHERE organization_id=? AND id=? AND status='requesting'",[$e->gatewayCode!==0?$e->gatewayCode:null,b2b_now(),$organizationId,$paymentId]);
        });
        payment_event('warning','b2b_request.failed',['organization_id'=>$organizationId,'order_id'=>$orderId,'payment_id'=>$paymentId,'code'=>$e->gatewayCode]);
        throw new B2BError(502,'payment_gateway_error','ارتباط با درگاه پرداخت ناموفق بود. کمی بعد دوباره تلاش کنید.');
    }

    try {
        return b2b_transaction(function(PDO $db) use ($organizationId,$orderId,$paymentId,$authority,$userId,$order): array {
            $updated=q("UPDATE organization_payments SET authority=?,status='pending',updated_at=? WHERE organization_id=? AND id=? AND status='requesting'",[$authority,b2b_now(),$organizationId,$paymentId])->rowCount();
            if ($updated!==1) throw new B2BError(409,'payment_conflict','وضعیت پرداخت همزمان تغییر کرد؛ دوباره تلاش کنید.');
            $row=b2b_order_payment_fetch($organizationId,$paymentId);
            if ($row===null) throw new B2BError(500,'payment_not_found','پرداخت ذخیره‌شده پیدا نشد.');
            b2b_audit_record($organizationId,'user',$userId,'payment.requested','payment',$paymentId,[
                'order_id'=>$orderId,
                'amount_rial'=>(int)$order['amount_rial'],
                'provider'=>'zarinpal',
            ]);
            return ['payment'=>b2b_order_payment_format($row),'checkout_url'=>payment_checkout_url($authority),'created'=>true];
        });
    } catch (PDOException $e) {
        if (!b2b_is_constraint_violation($e)) throw $e;
        // The gateway returned an Authority already stored for another payment;
        // the claim is rolled back and this row is closed as failed so the
        // foreign authority is never attached to this order.
        b2b_transaction(function(PDO $db) use ($organizationId,$paymentId): void {
            q("UPDATE organization_payments SET status='request_failed',verify_code=NULL,updated_at=? WHERE organization_id=? AND id=? AND status='requesting'",[b2b_now(),$organizationId,$paymentId]);
        });
        throw new B2BError(409,'payment_conflict','این تراکنش درگاه قبلاً برای پرداخت دیگری ثبت شده است.');
    }
}

// Task 05-C — Organization Payment Callback and Verification.
//
// The gateway returns the browser to the existing payment/zarinpal/callback
// route with Authority and Status. Organization payments are matched by that
// stored Authority; the linked order and the stored amounts must agree before
// the existing ZarinPal verify call is made. A paid payment is never verified
// again, and a repeated callback only reports the stored final state.
// Task 06-B: once a payment is stored as paid, the existing 06-A activation
// service is called for its order. Activation failure leaves the paid payment
// untouched and a repeated callback retries the activation.

function b2b_order_payment_callback_answer(bool $ok,int $httpStatus,?string $status,bool $paid,string $message,array $extra=[]): array {
    return array_merge([
        'ok'=>$ok,
        'http_status'=>$httpStatus,
        'status'=>$status,
        'paid'=>$paid,
        'already_processed'=>false,
        'error'=>null,
        'activated'=>false,
        'activation_status'=>'not_applicable',
        'activation_error'=>null,
        'retryable'=>false,
        'message'=>$message,
    ],$extra);
}

function b2b_order_payment_find_by_authority(string $authority): ?array {
    if (!payment_authority($authority)) return null;
    $row=q("SELECT * FROM organization_payments WHERE provider='zarinpal' AND authority=?",[$authority])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

// The existing callback route is shared with B2C. Only an Authority stored on
// an organization payment is handled here; everything else stays with the
// unchanged B2C callback.
function b2b_order_payment_callback_request_is_b2b(): bool {
    $authority=$_GET['Authority'] ?? null;
    return is_string($authority) && b2b_order_payment_find_by_authority($authority)!==null;
}

function b2b_order_payment_callback_respond(): void {
    $authority=$_GET['Authority'] ?? '';
    $status=$_GET['Status'] ?? '';
    $result=b2b_order_payment_callback(is_string($authority)?$authority:'',is_string($status)?$status:'');
    http_response_code((int)$result['http_status']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok'=>(bool)$result['ok'],
        'status'=>$result['status'],
        'paid'=>(bool)$result['paid'],
        'already_processed'=>(bool)$result['already_processed'],
        'activated'=>(bool)$result['activated'],
        'activation_status'=>$result['activation_status'],
        'activation_error'=>$result['activation_error'],
        'retryable'=>(bool)$result['retryable'],
        'error'=>$result['error'],
        'message'=>$result['message'],
    ],JSON_UNESCAPED_UNICODE);
    exit;
}

// Task 06-B — Payment Callback Activation Integration.
//
// Calls the existing 06-A activation service for one paid, verified order.
// The organization and order ids always come from the stored payment row
// passed by the callback. Activation never downgrades the paid payment: the
// failure only changes the activation fields of the callback answer, and the
// order stays unlinked so a repeated callback can retry the activation.
function b2b_order_payment_activation_attempt(int $organizationId,int $orderId): array {
    $order=b2b_order_fetch($organizationId,$orderId);
    if ($order===null) {
        payment_event('warning','b2b_callback.activation_failed',['organization_id'=>$organizationId,'order_id'=>$orderId,'error'=>'order_not_found','retryable'=>false]);
        return ['activated'=>false,'activation_status'=>'failed','activation_error'=>'order_not_found','retryable'=>false];
    }
    $wasLinked=$order['subscription_id']!==null;
    try {
        $result=b2b_order_subscription_activate($organizationId,$orderId);
        $subscriptionId=(int)$result['subscription']['id'];
        if ($wasLinked || !empty($result['already'])) {
            payment_event('info','b2b_callback.activation_existing',['organization_id'=>$organizationId,'order_id'=>$orderId,'subscription_id'=>$subscriptionId]);
            return ['activated'=>true,'subscription_id'=>$subscriptionId,'activation_status'=>'already_activated','activation_error'=>null,'retryable'=>false];
        }
        payment_event('info','b2b_callback.activated',['organization_id'=>$organizationId,'order_id'=>$orderId,'subscription_id'=>$subscriptionId]);
        return ['activated'=>true,'subscription_id'=>$subscriptionId,'activation_status'=>'activated','activation_error'=>null,'retryable'=>false];
    } catch (B2BError $e) {
        // Permanent order/payment data errors are not retried; a transient
        // internal failure leaves the order paid and unlinked for a retry.
        $permanent=in_array($e->errorCode,['order_not_found','order_not_paid','payment_not_verified','order_snapshot_invalid'],true);
        $retryable=!$permanent && b2b_order_payment_activation_retryable($organizationId,$orderId);
        payment_event('warning','b2b_callback.activation_failed',['organization_id'=>$organizationId,'order_id'=>$orderId,'error'=>$e->errorCode,'retryable'=>$retryable]);
        return ['activated'=>false,'activation_status'=>'failed','activation_error'=>$e->errorCode,'retryable'=>$retryable];
    } catch (Throwable $e) {
        $retryable=b2b_order_payment_activation_retryable($organizationId,$orderId);
        payment_event('warning','b2b_callback.activation_failed',['organization_id'=>$organizationId,'order_id'=>$orderId,'error'=>'activation_failed','retryable'=>$retryable]);
        return ['activated'=>false,'activation_status'=>'failed','activation_error'=>'activation_failed','retryable'=>$retryable];
    }
}

// Reads the stored order after a failed activation. A read error here must not
// escape the callback: the payment is already paid, so the answer still
// reports the payment and simply marks the activation as non-retryable.
function b2b_order_payment_activation_retryable(int $organizationId,int $orderId): bool {
    try {
        $latest=b2b_order_fetch($organizationId,$orderId);
    } catch (Throwable $e) {
        return false;
    }
    return $latest!==null && (string)$latest['status']==='paid' && $latest['subscription_id']===null;
}

function b2b_order_payment_paid_answer(int $organizationId,int $orderId,string $message,array $extra): array {
    $activation=b2b_order_payment_activation_attempt($organizationId,$orderId);
    if (!$activation['activated']) {
        $message=$activation['retryable']
            ? 'پرداخت تأیید شد اما فعال‌سازی اشتراک انجام نشد؛ می‌توان دوباره تلاش کرد.'
            : 'پرداخت تأیید شد اما فعال‌سازی اشتراک انجام نشد.';
    }
    return b2b_order_payment_callback_answer(true,200,'paid',true,$message,array_merge($extra,$activation));
}

function b2b_order_payment_finish_paid(array $payment,array $order,int $code,string $refId): array {
    $organizationId=(int)$payment['organization_id'];
    $paymentId=(int)$payment['id'];
    $orderId=(int)$order['id'];
    try {
        $saved=b2b_transaction(function(PDO $db) use ($organizationId,$paymentId,$orderId,$payment,$code,$refId): array {
            $now=b2b_now();
            $claimed=q("UPDATE organization_payments SET status='paid',ref_id=?,verify_code=?,paid_at=?,updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$refId,$code,$now,$now,$organizationId,$paymentId])->rowCount();
            if ($claimed!==1) {
                $current=(string)q('SELECT status FROM organization_payments WHERE organization_id=? AND id=?',[$organizationId,$paymentId])->fetchColumn();
                if ($current==='paid') return ['already'=>true];
                throw new B2BError(409,'payment_conflict','وضعیت پرداخت همزمان تغییر کرد.');
            }
            $orderClaimed=q("UPDATE organization_orders SET status='paid',paid_at=?,cancelled_at=NULL,updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$now,$now,$organizationId,$orderId])->rowCount();
            if ($orderClaimed!==1) throw new B2BError(409,'order_conflict','وضعیت سفارش همزمان تغییر کرد.');
            b2b_audit_record($organizationId,'system',null,'payment.verified','payment',$paymentId,[
                'order_id'=>$orderId,
                'amount_rial'=>(int)$payment['amount_rial'],
                'provider'=>'zarinpal',
                'verify_code'=>$code,
                'ref_id'=>$refId,
            ]);
            return ['already'=>false];
        });
    } catch (B2BError $e) {
        payment_event('warning','b2b_callback.verify_conflict',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        return b2b_order_payment_callback_answer(false,409,'pending',false,'ثبت نتیجه پرداخت با خطا روبه‌رو شد.',['error'=>'payment_conflict','payment_id'=>$paymentId,'order_id'=>$orderId]);
    } catch (PDOException $e) {
        if (!b2b_is_constraint_violation($e)) throw $e;
        payment_event('warning','b2b_callback.verify_conflict',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        return b2b_order_payment_callback_answer(false,409,'pending',false,'ثبت نتیجه پرداخت با خطا روبه‌رو شد.',['error'=>'payment_conflict','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if ($saved['already']) {
        payment_event('info','b2b_callback.duplicate',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'status'=>'paid']);
        return b2b_order_payment_paid_answer($organizationId,$orderId,'این پرداخت قبلاً تأیید شده است.',['already_processed'=>true,'payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    payment_event('info','b2b_callback.verified',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'code'=>$code]);
    return b2b_order_payment_paid_answer($organizationId,$orderId,'پرداخت تأیید شد.',['payment_id'=>$paymentId,'order_id'=>$orderId]);
}

function b2b_order_payment_finish_failed(array $payment,int $code): array {
    $organizationId=(int)$payment['organization_id'];
    $paymentId=(int)$payment['id'];
    $orderId=(int)$payment['order_id'];
    try {
        b2b_transaction(function(PDO $db) use ($organizationId,$paymentId,$orderId,$payment,$code): void {
            $now=b2b_now();
            $claimed=q("UPDATE organization_payments SET status='failed',verify_code=?,updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$code,$now,$organizationId,$paymentId])->rowCount();
            if ($claimed!==1) throw new B2BError(409,'payment_conflict','وضعیت پرداخت همزمان تغییر کرد.');
            $orderClaimed=q("UPDATE organization_orders SET status='failed',updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$now,$organizationId,$orderId])->rowCount();
            if ($orderClaimed!==1) throw new B2BError(409,'order_conflict','وضعیت سفارش همزمان تغییر کرد.');
            b2b_audit_record($organizationId,'system',null,'payment.failed','payment',$paymentId,[
                'order_id'=>$orderId,
                'amount_rial'=>(int)$payment['amount_rial'],
                'provider'=>'zarinpal',
                'verify_code'=>$code,
            ]);
        });
    } catch (B2BError $e) {
        payment_event('warning','b2b_callback.verify_conflict',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        $current=(string)q('SELECT status FROM organization_payments WHERE organization_id=? AND id=?',[$organizationId,$paymentId])->fetchColumn();
        if ($current==='failed') return b2b_order_payment_callback_answer(true,200,'failed',false,'این پرداخت قبلاً ناموفق ثبت شده است.',['already_processed'=>true,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        return b2b_order_payment_callback_answer(false,409,'pending',false,'ثبت نتیجه پرداخت با خطا روبه‌رو شد.',['error'=>'payment_conflict','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    payment_event('warning','b2b_callback.rejected',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'code'=>$code]);
    return b2b_order_payment_callback_answer(true,200,'failed',false,'پرداخت تأیید نشد.',['payment_id'=>$paymentId,'order_id'=>$orderId]);
}

function b2b_order_payment_finish_cancelled(array $payment): array {
    $organizationId=(int)$payment['organization_id'];
    $paymentId=(int)$payment['id'];
    $orderId=(int)$payment['order_id'];
    try {
        b2b_transaction(function(PDO $db) use ($organizationId,$paymentId,$orderId,$payment): void {
            $now=b2b_now();
            $claimed=q("UPDATE organization_payments SET status='cancelled',updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$now,$organizationId,$paymentId])->rowCount();
            if ($claimed!==1) throw new B2BError(409,'payment_conflict','وضعیت پرداخت همزمان تغییر کرد.');
            $orderClaimed=q("UPDATE organization_orders SET status='cancelled',cancelled_at=?,updated_at=? WHERE organization_id=? AND id=? AND status='pending'",[$now,$now,$organizationId,$orderId])->rowCount();
            if ($orderClaimed!==1) throw new B2BError(409,'order_conflict','وضعیت سفارش همزمان تغییر کرد.');
            b2b_audit_record($organizationId,'system',null,'payment.cancelled','payment',$paymentId,[
                'order_id'=>$orderId,
                'amount_rial'=>(int)$payment['amount_rial'],
                'provider'=>'zarinpal',
            ]);
        });
    } catch (B2BError $e) {
        payment_event('warning','b2b_callback.verify_conflict',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        $current=(string)q('SELECT status FROM organization_payments WHERE organization_id=? AND id=?',[$organizationId,$paymentId])->fetchColumn();
        if ($current==='cancelled') return b2b_order_payment_callback_answer(true,200,'cancelled',false,'این پرداخت قبلاً لغو شده است.',['already_processed'=>true,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        return b2b_order_payment_callback_answer(false,409,'pending',false,'ثبت نتیجه پرداخت با خطا روبه‌رو شد.',['error'=>'payment_conflict','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    payment_event('info','b2b_callback.cancelled',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
    return b2b_order_payment_callback_answer(true,200,'cancelled',false,'پرداخت لغو شد و سفارش بسته شد.',['payment_id'=>$paymentId,'order_id'=>$orderId]);
}

function b2b_order_payment_callback(string $authority,string $status): array {
    if (!payment_authority($authority)) {
        return b2b_order_payment_callback_answer(false,400,null,false,'شناسه پرداخت معتبر نیست.',['error'=>'invalid_authority']);
    }
    $status=strtoupper(trim($status));
    if (!in_array($status,['OK','NOK'],true)) {
        return b2b_order_payment_callback_answer(false,400,null,false,'وضعیت پرداخت معتبر نیست.',['error'=>'invalid_status']);
    }
    $payment=b2b_order_payment_find_by_authority($authority);
    if ($payment===null) {
        payment_event('warning','b2b_callback.not_found',['provider'=>'zarinpal']);
        return b2b_order_payment_callback_answer(false,404,null,false,'پرداخت سازمانی پیدا نشد.',['error'=>'payment_not_found']);
    }
    $organizationId=(int)$payment['organization_id'];
    $paymentId=(int)$payment['id'];
    $orderId=(int)$payment['order_id'];
    $order=b2b_order_fetch($organizationId,$orderId);
    if ($order===null || (int)$order['organization_id']!==$organizationId) {
        payment_event('error','b2b_callback.order_missing',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        return b2b_order_payment_callback_answer(false,409,null,false,'سفارش این پرداخت پیدا نشد.',['error'=>'order_not_found','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if ((int)$payment['amount_rial']!==(int)$order['amount_rial'] || (string)$payment['currency']!==(string)$order['currency'] || (int)$order['amount_rial']<1) {
        payment_event('warning','b2b_callback.amount_mismatch',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId]);
        b2b_audit_record($organizationId,'system',null,'payment.rejected','payment',$paymentId,[
            'order_id'=>$orderId,
            'reason'=>'amount_mismatch',
            'payment_amount_rial'=>(int)$payment['amount_rial'],
            'order_amount_rial'=>(int)$order['amount_rial'],
        ]);
        return b2b_order_payment_callback_answer(false,409,(string)$payment['status'],false,'مبلغ یا ارز پرداخت با سفارش مطابقت ندارد.',['error'=>'payment_mismatch','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    $paymentStatus=(string)$payment['status'];
    if ($paymentStatus==='paid') {
        payment_event('info','b2b_callback.duplicate',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'status'=>'paid']);
        return b2b_order_payment_paid_answer($organizationId,$orderId,'این پرداخت قبلاً تأیید شده است.',['already_processed'=>true,'payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if (in_array($paymentStatus,['failed','cancelled','request_failed'],true)) {
        payment_event('info','b2b_callback.duplicate',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'status'=>$paymentStatus]);
        return b2b_order_payment_callback_answer(true,200,$paymentStatus,false,'این پرداخت قبلاً نهایی شده است.',['already_processed'=>true,'payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if ($paymentStatus!=='pending' || (string)($payment['authority'] ?? '')!==$authority) {
        payment_event('warning','b2b_callback.invalid_state',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'status'=>$paymentStatus]);
        return b2b_order_payment_callback_answer(false,409,$paymentStatus,false,'وضعیت پرداخت برای تأیید مناسب نیست.',['error'=>'payment_not_pending','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if ((string)$order['status']!=='pending') {
        payment_event('warning','b2b_callback.order_not_pending',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'order_status'=>(string)$order['status']]);
        b2b_audit_record($organizationId,'system',null,'payment.rejected','payment',$paymentId,[
            'order_id'=>$orderId,
            'reason'=>'order_not_pending',
            'order_status'=>(string)$order['status'],
        ]);
        return b2b_order_payment_callback_answer(false,409,$paymentStatus,false,'این سفارش در وضعیت فعلی قابل تأیید پرداخت نیست.',['error'=>'order_not_payable','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
    if ($status==='NOK') return b2b_order_payment_finish_cancelled($payment);
    try {
        if (!payment_ready()) throw new PaymentError('درگاه پرداخت در دسترس نیست.');
        $result=payment_api('verify',['amount'=>(int)$payment['amount_rial'],'authority'=>$authority]);
        $code=payment_response_code($result);
        $data=is_array($result['data'] ?? null) ? $result['data'] : [];
        if (!in_array($code,[100,101],true)) return b2b_order_payment_finish_failed($payment,$code);
        $refId=(string)($data['ref_id'] ?? '');
        if (!preg_match('/^[0-9]{1,64}$/D',$refId)) throw new PaymentError('پاسخ درگاه معتبر نیست؛ پرداخت تأیید نشده است.',$code);
        return b2b_order_payment_finish_paid($payment,$order,$code,$refId);
    } catch (PaymentError $e) {
        payment_event('warning','b2b_callback.verify_error',['organization_id'=>$organizationId,'payment_id'=>$paymentId,'order_id'=>$orderId,'code'=>$e->gatewayCode]);
        return b2b_order_payment_callback_answer(false,502,'pending',false,'ارتباط با درگاه پرداخت ناموفق بود؛ وضعیت پرداخت نامشخص است.',['error'=>'payment_gateway_error','payment_id'=>$paymentId,'order_id'=>$orderId]);
    }
}

// Task 06-A — Organization Subscription Activation.
//
// Activates the subscription of one paid, verified organization order. Every
// value is read back from the stored order, its verified payment row and the
// order snapshot written at order creation; nothing is accepted from the
// browser or a callback. Subscription capacities come from the snapshot
// through the existing adapter (b2b_entitlement_subscription_capacities), the
// duration comes from the purchased billing period, and initial entitlements
// are the plan's feature rows passed through b2b_entitlement_feature_keys().
//
// The subscription insert, order linkage, initial entitlements and audit row
// run in one transaction. Idempotency and concurrency use the order's
// subscription_id link: the order is claimed with a conditional UPDATE that
// requires subscription_id IS NULL, so only one activation can commit and a
// repeated or concurrent call returns the already-linked subscription.
//
// Out of scope (deliberately absent): renewal, expiry jobs, entitlement
// enforcement, HTTP route and wiring into the payment callback.

function b2b_order_activation_int(array $row,string $column): ?int {
    $value=$row[$column] ?? null;
    if ($value===null) return null;
    if (is_int($value)) return $value;
    if (is_string($value) && preg_match('/^[0-9]{1,18}$/D',$value)===1) return (int)$value;
    return null;
}

// Validates the stored order snapshot and turns it into subscription data.
// Legacy orders created before migration 050 have NULL snapshot columns and
// are rejected rather than guessed. The snapshot amounts must still add up to
// the order's payable amount under its billing period's discount.
function b2b_order_activation_snapshot(array $order): array {
    $invalid=static fn(string $reason): B2BError => new B2BError(409,'order_snapshot_invalid','اطلاعات ثبت‌شدهٔ سفارش برای فعال‌سازی اشتراک معتبر نیست.',['reason'=>$reason]);
    $plans=b2b_pricing_plans();
    $planKey=(string)($order['plan_key'] ?? '');
    // Free has no order path (zero price is rejected at creation), so a paid
    // order on Free cannot be a valid purchase to activate.
    if ($planKey==='free' || !isset($plans[$planKey])) throw $invalid('plan_key');
    $plan=$plans[$planKey];
    $periods=b2b_pricing_billing_periods();
    $periodKey=$order['billing_period'] ?? null;
    if (!is_string($periodKey) || !isset($periods[$periodKey])) throw $invalid('billing_period');
    $months=b2b_order_activation_int($order,'billing_months');
    if ($months===null || $months!==(int)$periods[$periodKey]['months']) throw $invalid('billing_months');
    $base=b2b_order_activation_int($order,'base_amount_toman');
    $extra=b2b_order_activation_int($order,'extra_capacity_toman');
    $storage=b2b_order_activation_int($order,'storage_toman');
    $discount=b2b_order_activation_int($order,'discount_toman');
    if ($base===null || $extra===null || $storage===null || $discount===null) throw $invalid('amounts');
    if ($base<0 || $extra<0 || $storage<0 || $discount<0) throw $invalid('amounts');
    $subtotal=($base+$extra+$storage)*$months;
    $expectedDiscount=intdiv($subtotal*(int)$periods[$periodKey]['discount_percent'],100);
    $payable=$subtotal-$expectedDiscount;
    if ($payable<1 || $discount!==$expectedDiscount) throw $invalid('amounts');
    $amountToman=b2b_order_activation_int($order,'amount_toman');
    $amountRial=b2b_order_activation_int($order,'amount_rial');
    if ($amountToman===null || $amountRial===null || $amountToman!==$payable || $amountRial!==$payable*10) throw $invalid('amounts');

    $employees=b2b_order_activation_int($order,'employee_capacity');
    $managers=b2b_order_activation_int($order,'manager_capacity');
    $storageBytes=b2b_order_activation_int($order,'storage_bytes');
    if ($employees===null || $managers===null || $storageBytes===null) throw $invalid('capacities');
    if ($employees<$plan['min_employees'] || $employees>$plan['max_employees']) throw $invalid('capacities');
    if ($managers<$plan['min_managers'] || $managers>$plan['max_managers']) throw $invalid('capacities');
    $validStorage=false;
    foreach (array_keys(b2b_pricing_storage_packages()) as $gb) {
        if ((int)$gb*B2B_PRICING_BYTES_PER_GB===$storageBytes) { $validStorage=true; break; }
    }
    if (!$validStorage) throw $invalid('capacities');

    $defaults=b2b_entitlement_plan_defaults($planKey);
    $capacities=b2b_entitlement_subscription_capacities([
        'plan_key'=>$planKey,
        'employees'=>$employees,
        'managers'=>$managers,
        'storage_bytes'=>$storageBytes,
        'code_execution_limit'=>(int)$defaults['code_execution_limit'],
        'code_execution_window_minutes'=>(int)$defaults['code_execution_window_minutes'],
    ]);
    return [
        'plan_key'=>$planKey,
        'billing_period'=>$periodKey,
        'billing_months'=>$months,
        'capacities'=>$capacities,
    ];
}

// Returns the order's verified paid payment row or throws. Both the order row
// (status paid with paid_at) and a matching paid payment row (same amount and
// currency, successful verify code when one was recorded) must exist in the
// database. A pending, failed or cancelled order/payment never activates.
function b2b_order_activation_payment(int $organizationId,array $order): array {
    if ((string)($order['status'] ?? '')!=='paid' || ($order['paid_at'] ?? null)===null || trim((string)$order['paid_at'])==='') {
        throw new B2BError(409,'order_not_paid','فعال‌سازی اشتراک فقط برای سفارش پرداخت‌شده ممکن است.');
    }
    $payment=q("SELECT * FROM organization_payments WHERE organization_id=? AND order_id=? AND status='paid' AND paid_at IS NOT NULL AND amount_rial=? AND currency=? ORDER BY id ASC LIMIT 1",[$organizationId,(int)$order['id'],(int)$order['amount_rial'],(string)$order['currency']])->fetch(PDO::FETCH_ASSOC);
    if ($payment===false) {
        throw new B2BError(409,'payment_not_verified','پرداخت تأییدشده‌ای برای این سفارش ثبت نشده است.');
    }
    if ($payment['verify_code']!==null && !in_array((int)$payment['verify_code'],[100,101],true)) {
        throw new B2BError(409,'payment_not_verified','پرداخت تأییدشده‌ای برای این سفارش ثبت نشده است.');
    }
    return $payment;
}

function b2b_order_subscription_fetch(int $organizationId,int $subscriptionId): ?array {
    $row=q('SELECT * FROM organization_subscriptions WHERE organization_id=? AND id=?',[$organizationId,$subscriptionId])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

function b2b_order_subscription_format(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'plan_key'=>(string)$row['plan_key'],
        'status'=>(string)$row['status'],
        'starts_at'=>(string)$row['starts_at'],
        'expires_at'=>$row['expires_at']===null ? null : (string)$row['expires_at'],
        'auto_renew'=>(int)$row['auto_renew'],
        'renewed_from_id'=>$row['renewed_from_id']===null ? null : (int)$row['renewed_from_id'],
        'employee_capacity'=>(int)$row['employee_capacity'],
        'manager_capacity'=>(int)$row['manager_capacity'],
        'storage_bytes'=>(int)$row['storage_bytes'],
        'code_execution_limit'=>(int)$row['code_execution_limit'],
        'code_execution_window_minutes'=>(int)$row['code_execution_window_minutes'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

// expires_at is the activation time advanced by the purchased billing period
// in whole UTC calendar months, stored in the same `Y-m-d H:i:s` UTC format as
// every other B2B timestamp so the schema's expires_at > starts_at CHECK is a
// chronological comparison.
function b2b_order_subscription_expiry(string $startsAt,int $months): string {
    if ($months<1) throw new B2BError(409,'order_snapshot_invalid','مدت اشتراک ثبت‌شده معتبر نیست.',['reason'=>'billing_months']);
    $start=new DateTimeImmutable($startsAt,new DateTimeZone('UTC'));
    $end=$start->modify('+'.$months.' months');
    if ($end===false || $end<=$start) throw new B2BError(409,'order_snapshot_invalid','مدت اشتراک ثبت‌شده معتبر نیست.',['reason'=>'billing_months']);
    return $end->format('Y-m-d H:i:s');
}

// Returns ['subscription' => formatted subscription, 'already' => bool].
// 'already' is true when the order was already activated and the existing,
// same-organization subscription is returned unchanged.
function b2b_order_subscription_activate(int $organizationId,int $orderId): array {
    $organizationId=b2b_int($organizationId);
    $orderId=b2b_int($orderId);
    $order=b2b_order_fetch($organizationId,$orderId);
    if ($order===null) throw new B2BError(404,'order_not_found','سفارش سازمانی پیدا نشد.');
    if ($order['subscription_id']!==null) {
        return ['subscription'=>b2b_order_subscription_format(b2b_order_subscription_linked($organizationId,(int)$order['subscription_id'])),'already'=>true];
    }
    // Fail before opening a write transaction when the order is not payable yet.
    b2b_order_activation_payment($organizationId,$order);
    b2b_order_activation_snapshot($order);

    try {
        $result=b2b_transaction(function(PDO $db) use ($organizationId,$orderId): array {
        $current=b2b_order_fetch($organizationId,$orderId);
        if ($current===null) throw new B2BError(404,'order_not_found','سفارش سازمانی پیدا نشد.');
        if ($current['subscription_id']!==null) {
            return ['subscription_id'=>(int)$current['subscription_id'],'already'=>true];
        }
        // Re-read the trusted rows inside the transaction so a status change
        // between the pre-check and the write cannot slip through.
        b2b_order_activation_payment($organizationId,$current);
        $snapshot=b2b_order_activation_snapshot($current);
        $capacities=$snapshot['capacities'];
        $now=b2b_now();
        $expiresAt=b2b_order_subscription_expiry($now,$snapshot['billing_months']);
        q('INSERT INTO organization_subscriptions(organization_id,plan_key,status,starts_at,expires_at,auto_renew,renewed_from_id,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$organizationId,$capacities['plan_key'],'active',$now,$expiresAt,0,null,$capacities['employee_capacity'],$capacities['manager_capacity'],$capacities['storage_bytes'],$capacities['code_execution_limit'],$capacities['code_execution_window_minutes'],$now,$now]);
        $subscriptionId=(int)$db->lastInsertId();
        $claimed=q("UPDATE organization_orders SET subscription_id=?,updated_at=? WHERE organization_id=? AND id=? AND status='paid' AND subscription_id IS NULL",[$subscriptionId,$now,$organizationId,$orderId])->rowCount();
        if ($claimed!==1) {
            // Another activation linked this order first; roll back ours and
            // let the caller return the winner's subscription.
            throw new B2BError(409,'activation_conflict','فعال‌سازی این سفارش هم‌زمان توسط درخواست دیگری انجام شد.');
        }
        $featureRows=q('SELECT feature_key FROM organization_plan_features WHERE plan_key=?',[$capacities['plan_key']])->fetchAll(PDO::FETCH_COLUMN);
        $featureKeys=b2b_entitlement_feature_keys($featureRows);
        $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
        foreach ($featureKeys as $featureKey) {
            if ($driver==='mysql') {
                q("INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key,enabled,created_at,updated_at) VALUES (?,?,?,1,?,?) ON DUPLICATE KEY UPDATE subscription_id=VALUES(subscription_id),enabled=1,updated_at=VALUES(updated_at)",[$organizationId,$subscriptionId,$featureKey,$now,$now]);
            } else {
                q("INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key,enabled,created_at,updated_at) VALUES (?,?,?,1,?,?) ON CONFLICT(organization_id,feature_key) DO UPDATE SET subscription_id=excluded.subscription_id,enabled=1,updated_at=excluded.updated_at",[$organizationId,$subscriptionId,$featureKey,$now,$now]);
            }
        }
        b2b_audit_record($organizationId,'system',null,'subscription.activated','subscription',$subscriptionId,[
            'order_id'=>$orderId,
            'plan_key'=>$capacities['plan_key'],
            'billing_period'=>$snapshot['billing_period'],
            'billing_months'=>$snapshot['billing_months'],
            'amount_rial'=>(int)$current['amount_rial'],
            'employee_capacity'=>$capacities['employee_capacity'],
            'manager_capacity'=>$capacities['manager_capacity'],
            'storage_bytes'=>$capacities['storage_bytes'],
            'expires_at'=>$expiresAt,
        ]);
        return ['subscription_id'=>$subscriptionId,'already'=>false];
        });
    } catch (B2BError $e) {
        if ($e->errorCode!=='activation_conflict') throw $e;
        // The conditional claim failed: the transaction (including our
        // subscription insert) was rolled back. Return the committed link.
        $latest=b2b_order_fetch($organizationId,$orderId);
        if ($latest===null || $latest['subscription_id']===null) throw $e;
        $result=['subscription_id'=>(int)$latest['subscription_id'],'already'=>true];
    } catch (PDOException $e) {
        if (!b2b_is_constraint_violation($e)) throw $e;
        $latest=b2b_order_fetch($organizationId,$orderId);
        if ($latest===null || $latest['subscription_id']===null) throw $e;
        $result=['subscription_id'=>(int)$latest['subscription_id'],'already'=>true];
    }

    $row=b2b_order_subscription_linked($organizationId,(int)$result['subscription_id']);
    return ['subscription'=>b2b_order_subscription_format($row),'already'=>(bool)$result['already']];
}

function b2b_order_subscription_linked(int $organizationId,int $subscriptionId): array {
    $row=b2b_order_subscription_fetch($organizationId,$subscriptionId);
    if ($row===null) throw new B2BError(409,'subscription_conflict','اشتراک متصل به این سفارش پیدا نشد.');
    return $row;
}
