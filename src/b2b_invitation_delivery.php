<?php
declare(strict_types=1);

// Task 00-C — invitation delivery provider boundary.
//
// The platform has exactly one outbound messaging provider today: SMS.ir, used
// by the login verification code (src/auth.php). There is no e-mail sender.
// This file is the narrow boundary between the invitation lifecycle and that
// provider: it chooses the channel from the invitation recipient, reports
// whether the channel is configured, and performs one send. It never touches
// the database, so the caller (b2b_invitations.php) owns state and audit.
//
// Configuration (all read through config_value, i.e. the process environment
// or the protected env file; nothing is hardcoded):
//   SMSIR_API_KEY               existing SMS.ir credential (shared with OTP)
//   INVITATION_SMS_TEMPLATE_ID  SMS.ir template id approved for invitations
//   INVITATION_SMS_PARAMETER    template parameter name (default: Token)
//
// When the SMS template id is missing, or the recipient is an e-mail (no
// e-mail provider exists), the boundary reports `not_configured` and sends
// nothing. It never falls back to another channel and never invents a
// credential. A test can replace the transport by setting
// $GLOBALS['b2b_invitation_transport'] to a callable that receives
// ($channel, $recipient, $token) and returns bool; the payment gateway uses
// the same seam convention.

const B2B_INVITATION_DELIVERY_CHANNELS=['sms','email'];

function b2b_invitation_delivery_channel_for(array $invitation): ?string {
    if (($invitation['invited_phone'] ?? null)!==null && trim((string)$invitation['invited_phone'])!=='') return 'sms';
    if (($invitation['invited_email'] ?? null)!==null && trim((string)$invitation['invited_email'])!=='') return 'email';
    return null;
}

function b2b_invitation_delivery_recipient(array $invitation): ?string {
    $channel=b2b_invitation_delivery_channel_for($invitation);
    if ($channel==='sms') return trim((string)$invitation['invited_phone']);
    if ($channel==='email') return strtolower(trim((string)$invitation['invited_email']));
    return null;
}

function b2b_invitation_delivery_sms_configured(): bool {
    $apiKey=(string)config_value('SMSIR_API_KEY','');
    $templateId=filter_var(config_value('INVITATION_SMS_TEMPLATE_ID'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $parameter=trim((string)(config_value('INVITATION_SMS_PARAMETER') ?: 'Token'));
    return $apiKey!=='' && $templateId!==false && $parameter!=='' && function_exists('curl_init');
}

function b2b_invitation_delivery_configured(string $channel): bool {
    if ($channel==='sms') return b2b_invitation_delivery_sms_configured();
    // No e-mail provider is integrated in this codebase; until one is wired
    // through this boundary the e-mail channel stays explicitly unconfigured.
    return false;
}

// One delivery attempt. Returns ['status'=>'delivered'|'failed'|'not_configured','reason'=>string|null].
// The token and recipient are passed to the provider and nowhere else; a
// failed send logs only the provider answer, never the recipient or token.
function b2b_invitation_delivery_send(string $channel,string $recipient,string $token): array {
    if (!b2b_invitation_delivery_configured($channel)) {
        return ['status'=>'not_configured','reason'=>'channel_not_configured'];
    }
    $transport=$GLOBALS['b2b_invitation_transport'] ?? null;
    if (is_callable($transport)) {
        try {
            $sent=(bool)$transport($channel,$recipient,$token);
        } catch (Throwable $e) {
            log_warning('b2b','invitation_delivery','invitation transport raised an error',[
                'channel'=>$channel,
                'exception'=>get_class($e),
            ]);
            return ['status'=>'failed','reason'=>'transport_error'];
        }
        return $sent
            ? ['status'=>'delivered','reason'=>null]
            : ['status'=>'failed','reason'=>'provider_failed'];
    }
    if ($channel==='sms') {
        return b2b_invitation_delivery_sms_send($recipient,$token)
            ? ['status'=>'delivered','reason'=>null]
            : ['status'=>'failed','reason'=>'provider_failed'];
    }
    return ['status'=>'failed','reason'=>'unsupported_channel'];
}

function b2b_invitation_delivery_sms_send(string $phone,string $token): bool {
    $apiKey=(string)config_value('SMSIR_API_KEY','');
    $templateId=filter_var(config_value('INVITATION_SMS_TEMPLATE_ID'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $parameter=trim((string)(config_value('INVITATION_SMS_PARAMETER') ?: 'Token'));
    if ($apiKey==='' || $templateId===false || $parameter==='' || !function_exists('curl_init')) return false;
    $ch=curl_init('https://api.sms.ir/v1/send/verify');
    curl_setopt_array($ch,[
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>json_encode(['mobile'=>$phone,'templateId'=>$templateId,'parameters'=>[['name'=>$parameter,'value'=>$token]]],JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','x-api-key: '.$apiKey],
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_TIMEOUT=>10,
        CURLOPT_CONNECTTIMEOUT=>4,
        CURLOPT_FOLLOWLOCATION=>false,
    ]);
    $result=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $body=is_string($result) ? json_decode($result,true) : null;
    if ($status===200 && is_array($body) && (int)($body['status'] ?? 0)===1) return true;
    log_warning('b2b','invitation_delivery','SMS.ir invitation send failed',[
        'http_status'=>$status,
        'provider_status'=>is_array($body) ? (string)($body['status'] ?? 'unknown') : 'invalid-response',
        'provider_message'=>is_array($body) && isset($body['message']) && is_string($body['message']) ? $body['message'] : null,
    ]);
    return false;
}
