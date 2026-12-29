<?php
declare(strict_types=1);

// Public B2B pricing calculator quote endpoint (/api/pricing/quote) — Task 04.
//
// The smallest bridge between the interactive calculator and the approved
// commercial rules in src/b2b_pricing.php. It parses the four selection fields,
// delegates validation to b2b_pricing_validate_selection() and pricing to
// b2b_pricing_quote(), and computes, mirrors or caches no price of its own.
// The endpoint is read-only (GET) and answers JSON.

const B2B_PRICING_QUOTE_PLAN = 'pro';

// Pure response builder: [int $status, array $body] for a raw query array.
// Integer fields arrive as strings; a value that is not a plain decimal
// integer is passed through untouched so the pricing engine itself reports
// the field error code (no second copy of the rules lives here).
function b2b_pricing_quote_response(array $query): array {
    $selection=[];
    foreach (['employees','managers','storage_gb'] as $field) {
        if (!array_key_exists($field,$query)) continue;
        $raw=$query[$field];
        $selection[$field]=(is_string($raw) && preg_match('/^[0-9]{1,6}$/D',$raw)===1) ? (int)$raw : $raw;
    }
    if (array_key_exists('billing_period',$query)) $selection['billing_period']=$query['billing_period'];

    $errors=b2b_pricing_validate_selection(B2B_PRICING_QUOTE_PLAN,$selection);
    if ($errors) {
        return [422,['ok'=>false,'error'=>['code'=>'invalid_selection','fields'=>$errors]]];
    }
    try {
        $quote=b2b_pricing_quote(B2B_PRICING_QUOTE_PLAN,$selection);
    } catch (B2BPricingError $e) {
        return [422,['ok'=>false,'error'=>['code'=>'invalid_selection','fields'=>$e->fields]]];
    } catch (Throwable $e) {
        return [500,['ok'=>false,'error'=>['code'=>'calculation_failed','fields'=>[]]]];
    }
    return [200,['ok'=>true,'quote'=>b2b_pricing_quote_payload($quote)]];
}

// The numeric part of a quote the calculator renders. Every field is copied
// from b2b_pricing_quote(); nothing is derived here.
function b2b_pricing_quote_payload(array $quote): array {
    return [
        'plan_key'=>$quote['plan_key'],
        'billing_period'=>$quote['billing_period'],
        'months'=>$quote['months'],
        'employees'=>$quote['employees'],
        'managers'=>$quote['managers'],
        'storage_gb'=>$quote['storage_gb'],
        'included_employees'=>$quote['included_employees'],
        'included_managers'=>$quote['included_managers'],
        'extra_employees'=>$quote['extra_employees'],
        'extra_managers'=>$quote['extra_managers'],
        'monthly_breakdown'=>$quote['monthly_breakdown'],
        'monthly_toman'=>$quote['monthly_toman'],
        'subtotal_toman'=>$quote['subtotal_toman'],
        'discount_percent'=>$quote['discount_percent'],
        'discount_toman'=>$quote['discount_toman'],
        'payable_toman'=>$quote['payable_toman'],
        'monthly_equivalent_toman'=>$quote['monthly_equivalent_toman'],
    ];
}

// Sends the JSON response for the current GET query.
function b2b_pricing_quote_endpoint(): void {
    [$status,$body]=b2b_pricing_quote_response($_GET);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
