<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_organizations.php';
require_once __DIR__.'/b2b_teams.php';

// Task 00-B — Membership Service.
//
// Every operation resolves the membership through the organization id from the
// context, so a membership id from another organization answers 404. The two
// invariants that no ordinary membership operation may break are:
//   - the owner's membership stays active; removing or suspending it, or
//     changing its role, is refused (ownership changes only through the
//     explicit transfer operation);
//   - a caller cannot assign a role whose permissions exceed their own, and
//     the owner role is never handed out by a role assignment.
//
// Removal is a state change (status='removed', removed_at set); the row, its
// team references and its audit history are preserved.

const B2B_MEMBERSHIP_STATUSES=['invited','active','suspended','removed'];

const B2B_MEMBERSHIP_TRANSITIONS=[
    'invited'=>['removed'],
    'active'=>['suspended','removed'],
    'suspended'=>['active','removed'],
    'removed'=>[],
];

// Task 06-C — Employee & Manager capacity.
//
// Capacity is read from the organization's active subscription. Employee
// capacity counts active memberships whose role is employee; manager capacity
// counts active admin and learning_manager memberships. The owner role and
// custom roles consume no bucket, but every membership creation, activation,
// invitation acceptance and role change still requires a valid active
// subscription.
const B2B_CAPACITY_BUCKETS=[
    'employee'=>'employee',
    'admin'=>'manager',
    'learning_manager'=>'manager',
];

function b2b_membership_capacity_bucket(string $roleKey): ?string {
    $key=strtolower(trim($roleKey));
    return B2B_CAPACITY_BUCKETS[$key] ?? null;
}

function b2b_membership_active_subscription(int $organizationId): ?array {
    $now=b2b_now();
    $row=q("SELECT * FROM organization_subscriptions
        WHERE organization_id=? AND status='active' AND starts_at<=? AND (expires_at IS NULL OR expires_at>?)
        ORDER BY starts_at DESC,id DESC LIMIT 1",[$organizationId,$now,$now])->fetch(PDO::FETCH_ASSOC);
    return $row===false ? null : $row;
}

function b2b_membership_capacity_value(array $subscription,string $bucket): int {
    $column=$bucket==='employee' ? 'employee_capacity' : 'manager_capacity';
    $value=$subscription[$column] ?? null;
    if ($value===null || !b2b_is_int($value) || (int)$value<0) {
        throw new B2BError(409,'capacity_invalid','ظرفیت اشتراک سازمان معتبر نیست.');
    }
    return (int)$value;
}

function b2b_membership_capacity_usage(int $organizationId,string $bucket): int {
    $keys=array_keys(B2B_CAPACITY_BUCKETS,$bucket,true);
    $placeholders=implode(',',array_fill(0,count($keys),'?'));
    $params=array_merge([$organizationId,$organizationId],$keys);
    return (int)q("SELECT COUNT(*) FROM organization_memberships m
        INNER JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id
        WHERE m.organization_id=? AND m.status='active' AND r.organization_id=? AND r.role_key IN ($placeholders)",
        $params)->fetchColumn();
}

// Task 07-C — the overview dashboard counts every active membership of the
// organization, including the owner and custom roles that consume no capacity
// bucket. Gated by members.view so a caller without the permission can never
// read the number.
function b2b_membership_active_count(array $context): int {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)($context['organization_id'] ?? 0);
    if ($organizationId<1) return 0;
    return (int)q("SELECT COUNT(*) FROM organization_memberships WHERE organization_id=? AND status='active'",
        [$organizationId])->fetchColumn();
}

// Called inside the write transaction after the membership write, so the
// capacity read sees the write lock SQLite already granted to this transaction.
// Any competing writer can only run after this transaction commits or rolls
// back, which is what keeps two concurrent last-slot requests from both passing.
function b2b_membership_capacity_enforce(int $organizationId,string $roleKey): void {
    $subscription=b2b_membership_active_subscription($organizationId);
    if ($subscription===null) {
        throw new B2BError(409,'subscription_required','اشتراک فعال سازمان پیدا نشد؛ ظرفیت عضویت قابل بررسی نیست.');
    }
    $bucket=b2b_membership_capacity_bucket($roleKey);
    if ($bucket===null) return;
    $capacity=b2b_membership_capacity_value($subscription,$bucket);
    $usage=b2b_membership_capacity_usage($organizationId,$bucket);
    if ($usage>$capacity) {
        $label=$bucket==='employee' ? 'کارکنان' : 'مدیران';
        throw new B2BError(409,'capacity_exceeded','ظرفیت '.$label.' سازمان تکمیل شده است.');
    }
}

function b2b_membership_format(array $row,?array $role=null,?array $user=null): array {
    $item=[
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'user_id'=>(int)$row['user_id'],
        'role_id'=>(int)$row['role_id'],
        'status'=>(string)$row['status'],
        'joined_at'=>$row['joined_at']===null ? null : (string)$row['joined_at'],
        'removed_at'=>$row['removed_at']===null ? null : (string)$row['removed_at'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
    if ($role!==null) {
        $item['role_key']=(string)$role['role_key'];
        $item['role_title']=(string)$role['title'];
    }
    if ($user!==null) {
        $item['name']=(string)($user['name'] ?? '');
        $item['phone']=(string)($user['phone'] ?? '');
    }
    return $item;
}

function b2b_membership_list(array $context,array $filters=[],int $limit=100,?int $beforeId=null): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $limit=max(1,min(200,$limit));
    $sql='SELECT m.*,r.role_key AS role_key,r.title AS role_title,u.name AS user_name,u.phone AS user_phone
        FROM organization_memberships m
        INNER JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id
        INNER JOIN users u ON u.id=m.user_id
        WHERE m.organization_id=?';
    $params=[$organizationId];
    $status=trim((string)($filters['status'] ?? ''));
    if ($status!=='') {
        if (!in_array($status,B2B_MEMBERSHIP_STATUSES,true)) throw new B2BError(422,'validation_error','وضعیت عضویت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        $sql.=' AND m.status=?';
        $params[]=$status;
    }
    if ($beforeId!==null && $beforeId>0) {
        $sql.=' AND m.id<?';
        $params[]=$beforeId;
    }
    $sql.=' ORDER BY m.id DESC LIMIT '.$limit;
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $items=[];
    foreach ($rows as $row) {
        $items[]=b2b_membership_format($row,['role_key'=>$row['role_key'],'title'=>$row['role_title']],['name'=>$row['user_name'],'phone'=>$row['user_phone']]);
    }
    return $items;
}

function b2b_membership_get(array $context,int $membershipId): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $row=b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    $role=b2b_role_fetch($organizationId,(int)$row['role_id']);
    $user=q('SELECT id,name,phone FROM users WHERE id=?',[(int)$row['user_id']])->fetch();
    return b2b_membership_format($row,$role ?: null,$user ?: null);
}

function b2b_membership_is_owner_target(array $context,array $membership): bool {
    return (int)$membership['user_id']===(int)$context['organization']['owner_user_id'];
}

function b2b_membership_change_status(array $context,int $membershipId,string $newStatus): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    if (!in_array($newStatus,B2B_MEMBERSHIP_STATUSES,true)) {
        throw new B2BError(422,'validation_error','وضعیت عضویت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
    }
    $membership=b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    $oldStatus=(string)$membership['status'];
    if (!in_array($newStatus,B2B_MEMBERSHIP_TRANSITIONS[$oldStatus] ?? [],true)) {
        throw new B2BError(409,'invalid_status_transition','تغییر وضعیت عضویت از «'.$oldStatus.'» به «'.$newStatus.'» مجاز نیست.');
    }
    if (b2b_membership_is_owner_target($context,$membership)) {
        throw new B2BError(409,'owner_protected','عضویت مالک سازمان را نمی‌توان تغییر داد؛ ابتدا مالکیت را منتقل کنید.');
    }
    if ((int)$membership['user_id']===(int)$context['user_id']) {
        throw new B2BError(409,'self_protected','نمی‌توانید وضعیت عضویت خودتان را تغییر دهید.');
    }

    return b2b_transaction(function() use ($context,$organizationId,$membership,$membershipId,$oldStatus,$newStatus): array {
        $now=b2b_now();
        $removedAt=$newStatus==='removed' ? $now : null;
        $joinedAt=$membership['joined_at'] ?? $now;
        $teamCleanup=['teams_released'=>0,'managed_teams_cleared'=>0];
        if ($newStatus==='removed') {
            // Detach the member from every team in the same transaction, so a
            // removed membership keeps neither team access nor a manager
            // reference. The team service records the team-level audit events.
            $teamCleanup=b2b_teams_on_membership_removed($organizationId,$membershipId,(int)$context['user_id']);
        }
        $statement=q('UPDATE organization_memberships SET status=?,joined_at=?,removed_at=?,updated_at=? WHERE organization_id=? AND id=? AND status=?',
            [$newStatus,$joinedAt,$removedAt,$now,$organizationId,$membershipId,$oldStatus]);
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','وضعیت عضویت هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        if ($newStatus==='active') {
            $role=b2b_role_fetch($organizationId,(int)$membership['role_id']);
            b2b_membership_capacity_enforce($organizationId,$role ? (string)$role['role_key'] : '');
        }
        $removalMeta=['user_id'=>(int)$membership['user_id'],'from'=>$oldStatus,'to'=>$newStatus];
        if ($newStatus==='removed') {
            $removalMeta['teams_released']=$teamCleanup['teams_released'];
            $removalMeta['managed_teams_cleared']=$teamCleanup['managed_teams_cleared'];
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],$newStatus==='removed' ? 'membership.removed' : 'membership.status_changed','membership',$membershipId,$removalMeta);
        $updated=(array)b2b_membership_fetch($organizationId,$membershipId);
        $role=b2b_role_fetch($organizationId,(int)$updated['role_id']);
        return b2b_membership_format($updated,$role ?: null);
    });
}

function b2b_membership_assign_role(array $context,int $membershipId,int $roleId): array {
    b2b_authorization_require($context,'members.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $membership=b2b_require_scoped(b2b_membership_fetch($organizationId,$membershipId),'member_not_found','عضو پیدا نشد.');
    $role=b2b_require_scoped(b2b_role_fetch($organizationId,$roleId),'role_not_found','نقش پیدا نشد.');
    if ($membership['status']==='removed') {
        throw new B2BError(409,'member_removed','نقش عضو حذف‌شده قابل تغییر نیست.');
    }
    if (b2b_membership_is_owner_target($context,$membership)) {
        throw new B2BError(409,'owner_protected','نقش مالک سازمان از این مسیر تغییر نمی‌کند؛ از انتقال مالکیت استفاده کنید.');
    }
    if ((string)$role['role_key']==='owner') {
        throw new B2BError(409,'owner_role_reserved','نقش مالک فقط از طریق انتقال مالکیت اعطا می‌شود.');
    }
    if ((int)$membership['user_id']===(int)$context['user_id']) {
        throw new B2BError(409,'self_protected','نمی‌توانید نقش عضویت خودتان را تغییر دهید.');
    }
    $targetPermissions=array_keys(b2b_role_permissions($organizationId,$roleId));
    b2b_authorization_assert_subset($context['permissions'],$targetPermissions);

    $oldRole=b2b_role_fetch($organizationId,(int)$membership['role_id']);
    if ((int)$membership['role_id']===$roleId) {
        return b2b_membership_format($membership,$oldRole ?: null);
    }

    return b2b_transaction(function() use ($context,$organizationId,$membership,$membershipId,$role,$roleId,$oldRole): array {
        $now=b2b_now();
        $statement=q('UPDATE organization_memberships SET role_id=?,updated_at=? WHERE organization_id=? AND id=? AND role_id=? AND status=?',
            [$roleId,$now,$organizationId,$membershipId,(int)$membership['role_id'],(string)$membership['status']]);
        if ($statement->rowCount()!==1) {
            throw new B2BError(409,'invalid_status_transition','نقش یا وضعیت عضویت هم‌زمان تغییر کرد؛ دوباره تلاش کنید.');
        }
        b2b_membership_capacity_enforce($organizationId,(string)$role['role_key']);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'membership.role_changed','membership',$membershipId,[
            'user_id'=>(int)$membership['user_id'],
            'from_role_key'=>$oldRole ? (string)$oldRole['role_key'] : null,
            'to_role_key'=>(string)$role['role_key'],
        ]);
        $updated=(array)b2b_membership_fetch($organizationId,$membershipId);
        return b2b_membership_format($updated,$role);
    });
}
