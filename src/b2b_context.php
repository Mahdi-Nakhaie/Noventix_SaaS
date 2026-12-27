<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_common.php';

// Task 00-B — organization context and tenant-scoped lookups.
//
// The context is the single, server-side answer to "which organization is this
// request acting in, and on whose authority". It is established from the
// authenticated session user and the organization id in the request path, then
// validated against a real active membership. Nothing in a request body or
// query string can widen it: the id narrows which membership is consulted, it
// never grants one.
//
// Every lookup that touches a tenant-owned table takes the organization id as
// its first argument and includes it in the WHERE clause, so a record id from
// another tenant resolves to "not found" instead of leaking across tenants.

// The organization row itself is not tenant-owned (it is the tenant); this
// lookup is internal and every caller must have established the id from a
// validated context or a fresh creation.
function b2b_organization_row(int $organizationId): ?array {
    $row=q('SELECT * FROM organizations WHERE id=?',[$organizationId])->fetch();
    return $row ?: null;
}

function b2b_membership_fetch(int $organizationId,int $membershipId): ?array {
    $row=q('SELECT * FROM organization_memberships WHERE organization_id=? AND id=?',[$organizationId,$membershipId])->fetch();
    return $row ?: null;
}

function b2b_membership_for_user(int $organizationId,int $userId): ?array {
    $row=q('SELECT * FROM organization_memberships WHERE organization_id=? AND user_id=?',[$organizationId,$userId])->fetch();
    return $row ?: null;
}

function b2b_role_fetch(int $organizationId,int $roleId): ?array {
    $row=q('SELECT * FROM organization_roles WHERE organization_id=? AND id=?',[$organizationId,$roleId])->fetch();
    return $row ?: null;
}

function b2b_invitation_fetch(int $organizationId,int $invitationId): ?array {
    $row=q('SELECT * FROM organization_invitations WHERE organization_id=? AND id=?',[$organizationId,$invitationId])->fetch();
    return $row ?: null;
}

// The effective permission set of a role, read from the database every time so
// a permission change is visible on the next request without a session cache.
function b2b_role_permissions(int $organizationId,int $roleId): array {
    $keys=q('SELECT rp.permission_key FROM organization_role_permissions rp
            INNER JOIN organization_permissions p ON p.permission_key=rp.permission_key
            WHERE rp.organization_id=? AND rp.role_id=? ORDER BY rp.permission_key',[$organizationId,$roleId])->fetchAll(PDO::FETCH_COLUMN);
    $set=[];
    foreach ($keys as $key) $set[(string)$key]=true;
    return $set;
}

// Establish the request's organization context and fail closed.
//
// An organization the caller has no membership in answers 404 so the API never
// discloses that another tenant's organization exists. A membership that exists
// but is not active (invited, suspended, removed) is the caller's own earlier
// relationship, so it answers 403 with a distinct code.
function b2b_context_require(array $user,int $organizationId): array {
    $userId=(int)($user['id'] ?? 0);
    if ($userId<1) throw new B2BError(401,'auth_required','برای استفاده از این بخش وارد حساب خود شوید.');
    if ($organizationId<1) throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');

    $organization=b2b_organization_row($organizationId);
    if (!$organization) throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');

    $membership=b2b_membership_for_user($organizationId,$userId);
    if (!$membership) throw new B2BError(404,'organization_not_found','سازمان پیدا نشد.');
    if ($membership['status']!=='active') {
        throw new B2BError(403,'membership_inactive','عضویت شما در این سازمان فعال نیست.');
    }

    $role=b2b_role_fetch($organizationId,(int)$membership['role_id']);
    if (!$role) throw new B2BError(403,'membership_inactive','نقش عضویت شما در این سازمان معتبر نیست.');

    return [
        'organization_id'=>$organizationId,
        'user_id'=>$userId,
        'organization'=>$organization,
        'membership'=>$membership,
        'role'=>$role,
        'role_key'=>(string)$role['role_key'],
        'permissions'=>b2b_role_permissions($organizationId,(int)$membership['role_id']),
    ];
}

// The organization lifecycle states in which memberships, invitations and
// profile edits are accepted. Suspended and closed organizations keep their
// history and stay readable, but never change.
const B2B_WRITABLE_ORGANIZATION_STATUSES=['pending','active'];

function b2b_context_require_writable(array $context): void {
    $status=(string)($context['organization']['status'] ?? '');
    if (!in_array($status,B2B_WRITABLE_ORGANIZATION_STATUSES,true)) {
        throw new B2BError(409,'organization_not_writable','سازمان در وضعیت فعلی قابل تغییر نیست.');
    }
}

// A required tenant-owned row or a concealed 404. The parameter names the
// resource so a caller gets the right message without a second query.
function b2b_require_scoped(?array $row,string $code,string $message): array {
    if (!$row) throw new B2BError(404,$code,$message);
    return $row;
}
