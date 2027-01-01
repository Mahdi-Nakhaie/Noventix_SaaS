<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_memberships.php';
require_once __DIR__.'/b2b_entitlements.php';

// Task 06-G — centralized organization feature entitlement check.
//
// This is the single place that answers "does this organization have feature
// X?" for the B2B backend. It is deliberately independent of RBAC: a
// permission (organization.view, billing.view, ...) never grants a feature,
// and a feature entitlement never grants a permission. Routes call this check
// in addition to their own permission check.
//
// The decision is read from organization_entitlements only. It requires:
//   - a real organization row;
//   - an active membership of the calling user in that organization;
//   - an active subscription whose validity window contains the current time
//     (same definition as Task 06-C, b2b_membership_active_subscription);
//   - an enabled entitlement row for the same organization, the same feature
//     key, tied to that active subscription id.
// No B2C table (users' subscriptions / plans) is read here, so a B2C plan can
// never unlock an organization feature. The check writes nothing and emits no
// audit event.

const B2B_FEATURE_ACCESS_REASONS=[
    'allowed',
    'context_invalid',
    'organization_not_found',
    'membership_inactive',
    'feature_invalid',
    'feature_excluded',
    'subscription_missing',
    'entitlement_missing',
];

// Evaluates access for an organization context established by
// b2b_context_require(). The context snapshot is never trusted on its own:
// the organization, membership, role, subscription and entitlement are
// re-read so a suspended membership or an expired subscription denies access
// immediately. Returns a decision array and never throws for absent access;
// callers that need an API error use b2b_feature_access_require().
function b2b_feature_access_check(array $context,string $featureKey): array {
    $organizationId=(int)($context['organization_id'] ?? 0);
    $userId=(int)($context['user_id'] ?? 0);
    $key=trim($featureKey);
    $decision=[
        'allowed'=>false,
        'reason'=>'context_invalid',
        'organization_id'=>$organizationId,
        'user_id'=>$userId,
        'feature_key'=>$key,
        'subscription_id'=>null,
        'entitlement_id'=>null,
    ];

    if ($key==='') {
        $decision['reason']='feature_invalid';
        return $decision;
    }

    if (!is_array($context['membership'] ?? null) || (int)($context['membership']['id'] ?? 0)<1) {
        return $decision;
    }

    $organization=$organizationId>0 ? b2b_organization_row($organizationId) : null;
    if (!$organization) {
        $decision['reason']='organization_not_found';
        return $decision;
    }

    if ($userId<1) return $decision;

    $membership=b2b_membership_for_user($organizationId,$userId);
    if (!$membership || $membership['status']!=='active') {
        $decision['reason']='membership_inactive';
        return $decision;
    }
    if ((int)$membership['id']!==(int)$context['membership']['id']) {
        $decision['reason']='membership_inactive';
        return $decision;
    }
    $role=b2b_role_fetch($organizationId,(int)$membership['role_id']);
    if (!$role) {
        $decision['reason']='membership_inactive';
        return $decision;
    }

    // AI Tutor and AI Debugger are excluded from every organization plan
    // (Task 03-B); an organization entitlement can never enable them even if a
    // stray row exists.
    if (in_array($key,b2b_pricing_excluded_features(),true)) {
        $decision['reason']='feature_excluded';
        return $decision;
    }

    $lookup=b2b_read_retry(function() use ($organizationId,$key): array {
        $subscription=b2b_membership_active_subscription($organizationId);
        if ($subscription===null) return ['subscription'=>null,'entitlement'=>null];
        $entitlement=q('SELECT id FROM organization_entitlements
            WHERE organization_id=? AND subscription_id=? AND feature_key=? AND enabled=1
            LIMIT 1',[$organizationId,(int)$subscription['id'],$key])->fetch(PDO::FETCH_ASSOC);
        return ['subscription'=>$subscription,'entitlement'=>$entitlement===false ? null : $entitlement];
    });

    if ($lookup['subscription']===null) {
        $decision['reason']='subscription_missing';
        return $decision;
    }
    $decision['subscription_id']=(int)$lookup['subscription']['id'];
    if ($lookup['entitlement']===null) {
        $decision['reason']='entitlement_missing';
        return $decision;
    }

    $decision['allowed']=true;
    $decision['reason']='allowed';
    $decision['entitlement_id']=(int)$lookup['entitlement']['id'];
    return $decision;
}

function b2b_feature_access_can(array $context,string $featureKey): bool {
    return b2b_feature_access_check($context,$featureKey)['allowed'];
}

// The API-facing guard: returns the allowed decision or throws the specific
// B2BError the JSON layer already maps (403 feature_not_entitled, 403
// membership_inactive, 404 organization_not_found, 422 validation_error).
function b2b_feature_access_require(array $context,string $featureKey): array {
    $decision=b2b_feature_access_check($context,$featureKey);
    switch ($decision['reason']) {
        case 'allowed':
            return $decision;
        case 'feature_invalid':
            throw new B2BError(422,'validation_error','کلید قابلیت معتبر نیست.',['feature_key'=>'کلید قابلیت معتبر نیست.']);
        case 'organization_not_found':
            throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');
        case 'context_invalid':
            throw new B2BError(403,'membership_inactive','عضویت شما در این سازمان فعال نیست.');
        case 'membership_inactive':
            throw new B2BError(403,'membership_inactive','عضویت شما در این سازمان فعال نیست.');
        case 'feature_excluded':
        case 'subscription_missing':
        case 'entitlement_missing':
        default:
            throw new B2BError(403,'feature_not_entitled','این قابلیت در اشتراک فعال سازمان شما در دسترس نیست.',[
                'feature_key'=>$decision['feature_key'],
            ]);
    }
}

// Convenience entry points that start from the authenticated user and the
// organization id instead of an already-resolved context. They resolve the
// context through the same fail-closed guard (404 for another tenant, 403 for
// an inactive own membership), then run the central check.
function b2b_feature_access_check_user(array $user,int $organizationId,string $featureKey): array {
    return b2b_feature_access_check(b2b_context_require($user,$organizationId),$featureKey);
}

function b2b_feature_access_require_user(array $user,int $organizationId,string $featureKey): array {
    return b2b_feature_access_require(b2b_context_require($user,$organizationId),$featureKey);
}