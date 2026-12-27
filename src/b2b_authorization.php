<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';

// Task 00-B — role-based access control and the centralized authorization
// check.
//
// Authorization is permission-based and data-driven: the effective set comes
// from organization_role_permissions for the caller's current role. No
// authorization decision compares role names, and no request parameter can add
// a permission. Role names matter in exactly one place — protecting the system
// roles (owner, admin, learning_manager, employee) from ordinary edits, and
// reserving the owner role for the explicit ownership-transfer operation.

// The default catalogue used when an organization is provisioned. It is a
// provisioning template only: once written to organization_roles and
// organization_role_permissions, the database is the source of truth and the
// roles stay editable as data (except the system roles' protection rules).
function b2b_system_role_catalogue(): array {
    return [
        'owner'=>[
            'title'=>'Owner',
            'description'=>'Full access to the organization',
            'permissions'=>array_keys(b2b_permission_catalogue()),
        ],
        'admin'=>[
            'title'=>'Admin',
            'description'=>'Manages the organization, its people and learning',
            'permissions'=>[
                'organization.view','organization.manage','members.view','members.manage',
                'roles.view','roles.manage','teams.view','teams.manage','learning.manage',
                'billing.view','usage.view','audit.view',
            ],
        ],
        'learning_manager'=>[
            'title'=>'Learning Manager',
            'description'=>'Manages learning content for the organization',
            'permissions'=>['organization.view','members.view','teams.view','learning.manage','usage.view'],
        ],
        'employee'=>[
            'title'=>'Employee',
            'description'=>'Belongs to the organization and its teams',
            'permissions'=>['organization.view','teams.view'],
        ],
    ];
}

const B2B_SYSTEM_ROLE_KEYS=['owner','admin','learning_manager','employee'];

function b2b_authorization_can(array $context,string $permissionKey): bool {
    return $permissionKey!=='' && isset($context['permissions'][$permissionKey]);
}

function b2b_authorization_require(array $context,string $permissionKey): void {
    if (!b2b_authorization_can($context,$permissionKey)) {
        throw new B2BError(403,'forbidden','برای انجام این عملیات دسترسی لازم را ندارید.');
    }
}

// The owner is the one identity recorded on organizations.owner_user_id; the
// role row mirrors that fact but the column is the durable source of truth.
function b2b_authorization_is_owner(array $context): bool {
    return (int)($context['organization']['owner_user_id'] ?? 0)===(int)($context['user_id'] ?? 0);
}

// Privilege-escalation guard: an actor can only hand out permissions they
// already hold. It is applied to role creation, role permission edits, role
// assignment and invitation creation, so no path can manufacture a role (or
// invite someone into one) more powerful than the actor's own.
function b2b_authorization_assert_subset(array $actorPermissions,array $targetPermissions): void {
    foreach ($targetPermissions as $key) {
        if (!isset($actorPermissions[$key])) {
            throw new B2BError(403,'privilege_escalation','نمی‌توانید دسترسی‌ای بیشتر از دسترسی‌های خود اعطا کنید.');
        }
    }
}

function b2b_role_key_valid(string $roleKey): bool {
    return preg_match('/^[a-z][a-z0-9_]{1,39}$/D',$roleKey)===1;
}

function b2b_role_format(array $role,array $permissions): array {
    $keys=array_keys($permissions);
    sort($keys);
    return [
        'id'=>(int)$role['id'],
        'role_key'=>(string)$role['role_key'],
        'title'=>(string)$role['title'],
        'description'=>(string)$role['description'],
        'is_system'=>(int)$role['is_system']===1,
        'permissions'=>$keys,
    ];
}

function b2b_role_list(array $context): array {
    b2b_authorization_require($context,'roles.view');
    $organizationId=(int)$context['organization_id'];
    $rows=q('SELECT id,role_key,title,description,is_system FROM organization_roles WHERE organization_id=? ORDER BY is_system DESC, role_key ASC',[$organizationId])->fetchAll();
    $permissionsByRole=[];
    foreach (q('SELECT role_id,permission_key FROM organization_role_permissions WHERE organization_id=? ORDER BY permission_key',[$organizationId]) as $link) {
        $permissionsByRole[(int)$link['role_id']][(string)$link['permission_key']]=true;
    }
    $roles=[];
    foreach ($rows as $row) {
        $roles[]=b2b_role_format($row,$permissionsByRole[(int)$row['id']] ?? []);
    }
    return $roles;
}

function b2b_role_get(array $context,int $roleId): array {
    b2b_authorization_require($context,'roles.view');
    $organizationId=(int)$context['organization_id'];
    $role=b2b_require_scoped(b2b_role_fetch($organizationId,$roleId),'role_not_found','نقش پیدا نشد.');
    return b2b_role_format($role,b2b_role_permissions($organizationId,$roleId));
}

function b2b_role_create(array $context,array $input): array {
    b2b_authorization_require($context,'roles.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $roleKey=strtolower((string)b2b_field_string($input,'role_key',2,40,'کلید نقش'));
    if (!b2b_role_key_valid($roleKey)) {
        throw new B2BError(422,'validation_error','کلید نقش فقط می‌تواند حروف کوچک لاتین، عدد و زیرخط باشد.',['role_key'=>'کلید نقش نامعتبر است.']);
    }
    if (in_array($roleKey,B2B_SYSTEM_ROLE_KEYS,true)) {
        throw new B2BError(409,'reserved_role_key','کلید نقش سیستمی قابل استفادهٔ دوباره نیست.');
    }
    $title=(string)b2b_field_string($input,'title',1,100,'عنوان نقش');
    $description=(string)b2b_field_string($input,'description',0,500,'توضیح نقش',false);
    $permissions=b2b_assert_permission_keys(is_array($input['permissions'] ?? null) ? $input['permissions'] : []);
    b2b_authorization_assert_subset($context['permissions'],$permissions);

    return b2b_transaction(function(PDO $db) use ($context,$organizationId,$roleKey,$title,$description,$permissions): array {
        $existing=b2b_role_find_by_key($organizationId,$roleKey);
        if ($existing) throw new B2BError(409,'role_exists','نقشی با این کلید در سازمان وجود دارد.');
        $now=b2b_now();
        q('INSERT INTO organization_roles(organization_id,role_key,title,description,is_system,created_at,updated_at) VALUES (?,?,?,?,0,?,?)',[$organizationId,$roleKey,$title,$description,$now,$now]);
        $roleId=(int)$db->lastInsertId();
        foreach ($permissions as $permission) {
            q('INSERT INTO organization_role_permissions(organization_id,role_id,permission_key,created_at) VALUES (?,?,?,?)',[$organizationId,$roleId,$permission,$now]);
        }
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'role.created','role',$roleId,['role_key'=>$roleKey,'permissions'=>$permissions]);
        $role=b2b_role_fetch($organizationId,$roleId);
        return b2b_role_format((array)$role,b2b_role_permissions($organizationId,$roleId));
    });
}

function b2b_role_find_by_key(int $organizationId,string $roleKey): ?array {
    $row=q('SELECT * FROM organization_roles WHERE organization_id=? AND role_key=?',[$organizationId,$roleKey])->fetch();
    return $row ?: null;
}

function b2b_role_update_permissions(array $context,int $roleId,array $input): array {
    b2b_authorization_require($context,'roles.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];

    $role=b2b_require_scoped(b2b_role_fetch($organizationId,$roleId),'role_not_found','نقش پیدا نشد.');
    if ((int)$role['is_system']===1) {
        throw new B2BError(409,'system_role_protected','دسترسی‌های نقش‌های سیستمی از این مسیر تغییر نمی‌کنند.');
    }
    if (!array_key_exists('permissions',$input) || !is_array($input['permissions'])) {
        throw new B2BError(422,'validation_error','فهرست دسترسی‌ها الزامی است.',['permissions'=>'فهرست دسترسی‌ها الزامی است.']);
    }
    $permissions=b2b_assert_permission_keys($input['permissions']);
    $current=b2b_role_permissions($organizationId,$roleId);
    // Editing a role whose current or requested permission set is wider than
    // the actor's own would let the actor launder a privilege they do not hold.
    b2b_authorization_assert_subset($context['permissions'],array_keys($current));
    b2b_authorization_assert_subset($context['permissions'],$permissions);

    return b2b_transaction(function() use ($context,$organizationId,$roleId,$role,$permissions,$current): array {
        $now=b2b_now();
        q('DELETE FROM organization_role_permissions WHERE organization_id=? AND role_id=?',[$organizationId,$roleId]);
        foreach ($permissions as $permission) {
            q('INSERT INTO organization_role_permissions(organization_id,role_id,permission_key,created_at) VALUES (?,?,?,?)',[$organizationId,$roleId,$permission,$now]);
        }
        $added=array_values(array_diff($permissions,array_keys($current)));
        $removed=array_values(array_diff(array_keys($current),$permissions));
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'role.permissions_changed','role',$roleId,[
            'role_key'=>(string)$role['role_key'],
            'added'=>$added,
            'removed'=>$removed,
        ]);
        return b2b_role_format($role,b2b_role_permissions($organizationId,$roleId));
    });
}
