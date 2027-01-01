<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_entitlements.php';

// Task 00-B — Organization Service.
//
// Creating an organization is one transaction that writes the organization,
// its four system roles (Owner, Admin, Learning Manager, Employee) with their
// default permission rows, and the owner's active membership. The owner can
// therefore act on the organization immediately, and the ownership column and
// the owner-role membership can never exist apart.
//
// Status changes follow an explicit transition map; protected columns (slug,
// status, owner_user_id) are never writable through the update operation, and
// an ownership change is its own validated operation.

const B2B_ORGANIZATION_TRANSITIONS=[
    'pending'=>['active','closed'],
    'active'=>['suspended','closed'],
    'suspended'=>['active','closed'],
    'closed'=>[],
];

function b2b_organization_format(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'name'=>(string)$row['name'],
        'slug'=>(string)$row['slug'],
        'legal_name'=>$row['legal_name']===null ? null : (string)$row['legal_name'],
        'status'=>(string)$row['status'],
        'contact_email'=>$row['contact_email']===null ? null : (string)$row['contact_email'],
        'contact_phone'=>$row['contact_phone']===null ? null : (string)$row['contact_phone'],
        'owner_user_id'=>(int)$row['owner_user_id'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

function b2b_organization_provision_roles(int $organizationId,string $now): array {
    $roleIds=[];
    foreach (b2b_system_role_catalogue() as $roleKey=>$definition) {
        q('INSERT INTO organization_roles(organization_id,role_key,title,description,is_system,created_at,updated_at) VALUES (?,?,?,?,1,?,?)',
            [$organizationId,$roleKey,$definition['title'],$definition['description'],$now,$now]);
        $roleId=(int)db()->lastInsertId();
        foreach ($definition['permissions'] as $permission) {
            q('INSERT INTO organization_role_permissions(organization_id,role_id,permission_key,created_at) VALUES (?,?,?,?)',
                [$organizationId,$roleId,$permission,$now]);
        }
        $roleIds[$roleKey]=$roleId;
    }
    return $roleIds;
}

function b2b_organization_slug_available(string $slug): bool {
    return !(bool)q('SELECT 1 FROM organizations WHERE slug=?',[$slug])->fetchColumn();
}

function b2b_organization_generate_slug(string $name): string {
    $base=b2b_slugify($name);
    if (strlen($base)<2) $base='org';
    $base=substr($base,0,50);
    $candidate=$base;
    for ($suffix=2;$suffix<=100;$suffix++) {
        if (b2b_organization_slug_available($candidate)) return $candidate;
        $candidate=$base.'-'.$suffix;
    }
    throw new B2BError(409,'slug_taken','نشانی یکتای سازمان در دسترس نیست؛ نام دیگری انتخاب کنید.');
}

// Task 06-F — every new organization starts on the Free plan with a valid
// active subscription. Capacities come from b2b_pricing_quote('free') through
// the entitlement translation layer so the stored snapshot matches the priced
// catalogue exactly. The operation is idempotent: an organization that already
// has an active subscription keeps it and nothing is written. It runs inside
// the caller's transaction (or opens its own when called directly), so the
// subscription, its entitlements and its audit event commit or roll back with
// the organization.
function b2b_organization_free_subscription_ensure(int $organizationId,?string $now=null): array {
    if ($organizationId<1) throw new InvalidArgumentException('A subscription requires an organization.');
    return b2b_transaction(function(PDO $db) use ($organizationId,$now): array {
        b2b_require_scoped(b2b_organization_row($organizationId),'organization_not_found','سازمان پیدا نشد.');
        $now=$now ?? b2b_now();
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            // Serialize concurrent ensures for the same organization on MySQL.
            q('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$organizationId]);
        }
        $existing=(int)q("SELECT id FROM organization_subscriptions WHERE organization_id=? AND status='active' AND starts_at<=? AND (expires_at IS NULL OR expires_at>?) ORDER BY starts_at DESC, id DESC LIMIT 1",[$organizationId,$now,$now])->fetchColumn();
        if ($existing>0) return ['subscription_id'=>$existing,'already'=>true];

        $capacities=b2b_entitlement_subscription_capacities(b2b_pricing_quote('free'));
        q('INSERT INTO organization_subscriptions(organization_id,plan_key,status,starts_at,expires_at,auto_renew,renewed_from_id,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$organizationId,$capacities['plan_key'],'active',$now,null,0,null,$capacities['employee_capacity'],$capacities['manager_capacity'],$capacities['storage_bytes'],$capacities['code_execution_limit'],$capacities['code_execution_window_minutes'],$now,$now]);
        $subscriptionId=(int)$db->lastInsertId();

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
            'plan_key'=>$capacities['plan_key'],
            'source'=>'organization_create',
            'starts_at'=>$now,
            'expires_at'=>null,
            'employee_capacity'=>$capacities['employee_capacity'],
            'manager_capacity'=>$capacities['manager_capacity'],
            'storage_bytes'=>$capacities['storage_bytes'],
            'code_execution_limit'=>$capacities['code_execution_limit'],
            'code_execution_window_minutes'=>$capacities['code_execution_window_minutes'],
        ]);
        return ['subscription_id'=>$subscriptionId,'already'=>false];
    });
}

function b2b_organization_create(array $user,array $input): array {
    $userId=(int)($user['id'] ?? 0);
    if ($userId<1) throw new B2BError(401,'auth_required','برای ساخت سازمان وارد حساب خود شوید.');

    $name=(string)b2b_field_string($input,'name',2,200,'نام سازمان');
    $requestedSlug=$input['slug'] ?? null;
    $slug=null;
    if ($requestedSlug!==null && trim((string)$requestedSlug)!=='') {
        $slug=b2b_slugify((string)$requestedSlug);
        if (strlen($slug)<2 || strlen($slug)>60) {
            throw new B2BError(422,'validation_error','نشانی سازمان باید بین ۲ تا ۶۰ نویسهٔ لاتین کوچک، عدد یا خط تیره باشد.',['slug'=>'نشانی سازمان معتبر نیست.']);
        }
    }
    $legalName=b2b_field_string($input,'legal_name',0,255,'نام حقوقی',false);
    $contactEmail=b2b_normalize_email(b2b_field_string($input,'contact_email',0,255,'ایمیل تماس',false));
    $contactPhone=b2b_normalize_phone(b2b_field_string($input,'contact_phone',0,32,'شمارهٔ تماس',false));

    return b2b_transaction(function(PDO $db) use ($userId,$name,$slug,$legalName,$contactEmail,$contactPhone): array {
        $now=b2b_now();
        $finalSlug=$slug ?? b2b_organization_generate_slug($name);
        if ($slug!==null && !b2b_organization_slug_available($slug)) {
            throw new B2BError(409,'slug_taken','این نشانی سازمان قبلاً استفاده شده است.',['slug'=>'این نشانی قبلاً استفاده شده است.']);
        }
        try {
            q('INSERT INTO organizations(name,slug,legal_name,status,contact_email,contact_phone,owner_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
                [$name,$finalSlug,$legalName,'pending',$contactEmail,$contactPhone,$userId,$now,$now]);
        } catch (PDOException $e) {
            if (b2b_is_constraint_violation($e)) throw new B2BError(409,'slug_taken','این نشانی سازمان قبلاً استفاده شده است.',['slug'=>'این نشانی قبلاً استفاده شده است.']);
            throw $e;
        }
        $organizationId=(int)$db->lastInsertId();
        $roleIds=b2b_organization_provision_roles($organizationId,$now);
        q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at,removed_at,created_at,updated_at) VALUES (?,?,?,?,?,NULL,?,?)',
            [$organizationId,$userId,$roleIds['owner'],'active',$now,$now,$now]);
        $membershipId=(int)$db->lastInsertId();

        b2b_audit_record($organizationId,'user',$userId,'organization.created','organization',$organizationId,['name'=>$name,'slug'=>$finalSlug]);
        b2b_audit_record($organizationId,'user',$userId,'membership.created','membership',$membershipId,['user_id'=>$userId,'role_key'=>'owner']);
        b2b_organization_free_subscription_ensure($organizationId,$now);

        return [
            'organization'=>b2b_organization_format((array)b2b_organization_row($organizationId)),
            'membership'=>[
                'id'=>$membershipId,
                'user_id'=>$userId,
                'status'=>'active',
                'role_key'=>'owner',
            ],
        ];
    });
}

// Every organization the authenticated user can currently enter: active
// membership only, so a suspended or removed membership does not advertise the
// organization in the switcher.
function b2b_organization_list_for_user(array $user): array {
    $userId=(int)($user['id'] ?? 0);
    if ($userId<1) throw new B2BError(401,'auth_required','برای استفاده از این بخش وارد حساب خود شوید.');
    $rows=b2b_read_retry(fn()=>q('SELECT o.*,m.id AS membership_id,m.joined_at AS membership_joined_at,r.role_key AS role_key,r.title AS role_title
        FROM organization_memberships m
        INNER JOIN organizations o ON o.id=m.organization_id
        INNER JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id
        WHERE m.user_id=? AND m.status=? ORDER BY o.name ASC, o.id ASC',[$userId,'active'])->fetchAll());
    $items=[];
    foreach ($rows as $row) {
        $items[]=[
            'id'=>(int)$row['id'],
            'name'=>(string)$row['name'],
            'slug'=>(string)$row['slug'],
            'status'=>(string)$row['status'],
            'membership_id'=>(int)$row['membership_id'],
            'role_key'=>(string)$row['role_key'],
            'role_title'=>(string)$row['role_title'],
            'joined_at'=>(string)$row['membership_joined_at'],
        ];
    }
    return $items;
}

function b2b_organization_get(array $context): array {
    b2b_authorization_require($context,'organization.view');
    $permissions=array_keys($context['permissions']);
    sort($permissions);
    return [
        'organization'=>b2b_organization_format($context['organization']),
        'membership'=>[
            'id'=>(int)$context['membership']['id'],
            'user_id'=>(int)$context['membership']['user_id'],
            'status'=>(string)$context['membership']['status'],
            'joined_at'=>(string)$context['membership']['joined_at'],
            'role_key'=>(string)$context['role']['role_key'],
            'role_title'=>(string)$context['role']['title'],
        ],
        'permissions'=>$permissions,
    ];
}

const B2B_ORGANIZATION_PROTECTED_FIELDS=['id','slug','status','owner_user_id','created_at','updated_at','plan_key','subscription_id'];

function b2b_organization_update(array $context,array $input): array {
    b2b_authorization_require($context,'organization.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    foreach (B2B_ORGANIZATION_PROTECTED_FIELDS as $field) {
        if (array_key_exists($field,$input)) {
            throw new B2BError(422,'protected_field','این فیلد از این مسیر قابل تغییر نیست.',[$field=>'این فیلد فقط‌خواندنی است.']);
        }
    }

    $changes=[];
    $params=[];
    if (array_key_exists('name',$input)) {
        $changes['name']=(string)b2b_field_string($input,'name',2,200,'نام سازمان');
        $params[]=$changes['name'];
    }
    if (array_key_exists('legal_name',$input)) {
        $changes['legal_name']=b2b_field_string($input,'legal_name',0,255,'نام حقوقی',false);
        $params[]=$changes['legal_name'];
    }
    if (array_key_exists('contact_email',$input)) {
        $changes['contact_email']=b2b_normalize_email(b2b_field_string($input,'contact_email',0,255,'ایمیل تماس',false));
        $params[]=$changes['contact_email'];
    }
    if (array_key_exists('contact_phone',$input)) {
        $changes['contact_phone']=b2b_normalize_phone(b2b_field_string($input,'contact_phone',0,32,'شمارهٔ تماس',false));
        $params[]=$changes['contact_phone'];
    }
    if ($changes===[]) {
        throw new B2BError(422,'validation_error','هیچ فیلد قابل تغییری فرستاده نشده است.');
    }

    return b2b_transaction(function() use ($organizationId,$context,$changes,$params): array {
        $assignments=[];
        foreach (array_keys($changes) as $column) $assignments[]=$column.'=?';
        $assignments[]='updated_at=?';
        $params[]=b2b_now();
        $params[]=$organizationId;
        q('UPDATE organizations SET '.implode(',',$assignments).' WHERE id=?',$params);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'organization.updated','organization',$organizationId,['fields'=>array_keys($changes)]);
        return b2b_organization_format((array)b2b_organization_row($organizationId));
    });
}

function b2b_organization_set_status(array $context,string $newStatus): array {
    b2b_authorization_require($context,'organization.manage');
    $organizationId=(int)$context['organization_id'];
    $oldStatus=(string)$context['organization']['status'];
    if (!array_key_exists($newStatus,B2B_ORGANIZATION_TRANSITIONS)) {
        throw new B2BError(422,'validation_error','وضعیت سازمان معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
    }
    if (!in_array($newStatus,B2B_ORGANIZATION_TRANSITIONS[$oldStatus],true)) {
        throw new B2BError(409,'invalid_status_transition','تغییر وضعیت از «'.$oldStatus.'» به «'.$newStatus.'» مجاز نیست.');
    }
    return b2b_transaction(function() use ($context,$organizationId,$oldStatus,$newStatus): array {
        q('UPDATE organizations SET status=?,updated_at=? WHERE id=? AND status=?',[$newStatus,b2b_now(),$organizationId,$oldStatus]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'organization.status_changed','organization',$organizationId,['from'=>$oldStatus,'to'=>$newStatus]);
        return b2b_organization_format((array)b2b_organization_row($organizationId));
    });
}

// Ownership transfer is the only path to the owner role. It requires the
// current owner, an active target membership in the same organization, and
// swaps the two memberships between the owner and admin system roles in one
// transaction.
function b2b_organization_transfer_ownership(array $context,int $newMembershipId): array {
    b2b_authorization_require($context,'organization.manage');
    if (!b2b_authorization_is_owner($context)) {
        throw new B2BError(403,'owner_required','انتقال مالکیت فقط توسط مالک فعلی سازمان انجام می‌شود.');
    }
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $currentOwnerUserId=(int)$context['user_id'];

    $target=b2b_require_scoped(b2b_membership_fetch($organizationId,$newMembershipId),'member_not_found','عضو پیدا نشد.');
    if ((int)$target['user_id']===$currentOwnerUserId) {
        throw new B2BError(409,'owner_already','این عضویت متعلق به مالک فعلی است.');
    }
    if ($target['status']!=='active') {
        throw new B2BError(409,'member_not_active','فقط عضو فعال سازمان می‌تواند مالکیت را دریافت کند.');
    }
    $ownerRole=b2b_role_find_by_key($organizationId,'owner');
    $adminRole=b2b_role_find_by_key($organizationId,'admin');
    if (!$ownerRole || !$adminRole) throw new B2BError(409,'role_catalogue_incomplete','نقش‌های سیستمی سازمان کامل نیستند.');

    return b2b_transaction(function() use ($context,$organizationId,$currentOwnerUserId,$target,$ownerRole,$adminRole): array {
        $now=b2b_now();
        $newOwnerUserId=(int)$target['user_id'];
        q('UPDATE organizations SET owner_user_id=?,updated_at=? WHERE id=?',[$newOwnerUserId,$now,$organizationId]);
        q('UPDATE organization_memberships SET role_id=?,updated_at=? WHERE organization_id=? AND id=?',[(int)$ownerRole['id'],$now,$organizationId,(int)$target['id']]);
        q('UPDATE organization_memberships SET role_id=?,updated_at=? WHERE organization_id=? AND id=?',[(int)$adminRole['id'],$now,$organizationId,(int)$context['membership']['id']]);
        b2b_membership_capacity_enforce($organizationId,'admin');

        b2b_audit_record($organizationId,'user',$currentOwnerUserId,'organization.ownership_transferred','organization',$organizationId,[
            'from_user_id'=>$currentOwnerUserId,
            'to_user_id'=>$newOwnerUserId,
        ]);
        b2b_audit_record($organizationId,'user',$currentOwnerUserId,'membership.role_changed','membership',(int)$target['id'],[
            'user_id'=>$newOwnerUserId,
            'from_role_key'=>(string)$context['role']['role_key'],
            'to_role_key'=>'owner',
            'reason'=>'ownership_transfer',
        ]);
        b2b_audit_record($organizationId,'user',$currentOwnerUserId,'membership.role_changed','membership',(int)$context['membership']['id'],[
            'user_id'=>$currentOwnerUserId,
            'from_role_key'=>(string)$context['role']['role_key'],
            'to_role_key'=>'admin',
            'reason'=>'ownership_transfer',
        ]);

        return [
            'organization'=>b2b_organization_format((array)b2b_organization_row($organizationId)),
            'previous_owner_user_id'=>$currentOwnerUserId,
            'owner_user_id'=>$newOwnerUserId,
        ];
    });
}
