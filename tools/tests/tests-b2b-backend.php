<?php

// Integration suite for the Noventix B2B backend foundation (Task 00-B).
//
// Runs against a real SQLite database built from the deployed schema plus the
// migrations, driving the services directly and the HTTP contract through the
// dispatcher with a real session user. It proves: the schema integrity of the
// 16-table 00-A foundation, the organization/membership/invitation services,
// the permission-based RBAC checks, the tenant-isolation guarantees and the
// audit trail — through the same code paths the API serves.

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('B2B_DB') ?: '/tmp/nt-b2b/db.sqlite'));
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad($what.': got '.var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what.': expected a truthy value'); ok($what); }
function falsy($got,string $what): void { if ($got) bad($what.': expected a falsy value'); ok($what); }

function account(string $phone,string $name='کاربر تست',string $email=''): int {
    q('INSERT INTO users(name,phone,email,role) VALUES (?,?,?,?)',[$name,$phone,$email,'student']);
    return (int)db()->lastInsertId();
}

function user_row(int $id): array {
    $row=q('SELECT id,phone,name,role,email,status FROM users WHERE id=?',[$id])->fetch();
    return (array)$row;
}

// Requests go through the same dispatcher the router uses; the session is the
// only way a user is authenticated. $_GET/$_POST are set for the call and restored.
function api_call(string $path,string $method='GET',array $input=[],array $query=[]): array {
    $savedGet=$_GET; $savedPost=$_POST;
    $_GET=$query; $_POST=$input;
    try {
        return b2b_api_dispatch($path,$method);
    } finally {
        $_GET=$savedGet; $_POST=$savedPost;
    }
}

function expect_b2b_error(callable $fn,int $status,string $code,string $what): void {
    try { $fn(); } catch (B2BError $e) {
        same($e->status,$status,$what.' (status)');
        same($e->errorCode,$code,$what.' (code)');
        return;
    }
    bad($what.': no B2BError was thrown');
}

function expect_pdo(callable $fn,string $what): void {
    try { $fn(); } catch (PDOException $e) { ok($what); return; }
    bad($what.': the database accepted it');
}

function audit_count(int $orgId,string $eventType): int {
    return (int)q('SELECT COUNT(*) FROM organization_audit_logs WHERE organization_id=? AND event_type=?',[$orgId,$eventType])->fetchColumn();
}

function audit_has(int $orgId,string $eventType): bool {
    return (bool)q('SELECT 1 FROM organization_audit_logs WHERE organization_id=? AND event_type=? LIMIT 1',[$orgId,$eventType])->fetchColumn();
}

function role_id_for(int $orgId,string $roleKey): int {
    return (int)q('SELECT id FROM organization_roles WHERE organization_id=? AND role_key=?',[$orgId,$roleKey])->fetchColumn();
}

// Task 06-C — membership creation, activation and role change now require an
// active subscription. The pre-existing membership tests use this helper to
// give their organizations a generous active subscription; the 06-C section
// below seeds its own organizations with exact capacities.
// Task 06-F — every created organization now starts with an active Free
// subscription whose starts_at is the creation second. The fixture default
// starts at the current second, so the newer seeded row wins the "latest
// active subscription" lookup (tie broken by the higher id).
function membership_subscription_seed(int $orgId,int $employeeCapacity=100,int $managerCapacity=100,string $status='active',string $planKey='pro',?string $startsAt=null,?string $expiresAt=null): int {
    $starts=$startsAt ?? b2b_now();
    $expires=$expiresAt ?? b2b_now(time()+86400*30);
    q('INSERT INTO organization_subscriptions(organization_id,plan_key,status,starts_at,expires_at,auto_renew,renewed_from_id,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$orgId,$planKey,$status,$starts,$expires,0,null,$employeeCapacity,$managerCapacity,0,0,180,$starts,$starts]);
    return (int)db()->lastInsertId();
}

function capacity_bucket_usage(int $orgId,string $bucket): int {
    $roleKey=$bucket==='employee' ? 'employee' : null;
    if ($bucket==='employee') {
        return (int)q("SELECT COUNT(*) FROM organization_memberships m INNER JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id WHERE m.organization_id=? AND m.status='active' AND r.role_key='employee'",[$orgId])->fetchColumn();
    }
    return (int)q("SELECT COUNT(*) FROM organization_memberships m INNER JOIN organization_roles r ON r.organization_id=m.organization_id AND r.id=m.role_id WHERE m.organization_id=? AND m.status='active' AND r.role_key IN ('admin','learning_manager')",[$orgId])->fetchColumn();
}

function capacity_org_fixture(string $phone,string $slug,int $employeeCapacity,int $managerCapacity,string $planKey='pro',string $status='active',?string $startsAt=null,?string $expiresAt=null): array {
    $ownerId=account($phone,'مالک ظرفیت');
    $ownerUser=user_row($ownerId);
    $created=b2b_organization_create($ownerUser,['name'=>'سازمان ظرفیت '.$slug,'slug'=>$slug]);
    $orgId=(int)$created['organization']['id'];
    q('UPDATE organizations SET status=? WHERE id=?',['active',$orgId]);
    // Task 06-F — the creation now writes an active Free subscription; remove
    // it so the seeded capacities (and explicit expired/grace statuses) are the
    // single active candidate this fixture controls.
    q('DELETE FROM organization_entitlements WHERE organization_id=?',[$orgId]);
    q('DELETE FROM organization_subscriptions WHERE organization_id=?',[$orgId]);
    $subscriptionId=membership_subscription_seed($orgId,$employeeCapacity,$managerCapacity,$status,$planKey,$startsAt,$expiresAt);
    return [
        'id'=>$orgId,
        'context'=>b2b_context_require($ownerUser,$orgId),
        'subscription_id'=>$subscriptionId,
        'roles'=>[
            'employee'=>role_id_for($orgId,'employee'),
            'admin'=>role_id_for($orgId,'admin'),
            'learning_manager'=>role_id_for($orgId,'learning_manager'),
        ],
    ];
}

function capacity_invitation_accept(array $org,string $roleKey,int $userId): array {
    $invitation=b2b_invitation_create($org['context'],['role_id'=>$org['roles'][$roleKey],'invited_user_id'=>$userId]);
    return b2b_invitation_accept(user_row($userId),$invitation['token']);
}

// Task 06-G — one organization_entitlements row for an existing subscription,
// written the same way the activation/Free writers do (upsert on org+feature).
function entitlement_seed(int $orgId,int $subscriptionId,string $featureKey,int $enabled=1,?string $now=null): int {
    $now=$now ?? b2b_now();
    $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver==='mysql') {
        q("INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE subscription_id=VALUES(subscription_id),enabled=VALUES(enabled),updated_at=VALUES(updated_at)",[$orgId,$subscriptionId,$featureKey,$enabled,$now,$now]);
    } else {
        q("INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?) ON CONFLICT(organization_id,feature_key) DO UPDATE SET subscription_id=excluded.subscription_id,enabled=excluded.enabled,updated_at=excluded.updated_at",[$orgId,$subscriptionId,$featureKey,$enabled,$now,$now]);
    }
    return (int)q('SELECT id FROM organization_entitlements WHERE organization_id=? AND feature_key=?',[$orgId,$featureKey])->fetchColumn();
}

$baseTables=[
    'organizations','organization_plans','organization_plan_features','organization_permissions',
    'organization_roles','organization_role_permissions','organization_memberships','organization_invitations',
    'organization_teams','organization_team_members','organization_subscriptions','organization_entitlements',
    'organization_usage','organization_orders','organization_payments','organization_audit_logs',
];

// ---------------------------------------------------------------------------
echo "database — the 00-A foundation and its integrity hold\n";

$tables=q("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($baseTables as $table) truthy(in_array($table,$tables,true),'table '.$table.' exists');
same((int)db()->query('PRAGMA foreign_keys')->fetchColumn(),1,'SQLite foreign-key enforcement is on');
same(count(db()->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC)),0,'the fresh B2B schema has no foreign-key violations');

$sqliteMigration=(string)file_get_contents(ROOT.'/database/migrations/048_organizations_b2b_foundation.sqlite.sql');
$mysqlMigration=(string)file_get_contents(ROOT.'/database/migrations/048_organizations_b2b_foundation.mysql.sql');
foreach ($baseTables as $table) {
    truthy(str_contains($sqliteMigration,'CREATE TABLE IF NOT EXISTS '.$table.' ('),'SQLite migration declares '.$table);
    truthy(str_contains($mysqlMigration,'CREATE TABLE IF NOT EXISTS '.$table.' ('),'MySQL migration declares '.$table);
}
foreach ([
    'fk_org_role_permissions_role','fk_org_memberships_role','fk_org_invitations_role','fk_org_invitations_membership',
    'fk_org_teams_manager','fk_org_team_members_team','fk_org_team_members_membership','fk_org_subscriptions_renewed',
    'fk_org_entitlements_subscription','fk_org_orders_subscription','fk_org_payments_order',
] as $constraint) {
    truthy(str_contains($mysqlMigration,'CONSTRAINT '.$constraint.' FOREIGN KEY (organization_id, '),'MySQL declares the composite key '.$constraint);
}
foreach ([
    'FOREIGN KEY(organization_id, role_id) REFERENCES organization_roles(organization_id, id)',
    'FOREIGN KEY(organization_id, accepted_membership_id) REFERENCES organization_memberships(organization_id, id)',
    'FOREIGN KEY(organization_id, order_id) REFERENCES organization_orders(organization_id, id)',
] as $clause) truthy(str_contains($sqliteMigration,$clause),'SQLite declares '.$clause);

$planColumns=[]; foreach (db()->query('PRAGMA table_info(organization_plans)') as $c) $planColumns[(string)$c['name']]=true;
falsy(isset($planColumns['organization_id']),'organization_plans has no organization_id (global catalogue)');
same((int)q('SELECT COUNT(*) FROM organization_plans')->fetchColumn(),2,'the two seeded plans exist');
same((int)q('SELECT COUNT(*) FROM organization_permissions')->fetchColumn(),13,'the 13 permission keys are seeded');
// Task 03-B: migration 049 aligns the Free storage placeholder with the
// approved 200 MB, and both catalogue rows agree with the pricing plan.
$freePlanRow=(array)q("SELECT plan_key,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes FROM organization_plans WHERE plan_key='free'")->fetch(PDO::FETCH_ASSOC);
same((int)$freePlanRow['storage_bytes'],200*1048576,'migration 049 aligns Free storage with the approved 200 MB');
same(b2b_entitlement_plan_mismatches($freePlanRow),[],'the Free catalogue row matches the pricing plan');
$proPlanRow=(array)q("SELECT plan_key,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes FROM organization_plans WHERE plan_key='pro'")->fetch(PDO::FETCH_ASSOC);
same(b2b_entitlement_plan_mismatches($proPlanRow),[],'the Pro catalogue row matches the pricing plan');

// Raw fixture rows prove the constraints before the services are exercised.
$ownerId=account('09120000001','مالک');
q('INSERT INTO organizations(name,slug,status,owner_user_id) VALUES (?,?,?,?)',['تست یک','t-one','pending',$ownerId]);
$rawOrgOne=(int)db()->lastInsertId();
q('INSERT INTO organization_roles(organization_id,role_key,title,is_system) VALUES (?,?,?,1)',[$rawOrgOne,'owner','Owner']);
$rawRoleOne=(int)db()->lastInsertId();
q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at) VALUES (?,?,?,?,?)',[$rawOrgOne,$ownerId,$rawRoleOne,'active',b2b_now()]);
$rawMembershipOne=(int)db()->lastInsertId();
expect_pdo(fn()=>q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at) VALUES (?,?,?,?,?)',[$rawOrgOne,$ownerId,$rawRoleOne,'active',b2b_now()]),'a duplicate (organization, user) membership is refused');
q('INSERT INTO organizations(name,slug,status,owner_user_id) VALUES (?,?,?,?)',['تست دو','t-two','pending',$ownerId]);
$rawOrgTwo=(int)db()->lastInsertId();
q('INSERT INTO organization_roles(organization_id,role_key,title,is_system) VALUES (?,?,?,1)',[$rawOrgTwo,'owner','Owner']);
$rawRoleTwo=(int)db()->lastInsertId();
$rawOtherUser=account('09120000002','عضو');
expect_pdo(fn()=>q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at) VALUES (?,?,?,?,?)',[$rawOrgOne,$rawOtherUser,$rawRoleTwo,'active',b2b_now()]),'a role from another organization cannot be linked to a membership');
expect_pdo(fn()=>q('INSERT INTO organizations(name,slug,status,owner_user_id) VALUES (?,?,?,?)',['بی مالک','no-owner','pending',999999]),'an organization with an unknown owner is refused');
expect_pdo(fn()=>q('UPDATE organization_memberships SET status=? WHERE id=?',['invited',$rawMembershipOne]),'an active membership cannot become invited with a joined_at set');

// ---------------------------------------------------------------------------
echo "organizations — creation is transactional and allocates the system roles\n";

$ownerUser=user_row($ownerId);
$created=b2b_organization_create($ownerUser,['name'=>'شرکت نمونه','slug'=>'sample-co','contact_email'=>'INFO@Sample.CO ','contact_phone'=>'0912 000 0001']);
$orgId=(int)$created['organization']['id'];
$ownerMembershipId=(int)$created['membership']['id'];
$ownerRoleId=role_id_for($orgId,'owner');
$adminRoleId=role_id_for($orgId,'admin');
$employeeRoleId=role_id_for($orgId,'employee');
$learningRoleId=role_id_for($orgId,'learning_manager');
// Task 06-C — the membership/invitation/team tests need an active subscription.
$orgIdFixtureSubscription=membership_subscription_seed($orgId);
truthy($orgIdFixtureSubscription>0,'the membership fixture organization has an active subscription');
truthy($orgId>0,'an organization is created');
same($created['organization']['status'],'pending','a new organization starts pending');
same($created['organization']['slug'],'sample-co','the requested slug is kept');
same($created['organization']['contact_email'],'info@sample.co','the contact email is normalized');
same($created['organization']['contact_phone'],'09120000001','the contact phone is normalized');
same($created['organization']['owner_user_id'],$ownerId,'the creator is recorded as owner');
same($created['membership']['status'],'active','the creator gets an active membership');
same($created['membership']['role_key'],'owner','the creator membership carries the owner role');
same((int)q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$orgId])->fetchColumn(),4,'four system roles are provisioned');
same((int)q('SELECT COUNT(*) FROM organization_memberships WHERE organization_id=? AND status=?',[$orgId,'active'])->fetchColumn(),1,'exactly one active membership exists');
same((int)q('SELECT role_id FROM organization_memberships WHERE id=?',[$ownerMembershipId])->fetchColumn(),$ownerRoleId,'the owner membership points at the owner role');
same((int)q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=? AND role_id=?',[$orgId,$ownerRoleId])->fetchColumn(),13,'the owner role has all 13 permissions');
same((int)q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=? AND role_id=?',[$orgId,$adminRoleId])->fetchColumn(),12,'the admin role has 12 permissions');
same((int)q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=? AND role_id=? AND permission_key=?',[$orgId,$adminRoleId,'billing.manage'])->fetchColumn(),0,'the admin role does not include billing.manage');
same((int)q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=? AND role_id=?',[$orgId,$learningRoleId])->fetchColumn(),5,'the learning manager role has 5 permissions');
same((int)q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=? AND role_id=?',[$orgId,$employeeRoleId])->fetchColumn(),2,'the employee role has 2 permissions');
same(audit_count($orgId,'organization.created'),1,'organization creation is audited');
same(audit_count($orgId,'membership.created'),1,'the owner membership is audited');

expect_b2b_error(fn()=>b2b_organization_create($ownerUser,['name'=>'شرکت دوم','slug'=>'sample-co']),409,'slug_taken','a duplicate slug is refused');
expect_b2b_error(fn()=>b2b_organization_create($ownerUser,['name'=>'x']),422,'validation_error','a name shorter than two characters is refused');
expect_b2b_error(fn()=>b2b_organization_create(['id'=>0],['name'=>'شرکت بدون کاربر']),401,'auth_required','an anonymous caller cannot create an organization');
$auto=b2b_organization_create($ownerUser,['name'=>'Auto Slug Co']);
truthy(str_starts_with($auto['organization']['slug'],'auto-slug-co'),'a slug is generated from the name when none is sent');
same((int)q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[(int)$auto['organization']['id']])->fetchColumn(),4,'the second organization also gets its system roles');

// Second tenant for the isolation tests.
$otherOwnerId=account('09120000009','مالک دوم');
$createdB=b2b_organization_create(user_row($otherOwnerId),['name'=>'سازمان دیگر','slug'=>'other-co']);
$orgB=(int)$createdB['organization']['id'];
$orgBOwnerMembershipId=(int)$createdB['membership']['id'];
$orgBEmployeeRoleId=role_id_for($orgB,'employee');
$orgBFixtureSubscription=membership_subscription_seed($orgB);
truthy($orgBFixtureSubscription>0,'the second tenant fixture has an active subscription');
$otherOwnerUser=user_row($otherOwnerId);

// ---------------------------------------------------------------------------
echo "context — authentication, membership and fail-closed guards\n";

$outsider=account('09120000003','غریبه');
$outsiderUser=user_row($outsider);
expect_b2b_error(fn()=>b2b_context_require(['id'=>0],$orgId),401,'auth_required','an anonymous context request is 401');
expect_b2b_error(fn()=>b2b_context_require($outsiderUser,$orgId),404,'organization_not_found','a user with no membership gets a concealed 404');
expect_b2b_error(fn()=>b2b_context_require($outsiderUser,987654),404,'organization_not_found','a missing organization is a 404');
$ctxOwner=b2b_context_require($ownerUser,$orgId);
same($ctxOwner['organization_id'],$orgId,'the owner context resolves the organization');
same($ctxOwner['role_key'],'owner','the owner context resolves the role');
same(count($ctxOwner['permissions']),13,'the owner context carries every permission');
truthy(b2b_authorization_can($ctxOwner,'organization.manage'),'the owner can manage the organization');
falsy(b2b_authorization_can($ctxOwner,'no.such.permission'),'an unknown permission is never granted');
b2b_authorization_require($ctxOwner,'organization.manage');
ok('authorization require passes for a held permission');
expect_b2b_error(fn()=>b2b_authorization_require($ctxOwner,'billing.nothing'),403,'forbidden','an unheld permission is refused with 403');

// A suspended membership is 403 with its own code and disappears from the list.
q('UPDATE organization_memberships SET status=? WHERE organization_id=? AND user_id=?',['suspended',$orgB,$otherOwnerId]);
expect_b2b_error(fn()=>b2b_context_require($otherOwnerUser,$orgB),403,'membership_inactive','a suspended membership is refused with 403');
$listed=b2b_organization_list_for_user($ownerUser);
$listedIds=array_column($listed,'id');
truthy(in_array($orgId,$listedIds,true),'an active membership appears in the user list');
$listedB=b2b_organization_list_for_user($otherOwnerUser);
falsy(in_array($orgB,array_column($listedB,'id'),true),'a suspended membership does not appear in the user list');
q('UPDATE organization_memberships SET status=? WHERE organization_id=? AND user_id=?',['active',$orgB,$otherOwnerId]);
truthy(in_array($orgB,array_column(b2b_organization_list_for_user($otherOwnerUser),'id'),true),'reactivating the membership restores the listing');
$ctxOrgB=b2b_context_require($otherOwnerUser,$orgB);
same($ctxOrgB['organization_id'],$orgB,'the second tenant context resolves its own organization');
expect_b2b_error(fn()=>b2b_context_require($otherOwnerUser,$orgId),404,'organization_not_found','the second tenant cannot resolve a foreign organization');

// ---------------------------------------------------------------------------
echo "roles — database-driven roles and permission checks\n";

$roles=b2b_role_list($ctxOwner);
same(count($roles),4,'the organization starts with the four system roles');
same(array_column($roles,'role_key'),['admin','employee','learning_manager','owner'],'the four system roles are listed first, ordered by key');
foreach ($roles as $role) truthy($role['is_system'],'provisioned roles are system roles');
same(b2b_role_get($ctxOwner,$adminRoleId)['role_key'],'admin','a role can be read by id');

$auditor=b2b_role_create($ctxOwner,['role_key'=>'auditor','title'=>'Auditor','description'=>'Reads the audit trail','permissions'=>['members.view','audit.view']]);
same($auditor['is_system'],false,'a custom role is not a system role');
same($auditor['permissions'],['audit.view','members.view'],'role permissions are stored sorted');
same(audit_count($orgId,'role.created'),1,'role creation is audited');
$billingLead=b2b_role_create($ctxOwner,['role_key'=>'billing_lead','title'=>'Billing Lead','permissions'=>['billing.manage','organization.view']]);
same(count(b2b_role_list($ctxOwner)),6,'custom roles appear next to the system roles');

expect_b2b_error(fn()=>b2b_role_create($ctxOwner,['role_key'=>'owner','title'=>'Again']),409,'reserved_role_key','a system role key cannot be reused');
expect_b2b_error(fn()=>b2b_role_create($ctxOwner,['role_key'=>'AUDITOR','title'=>'Again']),409,'role_exists','a duplicate role key is refused in any case');
expect_b2b_error(fn()=>b2b_role_create($ctxOwner,['role_key'=>'Bad Key!','title'=>'Bad']),422,'validation_error','an invalid role key is refused');
expect_b2b_error(fn()=>b2b_role_create($ctxOwner,['role_key'=>'bad_perm_role','title'=>'Bad','permissions'=>['does.not.exist']]),422,'validation_error','an unknown permission key is refused');
expect_b2b_error(fn()=>b2b_role_update_permissions($ctxOwner,$employeeRoleId,['permissions'=>['organization.view']]),409,'system_role_protected','a system role permission set cannot be edited');
expect_b2b_error(fn()=>b2b_role_update_permissions($ctxOwner,$auditor['id'],['permissions'=>'nope']),422,'validation_error','a non-array permission list is refused');
expect_b2b_error(fn()=>b2b_role_get($ctxOwner,$orgBEmployeeRoleId),404,'role_not_found','a role from another organization is not found');
expect_b2b_error(fn()=>b2b_role_get($ctxOwner,999999),404,'role_not_found','a missing role is a 404');

// ---------------------------------------------------------------------------
echo "invitations — secure token lifecycle\n";

$empId=account('09120000010','کارمند یک','emp@example.com');
$empUser=user_row($empId);
$invite=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000010']);
$token=$invite['token'];
same($invite['status'],'pending','a new invitation is pending');
same(strlen($token),64,'the invitation token is 64 characters');
truthy(preg_match('/^[a-f0-9]{64}$/D',$token)===1,'the invitation token is hex');
$storedHash=(string)q('SELECT token_hash FROM organization_invitations WHERE id=?',[$invite['id']])->fetchColumn();
same($storedHash,hash('sha256',$token),'the SHA-256 digest of the token is what is stored');
$inviteRow=q('SELECT * FROM organization_invitations WHERE id=?',[$invite['id']])->fetch();
falsy(str_contains((string)json_encode($inviteRow),$token),'the raw token appears in no column of the stored row');
$invitations=b2b_invitation_list($ctxOwner);
same(count($invitations),1,'the invitation is listed for the organization');
falsy(array_key_exists('token_hash',$invitations[0]),'the listing never exposes the token hash');
falsy(array_key_exists('token',$invitations[0]),'the listing never exposes the raw token');
$createdAudit=(string)q('SELECT metadata_json FROM organization_audit_logs WHERE organization_id=? AND event_type=? ORDER BY id DESC LIMIT 1',[$orgId,'invitation.created'])->fetchColumn();
falsy(str_contains($createdAudit,$token)||str_contains($createdAudit,$storedHash),'the invitation audit row holds neither token nor hash');

expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000010']),409,'invitation_exists','a duplicate pending invitation is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId]),422,'validation_error','an invitation without a recipient is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000099','invited_email'=>'x@example.com']),422,'validation_error','an invitation with two recipients is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>987654]),422,'validation_error','an invitation for an unknown user is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$ownerRoleId,'invited_user_id'=>$outsider]),409,'owner_role_reserved','the owner role cannot be invited into');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$orgBEmployeeRoleId,'invited_user_id'=>$outsider]),404,'role_not_found','a role from another organization cannot be invited into');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$outsider,'expires_in_hours'=>0]),422,'validation_error','a zero ttl is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$outsider,'expires_in_hours'=>721]),422,'validation_error','a ttl beyond the maximum is refused');
expect_b2b_error(fn()=>b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$outsider,'expires_in_hours'=>'soon']),422,'validation_error','a non-numeric ttl is refused');

$accepted=b2b_invitation_accept($empUser,$token);
$empMembership=(int)$accepted['membership']['id'];
same($accepted['membership']['status'],'active','accepting an invitation creates an active membership');
same($accepted['membership']['role_key'],'employee','the membership takes the invited role');
same($accepted['organization']['id'],$orgId,'the acceptance answers the organization');
same(audit_count($orgId,'invitation.accepted'),1,'acceptance is audited');
$acceptedRow=q('SELECT status,accepted_at,accepted_membership_id FROM organization_invitations WHERE id=?',[$invite['id']])->fetch();
same($acceptedRow['status'],'accepted','the invitation becomes accepted');
same((int)$acceptedRow['accepted_membership_id'],$empMembership,'the invitation records the created membership');
truthy($acceptedRow['accepted_at']!==null,'the acceptance time is recorded');
expect_b2b_error(fn()=>b2b_invitation_accept($empUser,$token),409,'invitation_accepted','a second acceptance of the same token is refused');
$claim=q("UPDATE organization_invitations SET status='accepted',accepted_at=?,updated_at=? WHERE organization_id=? AND id=? AND status='pending' AND expires_at>?",[b2b_now(),b2b_now(),$orgId,$invite['id'],b2b_now()]);
same($claim->rowCount(),0,'the guarded claim matches nothing once accepted');
expect_b2b_error(fn()=>b2b_invitation_accept($empUser,'not-a-token'),404,'invitation_not_found','a malformed token is a concealed 404');
expect_b2b_error(fn()=>b2b_invitation_accept($empUser,str_repeat('ab',32)),404,'invitation_not_found','an unknown token is a concealed 404');

$ctxEmp=b2b_context_require($empUser,$orgId);
same($ctxEmp['role_key'],'employee','the employee membership resolves its role');
same(count($ctxEmp['permissions']),2,'the employee effective permissions are two');
falsy(b2b_authorization_can($ctxEmp,'members.manage'),'an employee cannot manage members');
expect_b2b_error(fn()=>b2b_invitation_create($ctxEmp,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000099']),403,'forbidden','an employee cannot create invitations');
expect_b2b_error(fn()=>b2b_audit_list($ctxEmp),403,'forbidden','an employee cannot read the audit log');
expect_b2b_error(fn()=>b2b_role_create($ctxEmp,['role_key'=>'sneaky','title'=>'Sneaky']),403,'forbidden','an employee cannot create roles');

$promoted=b2b_membership_assign_role($ctxOwner,$empMembership,$adminRoleId);
same($promoted['role_key'],'admin','the owner can promote an employee to admin');
same(audit_count($orgId,'membership.role_changed'),1,'a role change is audited');
$ctxAdmin=b2b_context_require($empUser,$orgId);
same($ctxAdmin['role_key'],'admin','the promoted membership resolves the admin role');
same(count($ctxAdmin['permissions']),12,'the admin context has 12 permissions');
falsy(b2b_authorization_can($ctxAdmin,'billing.manage'),'the admin lacks billing.manage');

$emp2Id=account('09120000011','کارمند دو');
$emp2User=user_row($emp2Id);
$inv2=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$emp2Id]);
$acc2=b2b_invitation_accept($emp2User,$inv2['token']);
$emp2Membership=(int)$acc2['membership']['id'];
same($acc2['membership']['role_key'],'employee','an invitation addressed to a user id is accepted by that user');

$emp4Id=account('09120000013','گیرندهٔ دیگر');
$invWrong=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000013']);
expect_b2b_error(fn()=>b2b_invitation_accept($emp2User,$invWrong['token']),403,'invitation_recipient_mismatch','a different user cannot accept the invitation');
$revokedWrong=b2b_invitation_revoke($ctxOwner,$invWrong['id']);
same($revokedWrong['status'],'canceled','revoking a pending invitation marks it canceled');
same(audit_count($orgId,'invitation.revoked'),1,'revocation is audited');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($emp4Id),$invWrong['token']),409,'invitation_canceled','a canceled invitation cannot be accepted');
expect_b2b_error(fn()=>b2b_invitation_revoke($ctxOwner,$invWrong['id']),409,'invalid_status_transition','a canceled invitation cannot be revoked again');

$emp3Id=account('09120000012','کارمند سه');
$inv3=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000012']);
q('UPDATE organization_invitations SET created_at=?,expires_at=? WHERE id=?',['2020-01-01 00:00:00','2020-01-02 00:00:00',$inv3['id']]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($emp3Id),$inv3['token']),409,'invitation_expired','an expired invitation cannot be accepted');
$inv3b=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000012']);
truthy((int)$inv3b['id']>$inv3['id'],'a new invitation can be issued after the previous one expired');

$emp5Id=account('09120000014','کارمند پنجم','Emp5@Example.com');
$inv5=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_email'=>'EMP5@example.com']);
same($inv5['invited_email'],'emp5@example.com','the invited email is normalized to lower case');
$acc5=b2b_invitation_accept(user_row($emp5Id),$inv5['token']);
same($acc5['membership']['status'],'active','an email invitation is accepted by the matching account');

$invDup=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_email'=>'emp@example.com']);
expect_b2b_error(fn()=>b2b_invitation_accept($empUser,$invDup['token']),409,'membership_exists','an active member cannot accept a second membership');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$invDup['id']])->fetchColumn(),'pending','the refused acceptance leaves the invitation pending');
b2b_invitation_revoke($ctxOwner,$invDup['id']);

// ---------------------------------------------------------------------------
echo "memberships — transitions, protections and history\n";

same(count(b2b_membership_list($ctxOwner)),4,'the member list spans the organization');
same(b2b_membership_get($ctxOwner,$emp2Membership)['status'],'active','a membership can be read by id');
expect_b2b_error(fn()=>b2b_membership_list($ctxOwner,['status'=>'bogus']),422,'validation_error','an invalid status filter is refused');

$suspended=b2b_membership_change_status($ctxOwner,$emp2Membership,'suspended');
same($suspended['status'],'suspended','an active member can be suspended');
expect_b2b_error(fn()=>b2b_context_require($emp2User,$orgId),403,'membership_inactive','a suspended member loses organization context');
$resumed=b2b_membership_change_status($ctxOwner,$emp2Membership,'active');
same($resumed['status'],'active','a suspended member can be reactivated');

expect_b2b_error(fn()=>b2b_membership_change_status($ctxOwner,$ownerMembershipId,'suspended'),409,'owner_protected','the owner membership cannot be suspended');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxOwner,$ownerMembershipId,$adminRoleId),409,'owner_protected','the owner membership role cannot be reassigned');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxOwner,$empMembership,$ownerRoleId),409,'owner_role_reserved','the owner role is reserved for ownership transfer');
expect_b2b_error(fn()=>b2b_membership_change_status($ctxAdmin,$empMembership,'suspended'),409,'self_protected','an admin cannot change their own membership status');

expect_b2b_error(fn()=>b2b_role_create($ctxAdmin,['role_key'=>'billing_clone','title'=>'Clone','permissions'=>['billing.manage']]),403,'privilege_escalation','an admin cannot create a role more powerful than themselves');
expect_b2b_error(fn()=>b2b_role_update_permissions($ctxAdmin,$auditor['id'],['permissions'=>['audit.view','billing.manage']]),403,'privilege_escalation','an admin cannot add a permission they do not hold');
$adminEdited=b2b_role_update_permissions($ctxAdmin,$auditor['id'],['permissions'=>['audit.view']]);
same($adminEdited['permissions'],['audit.view'],'an admin can narrow a role within their own permissions');
same(audit_count($orgId,'role.permissions_changed'),1,'a permission change is audited');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxAdmin,$emp2Membership,$billingLead['id']),403,'privilege_escalation','an admin cannot assign a role that exceeds their permissions');
$assigned=b2b_membership_assign_role($ctxAdmin,$emp2Membership,$auditor['id']);
same($assigned['role_key'],'auditor','an admin can assign a role within their permissions');
b2b_membership_assign_role($ctxAdmin,$emp2Membership,$employeeRoleId);

expect_b2b_error(fn()=>b2b_membership_get($ctxOwner,$orgBOwnerMembershipId),404,'member_not_found','a membership from another organization is not found');
expect_b2b_error(fn()=>b2b_membership_change_status($ctxOrgB,$emp2Membership,'suspended'),404,'member_not_found','another tenant cannot change a membership');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxOrgB,$emp2Membership,$orgBEmployeeRoleId),404,'member_not_found','another tenant cannot assign a role to a foreign membership');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxOwner,$emp2Membership,$orgBEmployeeRoleId),404,'role_not_found','a foreign role cannot be assigned');

$removed=b2b_membership_change_status($ctxOwner,$emp2Membership,'removed');
same($removed['status'],'removed','an active member can be removed');
truthy($removed['removed_at']!==null,'removal stamps removed_at');
same((int)q('SELECT COUNT(*) FROM organization_memberships WHERE id=?',[$emp2Membership])->fetchColumn(),1,'the removed membership row is preserved');
same(audit_count($orgId,'membership.removed'),1,'removal is audited');
expect_b2b_error(fn()=>b2b_membership_change_status($ctxOwner,$emp2Membership,'active'),409,'invalid_status_transition','a removed membership cannot be reactivated through status');
expect_b2b_error(fn()=>b2b_membership_assign_role($ctxOwner,$emp2Membership,$employeeRoleId),409,'member_removed','a removed membership cannot receive a role');
expect_b2b_error(fn()=>b2b_context_require($emp2User,$orgId),403,'membership_inactive','a removed member has no organization context');
$invAgain=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$emp2Id]);
$accAgain=b2b_invitation_accept($emp2User,$invAgain['token']);
same((int)$accAgain['membership']['id'],$emp2Membership,'re-inviting a removed member reactivates the same row');
same($accAgain['membership']['status'],'active','the reactivated membership is active');

$emp6Id=account('09120000015','کارمند ششم');
$inv6=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$emp6Id]);
$acc6=b2b_invitation_accept(user_row($emp6Id),$inv6['token']);
$emp6Membership=(int)$acc6['membership']['id'];
b2b_membership_change_status($ctxOwner,$emp6Membership,'removed');
same((int)q('SELECT COUNT(*) FROM organization_memberships WHERE organization_id=?',[$orgId])->fetchColumn(),5,'memberships are kept (one row per user) after a removal');

// ---------------------------------------------------------------------------
echo "organizations — profile updates, protected fields and lifecycle\n";

$ctxOwner=b2b_context_require($ownerUser,$orgId);
$updated=b2b_organization_update($ctxOwner,['name'=>'شرکت نمونهٔ اصلی','legal_name'=>'Sample LLC','contact_email'=>'ops@sample.co']);
same($updated['name'],'شرکت نمونهٔ اصلی','the organization name can be updated');
same($updated['legal_name'],'Sample LLC','the legal name can be updated');
same(audit_count($orgId,'organization.updated'),1,'an organization update is audited');
foreach (['slug','status','owner_user_id','id','plan_key'] as $protected) {
    $payload=$protected==='status' ? ['status'=>'active'] : ($protected==='slug' ? ['slug'=>'hijack'] : ($protected==='owner_user_id' ? ['owner_user_id'=>$empId] : ($protected==='plan_key' ? ['plan_key'=>'pro'] : ['id'=>123])));
    expect_b2b_error(fn()=>b2b_organization_update($ctxOwner,$payload),422,'protected_field','the protected field '.$protected.' is refused');
}
expect_b2b_error(fn()=>b2b_organization_update($ctxOwner,[]),422,'validation_error','an update without any field is refused');
expect_b2b_error(fn()=>b2b_organization_update($ctxOwner,['name'=>'A']),422,'validation_error','a one-character name is refused');
expect_b2b_error(fn()=>b2b_organization_update($ctxOwner,['contact_email'=>'not-an-email']),422,'validation_error','an invalid contact email is refused');
$ctxEmp2=b2b_context_require($emp2User,$orgId);
same($ctxEmp2['role_key'],'employee','the reactivated member is an employee again');
expect_b2b_error(fn()=>b2b_organization_update($ctxEmp2,['name'=>'تغییر غیرمجاز']),403,'forbidden','an employee cannot update the organization');
$injection="Acme'; DROP TABLE users;--";
$injected=b2b_organization_update($ctxOwner,['name'=>$injection]);
same($injected['name'],$injection,'an injection string is stored as a literal name, not executed');
same((int)q('SELECT COUNT(*) FROM users')->fetchColumn()>=1,true,'the users table survives the injection string');
b2b_organization_update($ctxOwner,['name'=>'شرکت نمونه']);

$autoOrgId=(int)$auto['organization']['id'];
$ctxAuto=b2b_context_require($ownerUser,$autoOrgId);
expect_b2b_error(fn()=>b2b_organization_set_status($ctxAuto,'suspended'),409,'invalid_status_transition','pending cannot jump to suspended');
expect_b2b_error(fn()=>b2b_organization_set_status($ctxAuto,'deleted'),422,'validation_error','an unknown organization status is refused');
same(b2b_organization_set_status($ctxAuto,'active')['status'],'active','pending can become active');
same(audit_count($autoOrgId,'organization.status_changed'),1,'a status change is audited');
$ctxAuto=b2b_context_require($ownerUser,$autoOrgId);
same(b2b_organization_set_status($ctxAuto,'suspended')['status'],'suspended','active can become suspended');
$ctxAuto=b2b_context_require($ownerUser,$autoOrgId);
expect_b2b_error(fn()=>b2b_organization_update($ctxAuto,['name'=>'سازمان معلق']),409,'organization_not_writable','a suspended organization cannot be edited');
same(b2b_organization_get($ctxAuto)['organization']['status'],'suspended','a suspended organization stays readable');
same(b2b_organization_set_status($ctxAuto,'active')['status'],'active','suspended can become active');
$ctxAuto=b2b_context_require($ownerUser,$autoOrgId);
same(b2b_organization_set_status($ctxAuto,'closed')['status'],'closed','active can become closed');
$ctxAuto=b2b_context_require($ownerUser,$autoOrgId);
expect_b2b_error(fn()=>b2b_organization_set_status($ctxAuto,'active'),409,'invalid_status_transition','a closed organization cannot reopen');
expect_b2b_error(fn()=>b2b_organization_update($ctxAuto,['name'=>'سازمان بسته']),409,'organization_not_writable','a closed organization cannot be edited');
expect_b2b_error(fn()=>b2b_role_create($ctxAuto,['role_key'=>'late_role','title'=>'Late']),409,'organization_not_writable','a closed organization cannot gain roles');
expect_b2b_error(fn()=>b2b_invitation_create($ctxAuto,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000099']),409,'organization_not_writable','a closed organization cannot send invitations');
truthy(is_array(b2b_membership_list($ctxAuto)),'a closed organization stays readable through its member list');

// ---------------------------------------------------------------------------
echo "ownership — transfer is explicit, validated and swaps the roles\n";

$transferId=account('09120000016','مالک آینده');
$transferUser=user_row($transferId);
$invTransfer=b2b_invitation_create($ctxOrgB,['role_id'=>$orgBEmployeeRoleId,'invited_user_id'=>$transferId]);
$accTransfer=b2b_invitation_accept($transferUser,$invTransfer['token']);
$transferMembership=(int)$accTransfer['membership']['id'];
$orgBAdminRoleId=role_id_for($orgB,'admin');
$orgBOwnerRoleId=role_id_for($orgB,'owner');

// Bring the future owner to admin so the non-owner owner_required path is real.
b2b_membership_assign_role($ctxOrgB,$transferMembership,$orgBAdminRoleId);
$ctxTransferAdmin=b2b_context_require($transferUser,$orgB);
truthy(b2b_authorization_can($ctxTransferAdmin,'organization.manage'),'the future owner has organization.manage as an admin');
expect_b2b_error(fn()=>b2b_organization_transfer_ownership($ctxTransferAdmin,$orgBOwnerMembershipId),403,'owner_required','a non-owner admin cannot transfer ownership');
expect_b2b_error(fn()=>b2b_organization_transfer_ownership($ctxOrgB,$orgBOwnerMembershipId),409,'owner_already','the owner cannot transfer to themselves');
expect_b2b_error(fn()=>b2b_organization_transfer_ownership($ctxOrgB,$ownerMembershipId),404,'member_not_found','a membership from another organization cannot receive ownership');
b2b_membership_change_status($ctxOrgB,$transferMembership,'suspended');
expect_b2b_error(fn()=>b2b_organization_transfer_ownership($ctxOrgB,$transferMembership),409,'member_not_active','ownership cannot go to a suspended member');
b2b_membership_change_status($ctxOrgB,$transferMembership,'active');

$transferred=b2b_organization_transfer_ownership($ctxOrgB,$transferMembership);
same($transferred['owner_user_id'],$transferId,'ownership moves to the target user');
same($transferred['previous_owner_user_id'],$otherOwnerId,'the previous owner is reported');
same((int)q('SELECT owner_user_id FROM organizations WHERE id=?',[$orgB])->fetchColumn(),$transferId,'the organization owner column is updated');
same((int)q('SELECT role_id FROM organization_memberships WHERE id=?',[$transferMembership])->fetchColumn(),$orgBOwnerRoleId,'the new owner holds the owner role');
same((int)q('SELECT role_id FROM organization_memberships WHERE id=?',[$orgBOwnerMembershipId])->fetchColumn(),$orgBAdminRoleId,'the previous owner falls back to the admin role');
same(audit_count($orgB,'organization.ownership_transferred'),1,'the ownership transfer is audited');
truthy(audit_has($orgB,'membership.role_changed'),'both role changes are audited');
$ctxOldOwnerB=b2b_context_require($otherOwnerUser,$orgB);
same($ctxOldOwnerB['role_key'],'admin','the previous owner now resolves as admin');
same(count($ctxOldOwnerB['permissions']),12,'the previous owner lost the owner permissions');
expect_b2b_error(fn()=>b2b_organization_transfer_ownership($ctxOldOwnerB,$transferMembership),403,'owner_required','the previous owner can no longer transfer ownership');
$ctxNewOwnerB=b2b_context_require($transferUser,$orgB);
truthy(b2b_authorization_is_owner($ctxNewOwnerB),'the new owner context reports ownership');
expect_b2b_error(fn()=>b2b_membership_change_status($ctxOldOwnerB,$transferMembership,'suspended'),409,'owner_protected','the new owner membership cannot be suspended');

// ---------------------------------------------------------------------------
echo "tenant isolation — reads and writes never cross an organization boundary\n";

b2b_organization_update($ctxOwner,['name'=>'نام محفوظ']);
b2b_organization_update($ctxOldOwnerB,['name'=>'نام سازمان دیگر']);
same((string)q('SELECT name FROM organizations WHERE id=?',[$orgId])->fetchColumn(),'نام محفوظ','a foreign tenant update leaves the organization untouched');
same((string)q('SELECT name FROM organizations WHERE id=?',[$orgB])->fetchColumn(),'نام سازمان دیگر','the second tenant updated only its own organization');
same(b2b_organization_get($ctxNewOwnerB)['organization']['id'],$orgB,'the second tenant reads its own organization');

expect_b2b_error(fn()=>b2b_membership_get($ctxNewOwnerB,$ownerMembershipId),404,'member_not_found','a foreign membership id is a concealed 404');
expect_b2b_error(fn()=>b2b_membership_change_status($ctxNewOwnerB,$ownerMembershipId,'suspended'),404,'member_not_found','a foreign membership cannot be modified');
expect_b2b_error(fn()=>b2b_role_get($ctxNewOwnerB,$ownerRoleId),404,'role_not_found','a foreign role id is a concealed 404');
expect_b2b_error(fn()=>b2b_role_update_permissions($ctxNewOwnerB,$ownerRoleId,['permissions'=>['organization.view']]),404,'role_not_found','a foreign role cannot be edited');
expect_b2b_error(fn()=>b2b_invitation_revoke($ctxNewOwnerB,$inv5['id']),404,'invitation_not_found','a foreign invitation cannot be revoked');
expect_b2b_error(fn()=>b2b_invitation_accept($transferUser,(string)$inv5['token']),409,'invitation_accepted','a token already used stays refused regardless of who presents it');
foreach (b2b_invitation_list($ctxNewOwnerB) as $row) {
    same($row['organization_id'],$orgB,'the second tenant sees only its own invitations');
}
foreach (b2b_membership_list($ctxNewOwnerB) as $row) {
    same($row['organization_id'],$orgB,'the second tenant lists only its own members');
}
foreach (b2b_role_list($ctxNewOwnerB) as $role) {
    truthy((int)q('SELECT COUNT(*) FROM organization_roles WHERE id=? AND organization_id=?',[$role['id'],$orgB])->fetchColumn()===1,'the second tenant sees only its own roles');
}

// Context switching: a user who is admin in one organization and employee in
// another gets each organization's permissions and nothing carried over.
$invSwitch=b2b_invitation_create($ctxNewOwnerB,['role_id'=>$orgBEmployeeRoleId,'invited_user_id'=>$empId]);
$accSwitch=b2b_invitation_accept($empUser,$invSwitch['token']);
same($accSwitch['membership']['role_key'],'employee','the admin of one organization joins another as employee');
$ctxEmpInB=b2b_context_require($empUser,$orgB);
same($ctxEmpInB['role_key'],'employee','the context for the second organization resolves the employee role');
falsy(b2b_authorization_can($ctxEmpInB,'members.view'),'the admin permission from the first organization does not carry over');
expect_b2b_error(fn()=>b2b_membership_list($ctxEmpInB),403,'forbidden','the first organization permission does not authorize the second');
$orgsForAdmin=array_column(b2b_organization_list_for_user($empUser),'id');
truthy(in_array($orgId,$orgsForAdmin,true)&&in_array($orgB,$orgsForAdmin,true),'a multi-organization user lists every organization they belong to');
$ctxBack=b2b_context_require($empUser,$orgId);
truthy(b2b_authorization_can($ctxBack,'members.view'),'switching back restores the first organization permissions');

// ---------------------------------------------------------------------------
echo "teams — tenant-scoped team and team-member management\n";

$teamA=b2b_team_create($ctxOwner,['name'=>'تیم فنی','description'=>'توسعه','manager_membership_id'=>$ownerMembershipId]);
truthy((int)$teamA['id']>0,'a team is created');
same($teamA['organization_id'],$orgId,'the team belongs to the active organization');
same($teamA['status'],'active','a new team is active');
same($teamA['manager_membership_id'],$ownerMembershipId,'the initial manager is recorded');
same($teamA['manager']['user_id'],$ownerId,'the manager identity is resolved');
same($teamA['active_member_count'],0,'a new team has no active members');
same(audit_count($orgId,'team.created'),1,'team creation is audited');

$teamB=b2b_team_create($ctxAdmin,['name'=>'Operations']);
same($teamB['manager_membership_id'],null,'a team can be created without a manager');
expect_b2b_error(fn()=>b2b_team_create($ctxOwner,['name'=>'operations']),409,'team_exists','a duplicate team name is refused case-insensitively');
expect_b2b_error(fn()=>b2b_team_create($ctxOwner,['name'=>'تیم بدون مدیر معتبر','manager_membership_id'=>$orgBOwnerMembershipId]),404,'member_not_found','a membership from another organization cannot manage a team');
expect_b2b_error(fn()=>b2b_team_create($ctxOwner,['name'=>'تیم با عضو حذف‌شده','manager_membership_id'=>$emp6Membership]),409,'member_not_active','a removed membership cannot manage a team');
expect_b2b_error(fn()=>b2b_team_create($ctxOwner,['name'=>'   ']),422,'validation_error','a blank team name is refused');

$teams=b2b_team_list($ctxOwner);
same(count($teams),2,'the organization lists its two teams');
same(array_column($teams,'name'),['Operations','تیم فنی'],'teams are listed newest first');
same(count(b2b_team_list($ctxOwner,['status'=>'archived'])),0,'the status filter narrows the list');
expect_b2b_error(fn()=>b2b_team_list($ctxOwner,['status'=>'bogus']),422,'validation_error','an invalid team status filter is refused');
same(b2b_team_get($ctxOwner,(int)$teamA['id'])['name'],'تیم فنی','a team can be read by id');
expect_b2b_error(fn()=>b2b_team_get($ctxOwner,999999),404,'team_not_found','a missing team is a 404');
expect_b2b_error(fn()=>b2b_team_get($ctxOrgB,(int)$teamA['id']),404,'team_not_found','another tenant cannot read a team');
expect_b2b_error(fn()=>b2b_team_update($ctxOrgB,(int)$teamA['id'],['name'=>'سرقت']),404,'team_not_found','another tenant cannot update a team');
expect_b2b_error(fn()=>b2b_team_set_status($ctxOrgB,(int)$teamA['id'],'archived'),404,'team_not_found','another tenant cannot change team status');

$updatedTeam=b2b_team_update($ctxOwner,(int)$teamA['id'],['name'=>'تیم فنی اصلی','description'=>'به‌روزرسانی']);
same($updatedTeam['name'],'تیم فنی اصلی','a team name can be updated');
same($updatedTeam['description'],'به‌روزرسانی','a team description can be updated');
same(audit_count($orgId,'team.updated'),1,'a team update is audited');
foreach (['status','organization_id','manager_membership_id','id'] as $protected) {
    expect_b2b_error(fn()=>b2b_team_update($ctxOwner,(int)$teamA['id'],[$protected=>'x']),422,'protected_field','the protected team field '.$protected.' is refused');
}
expect_b2b_error(fn()=>b2b_team_update($ctxOwner,(int)$teamA['id'],[]),422,'validation_error','a team update without fields is refused');
expect_b2b_error(fn()=>b2b_team_update($ctxOwner,(int)$teamA['id'],['name'=>'Operations']),409,'team_exists','renaming onto an existing team name is refused');

$addedMember=b2b_team_member_add($ctxOwner,(int)$teamA['id'],$empMembership);
same($addedMember['status'],'active','a membership can be added to a team');
same($addedMember['membership_id'],$empMembership,'the team member row carries the membership');
same($addedMember['user_id'],$empId,'the team member row resolves the user');
same($addedMember['membership_status'],'active','the team member row reports the membership status');
same(audit_count($orgId,'team.member_added'),1,'adding a team member is audited');
expect_b2b_error(fn()=>b2b_team_member_add($ctxOwner,(int)$teamA['id'],$empMembership),409,'team_member_exists','a duplicate team member is refused');
expect_b2b_error(fn()=>b2b_team_member_add($ctxOwner,(int)$teamA['id'],$emp6Membership),409,'member_not_active','a removed membership cannot join a team');
expect_b2b_error(fn()=>b2b_team_member_add($ctxOwner,(int)$teamA['id'],$orgBOwnerMembershipId),404,'member_not_found','a membership from another organization cannot join a team');
expect_b2b_error(fn()=>b2b_team_member_add($ctxOrgB,(int)$teamA['id'],$orgBOwnerMembershipId),404,'team_not_found','another tenant cannot add members to a team');
$teamMembers=b2b_team_member_list($ctxOwner,(int)$teamA['id']);
same(count($teamMembers),1,'the team lists its one active member');
same($teamMembers[0]['membership_id'],$empMembership,'the listed team member matches the added membership');
same(b2b_team_get($ctxOwner,(int)$teamA['id'])['active_member_count'],1,'the team active member count is updated');
expect_b2b_error(fn()=>b2b_team_member_list($ctxOwner,(int)$teamA['id'],['status'=>'bogus']),422,'validation_error','an invalid team member status filter is refused');

$changedManager=b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$empMembership);
same($changedManager['manager_membership_id'],$empMembership,'the team manager can be changed');
same($changedManager['manager']['user_id'],$empId,'the new manager identity is resolved');
same(audit_count($orgId,'team.manager_changed'),1,'a manager change is audited');
b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$empMembership);
same(audit_count($orgId,'team.manager_changed'),1,'re-assigning the same manager is a no-op');
expect_b2b_error(fn()=>b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$orgBOwnerMembershipId),404,'member_not_found','a foreign membership cannot be a team manager');
expect_b2b_error(fn()=>b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$emp6Membership),409,'member_not_active','a removed membership cannot be a team manager');
expect_b2b_error(fn()=>b2b_team_member_remove($ctxOwner,(int)$teamA['id'],$empMembership),409,'team_manager_assigned','the current manager cannot be removed from the team');
$restoredManager=b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$ownerMembershipId);
same($restoredManager['manager_membership_id'],$ownerMembershipId,'the manager can be changed back');
same(audit_count($orgId,'team.manager_changed'),2,'the second manager change is audited');

$removedTeamMember=b2b_team_member_remove($ctxOwner,(int)$teamA['id'],$empMembership);
same($removedTeamMember['status'],'removed','a team member can be removed');
truthy($removedTeamMember['removed_at']!==null,'removal stamps removed_at');
same((int)q('SELECT COUNT(*) FROM organization_team_members WHERE organization_id=? AND team_id=? AND membership_id=?',[$orgId,(int)$teamA['id'],$empMembership])->fetchColumn(),1,'the removed team member row is preserved');
same(audit_count($orgId,'team.member_removed'),1,'removing a team member is audited');
expect_b2b_error(fn()=>b2b_team_member_remove($ctxOwner,(int)$teamA['id'],$empMembership),409,'invalid_status_transition','an already removed team member cannot be removed again');
$readdedMember=b2b_team_member_add($ctxOwner,(int)$teamA['id'],$empMembership);
same($readdedMember['id'],$removedTeamMember['id'],'re-adding a removed member reuses the same row');
same($readdedMember['status'],'active','the re-added team member is active again');
same($readdedMember['removed_at'],null,'re-adding clears removed_at');
same((int)q('SELECT COUNT(*) FROM organization_team_members WHERE organization_id=? AND team_id=? AND membership_id=?',[$orgId,(int)$teamA['id'],$empMembership])->fetchColumn(),1,'no duplicate team member row is created');
same(audit_count($orgId,'team.member_added'),2,'the re-add is audited');

$archivedTeam=b2b_team_set_status($ctxOwner,(int)$teamA['id'],'archived');
same($archivedTeam['status'],'archived','a team can be archived');
same(audit_count($orgId,'team.archived'),1,'archiving a team is audited');
expect_b2b_error(fn()=>b2b_team_update($ctxOwner,(int)$teamA['id'],['name'=>'تیم بایگانی']),409,'team_archived','an archived team cannot be updated');
expect_b2b_error(fn()=>b2b_team_member_add($ctxOwner,(int)$teamA['id'],$emp2Membership),409,'team_archived','an archived team refuses new members');
expect_b2b_error(fn()=>b2b_team_member_remove($ctxOwner,(int)$teamA['id'],$empMembership),409,'team_archived','an archived team refuses member removal');
expect_b2b_error(fn()=>b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$ownerMembershipId),409,'team_archived','an archived team refuses manager changes');
$reactivatedTeam=b2b_team_set_status($ctxOwner,(int)$teamA['id'],'active');
same($reactivatedTeam['status'],'active','an archived team can be reactivated');
same(audit_count($orgId,'team.activated'),1,'reactivating a team is audited');
b2b_team_set_status($ctxOwner,(int)$teamA['id'],'active');
same(audit_count($orgId,'team.activated'),1,'setting the same team status is a no-op');
expect_b2b_error(fn()=>b2b_team_set_status($ctxOwner,(int)$teamA['id'],'deleted'),422,'validation_error','an unknown team status is refused');

$teamDetachId=account('09120000021','عضو جداشده');
$invDetach=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_user_id'=>$teamDetachId]);
$accDetach=b2b_invitation_accept(user_row($teamDetachId),$invDetach['token']);
$detachMembership=(int)$accDetach['membership']['id'];
b2b_team_member_add($ctxOwner,(int)$teamA['id'],$detachMembership);
b2b_team_manager_assign($ctxOwner,(int)$teamA['id'],$detachMembership);
b2b_membership_change_status($ctxOwner,$detachMembership,'removed');
$detachedRow=q('SELECT status,removed_at FROM organization_team_members WHERE organization_id=? AND team_id=? AND membership_id=?',[$orgId,(int)$teamA['id'],$detachMembership])->fetch();
same($detachedRow['status'],'removed','removing the organization membership detaches it from its teams');
truthy($detachedRow['removed_at']!==null,'the detached team member row records removed_at');
same(b2b_team_get($ctxOwner,(int)$teamA['id'])['manager_membership_id'],null,'the team manager pointer is cleared when its membership is removed');
truthy(audit_has($orgId,'team.manager_cleared'),'clearing the manager on membership removal is audited');
$clearedMeta=(string)q("SELECT metadata_json FROM organization_audit_logs WHERE organization_id=? AND event_type='team.manager_cleared' AND target_entity_id=? ORDER BY id DESC LIMIT 1",[$orgId,(int)$teamA['id']])->fetchColumn();
truthy(str_contains($clearedMeta,'membership_removed'),'the cleared manager audit records its reason');

$lmId=account('09120000022','مدیر آموزش');
$invLm=b2b_invitation_create($ctxOwner,['role_id'=>$learningRoleId,'invited_user_id'=>$lmId]);
$accLm=b2b_invitation_accept(user_row($lmId),$invLm['token']);
$ctxLm=b2b_context_require(user_row($lmId),$orgId);
same($ctxLm['role_key'],'learning_manager','the learning manager membership resolves its role');
truthy(b2b_authorization_can($ctxLm,'teams.view'),'the learning manager can view teams');
falsy(b2b_authorization_can($ctxLm,'teams.manage'),'the learning manager cannot manage teams');
truthy(is_array(b2b_team_list($ctxLm)),'the learning manager can list teams');
expect_b2b_error(fn()=>b2b_team_create($ctxLm,['name'=>'تیم غیرمجاز']),403,'forbidden','the learning manager cannot create teams');
expect_b2b_error(fn()=>b2b_team_member_add($ctxLm,(int)$teamA['id'],$ownerMembershipId),403,'forbidden','the learning manager cannot add team members');
truthy(b2b_authorization_can($ctxEmp2,'teams.view'),'the employee can view teams');
falsy(b2b_authorization_can($ctxEmp2,'teams.manage'),'the employee cannot manage teams');
truthy(is_array(b2b_team_list($ctxEmp2)),'the employee can list teams');
expect_b2b_error(fn()=>b2b_team_create($ctxEmp2,['name'=>'تیم کارمند']),403,'forbidden','the employee cannot create teams');
expect_b2b_error(fn()=>b2b_team_set_status($ctxEmp2,(int)$teamA['id'],'archived'),403,'forbidden','the employee cannot change team status');

// ---------------------------------------------------------------------------
echo "invitation delivery and lifecycle — provider boundary, retry and expiration\n";

putenv('SMSIR_API_KEY'); putenv('INVITATION_SMS_TEMPLATE_ID'); putenv('INVITATION_SMS_PARAMETER');
unset($GLOBALS['b2b_invitation_transport']);
// Invitations with a phone or e-mail created earlier in the suite already
// recorded attempts (provider disabled), so this section tracks deltas.
$attemptBase=audit_count($orgId,'invitation.delivery_attempted');
$failedBase=audit_count($orgId,'invitation.delivery_failed');

$delAsk=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000030']);
same($delAsk['delivery']['status'],'not_configured','without provider configuration delivery is safely disabled');
same($delAsk['delivery']['channel'],'sms','the invitation channel is derived from the recipient phone');
same($delAsk['delivery']['reason'],'channel_not_configured','the disabled delivery reports its reason');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$delAsk['id']])->fetchColumn(),'pending','a disabled delivery leaves the invitation pending');
same(audit_count($orgId,'invitation.delivery_attempted'),$attemptBase+1,'the delivery attempt is audited');
same(audit_count($orgId,'invitation.delivery_failed'),$failedBase+1,'the disabled delivery failure is audited');
$attemptMeta=(string)q("SELECT metadata_json FROM organization_audit_logs WHERE organization_id=? AND event_type='invitation.delivery_failed' ORDER BY id DESC LIMIT 1",[$orgId])->fetchColumn();
falsy(str_contains($attemptMeta,$delAsk['token']),'the delivery failure audit carries no raw token');
falsy(str_contains($attemptMeta,hash('sha256',$delAsk['token'])),'the delivery failure audit carries no token hash');
expect_b2b_error(fn()=>b2b_invitation_deliver($ctxEmp2,(int)$delAsk['id']),403,'forbidden','an employee cannot retry invitation delivery');
expect_b2b_error(fn()=>b2b_invitation_deliver($ctxLm,(int)$delAsk['id']),403,'forbidden','a learning manager cannot retry invitation delivery');

$GLOBALS['b2b_invitation_transport_calls']=[];
$GLOBALS['b2b_invitation_transport']=function(string $channel,string $recipient,string $token): bool {
    $GLOBALS['b2b_invitation_transport_calls'][]=['channel'=>$channel,'recipient'=>$recipient,'token'=>$token];
    return true;
};
putenv('SMSIR_API_KEY=test-invitation-key');
putenv('INVITATION_SMS_TEMPLATE_ID=9001');
$delivered=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000031']);
same($delivered['delivery']['status'],'delivered','a configured provider delivers the invitation');
same(count($GLOBALS['b2b_invitation_transport_calls']),1,'the provider is called once');
same($GLOBALS['b2b_invitation_transport_calls'][0]['channel'],'sms','the provider receives the sms channel');
same($GLOBALS['b2b_invitation_transport_calls'][0]['recipient'],'09120000031','the provider receives the invited phone');
same($GLOBALS['b2b_invitation_transport_calls'][0]['token'],$delivered['token'],'the provider receives the issued token');
same(audit_count($orgId,'invitation.delivery_attempted'),$attemptBase+2,'the delivered attempt is audited');
same(audit_count($orgId,'invitation.delivery_failed'),$failedBase+1,'a delivered invitation records no failure');
$deliveredMeta=(string)q("SELECT metadata_json FROM organization_audit_logs WHERE organization_id=? AND event_type='invitation.delivery_attempted' ORDER BY id DESC LIMIT 1",[$orgId])->fetchColumn();
falsy(str_contains($deliveredMeta,$delivered['token'])||str_contains($deliveredMeta,hash('sha256',$delivered['token'])),'the delivered attempt audit carries no token or hash');

$GLOBALS['b2b_invitation_transport']=fn(string $channel,string $recipient,string $token): bool=>false;
$failedDelivery=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000032']);
same($failedDelivery['delivery']['status'],'failed','a provider failure is reported');
same($failedDelivery['delivery']['reason'],'provider_failed','the provider failure reason is recorded');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$failedDelivery['id']])->fetchColumn(),'pending','a failed delivery preserves the pending invitation');
same(audit_count($orgId,'invitation.delivery_failed'),$failedBase+2,'the provider failure is audited');
$failedToken=$failedDelivery['token'];
$failedRecipient=account('09120000032','گیرندهٔ ناموفق');

$GLOBALS['b2b_invitation_transport']=fn(string $channel,string $recipient,string $token): bool=>true;
$retried=b2b_invitation_deliver($ctxOwner,(int)$failedDelivery['id']);
same($retried['id'],$failedDelivery['id'],'retry keeps the same invitation');
same($retried['delivery']['status'],'delivered','the retry delivers the invitation');
falsy($retried['token']===$failedToken,'the retry rotates the token');
same((string)q('SELECT token_hash FROM organization_invitations WHERE id=?',[$failedDelivery['id']])->fetchColumn(),hash('sha256',$retried['token']),'only the new token digest is stored');
same((int)q('SELECT COUNT(*) FROM organization_invitations WHERE organization_id=? AND invited_phone=?',[$orgId,'09120000032'])->fetchColumn(),1,'retry does not create a second invitation');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($failedRecipient),$failedToken),404,'invitation_not_found','the rotated-out token no longer works');
$accRetry=b2b_invitation_accept(user_row($failedRecipient),$retried['token']);
same($accRetry['membership']['status'],'active','the retried token is accepted');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($failedRecipient),$retried['token']),409,'invitation_accepted','an accepted retried invitation cannot be reused');
expect_b2b_error(fn()=>b2b_invitation_deliver($ctxOwner,(int)$failedDelivery['id']),409,'invitation_accepted','an accepted invitation cannot be delivered again');
same((int)q('SELECT COUNT(*) FROM organization_memberships WHERE organization_id=? AND user_id=?',[$orgId,$failedRecipient])->fetchColumn(),1,'retry and acceptance produce one membership');
same(audit_count($orgId,'invitation.delivery_attempted'),$attemptBase+4,'the retry attempt is audited');

$logFile=log_path();
$logBefore=is_file($logFile) ? (string)file_get_contents($logFile) : '';
$GLOBALS['b2b_invitation_transport']=function(string $channel,string $recipient,string $token): bool {
    throw new RuntimeException('simulated provider outage');
};
$thrownDelivery=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000033']);
same($thrownDelivery['delivery']['status'],'failed','a provider exception is reported as a failure');
same($thrownDelivery['delivery']['reason'],'transport_error','a provider exception keeps its reason');
$logAfter=is_file($logFile) ? (string)file_get_contents($logFile) : '';
falsy(str_contains(substr($logAfter,strlen($logBefore)),$thrownDelivery['token']),'the provider exception log carries no raw token');
falsy(str_contains(substr($logAfter,strlen($logBefore)),hash('sha256',$thrownDelivery['token'])),'the provider exception log carries no token hash');

putenv('SMSIR_API_KEY'); putenv('INVITATION_SMS_TEMPLATE_ID'); putenv('INVITATION_SMS_PARAMETER');
unset($GLOBALS['b2b_invitation_transport'],$GLOBALS['b2b_invitation_transport_calls']);

$expiredBefore=audit_count($orgId,'invitation.expired');
$expiredInv=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000034']);
q('UPDATE organization_invitations SET created_at=?,expires_at=? WHERE id=?',[b2b_now(time()-7200),b2b_now(time()-60),$expiredInv['id']]);
$expiredListed=null;
foreach (b2b_invitation_list($ctxOwner) as $row) { if ((int)$row['id']===(int)$expiredInv['id']) $expiredListed=$row; }
same($expiredListed['status']??null,'expired','listing persists the expired status');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$expiredInv['id']])->fetchColumn(),'expired','the expired status is stored');
same(audit_count($orgId,'invitation.expired'),$expiredBefore+1,'the expiration is audited once');
$expiredAudit=q("SELECT actor_type,actor_id FROM organization_audit_logs WHERE organization_id=? AND event_type='invitation.expired' ORDER BY id DESC LIMIT 1",[$orgId])->fetch();
same($expiredAudit['actor_type'],'system','the expiration audit uses the system actor');
same($expiredAudit['actor_id'],null,'the system expiration audit carries no actor id');
b2b_invitation_list($ctxOwner);
same(audit_count($orgId,'invitation.expired'),$expiredBefore+1,'a second sweep does not duplicate the expiration audit');
$expiredUser=account('09120000034','منقضی');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($expiredUser),$expiredInv['token']),409,'invitation_expired','an expired invitation cannot be accepted');
same($audit_count_check=audit_count($orgId,'invitation.expired'),$expiredBefore+1,'the refused acceptance of an already expired invitation adds no new audit row');
$reInvite=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000034','expires_in_hours'=>1]);
truthy((int)$reInvite['id']>(int)$expiredInv['id'],'an expired invitation no longer blocks a new invitation');
b2b_invitation_revoke($ctxOwner,(int)$reInvite['id']);

$lateInv=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000036']);
q('UPDATE organization_invitations SET created_at=?,expires_at=? WHERE id=?',[b2b_now(time()-7200),b2b_now(time()-60),$lateInv['id']]);
expect_b2b_error(fn()=>b2b_invitation_deliver($ctxOwner,(int)$lateInv['id']),409,'invitation_expired','an expired invitation cannot be delivered');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$lateInv['id']])->fetchColumn(),'expired','the delivery refusal persists the expiration');
$canceledInv=b2b_invitation_create($ctxOwner,['role_id'=>$employeeRoleId,'invited_phone'=>'09120000037']);
b2b_invitation_revoke($ctxOwner,(int)$canceledInv['id']);
expect_b2b_error(fn()=>b2b_invitation_deliver($ctxOwner,(int)$canceledInv['id']),409,'invitation_canceled','a canceled invitation cannot be delivered');

// ---------------------------------------------------------------------------
echo "audit — scrubber, ordering, filtering and transaction coupling\n";

$scrubbed=b2b_audit_scrub([
    'password'=>'p','token'=>'t','token_hash'=>'h','api_key'=>'k','secret'=>'s',
    'authorization'=>'a','session_id'=>'sid','private_key'=>'pk','cookie'=>'c',
    'nested'=>['password'=>'p2','visible'=>'ok'],
    'actor_note'=>'از این پس نامش password نیست ولی این کلید نیست',
    'role_key'=>'employee',
]);
falsy(array_key_exists('password',$scrubbed),'the password key is scrubbed');
foreach (['token','token_hash','api_key','secret','authorization','session_id','private_key','cookie'] as $key) falsy(array_key_exists($key,$scrubbed),'the '.$key.' key is scrubbed');
same($scrubbed['nested'],['visible'=>'ok'],'nested credential keys are scrubbed and safe keys kept');
same($scrubbed['role_key'],'employee','a plain value is kept intact');

$auditBefore=(int)q('SELECT COUNT(*) FROM organization_audit_logs WHERE organization_id=?',[$orgId])->fetchColumn();
try {
    b2b_transaction(function() use ($orgId,$ownerId): void {
        b2b_audit_record($orgId,'user',$ownerId,'organization.updated','organization',$orgId,['field'=>'rolled_back']);
        throw new RuntimeException('forced failure after the audit write');
    });
    bad('the forced failure must propagate');
} catch (RuntimeException $e) { ok('the forced failure propagates so the caller sees it'); }
same((int)q('SELECT COUNT(*) FROM organization_audit_logs WHERE organization_id=?',[$orgId])->fetchColumn(),$auditBefore,'a rolled-back transaction leaves no audit row behind');
falsy(db()->inTransaction(),'the failed transaction leaves no open transaction');

$auditId=b2b_audit_record($orgId,'user',$ownerId,'audit.probe','organization',$orgId,['password'=>'SI_SECRET_PASSWORD_55X8P9P4','token'=>'SI_SECRET_TOKEN_17GQK7Y8','safe'=>'kept']);
$probeRow=q('SELECT * FROM organization_audit_logs WHERE id=?',[$auditId])->fetch();
same((string)$probeRow['organization_id'],(string)$orgId,'an audit row carries its organization');
same((string)$probeRow['actor_type'],'user','an audit row carries the actor type');
same((int)$probeRow['actor_id'],$ownerId,'an audit row carries the actor id');
same((string)$probeRow['event_type'],'audit.probe','an audit row carries the event type');
same((string)$probeRow['target_entity_type'],'organization','an audit row carries the target type');
falsy(str_contains((string)$probeRow['metadata_json'],'SI_SECRET_PASSWORD_55X8P9P4'),'the password value never reaches the metadata');
falsy(str_contains((string)$probeRow['metadata_json'],'SI_SECRET_TOKEN_17GQK7Y8'),'the token value never reaches the metadata');
truthy(str_contains((string)$probeRow['metadata_json'],'kept'),'safe metadata is preserved');

$systemAuditId=b2b_audit_record($orgId,'system',99,'audit.system_probe','organization',$orgId);
same(q('SELECT actor_id FROM organization_audit_logs WHERE id=?',[$systemAuditId])->fetchColumn()===null,true,'a system actor has no actor id');
try { b2b_audit_record(0,'user',$ownerId,'audit.invalid','organization',0); bad('organization 0 must be refused'); } catch (InvalidArgumentException $e) { ok('an audit row without an organization is refused'); }
try { b2b_audit_record($orgId,'robot',null,'audit.invalid','organization',$orgId); bad('an invalid actor type must be refused'); } catch (InvalidArgumentException $e) { ok('an unknown actor type is refused'); }
$countBefore=$auditBefore+2;
try { b2b_audit_record($orgId,'user',$ownerId,'audit.badmeta','organization',$orgId,['score'=>INF]); bad('an unencodable metadata value must fail'); } catch (JsonException $e) { ok('an unencodable metadata value fails the write instead of being swallowed'); }
same((int)q('SELECT COUNT(*) FROM organization_audit_logs WHERE organization_id=?',[$orgId])->fetchColumn(),$countBefore,'a failed audit write leaves no partial row');

$pageOne=b2b_audit_list($ctxOwner,[],3);
same(count($pageOne),3,'an audit page honours the limit');
truthy($pageOne[0]['id']>$pageOne[1]['id']&&$pageOne[1]['id']>$pageOne[2]['id'],'audit rows are ordered newest first');
$pageTwo=b2b_audit_list($ctxOwner,[],3,$pageOne[2]['id']);
truthy(count($pageTwo)===3&&$pageTwo[0]['id']<$pageOne[2]['id'],'the before_id cursor pages to older rows');
$filtered=b2b_audit_list($ctxOwner,['event_type'=>'audit.probe'],50);
same(count($filtered),1,'the event_type filter returns only matching rows');
same($filtered[0]['event_type'],'audit.probe','the filtered row is the requested event');
same($filtered[0]['metadata']['safe'],'kept','the formatted metadata decodes back to its array');
expect_b2b_error(fn()=>b2b_audit_list($ctxOwner,['event_type'=>str_repeat('x',65)]),422,'validation_error','an over-long event type filter is refused');
same(b2b_audit_list($ctxOwner,['event_type'=>'no.such.event']),[],'an unknown event type returns an empty list');
foreach (b2b_audit_list($ctxOwner,[],100) as $row) truthy((int)q('SELECT COUNT(*) FROM organization_audit_logs WHERE id=? AND organization_id=?',[$row['id'],$orgId])->fetchColumn()===1,'every listed audit row belongs to the organization');
$foreignAuditIds=array_column(b2b_audit_list($ctxNewOwnerB,[],100),'id');
$ownAuditIds=array_column(b2b_audit_list($ctxOwner,[],100),'id');
same(array_intersect($foreignAuditIds,$ownAuditIds),[],'the two tenants audit lists are disjoint');

// ---------------------------------------------------------------------------
echo "orders — organization order creation, server pricing and snapshot\n";

$orderSavedSession=$_SESSION ?? null;

function order_count(int $orgId): int {
    return (int)q('SELECT COUNT(*) FROM organization_orders WHERE organization_id=?',[$orgId])->fetchColumn();
}

$proSelection=['employees'=>8,'managers'=>2,'storage_gb'=>5,'billing_period'=>'annual'];
$proQuote=b2b_pricing_quote('pro',$proSelection);
truthy((int)$proQuote['payable_rial']>0,'the pro quote has a positive payable amount');

// A valid order — the stored amount is the server quote, not a client value.
$orderInput=['request_key'=>'order-valid-1','plan_key'=>'pro','employees'=>8,'managers'=>2,'storage_gb'=>5,'billing_period'=>'annual'];
$createdOrder=b2b_order_create($ctxOwner,$orderInput);
same($createdOrder['created'],true,'a new order reports that it was created');
$order=$createdOrder['order'];
truthy((int)$order['id']>0,'the created order carries an id');
same($order['organization_id'],$orgId,'the order belongs to the caller organization');
same($order['purchaser_user_id'],$ownerId,'the order records the purchasing user');
same($order['plan_key'],'pro','the order records the chosen plan');
same($order['employee_capacity'],8,'the order records the employee capacity');
same($order['manager_capacity'],2,'the order records the manager capacity');
same($order['storage_bytes'],5*B2B_PRICING_BYTES_PER_GB,'the order records the purchased storage in bytes');
same($order['amount_toman'],$proQuote['payable_toman'],'the stored Toman amount equals the server quote');
same($order['amount_rial'],$proQuote['payable_rial'],'the stored Rial amount equals the server quote');
same($order['currency'],'IRR','the order currency is IRR');
same($order['status'],'pending','a new order starts pending');
same($order['subscription_id'],null,'a new order has no subscription yet');
same($order['paid_at'],null,'a pending order has no paid timestamp');
same(audit_count($orgId,'order.created'),1,'order creation is audited');

$storedRow=q('SELECT * FROM organization_orders WHERE id=?',[$order['id']])->fetch(PDO::FETCH_ASSOC);
same((int)$storedRow['amount_rial'],$proQuote['payable_rial'],'the persisted Rial amount matches the quote');
same((int)$storedRow['amount_toman'],$proQuote['payable_toman'],'the persisted Toman amount matches the quote');
same((string)$storedRow['billing_period'],'annual','the snapshot stores the billing period');
same((int)$storedRow['billing_months'],12,'the snapshot stores the billing period months');
same((int)$storedRow['base_amount_toman'],$proQuote['monthly_breakdown']['base']['amount_toman'],'the snapshot stores the base monthly amount');
same((int)$storedRow['extra_capacity_toman'],$proQuote['monthly_breakdown']['extra_employees']['amount_toman']+$proQuote['monthly_breakdown']['extra_managers']['amount_toman'],'the snapshot stores the combined extra-capacity amount');
same((int)$storedRow['storage_toman'],$proQuote['monthly_breakdown']['storage']['amount_toman'],'the snapshot stores the storage amount');
same((int)$storedRow['discount_toman'],$proQuote['discount_toman'],'the snapshot stores the discount');
same($order['snapshot']['billing_period'],'annual','the returned order exposes the snapshot billing period');
same($order['snapshot']['billing_months'],12,'the returned order exposes the snapshot months');
same($order['snapshot']['base_amount_toman'],$proQuote['monthly_breakdown']['base']['amount_toman'],'the returned order exposes the snapshot base amount');
same($order['snapshot']['extra_capacity_toman'],(int)$storedRow['extra_capacity_toman'],'the returned order exposes the snapshot extra-capacity amount');
same($order['snapshot']['storage_toman'],$proQuote['monthly_breakdown']['storage']['amount_toman'],'the returned order exposes the snapshot storage amount');
same($order['snapshot']['discount_toman'],$proQuote['discount_toman'],'the returned order exposes the snapshot discount');

// Invalid input is refused with 422 and stores nothing.
$orderCountBefore=order_count($orgId);
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['plan_key'=>'pro']),422,'validation_error','a missing request key is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>str_repeat('x',65),'plan_key'=>'pro']),422,'validation_error','an over-long request key is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-no-plan']),422,'validation_error','a missing plan is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-unknown-plan','plan_key'=>'gold']),422,'validation_error','an unknown plan is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-bad-employees','plan_key'=>'pro','employees'=>3]),422,'validation_error','an out-of-range employee capacity is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-bad-employees-text','plan_key'=>'pro','employees'=>'abc']),422,'validation_error','a non-numeric capacity is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-bad-storage','plan_key'=>'pro','storage_gb'=>3]),422,'validation_error','an unlisted storage package is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-bad-period','plan_key'=>'pro','billing_period'=>'weekly']),422,'validation_error','an unknown billing period is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,['request_key'=>'order-free','plan_key'=>'free']),422,'plan_not_purchasable','a zero-priced plan is not sold as an order');
same(order_count($orgId),$orderCountBefore,'rejected inputs store no order');

// A tampered amount is refused and never stored.
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-tampered-toman','payable_toman'=>1])),422,'amount_mismatch','a tampered payable_toman is rejected');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-tampered-amount','amount_toman'=>1000])),422,'amount_mismatch','a tampered amount_toman is rejected');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-tampered-rial','amount_rial'=>$proQuote['payable_rial']-10])),422,'amount_mismatch','a tampered amount_rial is rejected');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-tampered-text','payable_toman'=>'lots'])),422,'amount_mismatch','a non-numeric amount claim is rejected');
same(order_count($orgId),$orderCountBefore,'tampered amounts store no order');
$honestOrder=b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-correct-amount','payable_toman'=>$proQuote['payable_toman'],'payable_rial'=>$proQuote['payable_rial']]));
same($honestOrder['created'],true,'a client amount equal to the quote is accepted');
same($honestOrder['order']['amount_rial'],$proQuote['payable_rial'],'an accepted client amount matches the server quote');

// Authorization: an admin without billing.manage is refused; only an owner or
// a role holding billing.manage may create orders.
expect_b2b_error(fn()=>b2b_order_create($ctxAdmin,array_merge($orderInput,['request_key'=>'order-admin-denied'])),403,'forbidden','an admin without billing.manage cannot create an order');
$_SESSION=['uid'=>$empId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders','POST',array_merge($orderInput,['request_key'=>'order-admin-api'])),403,'forbidden','an admin without billing.manage is refused through the API');
same(order_count($orgId),$orderCountBefore+1,'unauthorized requests store no order');

// API happy path and replay: 201 for a new order, 200 for the same request key.
$_SESSION=['uid'=>$ownerId];
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/orders','POST',array_merge($orderInput,['request_key'=>'order-api-1']));
same($status,201,'creating an order through the API answers 201');
$apiOrderId=(int)$body['data']['id'];
same($body['data']['organization_id'],$orgId,'the API order belongs to the path organization');
same($body['data']['status'],'pending','the API order starts pending');
same($body['data']['amount_rial'],$proQuote['payable_rial'],'the API order amount is the server quote');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/orders','POST',array_merge($orderInput,['request_key'=>'order-api-1']));
same($status,200,'replaying the same request key through the API answers 200');
same($body['data']['id'],$apiOrderId,'the replay returns the original order');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders','GET'),405,'method_not_allowed','the orders endpoint only accepts POST');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders','POST',['plan_key'=>'pro']),422,'validation_error','an API order without a request key is refused');

// Tenant isolation: the same request key in another organization is a
// separate order, and foreign order ids are never visible or touched.
$_SESSION=['uid'=>$transferId];
$orderCountOrgA=order_count($orgId);
$orderB=b2b_order_create($ctxNewOwnerB,array_merge($orderInput,['request_key'=>'order-valid-1']));
same($orderB['created'],true,'another tenant creates its own order with its own request-key scope');
same($orderB['order']['organization_id'],$orgB,'the second tenant order belongs to the second organization');
truthy($orderB['order']['id']!==$order['id'],'the two tenants have distinct orders');
same(order_count($orgId),$orderCountOrgA,'the second tenant order does not touch the first tenant orders');
same((int)q('SELECT COUNT(*) FROM organization_orders WHERE request_key=?',['order-valid-1'])->fetchColumn(),2,'the request key is unique per organization, not globally');
truthy(b2b_order_fetch($orgB,$order['id'])===null,'the second tenant cannot read the first tenant order by id');
truthy(b2b_order_fetch($orgId,$orderB['order']['id'])===null,'the first tenant cannot read the second tenant order by id');
$orderBReplay=b2b_order_create($ctxNewOwnerB,array_merge($orderInput,['request_key'=>'order-valid-1']));
same($orderBReplay['created'],false,'the second tenant replay returns its own existing order');
same($orderBReplay['order']['id'],$orderB['order']['id'],'the second tenant replay resolves to its own order');
$_SESSION=['uid'=>$transferId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders','POST',array_merge($orderInput,['request_key'=>'order-cross-tenant'])),404,'organization_not_found','another tenant cannot create an order in a foreign organization');
same(order_count($orgId),$orderCountOrgA,'a cross-tenant order attempt writes nothing');
$_SESSION=['uid'=>$ownerId];

// Duplicate requests: same key and same selection is an idempotent replay;
// same key with a different selection is a conflict.
$auditBeforeReplay=audit_count($orgId,'order.created');
$replay=b2b_order_create($ctxOwner,$orderInput);
same($replay['created'],false,'a repeated request reports that no new order was created');
same($replay['order']['id'],$order['id'],'the repeated request returns the original order');
same($replay['order']['amount_rial'],$order['amount_rial'],'the replay keeps the original amount');
same(audit_count($orgId,'order.created'),$auditBeforeReplay,'a replay does not write a second audit event');
$dupKeyCount=(int)q('SELECT COUNT(*) FROM organization_orders WHERE organization_id=? AND request_key=?',[$orgId,'order-valid-1'])->fetchColumn();
same($dupKeyCount,1,'a repeated request stores exactly one row');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['employees'=>7])),409,'request_key_conflict','reusing a request key for a different selection is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['billing_period'=>'monthly'])),409,'request_key_conflict','reusing a request key for a different billing period is refused');
expect_b2b_error(fn()=>b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-api-1','employees'=>9])),409,'request_key_conflict','reusing an API request key for a different selection is refused');
$newKey=b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'order-valid-2']));
same($newKey['created'],true,'a different request key creates a new order');
truthy($newKey['order']['id']!==$order['id'],'the new order has its own id');

// Rollback: a failure inside the transaction (here the audit insert) must
// leave no order row and no audit event behind.
$rollbackKey='order-rollback-1';
$rollbackInput=array_merge($orderInput,['request_key'=>$rollbackKey]);
$orderCountBeforeRollback=order_count($orgId);
$auditBeforeRollback=audit_count($orgId,'order.created');
q("CREATE TRIGGER test_order_rollback BEFORE INSERT ON organization_audit_logs WHEN NEW.event_type='order.created' BEGIN SELECT RAISE(ABORT,'forced audit failure'); END");
$rollbackThrew=false;
try {
    b2b_order_create($ctxOwner,$rollbackInput);
} catch (Throwable $e) {
    $rollbackThrew=true;
} finally {
    q('DROP TRIGGER IF EXISTS test_order_rollback');
}
truthy($rollbackThrew,'a failing audit insert aborts the order creation');
truthy(b2b_order_fetch_by_request_key($orgId,$rollbackKey)===null,'the order row is rolled back when the transaction fails');
same(order_count($orgId),$orderCountBeforeRollback,'the rolled-back transaction stores no order');
same(audit_count($orgId,'order.created'),$auditBeforeRollback,'the rolled-back transaction stores no audit event');
$afterRollback=b2b_order_create($ctxOwner,$rollbackInput);
same($afterRollback['created'],true,'the same request succeeds once the failure is gone');
same($afterRollback['order']['organization_id'],$orgId,'the retried order belongs to the caller organization');

// ---------------------------------------------------------------------------
echo "payments — organization payment request through the existing ZarinPal infrastructure\n";

// Task 05-B: the payment request is opened through src/payments.php. The HTTP
// transport is replaced by $GLOBALS['payment_http'], so no request leaves the
// machine and no real payment is ever made.
$savedPaymentEnv=[
    'ZARINPAL_MERCHANT_ID'=>getenv('ZARINPAL_MERCHANT_ID'),
    'PAYMENT_BASE_URL'=>getenv('PAYMENT_BASE_URL'),
    'ZARINPAL_SANDBOX'=>getenv('ZARINPAL_SANDBOX'),
    'PAYMENT_SANDBOX'=>getenv('PAYMENT_SANDBOX'),
];
$savedPaymentHttp=$GLOBALS['payment_http'] ?? null;
$testMerchant='11111111-2222-3333-4444-555555555555';
function payment_env_live(string $merchant): void {
    putenv('ZARINPAL_MERCHANT_ID='.$merchant);
    putenv('PAYMENT_BASE_URL=https://noventix.ir');
    putenv('ZARINPAL_SANDBOX=0');
    putenv('PAYMENT_SANDBOX');
}
function payment_gateway_stub(string $mode,string $authority=''): void {
    $GLOBALS['payment_http_calls']=[];
    $GLOBALS['payment_http_request']=null;
    $GLOBALS['payment_http']=static function(string $url,string $body) use ($mode,$authority): string {
        $GLOBALS['payment_http_calls'][]=$url;
        $GLOBALS['payment_http_request']=['url'=>$url,'body'=>json_decode($body,true)];
        if ($mode==='network') throw new PaymentError('ارتباط با زرین‌پال ناموفق بود.');
        if ($mode==='error') return json_encode(['data'=>[],'errors'=>['code'=>-9,'message'=>'refused']]);
        if ($mode==='invalid') return json_encode(['data'=>['code'=>100,'authority'=>'bad']]);
        $data=['code'=>100,'authority'=>$authority,'message'=>'ok'];
        if (str_contains($url,'verify.json')) $data['ref_id']=(string)crc32($authority);
        return json_encode(['data'=>$data,'errors'=>[]]);
    };
}
function order_payment_rows(int $orgId,int $orderId): array {
    return q('SELECT * FROM organization_payments WHERE organization_id=? AND order_id=? ORDER BY id ASC',[$orgId,$orderId])->fetchAll(PDO::FETCH_ASSOC);
}
payment_env_live($testMerchant);

// A valid pending order opens one gateway payment and stores its Authority.
$payOrder=b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-valid-1']))['order'];
$payOrderId=(int)$payOrder['id'];
$authorityOne='A'.str_repeat('1',35);
payment_gateway_stub('ok',$authorityOne);
$started=b2b_order_start_payment($ctxOwner,$payOrderId);
same($started['created'],true,'a new payment request reports that it was created');
$payment=$started['payment'];
same($payment['organization_id'],$orgId,'the payment belongs to the caller organization');
same($payment['order_id'],$payOrderId,'the payment is linked to the requested order');
same($payment['authority'],$authorityOne,'the gateway Authority is stored on the payment');
same($payment['status'],'pending','a payment with an Authority is pending');
same($payment['amount_rial'],(int)$payOrder['amount_rial'],'the payment amount comes from the stored order');
same($payment['currency'],(string)$payOrder['currency'],'the payment currency comes from the stored order');
same($payment['provider'],'zarinpal','the payment provider is zarinpal');
same($started['checkout_url'],'https://payment.zarinpal.com/pg/StartPay/'.rawurlencode($authorityOne),'the checkout URL points at the configured gateway with the Authority');
same(count($GLOBALS['payment_http_calls']),1,'the gateway was called once');
same($GLOBALS['payment_http_request']['url'],'https://payment.zarinpal.com/pg/v4/payment/request.json','the payment is requested through the existing ZarinPal v4 endpoint');
$gwBody=$GLOBALS['payment_http_request']['body'];
same($gwBody['merchant_id'],$testMerchant,'the configured merchant ID is sent');
same($gwBody['amount'],(int)$payOrder['amount_rial'],'the gateway amount is the stored order Rial amount');
same($gwBody['currency'],(string)$payOrder['currency'],'the gateway currency is the stored order currency');
same($gwBody['order_id'],(string)$payment['id'],'the gateway order_id identifies the payment row');
same($gwBody['callback_url'],'https://noventix.ir/payment/zarinpal/callback','the callback URL is the existing payment callback');
same($gwBody['metadata']['mobile'] ?? null,'09120000001','a valid purchaser mobile is passed as metadata');
$storedPayment=q('SELECT * FROM organization_payments WHERE id=?',[$payment['id']])->fetch(PDO::FETCH_ASSOC);
same((string)$storedPayment['authority'],$authorityOne,'the Authority row is persisted');
same((int)$storedPayment['order_id'],$payOrderId,'the persisted row points at the order');
same((int)$storedPayment['amount_rial'],(int)$payOrder['amount_rial'],'the persisted row stores the order amount');
same(audit_count($orgId,'payment.requested'),1,'opening a payment is audited as payment.requested');
same(count(order_payment_rows($orgId,$payOrderId)),1,'exactly one payment row is stored');

// A repeated request returns the active payment instead of opening another.
$repeat=b2b_order_start_payment($ctxOwner,$payOrderId);
same($repeat['created'],false,'a repeated request returns the active payment instead of opening a new one');
same($repeat['payment']['id'],$payment['id'],'the repeated request returns the same payment');
same($repeat['payment']['authority'],$authorityOne,'the repeated payment keeps its Authority');
same($repeat['checkout_url'],$started['checkout_url'],'the repeated request returns the same checkout URL');
same(count($GLOBALS['payment_http_calls']),1,'a repeated request does not call the gateway again');
same(count(order_payment_rows($orgId,$payOrderId)),1,'a repeated request stores no second payment');
same(audit_count($orgId,'payment.requested'),1,'a repeated request writes no second audit event');

// Tenant isolation: a foreign order id is invisible and no payment is written.
expect_b2b_error(fn()=>b2b_order_start_payment($ctxNewOwnerB,$payOrderId),404,'order_not_found','another tenant cannot open a payment for a foreign order');
same((int)q('SELECT COUNT(*) FROM organization_payments WHERE organization_id=? AND order_id=?',[$orgB,$payOrderId])->fetchColumn(),0,'a cross-tenant payment attempt writes no payment');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,999999999),404,'order_not_found','an unknown order id is refused');
$_SESSION=['uid'=>$transferId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders/'.$payOrderId.'/pay','POST'),404,'organization_not_found','another tenant cannot open a payment through a foreign organization API path');
$_SESSION=['uid'=>$ownerId];

// Authorization: opening a payment needs billing.manage.
expect_b2b_error(fn()=>b2b_order_start_payment($ctxAdmin,$payOrderId),403,'forbidden','an admin without billing.manage cannot open a payment');
$_SESSION=['uid'=>$empId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders/'.$payOrderId.'/pay','POST'),403,'forbidden','an admin without billing.manage is refused through the API');
$_SESSION=['uid'=>$ownerId];

// Non-payable orders are refused before any gateway call.
$paidOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-paid']))['order']['id'];
q("UPDATE organization_orders SET status='paid',paid_at=? WHERE organization_id=? AND id=?",[b2b_now(),$orgId,$paidOrderId]);
$cancelledOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-cancelled']))['order']['id'];
q("UPDATE organization_orders SET status='cancelled',cancelled_at=? WHERE organization_id=? AND id=?",[b2b_now(),$orgId,$cancelledOrderId]);
$alreadyPaidOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-already-paid']))['order']['id'];
$alreadyPaidAmount=(int)q('SELECT amount_rial FROM organization_orders WHERE organization_id=? AND id=?',[$orgId,$alreadyPaidOrderId])->fetchColumn();
q("INSERT INTO organization_payments(organization_id,order_id,provider,authority,amount_rial,currency,status,paid_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)",[$orgId,$alreadyPaidOrderId,'zarinpal','A'.str_repeat('3',35),$alreadyPaidAmount,'IRR','paid',b2b_now(),b2b_now(),b2b_now()]);
payment_gateway_stub('ok','A'.str_repeat('2',35));
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$paidOrderId),409,'order_not_payable','a paid order cannot start a payment');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$cancelledOrderId),409,'order_not_payable','a cancelled order cannot start a payment');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$alreadyPaidOrderId),409,'order_already_paid','an order with a paid payment cannot start another payment');
same($GLOBALS['payment_http_calls'],[],'non-payable orders never reach the gateway');
same(count(order_payment_rows($orgId,$paidOrderId))+count(order_payment_rows($orgId,$cancelledOrderId)),0,'non-payable orders store no payment');
same(count(order_payment_rows($orgId,$alreadyPaidOrderId)),1,'an already-paid order stores no extra payment');

// A fresh 'requesting' row means another request is still talking to the
// gateway; a second request is refused instead of opening a parallel payment.
$busyOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-busy']))['order']['id'];
$busyAmount=(int)q('SELECT amount_rial FROM organization_orders WHERE organization_id=? AND id=?',[$orgId,$busyOrderId])->fetchColumn();
q("INSERT INTO organization_payments(organization_id,order_id,provider,amount_rial,currency,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)",[$orgId,$busyOrderId,'zarinpal',$busyAmount,'IRR','requesting',b2b_now(),b2b_now()]);
payment_gateway_stub('ok','A'.str_repeat('4',35));
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$busyOrderId),409,'payment_in_progress','a payment already in progress is refused');
same($GLOBALS['payment_http_calls'],[],'an in-progress payment never reaches the gateway');
same(count(order_payment_rows($orgId,$busyOrderId)),1,'an in-progress payment stores no second row');

// A stale 'requesting' row (abandoned before the gateway answered) is closed
// and a new payment is opened for the same order.
$staleOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-stale']))['order']['id'];
$staleAmount=(int)q('SELECT amount_rial FROM organization_orders WHERE organization_id=? AND id=?',[$orgId,$staleOrderId])->fetchColumn();
q("INSERT INTO organization_payments(organization_id,order_id,provider,amount_rial,currency,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)",[$orgId,$staleOrderId,'zarinpal',$staleAmount,'IRR','requesting',b2b_now(time()-B2B_PAYMENT_REQUESTING_TIMEOUT_SECONDS-60),b2b_now(time()-B2B_PAYMENT_REQUESTING_TIMEOUT_SECONDS-60)]);
payment_gateway_stub('ok','A'.str_repeat('5',35));
$recovered=b2b_order_start_payment($ctxOwner,$staleOrderId);
same($recovered['created'],true,'a stale requesting row is replaced by a new payment');
$staleRows=order_payment_rows($orgId,$staleOrderId);
same(count($staleRows),2,'the stale attempt and the new payment are both kept');
same($staleRows[0]['status'],'request_failed','the stale requesting row is closed as failed');
same($staleRows[0]['authority'],null,'the stale row carries no Authority');
same($staleRows[1]['status'],'pending','the new payment is pending');
same($staleRows[1]['authority'],'A'.str_repeat('5',35),'the new payment stores the new Authority');
same(count($GLOBALS['payment_http_calls']),1,'the stale row is replaced with one gateway call');

// A pending row without a usable Authority can never be resumed; it is closed
// and a new payment is opened.
$badPendingOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-bad-pending']))['order']['id'];
$badPendingAmount=(int)q('SELECT amount_rial FROM organization_orders WHERE organization_id=? AND id=?',[$orgId,$badPendingOrderId])->fetchColumn();
q("INSERT INTO organization_payments(organization_id,order_id,provider,authority,amount_rial,currency,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)",[$orgId,$badPendingOrderId,'zarinpal','X'.str_repeat('6',35),$badPendingAmount,'IRR','pending',b2b_now(),b2b_now()]);
payment_gateway_stub('ok','A'.str_repeat('7',35));
$replaced=b2b_order_start_payment($ctxOwner,$badPendingOrderId);
same($replaced['created'],true,'a pending row with an unusable Authority is replaced by a new payment');
$badPendingRows=order_payment_rows($orgId,$badPendingOrderId);
same(count($badPendingRows),2,'the unusable attempt and the new payment are both kept');
same($badPendingRows[0]['status'],'request_failed','the pending row without a usable Authority is closed as failed');
same($badPendingRows[1]['status'],'pending','the replacement payment is pending');
same($badPendingRows[1]['authority'],'A'.str_repeat('7',35),'the replacement payment stores the new Authority');

// Gateway refusal: the row is closed with the gateway code and the caller
// receives a 502 without an Authority or a checkout URL.
$errorOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-gateway-error']))['order']['id'];
$auditBeforeError=audit_count($orgId,'payment.requested');
payment_gateway_stub('error');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$errorOrderId),502,'payment_gateway_error','a gateway refusal answers 502');
$errorRows=order_payment_rows($orgId,$errorOrderId);
same(count($errorRows),1,'the failed attempt stores one payment row');
same($errorRows[0]['status'],'request_failed','a gateway refusal closes the payment as request_failed');
same((int)$errorRows[0]['verify_code'],-9,'the gateway refusal code is stored on the payment');
same($errorRows[0]['authority'],null,'a refused payment stores no Authority');
same(audit_count($orgId,'payment.requested'),$auditBeforeError,'a refused gateway request writes no payment.requested audit event');
same(count($GLOBALS['payment_http_calls']),1,'a refused gateway request called the gateway once');

// A malformed gateway Authority is treated as a gateway failure.
$invalidOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-invalid-authority']))['order']['id'];
payment_gateway_stub('invalid');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$invalidOrderId),502,'payment_gateway_error','a malformed gateway Authority answers 502');
$invalidRows=order_payment_rows($orgId,$invalidOrderId);
same(count($invalidRows),1,'the malformed-Authority attempt stores one payment row');
same($invalidRows[0]['status'],'request_failed','a malformed Authority closes the payment as request_failed');
same((int)$invalidRows[0]['verify_code'],100,'the gateway response code is stored on the payment');
same($invalidRows[0]['authority'],null,'a malformed Authority is never stored');

// A transport failure (the gateway call throws) also closes the row.
$networkOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-gateway-network']))['order']['id'];
payment_gateway_stub('network');
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$networkOrderId),502,'payment_gateway_error','a gateway transport failure answers 502');
$networkRows=order_payment_rows($orgId,$networkOrderId);
same(count($networkRows),1,'the transport-failure attempt stores one payment row');
same($networkRows[0]['status'],'request_failed','a transport failure closes the payment as request_failed');
same($networkRows[0]['verify_code'],null,'a transport failure stores no gateway code');
same($networkRows[0]['authority'],null,'a transport failure stores no Authority');

// After a failed attempt the same order can be retried with a new payment.
payment_gateway_stub('ok','A'.str_repeat('8',35));
$retried=b2b_order_start_payment($ctxOwner,$errorOrderId);
same($retried['created'],true,'a failed payment can be retried with a new payment');
same($retried['payment']['authority'],'A'.str_repeat('8',35),'the retried payment stores a new Authority');
$retryRows=order_payment_rows($orgId,$errorOrderId);
same(count($retryRows),2,'the retry adds a second payment row');
same($retryRows[0]['status'],'request_failed','the failed attempt stays recorded');
same($retryRows[1]['status'],'pending','the retry is pending');

// An Authority the gateway already returned for another payment is refused:
// the claim is rolled back, the attempt is closed and the foreign Authority is
// never attached to this order.
$collisionOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-authority-collision']))['order']['id'];
$auditBeforeCollision=audit_count($orgId,'payment.requested');
payment_gateway_stub('ok',$authorityOne);
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$collisionOrderId),409,'payment_conflict','a duplicate gateway Authority is refused');
$collisionRows=order_payment_rows($orgId,$collisionOrderId);
same(count($collisionRows),1,'the colliding attempt stores one payment row');
same($collisionRows[0]['status'],'request_failed','the colliding attempt is closed as request_failed');
same($collisionRows[0]['authority'],null,'the foreign Authority is not attached to this order');
same((int)q('SELECT order_id FROM organization_payments WHERE organization_id=? AND id=?',[$orgId,$payment['id']])->fetchColumn(),$payOrderId,'the original payment keeps its own order');
same(audit_count($orgId,'payment.requested'),$auditBeforeCollision,'a colliding Authority writes no payment.requested audit event');

// Without a usable real gateway configuration the request is refused with
// 503 and nothing is stored (a sandbox Authority could never settle a B2B
// payment, so the sandbox is not accepted).
$unavailableOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-unavailable']))['order']['id'];
putenv('ZARINPAL_MERCHANT_ID=not-a-uuid');
putenv('PAYMENT_SANDBOX=0');
payment_gateway_stub('ok','A'.str_repeat('b',35));
expect_b2b_error(fn()=>b2b_order_start_payment($ctxOwner,$unavailableOrderId),503,'payment_unavailable','an unconfigured gateway answers 503');
same($GLOBALS['payment_http_calls'],[],'an unavailable gateway is never called');
same(count(order_payment_rows($orgId,$unavailableOrderId)),0,'an unavailable gateway stores no payment');
payment_env_live($testMerchant);

// API: the pay endpoint follows the same rules and returns the gateway URL.
$apiPayOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'pay-order-api']))['order']['id'];
$apiPayAmount=(int)q('SELECT amount_rial FROM organization_orders WHERE organization_id=? AND id=?',[$orgId,$apiPayOrderId])->fetchColumn();
payment_gateway_stub('ok','A'.str_repeat('9',35));
$savedPaymentSession=$_SESSION ?? null;
$_SESSION=[];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders/'.$apiPayOrderId.'/pay','POST'),401,'auth_required','an anonymous payment request through the API is 401');
$_SESSION=['uid'=>$ownerId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders/'.$apiPayOrderId.'/pay','GET'),405,'method_not_allowed','a GET on the pay endpoint is 405');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/orders/'.$apiPayOrderId.'/pay','POST');
same($status,201,'a new payment through the API answers 201');
same($body['ok'],true,'the pay API envelope carries ok');
same($body['data']['payment']['order_id'],$apiPayOrderId,'the API payment is linked to the requested order');
same($body['data']['payment']['authority'],'A'.str_repeat('9',35),'the API payment carries the gateway Authority');
same($body['data']['payment']['amount_rial'],$apiPayAmount,'the API payment amount is the stored order amount');
same($body['data']['checkout_url'],'https://payment.zarinpal.com/pg/StartPay/A'.str_repeat('9',35),'the API returns the valid gateway URL');
$apiPaymentId=(int)$body['data']['payment']['id'];
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/orders/'.$apiPayOrderId.'/pay','POST');
same($status,200,'a repeated payment request through the API answers 200');
same($body['data']['payment']['id'],$apiPaymentId,'the repeated API request returns the same payment');
same(count($GLOBALS['payment_http_calls']),1,'the repeated API request does not call the gateway again');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/orders/999999999/pay','POST'),404,'order_not_found','an unknown order through the pay API is 404');
$_SESSION=$savedPaymentSession;

// Task 05-C: organization payment callback and verification. The callback is
// driven directly with the same GET values the gateway returns and the
// existing transport stub, so no real verify call leaves the machine.
$cbSubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
$cbEntBefore=(int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=?',[$orgId])->fetchColumn();
$cbOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-ok']))['order']['id'];
$cbAuthority='A'.str_repeat('c',35);
payment_gateway_stub('ok',$cbAuthority);
$cbPayment=b2b_order_start_payment($ctxOwner,$cbOrderId)['payment'];
$cbAuditBefore=audit_count($orgId,'payment.verified');
$cbActAuditBefore=audit_count($orgId,'subscription.activated');
$cbPaymentOrdersBefore=(int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn();
payment_gateway_stub('ok',$cbAuthority);
$cbResult=b2b_order_payment_callback($cbAuthority,'OK');
same($cbResult['ok'],true,'a successful callback reports ok');
same($cbResult['http_status'],200,'a successful callback answers 200');
same($cbResult['status'],'paid','a successful callback reports paid');
same($cbResult['paid'],true,'a successful callback marks the payment paid');
same($cbResult['already_processed'],false,'the first successful callback is not a duplicate');
same($cbResult['error'],null,'a successful callback carries no error');
same(count($GLOBALS['payment_http_calls']),1,'a successful callback verifies once');
same(str_ends_with((string)$GLOBALS['payment_http_calls'][0],'/pg/v4/payment/verify.json'),true,'verification goes through the existing ZarinPal verify endpoint');
same($GLOBALS['payment_http_request']['body']['amount'],(int)$cbPayment['amount_rial'],'verification sends the stored payment amount');
same($GLOBALS['payment_http_request']['body']['authority'],$cbAuthority,'verification sends the callback Authority');
same($GLOBALS['payment_http_request']['body']['merchant_id'],$testMerchant,'verification sends the configured merchant ID');
$cbPaidRow=q('SELECT * FROM organization_payments WHERE id=?',[$cbPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbPaidRow['status'],'paid','the payment row is stored as paid');
same((int)$cbPaidRow['verify_code'],100,'the successful verify code is stored');
same((string)$cbPaidRow['ref_id'],(string)crc32($cbAuthority),'the gateway ref_id is stored');
truthy($cbPaidRow['paid_at']!==null,'a paid payment records paid_at');
$cbPaidOrder=b2b_order_fetch($orgId,$cbOrderId);
same($cbPaidOrder['status'],'paid','the linked order becomes paid');
truthy($cbPaidOrder['paid_at']!==null,'the paid order records paid_at');
same($cbPaidOrder['cancelled_at'],null,'the paid order clears cancelled_at');
same(audit_count($orgId,'payment.verified'),$cbAuditBefore+1,'a successful verification writes one payment.verified audit event');
same($cbResult['activated'],true,'a successful payment activates the organization subscription');
same($cbResult['activation_status'],'activated','a successful payment reports the activation status');
same($cbResult['activation_error'],null,'a successful activation carries no activation error');
same($cbResult['retryable'],false,'a successful activation is not marked retryable');
$cbActivatedOrder=b2b_order_fetch($orgId,$cbOrderId);
truthy($cbActivatedOrder['subscription_id']!==null,'a successful payment links the order to its subscription');
$cbActivatedSubId=(int)$cbActivatedOrder['subscription_id'];
same($cbResult['subscription_id'],$cbActivatedSubId,'the callback answer reports the activated subscription id');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbSubsBefore+1,'a successful payment activates exactly one organization subscription');
$cbFeatureCount=count(b2b_entitlement_feature_keys(q('SELECT feature_key FROM organization_plan_features WHERE plan_key=?',['pro'])->fetchAll(PDO::FETCH_COLUMN)));
same((int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=? AND subscription_id=? AND enabled=1',[$orgId,$cbActivatedSubId])->fetchColumn(),$cbFeatureCount,'a successful payment enables the plan entitlements for the new subscription');
truthy((int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=?',[$orgId])->fetchColumn()>=$cbEntBefore,'a successful payment keeps prior entitlements and adds the new subscription entitlements');
same(audit_count($orgId,'subscription.activated'),$cbActAuditBefore+1,'a successful payment writes one subscription.activated audit event');
same((int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn(),$cbPaymentOrdersBefore,'the B2B callback writes no B2C payment order');

// A repeated callback only reports the stored result and never verifies the
// already-paid transaction again.
$cbDuplicate=b2b_order_payment_callback($cbAuthority,'OK');
same($cbDuplicate['ok'],true,'a duplicate successful callback reports ok');
same($cbDuplicate['http_status'],200,'a duplicate successful callback answers 200');
same($cbDuplicate['status'],'paid','a duplicate successful callback reports paid');
same($cbDuplicate['paid'],true,'a duplicate successful callback keeps the payment paid');
same($cbDuplicate['already_processed'],true,'a duplicate successful callback is flagged as already processed');
same($cbDuplicate['activated'],true,'a duplicate successful callback reports the linked subscription');
same($cbDuplicate['activation_status'],'already_activated','a duplicate successful callback reports the existing activation');
same($cbDuplicate['subscription_id'],$cbActivatedSubId,'a duplicate successful callback returns the same subscription');
same(count($GLOBALS['payment_http_calls']),1,'a duplicate successful callback does not call verify again');
same(audit_count($orgId,'payment.verified'),$cbAuditBefore+1,'a duplicate successful callback writes no second paid audit event');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbSubsBefore+1,'a duplicate successful callback stores no second subscription');
same(audit_count($orgId,'subscription.activated'),$cbActAuditBefore+1,'a duplicate successful callback writes no second activation audit event');
$cbPaidRowAgain=q('SELECT * FROM organization_payments WHERE id=?',[$cbPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbPaidRowAgain['ref_id'],$cbPaidRow['ref_id'],'a duplicate successful callback keeps the original ref_id');
same($cbPaidRowAgain['paid_at'],$cbPaidRow['paid_at'],'a duplicate successful callback keeps the original paid_at');

// A verify refusal marks the payment and order failed and audits the event.
$cbFailOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-failed']))['order']['id'];
$cbFailAuthority='A'.str_repeat('d',35);
payment_gateway_stub('ok',$cbFailAuthority);
$cbFailPayment=b2b_order_start_payment($ctxOwner,$cbFailOrderId)['payment'];
$cbFailAuditBefore=audit_count($orgId,'payment.failed');
payment_gateway_stub('error');
$cbFailResult=b2b_order_payment_callback($cbFailAuthority,'OK');
same($cbFailResult['ok'],true,'a failed verification callback is recorded');
same($cbFailResult['status'],'failed','a failed verification reports failed');
same($cbFailResult['paid'],false,'a failed verification is not paid');
$cbFailRow=q('SELECT * FROM organization_payments WHERE id=?',[$cbFailPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbFailRow['status'],'failed','the payment row is stored as failed');
same((int)$cbFailRow['verify_code'],-9,'the refusal code is stored on the failed payment');
same($cbFailRow['paid_at'],null,'a failed payment has no paid_at');
same(b2b_order_fetch($orgId,$cbFailOrderId)['status'],'failed','the linked order becomes failed');
same(audit_count($orgId,'payment.failed'),$cbFailAuditBefore+1,'a failed verification writes one payment.failed audit event');
same($cbFailResult['activated'],false,'a failed verification activates no subscription');
same($cbFailResult['activation_status'],'not_applicable','a failed verification reports no activation step');
same(b2b_order_fetch($orgId,$cbFailOrderId)['subscription_id'],null,'a failed payment leaves the order unlinked');

// A NOK return cancels the pending payment and closes the order, without
// calling the gateway.
$cbCancelOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-cancelled']))['order']['id'];
$cbCancelAuthority='A'.str_repeat('e',35);
payment_gateway_stub('ok',$cbCancelAuthority);
$cbCancelPayment=b2b_order_start_payment($ctxOwner,$cbCancelOrderId)['payment'];
$cbCancelAuditBefore=audit_count($orgId,'payment.cancelled');
payment_gateway_stub('ok',$cbCancelAuthority);
$cbCancelResult=b2b_order_payment_callback($cbCancelAuthority,'NOK');
same($cbCancelResult['ok'],true,'a cancelled callback is recorded');
same($cbCancelResult['status'],'cancelled','a cancelled callback reports cancelled');
same($cbCancelResult['paid'],false,'a cancelled callback is not paid');
same(count($GLOBALS['payment_http_calls']),0,'a cancelled callback does not call verify');
$cbCancelRow=q('SELECT * FROM organization_payments WHERE id=?',[$cbCancelPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbCancelRow['status'],'cancelled','the payment row is stored as cancelled');
$cbCancelStoredOrder=b2b_order_fetch($orgId,$cbCancelOrderId);
same($cbCancelStoredOrder['status'],'cancelled','the linked order becomes cancelled');
truthy($cbCancelStoredOrder['cancelled_at']!==null,'a cancelled order records cancelled_at');
same(audit_count($orgId,'payment.cancelled'),$cbCancelAuditBefore+1,'a cancelled callback writes one payment.cancelled audit event');
same($cbCancelResult['activated'],false,'a cancelled callback activates no subscription');
same($cbCancelResult['activation_status'],'not_applicable','a cancelled callback reports no activation step');
same($cbCancelStoredOrder['subscription_id'],null,'a cancelled payment leaves the order unlinked');
$cbCancelDuplicate=b2b_order_payment_callback($cbCancelAuthority,'NOK');
same($cbCancelDuplicate['already_processed'],true,'a repeated cancelled callback is flagged as already processed');
same(audit_count($orgId,'payment.cancelled'),$cbCancelAuditBefore+1,'a repeated cancelled callback writes no second audit event');

// Malformed Authorities and unknown Authorities are rejected before any
// lookup result could touch an order or call the gateway.
payment_gateway_stub('ok');
$cbBadAuthority=b2b_order_payment_callback('not-an-authority','OK');
same($cbBadAuthority['ok'],false,'a malformed Authority is refused');
same($cbBadAuthority['http_status'],400,'a malformed Authority answers 400');
same($cbBadAuthority['error'],'invalid_authority','a malformed Authority reports invalid_authority');
$cbUnknownAuthority='A'.str_repeat('f',35);
$cbUnknown=b2b_order_payment_callback($cbUnknownAuthority,'OK');
same($cbUnknown['ok'],false,'an unknown Authority is refused');
same($cbUnknown['http_status'],404,'an unknown Authority answers 404');
same($cbUnknown['error'],'payment_not_found','an unknown Authority reports payment_not_found');
$cbBadStatus=b2b_order_payment_callback($cbAuthority,'PENDING');
same($cbBadStatus['http_status'],400,'an unsupported Status answers 400');
same($cbBadStatus['error'],'invalid_status','an unsupported Status reports invalid_status');
same(count($GLOBALS['payment_http_calls']),0,'rejected callback inputs never call the gateway');

// A payment whose stored amount no longer matches its order is rejected and
// audited without calling verify.
$cbAmountOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-amount']))['order']['id'];
$cbAmountAuthority='A'.str_repeat('g',35);
payment_gateway_stub('ok',$cbAmountAuthority);
$cbAmountPayment=b2b_order_start_payment($ctxOwner,$cbAmountOrderId)['payment'];
q('UPDATE organization_payments SET amount_rial=amount_rial+1 WHERE id=?',[$cbAmountPayment['id']]);
$cbAmountAuditBefore=audit_count($orgId,'payment.rejected');
payment_gateway_stub('ok',$cbAmountAuthority);
$cbAmountResult=b2b_order_payment_callback($cbAmountAuthority,'OK');
same($cbAmountResult['ok'],false,'an amount mismatch is refused');
same($cbAmountResult['http_status'],409,'an amount mismatch answers 409');
same($cbAmountResult['error'],'payment_mismatch','an amount mismatch reports payment_mismatch');
same(count($GLOBALS['payment_http_calls']),0,'an amount mismatch never calls verify');
same(q('SELECT status FROM organization_payments WHERE id=?',[$cbAmountPayment['id']])->fetchColumn(),'pending','an amount mismatch leaves the payment pending');
same(b2b_order_fetch($orgId,$cbAmountOrderId)['status'],'pending','an amount mismatch leaves the order pending');
same(audit_count($orgId,'payment.rejected'),$cbAmountAuditBefore+1,'an amount mismatch writes one payment.rejected audit event');

// A well-formed code with no usable ref_id is an invalid gateway response: the
// payment stays pending so a later callback can still settle it.
$cbInvalidOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-invalid']))['order']['id'];
$cbInvalidAuthority='A'.str_repeat('h',35);
payment_gateway_stub('ok',$cbInvalidAuthority);
$cbInvalidPayment=b2b_order_start_payment($ctxOwner,$cbInvalidOrderId)['payment'];
payment_gateway_stub('invalid');
$cbInvalidResult=b2b_order_payment_callback($cbInvalidAuthority,'OK');
same($cbInvalidResult['ok'],false,'an invalid gateway response is refused');
same($cbInvalidResult['http_status'],502,'an invalid gateway response answers 502');
same($cbInvalidResult['error'],'payment_gateway_error','an invalid gateway response reports payment_gateway_error');
same(count($GLOBALS['payment_http_calls']),1,'an invalid gateway response called verify once');
same(q('SELECT status FROM organization_payments WHERE id=?',[$cbInvalidPayment['id']])->fetchColumn(),'pending','an invalid gateway response leaves the payment pending');
same(b2b_order_fetch($orgId,$cbInvalidOrderId)['status'],'pending','an invalid gateway response leaves the order pending');
same(b2b_order_fetch($orgId,$cbInvalidOrderId)['subscription_id'],null,'an invalid gateway response activates no subscription');

// A transport failure is also left pending rather than marking a possibly
// paid transaction as failed or cancelled.
$cbNetworkOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-network']))['order']['id'];
$cbNetworkAuthority='A'.str_repeat('i',35);
payment_gateway_stub('ok',$cbNetworkAuthority);
$cbNetworkPayment=b2b_order_start_payment($ctxOwner,$cbNetworkOrderId)['payment'];
payment_gateway_stub('network');
$cbNetworkResult=b2b_order_payment_callback($cbNetworkAuthority,'OK');
same($cbNetworkResult['ok'],false,'a network error is refused');
same($cbNetworkResult['http_status'],502,'a network error answers 502');
same($cbNetworkResult['error'],'payment_gateway_error','a network error reports payment_gateway_error');
same(count($GLOBALS['payment_http_calls']),1,'a network error called verify once');
same(q('SELECT status FROM organization_payments WHERE id=?',[$cbNetworkPayment['id']])->fetchColumn(),'pending','a network error leaves the payment pending');
same(b2b_order_fetch($orgId,$cbNetworkOrderId)['status'],'pending','a network error leaves the order pending');
same(b2b_order_fetch($orgId,$cbNetworkOrderId)['subscription_id'],null,'a network error activates no subscription');

// The shared callback route recognizes a stored organization Authority and
// ignores anything else so the B2C callback keeps handling its own rows.
$savedCbGet=$_GET;
$_GET=['Authority'=>$cbAuthority];
same(b2b_order_payment_callback_request_is_b2b(),true,'the callback route recognizes a stored organization Authority');
$_GET=['Authority'=>$cbUnknownAuthority];
same(b2b_order_payment_callback_request_is_b2b(),false,'the callback route ignores an unknown Authority');
$_GET=$savedCbGet;

// ---------------------------------------------------------------------------
echo "subscription activation — Task 06-A paid-order activation, idempotency and rollback\n";

// Creates and marks paid a fresh organization order without calling the
// payment callback. Task 06-B made the callback activate the subscription, so
// this 06-A fixture stores the same paid order and verified paid payment row
// directly to exercise the activation service on an unlinked paid order.
function activation_paid_order(array $ctx,int $orgId,array $input,string $requestKey,string $letter): int {
    $orderId=(int)b2b_order_create($ctx,array_merge($input,['request_key'=>$requestKey]))['order']['id'];
    $authority='A'.str_repeat($letter,35);
    payment_gateway_stub('ok',$authority);
    b2b_order_start_payment($ctx,$orderId);
    $paymentId=(int)q('SELECT id FROM organization_payments WHERE organization_id=? AND order_id=? ORDER BY id DESC LIMIT 1',[$orgId,$orderId])->fetchColumn();
    $now=b2b_now();
    q("UPDATE organization_payments SET status='paid',ref_id=?,verify_code=100,paid_at=?,updated_at=? WHERE organization_id=? AND id=?",[(string)crc32($authority),$now,$now,$orgId,$paymentId]);
    q("UPDATE organization_orders SET status='paid',paid_at=?,updated_at=? WHERE organization_id=? AND id=?",[$now,$now,$orgId,$orderId]);
    if (b2b_order_fetch($orgId,$orderId)['status']!=='paid') bad('activation fixture order '.$requestKey.' was not paid');
    return $orderId;
}

function activation_subscription_count(int $orgId): int {
    return (int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
}

function activation_entitlement_snapshot(int $orgId): array {
    return q('SELECT feature_key,subscription_id,enabled FROM organization_entitlements WHERE organization_id=? ORDER BY feature_key',[$orgId])->fetchAll(PDO::FETCH_ASSOC);
}

$actPaidOrderId=activation_paid_order($ctxOwner,$orgId,$orderInput,'activation-order-paid','j');
$actPaidOrder=b2b_order_fetch($orgId,$actPaidOrderId);
same($actPaidOrder['status'],'paid','the activation fixture order is paid');
same($actPaidOrder['subscription_id'],null,'the paid fixture order has no subscription before activation');

// A paid, verified order activates exactly one active subscription whose
// capacities come from the order snapshot and whose duration is the purchased
// billing period.
$actSubsBefore=activation_subscription_count($orgId);
$actAuditBefore=audit_count($orgId,'subscription.activated');
$actResult=b2b_order_subscription_activate($orgId,$actPaidOrderId);
same($actResult['already'],false,'the first activation is not a replay');
$actSub=$actResult['subscription'];
truthy($actSub['id']>0,'the activated subscription carries an id');
same($actSub['organization_id'],$orgId,'the subscription belongs to the paid order organization');
same($actSub['plan_key'],'pro','the subscription plan comes from the order');
same($actSub['status'],'active','the activated subscription is active');
same($actSub['employee_capacity'],8,'the employee capacity comes from the order snapshot');
same($actSub['manager_capacity'],2,'the manager capacity comes from the order snapshot');
same($actSub['storage_bytes'],5*B2B_PRICING_BYTES_PER_GB,'the storage capacity comes from the order snapshot');
$actDefaults=b2b_entitlement_plan_defaults('pro');
same($actSub['code_execution_limit'],(int)$actDefaults['code_execution_limit'],'the execution quota comes from the plan defaults');
same($actSub['code_execution_window_minutes'],(int)$actDefaults['code_execution_window_minutes'],'the execution window comes from the plan defaults');
same($actSub['auto_renew'],0,'the activated subscription does not auto-renew');
same($actSub['renewed_from_id'],null,'the activated subscription is not a renewal');
truthy($actSub['expires_at']!==null,'the activated subscription has an expiry');
truthy(strtotime($actSub['expires_at'].' UTC')>strtotime($actSub['starts_at'].' UTC'),'the expiry is after the start');
$actMonths=(int)b2b_pricing_billing_periods()['annual']['months'];
$actExpectedExpiry=(new DateTimeImmutable($actSub['starts_at'],new DateTimeZone('UTC')))->modify('+'.$actMonths.' months')->format('Y-m-d H:i:s');
same($actSub['expires_at'],$actExpectedExpiry,'the expiry is the purchased billing period after activation');
same($actSub['starts_at'],b2b_now(),'the subscription starts at activation time');
same(b2b_order_fetch($orgId,$actPaidOrderId)['subscription_id'],$actSub['id'],'the paid order is linked to its subscription');
same(activation_subscription_count($orgId),$actSubsBefore+1,'activation stores exactly one subscription');
$actFeatureKeys=b2b_entitlement_feature_keys(q('SELECT feature_key FROM organization_plan_features WHERE plan_key=?',['pro'])->fetchAll(PDO::FETCH_COLUMN));
truthy(count($actFeatureKeys)>0,'the pro plan has entitlement features');
same((int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=? AND subscription_id=? AND enabled=1',[$orgId,$actSub['id']])->fetchColumn(),count($actFeatureKeys),'activation registers the plan feature entitlements for the subscription');
same(audit_count($orgId,'subscription.activated'),$actAuditBefore+1,'activation writes one subscription.activated audit event');
$actAuditRow=q("SELECT * FROM organization_audit_logs WHERE organization_id=? AND event_type='subscription.activated' ORDER BY id DESC LIMIT 1",[$orgId])->fetch(PDO::FETCH_ASSOC);
$actAuditMeta=json_decode((string)$actAuditRow['metadata_json'],true);
same($actAuditMeta['order_id'] ?? null,$actPaidOrderId,'the audit event records the activated order');
same($actAuditMeta['plan_key'] ?? null,'pro','the audit event records the activated plan');
same($actAuditMeta['billing_months'] ?? null,$actMonths,'the audit event records the billing period months');

// Re-running activation returns the same subscription and creates nothing new.
$actAuditAfterFirst=audit_count($orgId,'subscription.activated');
$actAgain=b2b_order_subscription_activate($orgId,$actPaidOrderId);
same($actAgain['already'],true,'a repeated activation reports that it was already activated');
same($actAgain['subscription']['id'],$actSub['id'],'a repeated activation returns the same subscription');
same($actAgain['subscription']['starts_at'],$actSub['starts_at'],'a repeated activation does not rewrite the start time');
same(activation_subscription_count($orgId),$actSubsBefore+1,'a repeated activation stores no second subscription');
same(audit_count($orgId,'subscription.activated'),$actAuditAfterFirst,'a repeated activation writes no second audit event');

// An unpaid, failed or unverified order never activates.
$actPendingOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'activation-order-pending']))['order']['id'];
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actPendingOrderId),409,'order_not_paid','a pending order is refused');
same(b2b_order_fetch($orgId,$actPendingOrderId)['subscription_id'],null,'a refused pending order stays unlinked');

$actFailedOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'activation-order-failed']))['order']['id'];
$actFailedAuthority='A'.str_repeat('q',35);
payment_gateway_stub('ok',$actFailedAuthority);
b2b_order_start_payment($ctxOwner,$actFailedOrderId);
payment_gateway_stub('error');
b2b_order_payment_callback($actFailedAuthority,'OK');
same(b2b_order_fetch($orgId,$actFailedOrderId)['status'],'failed','the failed activation fixture order is failed');
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actFailedOrderId),409,'order_not_paid','a failed-payment order is refused');
same(b2b_order_fetch($orgId,$actFailedOrderId)['subscription_id'],null,'a refused failed order stays unlinked');

$actUnverifiedOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'activation-order-unverified']))['order']['id'];
q("UPDATE organization_orders SET status='paid',paid_at=? WHERE organization_id=? AND id=?",[b2b_now(),$orgId,$actUnverifiedOrderId]);
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actUnverifiedOrderId),409,'payment_not_verified','an order marked paid without a verified payment row is refused');
same(b2b_order_fetch($orgId,$actUnverifiedOrderId)['subscription_id'],null,'an unverified paid order stays unlinked');

$actBadVerifyOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'activation-order-bad-verify']))['order']['id'];
$actBadVerifyAuthority='A'.str_repeat('k',35);
payment_gateway_stub('ok',$actBadVerifyAuthority);
b2b_order_start_payment($ctxOwner,$actBadVerifyOrderId);
$actBadVerifyPaymentId=(int)q('SELECT id FROM organization_payments WHERE organization_id=? AND order_id=?',[$orgId,$actBadVerifyOrderId])->fetchColumn();
q("UPDATE organization_orders SET status='paid',paid_at=? WHERE organization_id=? AND id=?",[b2b_now(),$orgId,$actBadVerifyOrderId]);
q("UPDATE organization_payments SET status='paid',paid_at=?,verify_code=-9 WHERE id=?",[b2b_now(),$actBadVerifyPaymentId]);
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actBadVerifyOrderId),409,'payment_not_verified','a paid payment row with an unsuccessful verify code is refused');
same(b2b_order_fetch($orgId,$actBadVerifyOrderId)['subscription_id'],null,'a bad-verify order stays unlinked');
same(activation_subscription_count($orgId),$actSubsBefore+1,'refused activations store no subscription');
same(audit_count($orgId,'subscription.activated'),$actAuditAfterFirst,'refused activations write no audit event');

// Tenant isolation: another organization cannot activate a foreign order.
$actOrgBSubsBefore=activation_subscription_count($orgB);
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgB,$actPaidOrderId),404,'order_not_found','another organization cannot activate a foreign order');
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,999999999),404,'order_not_found','an unknown order id is refused');
same(activation_subscription_count($orgB),$actOrgBSubsBefore,'a cross-organization activation creates no subscription');
same(b2b_order_fetch($orgId,$actPaidOrderId)['subscription_id'],$actSub['id'],'the foreign attempt leaves the original link intact');

// Incomplete or invalid snapshots never activate: a tampered amount breakdown
// and a legacy order without any snapshot columns are both refused.
$actBadSnapshotOrderId=activation_paid_order($ctxOwner,$orgId,$orderInput,'activation-order-bad-snapshot','l');
q('UPDATE organization_orders SET base_amount_toman=base_amount_toman+1 WHERE organization_id=? AND id=?',[$orgId,$actBadSnapshotOrderId]);
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actBadSnapshotOrderId),409,'order_snapshot_invalid','an order snapshot whose amounts do not add up is refused');
same(b2b_order_fetch($orgId,$actBadSnapshotOrderId)['subscription_id'],null,'an invalid snapshot leaves the order unlinked');

$actLegacyOrderId=activation_paid_order($ctxOwner,$orgId,$orderInput,'activation-order-legacy','m');
q('UPDATE organization_orders SET billing_period=NULL,billing_months=NULL,base_amount_toman=NULL,extra_capacity_toman=NULL,storage_toman=NULL,discount_toman=NULL WHERE organization_id=? AND id=?',[$orgId,$actLegacyOrderId]);
expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actLegacyOrderId),409,'order_snapshot_invalid','an order created before the snapshot exists is refused');
same(b2b_order_fetch($orgId,$actLegacyOrderId)['subscription_id'],null,'a legacy order without a snapshot stays unlinked');
same(activation_subscription_count($orgId),$actSubsBefore+1,'invalid snapshots store no subscription');
same(audit_count($orgId,'subscription.activated'),$actAuditAfterFirst,'invalid snapshots write no audit event');

// Concurrent activation: when the conditional claim cannot link the order
// (another activation linked it first), the losing transaction is rolled back
// and no second subscription survives. A trigger simulates the competing link
// that appears right before the claim.
$actRaceOrderId=activation_paid_order($ctxOwner,$orgId,$orderInput,'activation-order-race','n');
$actRaceNow=b2b_now();
$actRaceExpires=b2b_order_subscription_expiry($actRaceNow,$actMonths);
q('INSERT INTO organization_subscriptions(organization_id,plan_key,status,starts_at,expires_at,auto_renew,renewed_from_id,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
    [$orgId,'pro','active',$actRaceNow,$actRaceExpires,0,null,8,2,5*B2B_PRICING_BYTES_PER_GB,(int)$actDefaults['code_execution_limit'],(int)$actDefaults['code_execution_window_minutes'],$actRaceNow,$actRaceNow]);
$actRaceWinnerId=(int)db()->lastInsertId();
$actRaceSubsBefore=activation_subscription_count($orgId);
$actRaceAuditBefore=audit_count($orgId,'subscription.activated');
$actRaceEntsBefore=activation_entitlement_snapshot($orgId);
q('CREATE TRIGGER test_activation_race BEFORE INSERT ON organization_subscriptions WHEN NEW.organization_id='.$orgId.' BEGIN UPDATE organization_orders SET subscription_id='.$actRaceWinnerId.' WHERE organization_id='.$orgId.' AND id='.$actRaceOrderId.'; END');
try {
    expect_b2b_error(fn()=>b2b_order_subscription_activate($orgId,$actRaceOrderId),409,'activation_conflict','a competing activation makes the conditional claim fail');
} finally {
    q('DROP TRIGGER IF EXISTS test_activation_race');
}
same(activation_subscription_count($orgId),$actRaceSubsBefore,'the losing activation rolls back its own subscription row');
same(b2b_order_fetch($orgId,$actRaceOrderId)['subscription_id'],null,'the losing activation leaves the order unlinked');
same(activation_entitlement_snapshot($orgId),$actRaceEntsBefore,'the losing activation changes no entitlement');
same(audit_count($orgId,'subscription.activated'),$actRaceAuditBefore,'the losing activation writes no audit event');

// Rollback: a failure inside the activation transaction (here the audit
// insert) leaves no subscription, no entitlement change and no link behind,
// and the same order can be activated once the failure is gone.
$actRollbackOrderId=activation_paid_order($ctxOwner,$orgId,$orderInput,'activation-order-rollback','o');
$actRollbackSubsBefore=activation_subscription_count($orgId);
$actRollbackAuditBefore=audit_count($orgId,'subscription.activated');
$actRollbackEntsBefore=activation_entitlement_snapshot($orgId);
q("CREATE TRIGGER test_activation_rollback BEFORE INSERT ON organization_audit_logs WHEN NEW.event_type='subscription.activated' BEGIN SELECT RAISE(ABORT,'forced activation audit failure'); END");
$actRollbackThrew=false;
try {
    b2b_order_subscription_activate($orgId,$actRollbackOrderId);
} catch (Throwable $e) {
    $actRollbackThrew=true;
} finally {
    q('DROP TRIGGER IF EXISTS test_activation_rollback');
}
truthy($actRollbackThrew,'a failing audit insert aborts the activation');
same(b2b_order_fetch($orgId,$actRollbackOrderId)['subscription_id'],null,'the failed activation leaves the order unlinked');
same(activation_subscription_count($orgId),$actRollbackSubsBefore,'the failed activation rolls back its subscription row');
same(activation_entitlement_snapshot($orgId),$actRollbackEntsBefore,'the failed activation rolls back its entitlement changes');
same(audit_count($orgId,'subscription.activated'),$actRollbackAuditBefore,'the failed activation rolls back its audit event');
$actRollbackRetry=b2b_order_subscription_activate($orgId,$actRollbackOrderId);
same($actRollbackRetry['already'],false,'the same order activates once the failure is gone');
same(b2b_order_fetch($orgId,$actRollbackOrderId)['subscription_id'],$actRollbackRetry['subscription']['id'],'the retried activation links the order');
same(activation_subscription_count($orgId),$actRollbackSubsBefore+1,'the retried activation stores exactly one subscription');

// ---------------------------------------------------------------------------
echo "payment callback activation — Task 06-B activation after confirmed payment and safe retry\n";

// Activation failure after a confirmed payment: the payment and order stay paid
// and verified, no subscription is stored, and the callback answer reports the
// paid payment with a retryable activation failure. A forced failure on the
// activation audit insert inside the activation transaction simulates the
// internal error.
$cbActFailOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-activate-fail']))['order']['id'];
$cbActFailAuthority='A'.str_repeat('p',35);
payment_gateway_stub('ok',$cbActFailAuthority);
$cbActFailPayment=b2b_order_start_payment($ctxOwner,$cbActFailOrderId)['payment'];
$cbActFailSubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
$cbActFailAuditBefore=audit_count($orgId,'subscription.activated');
$cbActFailVerifyBefore=audit_count($orgId,'payment.verified');
payment_gateway_stub('ok',$cbActFailAuthority);
q("CREATE TRIGGER test_callback_activation_fail BEFORE INSERT ON organization_audit_logs WHEN NEW.event_type='subscription.activated' BEGIN SELECT RAISE(ABORT,'forced activation audit failure'); END");
$cbActFailThrew=false;
try {
    $cbActFailResult=b2b_order_payment_callback($cbActFailAuthority,'OK');
} catch (Throwable $e) {
    $cbActFailThrew=true;
    $cbActFailResult=null;
} finally {
    q('DROP TRIGGER IF EXISTS test_callback_activation_fail');
}
same($cbActFailThrew,false,'an activation failure is reported by the callback instead of escaping');
truthy(is_array($cbActFailResult),'the callback returns an answer when activation fails');
same($cbActFailResult['ok'],true,'the callback still reports the confirmed payment as ok');
same($cbActFailResult['http_status'],200,'the callback still answers 200 for a confirmed payment');
same($cbActFailResult['status'],'paid','the callback reports paid when only activation failed');
same($cbActFailResult['paid'],true,'the callback reports the payment paid');
same($cbActFailResult['already_processed'],false,'the first confirmed callback is not a duplicate');
same($cbActFailResult['error'],null,'a failed activation is not reported as a payment error');
same($cbActFailResult['activated'],false,'a failed activation reports not activated');
same($cbActFailResult['activation_status'],'failed','a failed activation reports the failed activation status');
same($cbActFailResult['retryable'],true,'a failed activation on a paid unlinked order is retryable');
truthy(($cbActFailResult['subscription_id'] ?? null)===null,'a failed activation reports no subscription id');
$cbActFailRow=q('SELECT * FROM organization_payments WHERE id=?',[$cbActFailPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbActFailRow['status'],'paid','a failed activation keeps the payment row paid');
same((int)$cbActFailRow['verify_code'],100,'a failed activation keeps the verified payment code');
same((string)$cbActFailRow['ref_id'],(string)crc32($cbActFailAuthority),'a failed activation keeps the gateway ref_id');
truthy($cbActFailRow['paid_at']!==null,'a failed activation keeps the payment paid_at');
$cbActFailPaidAt=$cbActFailRow['paid_at'];
$cbActFailOrder=b2b_order_fetch($orgId,$cbActFailOrderId);
same($cbActFailOrder['status'],'paid','a failed activation keeps the order paid');
truthy($cbActFailOrder['paid_at']!==null,'a failed activation keeps the order paid_at');
same($cbActFailOrder['subscription_id'],null,'a failed activation leaves the order unlinked');
same(audit_count($orgId,'payment.verified'),$cbActFailVerifyBefore+1,'a failed activation keeps the payment.verified audit event');
same(audit_count($orgId,'subscription.activated'),$cbActFailAuditBefore,'a failed activation writes no subscription.activated audit event');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbActFailSubsBefore,'a failed activation stores no subscription');
same(count($GLOBALS['payment_http_calls']),1,'a failed activation is after one verify call');

// A repeated callback retries the activation for the same paid order, without
// verifying the payment again, and links exactly one subscription.
$cbActRetrySubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
$cbActRetryAuditBefore=audit_count($orgId,'subscription.activated');
payment_gateway_stub('ok',$cbActFailAuthority);
$cbActRetryResult=b2b_order_payment_callback($cbActFailAuthority,'OK');
same($cbActRetryResult['ok'],true,'the retry callback reports ok');
same($cbActRetryResult['http_status'],200,'the retry callback answers 200');
same($cbActRetryResult['status'],'paid','the retry callback reports the payment paid');
same($cbActRetryResult['paid'],true,'the retry callback keeps the payment paid');
same($cbActRetryResult['already_processed'],true,'the retry callback is flagged as already processed');
same($cbActRetryResult['activated'],true,'the retry callback activates the subscription');
same($cbActRetryResult['activation_status'],'activated','the retry callback reports a fresh activation');
same($cbActRetryResult['retryable'],false,'a completed retry is no longer retryable');
same($cbActRetryResult['activation_error'],null,'a completed retry carries no activation error');
same(count($GLOBALS['payment_http_calls']),0,'the retry callback does not verify the paid payment again');
same(audit_count($orgId,'payment.verified'),$cbActFailVerifyBefore+1,'the retry callback writes no second payment.verified audit event');
$cbActRetryOrder=b2b_order_fetch($orgId,$cbActFailOrderId);
truthy($cbActRetryOrder['subscription_id']!==null,'the retry callback links the order to its subscription');
same($cbActRetryResult['subscription_id'],(int)$cbActRetryOrder['subscription_id'],'the retry callback reports the linked subscription id');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbActRetrySubsBefore+1,'the retry callback stores exactly one subscription');
same(audit_count($orgId,'subscription.activated'),$cbActRetryAuditBefore+1,'the retry callback writes one subscription.activated audit event');
$cbActRetryRow=q('SELECT * FROM organization_payments WHERE id=?',[$cbActFailPayment['id']])->fetch(PDO::FETCH_ASSOC);
same($cbActRetryRow['paid_at'],$cbActFailPaidAt,'the retry callback keeps the original payment paid_at');
$cbActRetryAgain=b2b_order_payment_callback($cbActFailAuthority,'OK');
same($cbActRetryAgain['activation_status'],'already_activated','a further callback reports the existing activation');
same($cbActRetryAgain['subscription_id'],(int)$cbActRetryOrder['subscription_id'],'a further callback returns the same subscription');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbActRetrySubsBefore+1,'a further callback stores no second subscription');
same(audit_count($orgId,'subscription.activated'),$cbActRetryAuditBefore+1,'a further callback writes no second activation audit event');

// An order that is not payable when the callback arrives never activates the
// subscription and leaves the pending payment untouched.
$cbNotPayableOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-order-not-payable']))['order']['id'];
$cbNotPayableAuthority='A'.str_repeat('r',35);
payment_gateway_stub('ok',$cbNotPayableAuthority);
$cbNotPayablePayment=b2b_order_start_payment($ctxOwner,$cbNotPayableOrderId)['payment'];
$cbNotPayableSubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
q("UPDATE organization_orders SET status='failed',updated_at=? WHERE organization_id=? AND id=?",[b2b_now(),$orgId,$cbNotPayableOrderId]);
payment_gateway_stub('ok',$cbNotPayableAuthority);
$cbNotPayableResult=b2b_order_payment_callback($cbNotPayableAuthority,'OK');
same($cbNotPayableResult['ok'],false,'a callback for a non-payable order is refused');
same($cbNotPayableResult['http_status'],409,'a callback for a non-payable order answers 409');
same($cbNotPayableResult['error'],'order_not_payable','a callback for a non-payable order reports order_not_payable');
same($cbNotPayableResult['activated'],false,'a callback for a non-payable order activates nothing');
same(count($GLOBALS['payment_http_calls']),0,'a callback for a non-payable order never calls verify');
same(q('SELECT status FROM organization_payments WHERE id=?',[$cbNotPayablePayment['id']])->fetchColumn(),'pending','a callback for a non-payable order leaves the payment pending');
same(b2b_order_fetch($orgId,$cbNotPayableOrderId)['subscription_id'],null,'a callback for a non-payable order leaves the order unlinked');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbNotPayableSubsBefore,'a callback for a non-payable order stores no subscription');
$cbMissingAttempt=b2b_order_payment_activation_attempt($orgId,999999999);
same($cbMissingAttempt['activated'],false,'activating a missing order is refused');
same($cbMissingAttempt['activation_error'],'order_not_found','activating a missing order reports order_not_found');
same($cbMissingAttempt['retryable'],false,'a missing order activation is not retryable');

// A paid, verified order whose stored snapshot is invalid fails activation
// permanently: the payment stays paid but the failure is not retryable and no
// subscription is stored.
$cbSnapshotOrderId=(int)b2b_order_create($ctxOwner,array_merge($orderInput,['request_key'=>'callback-activate-snapshot']))['order']['id'];
$cbSnapshotAuthority='A'.str_repeat('t',35);
payment_gateway_stub('ok',$cbSnapshotAuthority);
$cbSnapshotPayment=b2b_order_start_payment($ctxOwner,$cbSnapshotOrderId)['payment'];
q('UPDATE organization_orders SET base_amount_toman=base_amount_toman+1 WHERE organization_id=? AND id=?',[$orgId,$cbSnapshotOrderId]);
$cbSnapshotSubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn();
payment_gateway_stub('ok',$cbSnapshotAuthority);
$cbSnapshotResult=b2b_order_payment_callback($cbSnapshotAuthority,'OK');
same($cbSnapshotResult['ok'],true,'a paid order with an invalid snapshot still reports the payment ok');
same($cbSnapshotResult['status'],'paid','a paid order with an invalid snapshot reports paid');
same($cbSnapshotResult['paid'],true,'a paid order with an invalid snapshot stays paid');
same($cbSnapshotResult['activated'],false,'an invalid snapshot activates nothing');
same($cbSnapshotResult['activation_status'],'failed','an invalid snapshot reports a failed activation');
same($cbSnapshotResult['activation_error'],'order_snapshot_invalid','an invalid snapshot reports order_snapshot_invalid');
same($cbSnapshotResult['retryable'],false,'an invalid snapshot activation is not retryable');
same(str_contains((string)$cbSnapshotResult['message'],'می‌توان دوباره'),false,'a non-retryable activation failure offers no retry');
same(q('SELECT status FROM organization_payments WHERE id=?',[$cbSnapshotPayment['id']])->fetchColumn(),'paid','an invalid snapshot keeps the payment paid');
same(b2b_order_fetch($orgId,$cbSnapshotOrderId)['subscription_id'],null,'an invalid snapshot leaves the order unlinked');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$orgId])->fetchColumn(),$cbSnapshotSubsBefore,'an invalid snapshot stores no subscription');

// The B2C side stays separate: a B2C Authority stored in payment_orders is not
// recognized by the B2B dispatch and a B2B callback never touches that row.
$b2cAuthority='A'.str_repeat('s',35);
q("INSERT INTO payment_orders(user_id,plan,amount_rial,currency,request_key,authority,status) VALUES (?,?,?,?,?,?,?)",[$ownerId,'pro',1000,'IRR','b2c-callback-untouched',$b2cAuthority,'pending']);
$b2cRowBefore=q('SELECT status,authority FROM payment_orders WHERE authority=?',[$b2cAuthority])->fetch(PDO::FETCH_ASSOC);
$savedB2cGet=$_GET;
$_GET=['Authority'=>$b2cAuthority];
same(b2b_order_payment_callback_request_is_b2b(),false,'a B2C Authority is not recognized by the B2B callback dispatch');
$_GET=$savedB2cGet;
payment_gateway_stub('ok');
$b2cViaB2b=b2b_order_payment_callback($b2cAuthority,'OK');
same($b2cViaB2b['error'],'payment_not_found','a B2C Authority is not handled by the B2B callback');
same(count($GLOBALS['payment_http_calls']),0,'a B2C Authority through the B2B callback never calls verify');
same(q('SELECT status,authority FROM payment_orders WHERE authority=?',[$b2cAuthority])->fetch(PDO::FETCH_ASSOC),$b2cRowBefore,'a B2B callback leaves the B2C payment row untouched');

// Restore the payment environment and transport for the rest of the suite.
if ($savedPaymentHttp===null) unset($GLOBALS['payment_http']); else $GLOBALS['payment_http']=$savedPaymentHttp;
unset($GLOBALS['payment_http_calls'],$GLOBALS['payment_http_request']);
foreach ($savedPaymentEnv as $key=>$value) {
    if ($value===false) putenv($key); else putenv($key.'='.$value);
}

// ---------------------------------------------------------------------------
echo "membership capacity — enforced from the active subscription\n";

same(b2b_membership_capacity_bucket('employee'),'employee','employee counts toward the employee bucket');
same(b2b_membership_capacity_bucket('admin'),'manager','admin counts toward the manager bucket');
same(b2b_membership_capacity_bucket('learning_manager'),'manager','learning_manager counts toward the manager bucket');
same(b2b_membership_capacity_bucket('owner'),null,'owner consumes no capacity bucket');
same(b2b_membership_capacity_bucket('auditor'),null,'a custom role consumes no capacity bucket');

$capOrgA=capacity_org_fixture('09120000050','cap-a',2,1);
$capEmp1=account('09120000051','کارمند ظرفیت یک');
$capEmp2=account('09120000052','کارمند ظرفیت دو');
$capEmp3=account('09120000053','کارمند ظرفیت سه');
$capEmp4=account('09120000054','کارمند ظرفیت چهار');
$capEmp5=account('09120000058','کارمند ظرفیت پنج');
$capAdmin1=account('09120000055','مدیر ظرفیت یک');
$capAdmin2=account('09120000056','مدیر ظرفیت دو');
$capLm1=account('09120000057','مدیر یادگیری');

$capAcc1=capacity_invitation_accept($capOrgA,'employee',$capEmp1);
same($capAcc1['membership']['status'],'active','a member within employee capacity is accepted');
capacity_invitation_accept($capOrgA,'employee',$capEmp2);
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'employee usage reaches the configured cap');
same(b2b_membership_capacity_usage($capOrgA['id'],'employee'),2,'the service usage matches the employee cap');

$capInv3=b2b_invitation_create($capOrgA['context'],['role_id'=>$capOrgA['roles']['employee'],'invited_user_id'=>$capEmp3]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capEmp3),$capInv3['token']),409,'capacity_exceeded','a new member beyond employee capacity is refused');
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'the refused member consumes no employee capacity');
falsy(b2b_membership_for_user($capOrgA['id'],$capEmp3),'the refused member gets no membership row');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$capInv3['id']])->fetchColumn(),'pending','the refused acceptance leaves the invitation pending');

$capEmp2Membership=b2b_membership_for_user($capOrgA['id'],$capEmp2);
b2b_membership_change_status($capOrgA['context'],(int)$capEmp2Membership['id'],'suspended');
same(capacity_bucket_usage($capOrgA['id'],'employee'),1,'a suspended membership frees its capacity slot');
$capAcc3=b2b_invitation_accept(user_row($capEmp3),$capInv3['token']);
same($capAcc3['membership']['status'],'active','the pending invitation can be accepted after a slot frees');
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'the accepted member refills the slot');

b2b_membership_change_status($capOrgA['context'],(int)$capAcc3['membership']['id'],'removed');
same(capacity_bucket_usage($capOrgA['id'],'employee'),1,'a removed membership frees its capacity slot');
$capAcc4=capacity_invitation_accept($capOrgA,'employee',$capEmp4);
same($capAcc4['membership']['status'],'active','a new member is accepted after a removal frees a slot');
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'employee usage stays at the cap');

$capAdmin1Acc=capacity_invitation_accept($capOrgA,'admin',$capAdmin1);
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'an admin within manager capacity is accepted');
$capInvAdmin2=b2b_invitation_create($capOrgA['context'],['role_id'=>$capOrgA['roles']['admin'],'invited_user_id'=>$capAdmin2]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capAdmin2),$capInvAdmin2['token']),409,'capacity_exceeded','a second admin beyond manager capacity is refused');
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'the refused admin consumes no manager capacity');

$capEmp1Membership=b2b_membership_for_user($capOrgA['id'],$capEmp1);
expect_b2b_error(fn()=>b2b_membership_assign_role($capOrgA['context'],(int)$capEmp1Membership['id'],$capOrgA['roles']['admin']),409,'capacity_exceeded','a role change into a full manager bucket is refused');
same((int)b2b_membership_for_user($capOrgA['id'],$capEmp1)['role_id'],$capOrgA['roles']['employee'],'a refused role change keeps the original role');
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'a refused role change consumes no manager capacity');
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'a refused role change keeps employee usage unchanged');

b2b_membership_change_status($capOrgA['context'],(int)$capAdmin1Acc['membership']['id'],'suspended');
same(capacity_bucket_usage($capOrgA['id'],'manager'),0,'a suspended manager frees the manager slot');
$capPromoted=b2b_membership_assign_role($capOrgA['context'],(int)$capEmp1Membership['id'],$capOrgA['roles']['admin']);
same($capPromoted['role_key'],'admin','a role change into a free manager slot is accepted');
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'the promoted manager fills the manager slot');
same(capacity_bucket_usage($capOrgA['id'],'employee'),1,'leaving the employee role frees an employee slot');

$capInvLm=b2b_invitation_create($capOrgA['context'],['role_id'=>$capOrgA['roles']['learning_manager'],'invited_user_id'=>$capLm1]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capLm1),$capInvLm['token']),409,'capacity_exceeded','learning_manager shares the manager capacity bucket');
b2b_membership_change_status($capOrgA['context'],(int)$capEmp1Membership['id'],'removed');
same(capacity_bucket_usage($capOrgA['id'],'manager'),0,'removing the manager frees the manager slot');
$capLmAcc=b2b_invitation_accept(user_row($capLm1),$capInvLm['token']);
same($capLmAcc['membership']['role_key'],'learning_manager','a learning_manager is accepted into the freed manager slot');
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'learning_manager fills the manager bucket');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capAdmin2),$capInvAdmin2['token']),409,'capacity_exceeded','an admin is refused while learning_manager holds the manager slot');

capacity_invitation_accept($capOrgA,'employee',$capEmp5);
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'employee usage reaches the cap again');
$capLm1Membership=b2b_membership_for_user($capOrgA['id'],$capLm1);
expect_b2b_error(fn()=>b2b_membership_assign_role($capOrgA['context'],(int)$capLm1Membership['id'],$capOrgA['roles']['employee']),409,'capacity_exceeded','a role change into a full employee bucket is refused');
same((int)b2b_membership_for_user($capOrgA['id'],$capLm1)['role_id'],$capOrgA['roles']['learning_manager'],'the refused demotion keeps the learning_manager role');
same(capacity_bucket_usage($capOrgA['id'],'employee'),2,'the refused demotion consumes no employee capacity');
same(capacity_bucket_usage($capOrgA['id'],'manager'),1,'the refused demotion keeps the manager slot');

// Two organizations keep separate capacity counters: a full organization does
// not block another organization's last slot.
$capOrgB=capacity_org_fixture('09120000060','cap-b',1,0);
$capB1=account('09120000061','کارمند سازمان ب');
$capB2=account('09120000062','کارمند دوم سازمان ب');
capacity_invitation_accept($capOrgB,'employee',$capB1);
same(capacity_bucket_usage($capOrgB['id'],'employee'),1,'the first organization reaches its employee cap');
$capInvB2=b2b_invitation_create($capOrgB['context'],['role_id'=>$capOrgB['roles']['employee'],'invited_user_id'=>$capB2]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capB2),$capInvB2['token']),409,'capacity_exceeded','the second organization cannot exceed its own capacity');
$capOrgC=capacity_org_fixture('09120000063','cap-c',1,0);
$capC1=account('09120000064','کارمند سازمان ج');
$capCAcc=capacity_invitation_accept($capOrgC,'employee',$capC1);
same($capCAcc['membership']['status'],'active','another organization accepts its own member while the first is full');
same(capacity_bucket_usage($capOrgB['id'],'employee'),1,'the first organization keeps its own usage');

// The Free plan is limited by its real included capacity (3 employees, 0 managers).
$capFreePlan=b2b_pricing_plans()['free'];
same((int)$capFreePlan['included_employees'],3,'the Free plan includes 3 employees');
same((int)$capFreePlan['included_managers'],0,'the Free plan includes 0 managers');
$capOrgFree=capacity_org_fixture('09120000065','cap-free',(int)$capFreePlan['included_employees'],(int)$capFreePlan['included_managers'],'free');
$capFreeUsers=[
    account('09120000090','کارمند پلن رایگان یک'),
    account('09120000091','کارمند پلن رایگان دو'),
    account('09120000092','کارمند پلن رایگان سه'),
    account('09120000093','کارمند پلن رایگان چهار'),
];
$capFreeAccepted=0;
foreach ([0,1,2] as $index) {
    $accepted=capacity_invitation_accept($capOrgFree,'employee',$capFreeUsers[$index]);
    same($accepted['membership']['status'],'active','the Free plan accepts an employee within its 3 included seats ('.($index+1).')');
    $capFreeAccepted++;
}
same($capFreeAccepted,3,'the Free plan accepts exactly its 3 included employees');
same(capacity_bucket_usage($capOrgFree['id'],'employee'),3,'the Free plan fills its employee capacity');
$capInvFree4=b2b_invitation_create($capOrgFree['context'],['role_id'=>$capOrgFree['roles']['employee'],'invited_user_id'=>$capFreeUsers[3]]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capFreeUsers[3]),$capInvFree4['token']),409,'capacity_exceeded','the Free plan refuses a fourth employee');
$capFreeFirst=b2b_membership_for_user($capOrgFree['id'],$capFreeUsers[0]);
expect_b2b_error(fn()=>b2b_membership_assign_role($capOrgFree['context'],(int)$capFreeFirst['id'],$capOrgFree['roles']['admin']),409,'capacity_exceeded','the Free plan refuses a manager because its manager capacity is 0');

// No active subscription: invitation acceptance, activation and role change
// are refused with an explicit error and no membership write survives.
$capNoOwnerId=account('09120000070','مالک بدون اشتراک');
$capNoOwnerUser=user_row($capNoOwnerId);
$capNoCreated=b2b_organization_create($capNoOwnerUser,['name'=>'سازمان بدون اشتراک','slug'=>'cap-none']);
$capOrgNone=(int)$capNoCreated['organization']['id'];
q('UPDATE organizations SET status=? WHERE id=?',['active',$capOrgNone]);
// Task 06-F — organization creation now seeds an active Free subscription;
// remove it to exercise the no-active-subscription guard.
q('DELETE FROM organization_entitlements WHERE organization_id=?',[$capOrgNone]);
q('DELETE FROM organization_subscriptions WHERE organization_id=?',[$capOrgNone]);
$capNoCtx=b2b_context_require($capNoOwnerUser,$capOrgNone);
$capNoEmp=account('09120000071','کارمند بدون اشتراک');
$capNoInv=b2b_invitation_create($capNoCtx,['role_id'=>role_id_for($capOrgNone,'employee'),'invited_user_id'=>$capNoEmp]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capNoEmp),$capNoInv['token']),409,'subscription_required','invitation acceptance without an active subscription is refused');
same(capacity_bucket_usage($capOrgNone,'employee'),0,'no membership is created without an active subscription');

$capOrgGone=capacity_org_fixture('09120000072','cap-gone',5,5);
$capGone1=account('09120000073','عضو بدون اشتراک یک');
$capGone2=account('09120000074','عضو بدون اشتراک دو');
$capG1=capacity_invitation_accept($capOrgGone,'employee',$capGone1);
$capG2=capacity_invitation_accept($capOrgGone,'employee',$capGone2);
$capG1MembershipId=(int)$capG1['membership']['id'];
b2b_membership_change_status($capOrgGone['context'],$capG1MembershipId,'suspended');
q('DELETE FROM organization_subscriptions WHERE organization_id=?',[$capOrgGone['id']]);
expect_b2b_error(fn()=>b2b_membership_change_status($capOrgGone['context'],$capG1MembershipId,'active'),409,'subscription_required','membership activation without an active subscription is refused');
same((string)b2b_membership_for_user($capOrgGone['id'],$capGone1)['status'],'suspended','the refused activation keeps the membership suspended');
$capG2Membership=b2b_membership_for_user($capOrgGone['id'],$capGone2);
expect_b2b_error(fn()=>b2b_membership_assign_role($capOrgGone['context'],(int)$capG2Membership['id'],$capOrgGone['roles']['admin']),409,'subscription_required','a role change without an active subscription is refused');
same((int)b2b_membership_for_user($capOrgGone['id'],$capGone2)['role_id'],$capOrgGone['roles']['employee'],'the refused role change keeps the employee role');

// An expired subscription is not active capacity even while its row says active.
$capOrgExpired=capacity_org_fixture('09120000075','cap-expired',5,5,'pro','active',b2b_now(time()-86400*10),b2b_now(time()-86400));
$capExpEmp=account('09120000076','عضو اشتراک منقضی');
$capExpInv=b2b_invitation_create($capOrgExpired['context'],['role_id'=>$capOrgExpired['roles']['employee'],'invited_user_id'=>$capExpEmp]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capExpEmp),$capExpInv['token']),409,'subscription_required','an expired subscription does not authorize membership creation');
$capOrgGrace=capacity_org_fixture('09120000077','cap-grace',5,5,'pro','grace');
$capGraceEmp=account('09120000078','عضو مهلت اشتراک');
$capGraceInv=b2b_invitation_create($capOrgGrace['context'],['role_id'=>$capOrgGrace['roles']['employee'],'invited_user_id'=>$capGraceEmp]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capGraceEmp),$capGraceInv['token']),409,'subscription_required','a grace subscription is not an active subscription');

// An invalid capacity value is refused instead of being treated as unlimited.
$capOrgInvalid=capacity_org_fixture('09120000079','cap-invalid',5,5);
db()->exec('PRAGMA ignore_check_constraints=ON');
try {
    q('UPDATE organization_subscriptions SET employee_capacity=? WHERE organization_id=?',[-1,$capOrgInvalid['id']]);
} finally {
    db()->exec('PRAGMA ignore_check_constraints=OFF');
}
same((int)q('SELECT employee_capacity FROM organization_subscriptions WHERE organization_id=? ORDER BY id DESC LIMIT 1',[$capOrgInvalid['id']])->fetchColumn(),-1,'the invalid employee capacity fixture is stored');
$capInvalidEmp=account('09120000083','عضو ظرفیت نامعتبر');
$capInvalidInv=b2b_invitation_create($capOrgInvalid['context'],['role_id'=>$capOrgInvalid['roles']['employee'],'invited_user_id'=>$capInvalidEmp]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capInvalidEmp),$capInvalidInv['token']),409,'capacity_invalid','an invalid subscription capacity is refused');

// Concurrent last-slot requests: the trigger inserts a competing active
// membership right before the invitation insert. The transaction then sees one
// member more than capacity and rolls back both writes, so the losing request
// cannot leave a second membership behind.
$capOrgRace=capacity_org_fixture('09120000084','cap-race',1,0);
$capRace1=account('09120000085','هم‌زمان یک');
$capRace2=account('09120000086','هم‌زمان دو');
$capRaceInv1=b2b_invitation_create($capOrgRace['context'],['role_id'=>$capOrgRace['roles']['employee'],'invited_user_id'=>$capRace1]);
$capRaceInv2=b2b_invitation_create($capOrgRace['context'],['role_id'=>$capOrgRace['roles']['employee'],'invited_user_id'=>$capRace2]);
$capRaceNow=b2b_now();
q("CREATE TRIGGER test_capacity_race BEFORE INSERT ON organization_memberships WHEN NEW.organization_id=".$capOrgRace['id']." AND NEW.user_id=".$capRace2." BEGIN INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at,removed_at,created_at,updated_at) VALUES (".$capOrgRace['id'].",".$capRace1.",".$capOrgRace['roles']['employee'].",'active','".$capRaceNow."',NULL,'".$capRaceNow."','".$capRaceNow."'); END");
try {
    expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capRace2),$capRaceInv2['token']),409,'capacity_exceeded','the losing concurrent request is refused');
} finally {
    q('DROP TRIGGER IF EXISTS test_capacity_race');
}
same(capacity_bucket_usage($capOrgRace['id'],'employee'),0,'the losing request rolls back its membership and the competing insert');
falsy(b2b_membership_for_user($capOrgRace['id'],$capRace2),'the losing request creates no membership row');
same((string)q('SELECT status FROM organization_invitations WHERE id=?',[$capRaceInv2['id']])->fetchColumn(),'pending','the losing request leaves its invitation pending');
$capRaceAccepted=b2b_invitation_accept(user_row($capRace1),$capRaceInv1['token']);
same($capRaceAccepted['membership']['status'],'active','the winner is accepted into the single remaining slot');
same(capacity_bucket_usage($capOrgRace['id'],'employee'),1,'the winner fills the last slot');
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($capRace2),$capRaceInv2['token']),409,'capacity_exceeded','the second request is refused once the last slot is taken');
same(capacity_bucket_usage($capOrgRace['id'],'employee'),1,'the refused second request leaves usage at the cap');

// ---------------------------------------------------------------------------
echo "Free organization creation — Task 06-F active Free subscription and capacities\n";

// A freshly created organization must be usable immediately: one active Free
// subscription with the priced Free capacities and no manager slot.
$fOrgOwnerId=account('09120000100','مالک رایگان تازه');
$fOrgOwnerUser=user_row($fOrgOwnerId);
$fOrgCreated=b2b_organization_create($fOrgOwnerUser,['name'=>'سازمان رایگان تازه','slug'=>'free-fresh']);
$fOrgId=(int)$fOrgCreated['organization']['id'];
$fOrgSubs=q('SELECT * FROM organization_subscriptions WHERE organization_id=? ORDER BY id',[$fOrgId])->fetchAll(PDO::FETCH_ASSOC);
same(count($fOrgSubs),1,'a new organization has exactly one subscription');
$fSub=$fOrgSubs[0];
same($fSub['plan_key'],'free','the new organization subscription is on the Free plan');
same($fSub['status'],'active','the Free subscription is active');
same($fSub['starts_at'],$fOrgCreated['organization']['created_at'],'the Free subscription starts with the organization');
same($fSub['expires_at'],null,'the Free subscription has no expiry');
same((int)$fSub['auto_renew'],0,'the Free subscription does not auto-renew');
same($fSub['renewed_from_id'],null,'the Free subscription has no renewal parent');
same((int)$fSub['employee_capacity'],3,'the Free subscription has 3 employee seats');
same((int)$fSub['manager_capacity'],0,'the Free subscription has 0 manager seats');
same((int)$fSub['storage_bytes'],209715200,'the Free subscription has 200 MB of storage');
same((int)$fSub['storage_bytes'],200*1024*1024,'the Free storage matches 200 MB in bytes');
same((int)$fSub['code_execution_limit'],50,'the Free subscription allows 50 code executions per window');
same((int)$fSub['code_execution_window_minutes'],180,'the Free code execution window is 3 hours');
$fPlanFeatureKeys=b2b_entitlement_feature_keys(q('SELECT feature_key FROM organization_plan_features WHERE plan_key=?',['free'])->fetchAll(PDO::FETCH_COLUMN));
same(count($fPlanFeatureKeys),0,'the Free plan catalogue defines no feature rows');
same((int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=?',[$fOrgId])->fetchColumn(),0,'no feature entitlement is written when the Free plan defines none');
same(audit_count($fOrgId,'subscription.activated'),1,'the Free subscription activation is audited once');
same((int)b2b_membership_active_subscription($fOrgId)['id'],(int)$fSub['id'],'the active subscription lookup returns the Free subscription');

// Re-running the ensure operation is idempotent.
$fEnsure=b2b_organization_free_subscription_ensure($fOrgId);
same($fEnsure['already'],true,'ensuring again reports an existing subscription');
same($fEnsure['subscription_id'],(int)$fSub['id'],'ensuring again returns the same subscription');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$fOrgId])->fetchColumn(),1,'ensuring again stores no second subscription');
same(audit_count($fOrgId,'subscription.activated'),1,'ensuring again writes no second activation audit');

// The created organization immediately enforces its Free member capacity.
q('UPDATE organizations SET status=? WHERE id=?',['active',$fOrgId]);
$fCtx=b2b_context_require($fOrgOwnerUser,$fOrgId);
$fOrgFixture=[
    'id'=>$fOrgId,
    'context'=>$fCtx,
    'roles'=>[
        'employee'=>role_id_for($fOrgId,'employee'),
        'admin'=>role_id_for($fOrgId,'admin'),
        'learning_manager'=>role_id_for($fOrgId,'learning_manager'),
    ],
];
$fEmps=[
    account('09120000101','عضو رایگان یک'),
    account('09120000102','عضو رایگان دو'),
    account('09120000103','عضو رایگان سه'),
    account('09120000104','عضو رایگان چهار'),
];
foreach ([0,1,2] as $fIndex) {
    $fAccepted=capacity_invitation_accept($fOrgFixture,'employee',$fEmps[$fIndex]);
    same($fAccepted['membership']['status'],'active','the created Free organization accepts employee '.($fIndex+1).' of 3');
}
same(capacity_bucket_usage($fOrgId,'employee'),3,'the created Free organization employee usage reaches 3');
$fInv4=b2b_invitation_create($fCtx,['role_id'=>$fOrgFixture['roles']['employee'],'invited_user_id'=>$fEmps[3]]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($fEmps[3]),$fInv4['token']),409,'capacity_exceeded','the created Free organization refuses a fourth employee');
same(capacity_bucket_usage($fOrgId,'employee'),3,'the refused fourth employee consumes no slot');
falsy(b2b_membership_for_user($fOrgId,$fEmps[3]),'the refused fourth employee gets no membership row');

$fAdminId=account('09120000105','مدیر رایگان');
$fAdminInv=b2b_invitation_create($fCtx,['role_id'=>$fOrgFixture['roles']['admin'],'invited_user_id'=>$fAdminId]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($fAdminId),$fAdminInv['token']),409,'capacity_exceeded','the created Free organization refuses an admin');
$fLmId=account('09120000106','مدیر یادگیری رایگان');
$fLmInv=b2b_invitation_create($fCtx,['role_id'=>$fOrgFixture['roles']['learning_manager'],'invited_user_id'=>$fLmId]);
expect_b2b_error(fn()=>b2b_invitation_accept(user_row($fLmId),$fLmInv['token']),409,'capacity_exceeded','the created Free organization refuses a learning manager');
same(capacity_bucket_usage($fOrgId,'manager'),0,'no manager bucket slot is consumed');

$fEmp1Membership=b2b_membership_for_user($fOrgId,$fEmps[0]);
expect_b2b_error(fn()=>b2b_membership_assign_role($fCtx,(int)$fEmp1Membership['id'],$fOrgFixture['roles']['admin']),409,'capacity_exceeded','the created Free organization refuses promoting an employee to admin');
same((int)b2b_membership_for_user($fOrgId,$fEmps[0])['role_id'],$fOrgFixture['roles']['employee'],'the refused promotion keeps the employee role');

// An organization with an active Pro subscription is left untouched: the
// ensure operation finds it and never writes a Free subscription.
$fProOwnerId=account('09120000110','مالک پرو');
$fProCreated=b2b_organization_create(user_row($fProOwnerId),['name'=>'سازمان پرو','slug'=>'pro-stays']);
$fProOrgId=(int)$fProCreated['organization']['id'];
$fProSubId=membership_subscription_seed($fProOrgId,6,1,'active','pro');
$fProSubsBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$fProOrgId])->fetchColumn();
$fProEnsure=b2b_organization_free_subscription_ensure($fProOrgId);
same($fProEnsure['already'],true,'a Pro organization with an active subscription needs no Free subscription');
same($fProEnsure['subscription_id'],$fProSubId,'the active Pro subscription is the one found');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=?',[$fProOrgId])->fetchColumn(),$fProSubsBefore,'ensuring a Free subscription for a Pro organization adds no row');
same((string)q('SELECT plan_key FROM organization_subscriptions WHERE id=?',[$fProSubId])->fetchColumn(),'pro','the Pro subscription keeps its plan');

// Rollback: if the subscription audit insert fails, the organization, its
// roles, the owner membership and the subscription all roll back together.
$fRollbackOwnerId=account('09120000120','مالک رول‌بک');
$fRollbackUser=user_row($fRollbackOwnerId);
$fRollbackSlug='free-rollback';
$fOrgCountBefore=(int)q('SELECT COUNT(*) FROM organizations')->fetchColumn();
$fSubCountBefore=(int)q('SELECT COUNT(*) FROM organization_subscriptions')->fetchColumn();
$fMemCountBefore=(int)q('SELECT COUNT(*) FROM organization_memberships')->fetchColumn();
q("CREATE TRIGGER test_free_activation_rollback BEFORE INSERT ON organization_audit_logs WHEN NEW.event_type='subscription.activated' BEGIN SELECT RAISE(ABORT,'forced free activation audit failure'); END");
$fRollbackThrew=false;
try {
    b2b_organization_create($fRollbackUser,['name'=>'سازمان رول‌بک','slug'=>$fRollbackSlug]);
} catch (Throwable $e) {
    $fRollbackThrew=true;
} finally {
    q('DROP TRIGGER IF EXISTS test_free_activation_rollback');
}
truthy($fRollbackThrew,'a failing subscription audit aborts organization creation');
falsy((bool)q('SELECT 1 FROM organizations WHERE slug=?',[$fRollbackSlug])->fetchColumn(),'the failed creation rolls back the organization row');
same((int)q('SELECT COUNT(*) FROM organizations')->fetchColumn(),$fOrgCountBefore,'the failed creation stores no organization');
same((int)q('SELECT COUNT(*) FROM organization_subscriptions')->fetchColumn(),$fSubCountBefore,'the failed creation stores no orphan subscription');
same((int)q('SELECT COUNT(*) FROM organization_memberships')->fetchColumn(),$fMemCountBefore,'the failed creation stores no orphan membership');

// ---------------------------------------------------------------------------
echo "feature access — Task 06-G centralized, RBAC-independent entitlement check\n";

// Two tenants, each with an active Pro subscription and no entitlements yet.
$entOrgA=capacity_org_fixture('09120000301','feature-a',10,2);
$entOrgB=capacity_org_fixture('09120000302','feature-b',10,2);
$entOwnerA=user_row((int)q('SELECT owner_user_id FROM organizations WHERE id=?',[$entOrgA['id']])->fetchColumn());
$entOwnerB=user_row((int)q('SELECT owner_user_id FROM organizations WHERE id=?',[$entOrgB['id']])->fetchColumn());
$entCtxA=$entOrgA['context'];
$entCtxB=$entOrgB['context'];

// Missing entitlement on an otherwise healthy organization is denied.
$entMissing=b2b_feature_access_check($entCtxA,'data_tools');
same($entMissing['allowed'],false,'an organization without the entitlement is not allowed');
same($entMissing['reason'],'entitlement_missing','the denial names the missing entitlement');
falsy(b2b_feature_access_can($entCtxA,'data_tools'),'can() agrees the missing entitlement is denied');
expect_b2b_error(fn()=>b2b_feature_access_require($entCtxA,'data_tools'),403,'feature_not_entitled','require() throws the specific feature_not_entitled error');
expect_b2b_error(fn()=>b2b_feature_access_require_user($entOwnerA,$entOrgA['id'],'data_tools'),403,'feature_not_entitled','the user entry point throws the same specific error');

// A valid entitlement for the organization's active subscription is allowed.
$entRowA=entitlement_seed($entOrgA['id'],$entOrgA['subscription_id'],'data_tools');
$entAllowed=b2b_feature_access_check($entCtxA,'data_tools');
same($entAllowed['allowed'],true,'the entitlement of the active subscription allows the feature');
same($entAllowed['reason'],'allowed','the allowed decision carries the allowed reason');
same($entAllowed['subscription_id'],$entOrgA['subscription_id'],'the decision names the active subscription');
same($entAllowed['entitlement_id'],$entRowA,'the decision names the controlling entitlement row');
same($entAllowed['feature_key'],'data_tools','the decision echoes the feature key');
truthy(b2b_feature_access_can($entCtxA,'data_tools'),'can() agrees the entitlement allows the feature');
same(b2b_feature_access_require($entCtxA,'data_tools')['allowed'],true,'require() returns the allowed decision without throwing');
same(b2b_feature_access_require_user($entOwnerA,$entOrgA['id'],'data_tools')['allowed'],true,'the user entry point allows the entitled owner');
same(b2b_feature_access_check($entCtxA,' data_tools ')['allowed'],true,'the feature key is trimmed before lookup');

// A disabled entitlement does not allow the feature.
entitlement_seed($entOrgA['id'],$entOrgA['subscription_id'],'chart_tools',0);
same(b2b_feature_access_check($entCtxA,'chart_tools')['reason'],'entitlement_missing','a disabled entitlement does not allow the feature');

// Features excluded from every organization plan stay denied even if a row
// exists for them.
entitlement_seed($entOrgA['id'],$entOrgA['subscription_id'],'ai_tutor');
$entExcluded=b2b_feature_access_check($entCtxA,'ai_tutor');
same($entExcluded['allowed'],false,'an excluded feature stays denied even with a stored row');
same($entExcluded['reason'],'feature_excluded','the denial reason marks the excluded feature');
expect_b2b_error(fn()=>b2b_feature_access_require($entCtxA,'ai_tutor'),403,'feature_not_entitled','require() refuses an excluded feature');

// Invalid input and invalid context.
expect_b2b_error(fn()=>b2b_feature_access_require($entCtxA,'   '),422,'validation_error','an empty feature key is a validation error');
same(b2b_feature_access_check($entCtxA,'')['reason'],'feature_invalid','an empty key is rejected before any database read');
same(b2b_feature_access_check(['organization_id'=>$entOrgA['id'],'user_id'=>$entOwnerA['id']],'data_tools')['reason'],'context_invalid','a context without a membership is denied');
$entGhostCtx=['organization_id'=>999999,'user_id'=>$entOwnerA['id'],'membership'=>['id'=>$entCtxA['membership']['id']]];
same(b2b_feature_access_check($entGhostCtx,'data_tools')['reason'],'organization_not_found','a context for a missing organization is denied');
expect_b2b_error(fn()=>b2b_feature_access_require($entGhostCtx,'data_tools'),404,'organization_not_found','require() returns the concealed organization_not_found');

// The check is read-only.
$entAuditBefore=(int)q('SELECT COUNT(*) FROM organization_audit_logs')->fetchColumn();
$entRowCountBefore=(int)q('SELECT COUNT(*) FROM organization_entitlements')->fetchColumn();
b2b_feature_access_check($entCtxA,'data_tools');
b2b_feature_access_check($entCtxB,'data_tools');
same((int)q('SELECT COUNT(*) FROM organization_audit_logs')->fetchColumn(),$entAuditBefore,'the feature check writes no audit event');
same((int)q('SELECT COUNT(*) FROM organization_entitlements')->fetchColumn(),$entRowCountBefore,'the feature check changes no entitlement row');

// Tenant isolation: the other organization's entitlement never leaks into a
// tenant's own decision, and the other tenant's organization id stays hidden.
$entOther=b2b_feature_access_check($entCtxB,'data_tools');
same($entOther['allowed'],false,'another organization cannot use tenant A entitlement');
same($entOther['reason'],'entitlement_missing','the other organization sees no entitlement of its own');
expect_b2b_error(fn()=>b2b_feature_access_require($entCtxB,'data_tools'),403,'feature_not_entitled','another tenant reading its own context is denied');
expect_b2b_error(fn()=>b2b_feature_access_require_user($entOwnerB,$entOrgA['id'],'data_tools'),404,'organization_not_found','a user of another tenant cannot probe tenant A feature access');
expect_pdo(fn()=>entitlement_seed($entOrgB['id'],$entOrgA['subscription_id'],'automation'),'an entitlement cannot cite another organization subscription');

// The entitlement must belong to the currently active subscription: a row
// tied to an older expired subscription, or with no subscription at all, does
// not count.
$entOldSub=membership_subscription_seed($entOrgA['id'],10,2,'expired','pro',b2b_now(time()-86400*60),b2b_now(time()-86400*30));
q('UPDATE organization_entitlements SET subscription_id=? WHERE organization_id=? AND feature_key=?',[$entOldSub,$entOrgA['id'],'automation']);
$entStale=b2b_feature_access_check($entCtxA,'automation');
same($entStale['allowed'],false,'an entitlement tied to an old expired subscription does not count for the active one');
same($entStale['reason'],'entitlement_missing','the stale-subscription entitlement reads as missing');
q('INSERT INTO organization_entitlements(organization_id,subscription_id,feature_key,enabled,created_at,updated_at) VALUES (?,?,?,?,?,?)',[$entOrgA['id'],null,'ready_made_tools',1,b2b_now(),b2b_now()]);
same(b2b_feature_access_check($entCtxA,'ready_made_tools')['allowed'],false,'an entitlement with no subscription does not grant access');

// Expired and inactive subscriptions deny even a seeded entitlement.
$entExpired=capacity_org_fixture('09120000303','feature-expired',10,2,'pro','active',b2b_now(time()-86400*10),b2b_now(time()-86400));
$entExpiredOwner=user_row((int)q('SELECT owner_user_id FROM organizations WHERE id=?',[$entExpired['id']])->fetchColumn());
entitlement_seed($entExpired['id'],$entExpired['subscription_id'],'data_tools');
$entExpiredCheck=b2b_feature_access_check($entExpired['context'],'data_tools');
same($entExpiredCheck['allowed'],false,'an expired subscription denies a seeded entitlement');
same($entExpiredCheck['reason'],'subscription_missing','the expired subscription is treated as missing');
expect_b2b_error(fn()=>b2b_feature_access_require_user($entExpiredOwner,$entExpired['id'],'data_tools'),403,'feature_not_entitled','the expired organization gets the specific feature denial');

$entCanceled=capacity_org_fixture('09120000304','feature-canceled',10,2,'pro','canceled');
entitlement_seed($entCanceled['id'],$entCanceled['subscription_id'],'data_tools');
same(b2b_feature_access_check($entCanceled['context'],'data_tools')['reason'],'subscription_missing','a canceled subscription denies a seeded entitlement');
$entGrace=capacity_org_fixture('09120000305','feature-grace',10,2,'pro','grace');
entitlement_seed($entGrace['id'],$entGrace['subscription_id'],'data_tools');
same(b2b_feature_access_check($entGrace['context'],'data_tools')['reason'],'subscription_missing','a grace-period subscription is not active and denies a seeded entitlement');

// An inactive membership denies even inside an entitled organization, and the
// decision re-reads the membership instead of trusting the context snapshot.
$entEmpId=account('09120000310','کارمند قابلیت');
$entEmpAccepted=capacity_invitation_accept($entOrgA,'employee',$entEmpId);
$entEmpMembershipId=(int)$entEmpAccepted['membership']['id'];
$entEmpCtx=b2b_context_require(user_row($entEmpId),$entOrgA['id']);
same(b2b_feature_access_check($entEmpCtx,'data_tools')['allowed'],true,'an active employee of the entitled organization is allowed');
q('UPDATE organization_memberships SET status=? WHERE organization_id=? AND id=?',['suspended',$entOrgA['id'],$entEmpMembershipId]);
$entSuspended=b2b_feature_access_check($entEmpCtx,'data_tools');
same($entSuspended['allowed'],false,'a suspended membership denies an otherwise valid entitlement');
same($entSuspended['reason'],'membership_inactive','the denial reason names the inactive membership');
expect_b2b_error(fn()=>b2b_feature_access_require($entEmpCtx,'data_tools'),403,'membership_inactive','require() reports the inactive membership');
expect_b2b_error(fn()=>b2b_feature_access_require_user(user_row($entEmpId),$entOrgA['id'],'data_tools'),403,'membership_inactive','the user entry point refuses the suspended member');
q('UPDATE organization_memberships SET status=? WHERE organization_id=? AND id=?',['active',$entOrgA['id'],$entEmpMembershipId]);

// RBAC independence: a permission never grants a feature, and a feature
// entitlement never grants a permission.
truthy(b2b_authorization_can($entCtxB,'organization.view'),'tenant B owner holds organization.view');
b2b_authorization_require($entCtxB,'organization.view');
same(b2b_feature_access_check($entCtxB,'data_tools')['allowed'],false,'holding the permission does not grant the feature');
expect_b2b_error(fn()=>b2b_feature_access_require($entCtxB,'data_tools'),403,'feature_not_entitled','permission alone never passes the feature guard');
truthy(b2b_feature_access_can($entEmpCtx,'data_tools'),'the employee has the entitled feature');
falsy(b2b_authorization_can($entEmpCtx,'billing.view'),'the feature entitlement does not grant billing.view');
expect_b2b_error(fn()=>b2b_authorization_require($entEmpCtx,'billing.view'),403,'forbidden','the RBAC guard still refuses the missing permission');

// B2C isolation: a user's Pro subscription in the B2C subscriptions table is
// never read by the organization check.
$entB2cUserId=account('09120000320','کاربر پرو بی‌تو‌سی');
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$entB2cUserId,'pro','active',b2b_now(),b2b_now(time()+86400*30)]);
same(plan_for(user_row($entB2cUserId)),'pro','the B2C plan lookup still reads the user subscription');
$entB2cCreated=b2b_organization_create(user_row($entB2cUserId),['name'=>'سازمان کاربر بی‌تو‌سی','slug'=>'b2c-user-org']);
$entB2cOrgId=(int)$entB2cCreated['organization']['id'];
$entB2cCtx=b2b_context_require(user_row($entB2cUserId),$entB2cOrgId);
same((int)q('SELECT COUNT(*) FROM organization_entitlements WHERE organization_id=?',[$entB2cOrgId])->fetchColumn(),0,'a new Free organization has no paid entitlement');
$entB2cCheck=b2b_feature_access_check($entB2cCtx,'data_tools');
same($entB2cCheck['allowed'],false,'a B2C Pro subscription does not unlock an organization feature');
same($entB2cCheck['reason'],'entitlement_missing','the organization feature is decided only by organization_entitlements');
same(plan_for(user_row($entB2cUserId)),'pro','the feature check does not alter the B2C plan state');
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$entB2cUserId])->fetchColumn(),1,'the feature check writes no B2C subscription row');
expect_b2b_error(fn()=>b2b_feature_access_require($entB2cCtx,'automation'),403,'feature_not_entitled','the Free organization of a B2C Pro user still has no Pro feature');

// ---------------------------------------------------------------------------
echo "API contract — session auth, guards and safe errors\n";

$savedSession=$_SESSION ?? null;
$_SESSION=[];
expect_b2b_error(fn()=>api_call('api/b2b/organizations'),401,'auth_required','an anonymous listing is 401');
expect_b2b_error(fn()=>api_call('api/b2b/organizations','POST',['name'=>'بی حساب']),401,'auth_required','an anonymous create is 401');
expect_b2b_error(fn()=>api_call('api/b2b/invitations/accept','POST',['token'=>'x']),401,'auth_required','an anonymous acceptance is 401');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId),401,'auth_required','an anonymous read is 401');
expect_b2b_error(fn()=>b2b_api_require_user(),401,'auth_required','the guard refuses a missing session');

$blockedId=account('09120000020','مسدود');
q('UPDATE users SET status=?,suspended_until=NULL WHERE id=?',['suspended',$blockedId]);
$_SESSION=['uid'=>$blockedId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations'),401,'auth_required','a blocked account session is treated as signed out');
q('UPDATE users SET status=? WHERE id=?',['active',$blockedId]);

$_SESSION=['uid'=>$ownerId];
[$status,$body]=api_call('api/b2b/organizations');
same($status,200,'the organization listing answers 200');
same($body['ok'],true,'the listing envelope carries ok');
truthy(in_array($orgId,array_column($body['data']['items'],'id'),true),'the listing includes the caller organization');
falsy(str_contains((string)json_encode($body),'token_hash'),'the listing carries no token hash');

[$status,$body]=api_call('api/b2b/permissions');
same($status,200,'the permission catalogue answers 200');
same(count($body['data']['items']),13,'the catalogue lists 13 permissions');

[$status,$body]=api_call('api/b2b/organizations','POST',['name'=>'سازمان API','slug'=>'api-org']);
same($status,201,'creating an organization through the API answers 201');
$apiOrgId=(int)$body['data']['organization']['id'];
truthy($apiOrgId>0,'the API create returns the new organization');
expect_b2b_error(fn()=>api_call('api/b2b/organizations','POST',['name'=>'تکراری','slug'=>'api-org']),409,'slug_taken','a duplicate slug through the API answers 409');

[$status,$body]=api_call('api/b2b/organizations/'.$orgId);
same($status,200,'the organization read answers 200');
same($body['data']['organization']['id'],$orgId,'the read returns the requested organization');
truthy($body['data']['permissions']===array_values(array_unique($body['data']['permissions'])),'the returned permission list has no duplicates');
$sortedPermissions=$body['data']['permissions']; sort($sortedPermissions);
same($body['data']['permissions'],$sortedPermissions,'the returned permission list is sorted');
falsy(array_key_exists('password_hash',$body['data']['membership']),'the membership summary carries no credential column');

expect_b2b_error(fn()=>api_call('api/b2b/organizations/abc'),404,'not_found','a non-numeric organization path id is a 404');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/0'),404,'not_found','a zero organization path id is a 404');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/999999'),404,'organization_not_found','a missing organization through the API is a 404');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/unknown'),404,'not_found','an unknown sub-path is a 404');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId,'POST'),405,'method_not_allowed','a POST without a sub-path is 405');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members','POST'),405,'method_not_allowed','a POST to a read-only path is 405');

$_SESSION=['uid'=>$otherOwnerId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId),404,'organization_not_found','another tenant cannot read the organization');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/status','POST',['status'=>'closed']),404,'organization_not_found','another tenant cannot change the organization status');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members'),404,'organization_not_found','another tenant cannot list the members');

$_SESSION=['uid'=>$emp2Id];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members'),403,'forbidden','an employee cannot list members through the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/audit'),403,'forbidden','an employee cannot read the audit log through the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/roles','POST',['role_key'=>'sneaky_role','title'=>'Sneaky']),403,'forbidden','an employee cannot create roles through the API');

$_SESSION=['uid'=>$ownerId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members','GET',[],['status'=>"active' OR '1'='1"]),422,'validation_error','an injection string in the status filter is refused');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members','GET',[],['before_id'=>'abc']),422,'validation_error','a non-numeric before_id is refused');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/members','GET',[],['limit'=>'99999']);
same($status,200,'an oversized limit is clamped, not rejected');
truthy(count($body['data']['items'])>0,'the member list returns rows');
foreach ($body['data']['items'] as $item) same($item['organization_id'],$orgId,'every returned member belongs to the organization');

expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/roles','POST',['role_key'=>"x'; DROP TABLE organization_roles;--",'title'=>'x']),422,'validation_error','a role-key injection string is refused');
truthy((int)q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$orgId])->fetchColumn()>=4,'the roles table survives the injection key');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/members/'.$emp2Membership.'/status','POST',['status'=>['array']]),422,'validation_error','a non-string status is refused by the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/audit','GET',[],['limit'=>'x']),422,'validation_error','a non-numeric limit is refused');
$rolesResponse=api_call('api/b2b/organizations/'.$orgId.'/roles');
same($rolesResponse[0],200,'the roles endpoint answers 200 for the owner');
truthy(count($rolesResponse[1]['data']['items'])>=4,'the roles endpoint returns the role list');

[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/audit','GET',[],['event_type'=>'organization.created']);
same($status,200,'the audit endpoint answers 200 for the owner');
truthy(count($body['data']['items'])>0,'the audit endpoint returns rows');
foreach ($body['data']['items'] as $row) same($row['event_type'],'organization.created','the audit endpoint honours the event_type filter');

[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams','POST',['name'=>'تیم API','manager_membership_id'=>$ownerMembershipId]);
same($status,201,'creating a team through the API answers 201');
$apiTeamId=(int)$body['data']['id'];
same($body['data']['manager_membership_id'],$ownerMembershipId,'the API team create records the manager');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams');
same($status,200,'the team list answers 200');
truthy(in_array($apiTeamId,array_column($body['data']['items'],'id'),true),'the team list includes the new team');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId);
same($status,200,'the team read answers 200');
same($body['data']['id'],$apiTeamId,'the team read returns the requested team');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/update','POST',['description'=>'از API']);
same($status,200,'the team update answers 200');
same($body['data']['description'],'از API','the team update applies the description');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/members','POST',['membership_id'=>$emp2Membership]);
same($status,201,'adding a team member through the API answers 201');
same($body['data']['membership_id'],$emp2Membership,'the API team member add returns the membership');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/members');
same($status,200,'the team member list answers 200');
truthy(count($body['data']['items'])>=1,'the team member list returns rows');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/members/'.$emp2Membership.'/remove','POST');
same($status,200,'removing a team member through the API answers 200');
same($body['data']['status'],'removed','the API team member removal marks the row removed');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/manager','POST',['membership_id'=>$empMembership]);
same($status,200,'assigning a team manager through the API answers 200');
same($body['data']['manager_membership_id'],$empMembership,'the API manager assignment is applied');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/status','POST',['status'=>'archived']);
same($status,200,'archiving a team through the API answers 200');
same($body['data']['status'],'archived','the API team archive is applied');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/members','POST',['membership_id'=>$emp2Membership]),409,'team_archived','the API refuses new members on an archived team');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/update','POST',['name'=>'تغییر']),409,'team_archived','the API refuses updates on an archived team');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams/'.$apiTeamId.'/status','POST',['status'=>'active']);
same($status,200,'reactivating a team through the API answers 200');
same($body['data']['status'],'active','the API team reactivation is applied');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/teams/abc'),404,'not_found','a non-numeric team path id is a 404');

[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/invitations','POST',['role_id'=>$employeeRoleId,'invited_phone'=>'09120000040']);
same($status,201,'creating an invitation through the API answers 201');
$apiInvId=(int)$body['data']['id'];
same($body['data']['delivery']['status'],'not_configured','the API invitation create reports the disabled delivery');
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/invitations/'.$apiInvId.'/deliver','POST');
same($status,200,'the invitation delivery endpoint answers 200');
same($body['data']['delivery']['status'],'not_configured','the API delivery reports the disabled provider');
same($body['data']['id'],$apiInvId,'the API delivery keeps the invitation id');
api_call('api/b2b/organizations/'.$orgId.'/invitations/'.$apiInvId.'/revoke','POST');

$_SESSION=['uid'=>$emp2Id];
[$status,$body]=api_call('api/b2b/organizations/'.$orgId.'/teams');
same($status,200,'an employee can list teams through the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/teams','POST',['name'=>'تیم کارمند']),403,'forbidden','an employee cannot create teams through the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/invitations/'.$apiInvId.'/deliver','POST'),403,'forbidden','an employee cannot retry invitation delivery through the API');
$_SESSION=['uid'=>$otherOwnerId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$orgId.'/teams'),404,'organization_not_found','another tenant cannot list a foreign organization teams');
$_SESSION=['uid'=>$ownerId];

expect_b2b_error(fn()=>api_call('api/b2b/invitations/accept','POST',['token'=>123]),422,'validation_error','a non-string invitation token is refused');
expect_b2b_error(fn()=>api_call('api/b2b/invitations/accept','POST',['token'=>'nope']),404,'invitation_not_found','an unknown invitation token is a concealed 404');

// The route id parser never lets anything but a positive integer through.
foreach (['12 OR 1=1','-3','0','1.5','../1','abc'] as $badId) {
    expect_b2b_error(fn()=>b2b_request_id($badId),404,'not_found','the request id parser refuses '.$badId);
}
same(b2b_request_id('42'),42,'the request id parser accepts a positive integer');

// Error messages handed to clients never carry SQL, table names or traces.
try { api_call('api/b2b/organizations/999999'); } catch (B2BError $e) {
    falsy(str_contains($e->getMessage(),'organization_'),'the 404 message names no internal table');
    falsy(str_contains(strtolower($e->getMessage()),'sql')||str_contains($e->getMessage(),'#0 '),'the 404 message carries no SQL or trace');
}

// JSON encoding is XSS-safe for any reflected value.
$encoded=b2b_api_encode(['value'=>'<script>alert(1)</script>&']);
falsy(str_contains($encoded,'<script>'),'the JSON encoder escapes angle brackets');
truthy(str_contains($encoded,'\u003Cscript'),'the JSON encoder uses unicode escapes for tags');

// An empty JSON body decodes to an empty input instead of failing.
$savedType=$_SERVER['CONTENT_TYPE'] ?? null;
$_SERVER['CONTENT_TYPE']='application/json';
same(b2b_api_input(),[],'an empty JSON body is treated as empty input');
$_SERVER['CONTENT_TYPE']='application/x-www-form-urlencoded';
$_POST=['name'=>'form-name'];
same(b2b_api_input(),['name'=>'form-name'],'a form-encoded body is read from $_POST');
$_POST=[];
if ($savedType===null) unset($_SERVER['CONTENT_TYPE']); else $_SERVER['CONTENT_TYPE']=$savedType;
if ($savedSession===null) unset($_SESSION); else $_SESSION=$savedSession;

// ---------------------------------------------------------------------------
echo "learning reporting — organization-origin activities only\n";

$lrSessionBefore=$_SESSION ?? null;
$lrOrgA=capacity_org_fixture('09129991001','learn-report-a',10,10);
$lrOrgB=capacity_org_fixture('09129991002','learn-report-b',10,10);
$lrOrgAId=$lrOrgA['id']; $lrOrgBId=$lrOrgB['id'];
$lrCtxOwnerA=$lrOrgA['context']; $lrCtxOwnerB=$lrOrgB['context'];
$lrEmployeeRoleA=$lrOrgA['roles']['employee'];
$lrOwnerAUserId=(int)$lrCtxOwnerA['user_id'];
$lrOwnerBUserId=(int)$lrCtxOwnerB['user_id'];

$lrLearnerAId=account('09129991011','یادگیرنده الف');
$lrInvLearnerA=b2b_invitation_create($lrCtxOwnerA,['role_id'=>$lrEmployeeRoleA,'invited_user_id'=>$lrLearnerAId]);
$lrLearnerAMembership=(int)b2b_invitation_accept(user_row($lrLearnerAId),$lrInvLearnerA['token'])['membership']['id'];

$lrLmUserId=account('09129991012','مدیر آموزش الف');
$lrInvLm=b2b_invitation_create($lrCtxOwnerA,['role_id'=>$lrOrgA['roles']['learning_manager'],'invited_user_id'=>$lrLmUserId]);
$lrLmMembership=(int)b2b_invitation_accept(user_row($lrLmUserId),$lrInvLm['token'])['membership']['id'];
$lrCtxLmA=b2b_context_require(user_row($lrLmUserId),$lrOrgAId);

$lrLearnerBId=account('09129991013','یادگیرنده ب');
$lrInvLearnerB=b2b_invitation_create($lrCtxOwnerB,['role_id'=>$lrOrgB['roles']['employee'],'invited_user_id'=>$lrLearnerBId]);
$lrLearnerBMembership=(int)b2b_invitation_accept(user_row($lrLearnerBId),$lrInvLearnerB['token'])['membership']['id'];

$lrSuspendedAId=account('09129991014','کارمند تعلیق‌شده');
$lrInvSuspended=b2b_invitation_create($lrCtxOwnerA,['role_id'=>$lrEmployeeRoleA,'invited_user_id'=>$lrSuspendedAId]);
$lrSuspendedAMembership=(int)b2b_invitation_accept(user_row($lrSuspendedAId),$lrInvSuspended['token'])['membership']['id'];
b2b_membership_change_status($lrCtxOwnerA,$lrSuspendedAMembership,'suspended');

q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['learn-report-course','دوره گزارش‌گیری','شرح دوره','published']);
$lrCourseId=(int)db()->lastInsertId();
$lrLessonIds=[];
foreach ([1,2,3,4,5] as $lrPos) {
    q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$lrCourseId,'درس '.$lrPos,'محتوا',$lrPos,'published']);
    $lrLessonIds[$lrPos]=(int)db()->lastInsertId();
}
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$lrCourseId,'درس پیش‌نویس','محتوا',6,'draft']);
$lrDraftLesson=(int)db()->lastInsertId();
$lrLesson1=$lrLessonIds[1]; $lrLesson2=$lrLessonIds[2]; $lrLesson4=$lrLessonIds[3]; $lrLesson5=$lrLessonIds[4]; $lrPersonalLesson=$lrLessonIds[5];

$lrEmptyA=b2b_learning_report($lrCtxOwnerA);
same($lrEmptyA['organization_id'],$lrOrgAId,'the report is scoped to the requested organization');
same($lrEmptyA['totals']['activities'],0,'an organization with no activity reports zero activities');
same($lrEmptyA['totals']['learners'],0,'an organization with no activity reports zero learners');
same($lrEmptyA['totals']['completed_activities'],0,'an organization with no activity reports zero completions');
same($lrEmptyA['totals']['completed_learners'],0,'an organization with no activity reports zero completed learners');
same($lrEmptyA['totals']['average_progress_percent'],0.0,'an empty report has zero average progress');
same($lrEmptyA['totals']['completion_rate_percent'],0.0,'an empty report has zero completion rate');
same($lrEmptyA['learners'],[],'an empty report has no learner rows');

// Personal B2C lesson progress exists in the global table but is never counted.
q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?)",[$lrLearnerAId,$lrPersonalLesson,600,600,b2b_now()]);
q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?)",[$lrLearnerBId,$lrPersonalLesson,600,600,b2b_now()]);
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],0,'personal lesson progress is not shown in the organization report');
same(b2b_learning_report($lrCtxOwnerB)['totals']['activities'],0,'personal progress of another user is not shown either');

// Permission: only a real learning.manage holder may read or write.
$lrCtxLearnerA=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
expect_b2b_error(fn()=>b2b_learning_report($lrCtxLearnerA),403,'forbidden','an employee without learning.manage cannot read the report');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/report','GET'),403,'forbidden','the report API refuses an employee');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLmMembership,'lesson_id'=>$lrLesson1,'completed'=>true]),403,'forbidden','the activity API refuses an employee recording another member');
$_SESSION=['uid'=>$lrLmUserId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/report','GET');
same($lrStatus,200,'a learning manager can read the report through the API');
same($lrBody['data']['totals']['activities'],0,'the API report starts empty');
$_SESSION=['uid'=>$lrOwnerAUserId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/report','GET');
same($lrStatus,200,'the owner with learning.manage can read the report');

// The explicit organization-origin write path also writes the real lesson_progress.
$_SESSION=['uid'=>$lrLmUserId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson1,'progress_percent'=>40,'completed'=>false]);
same($lrStatus,201,'recording an organization activity answers 201');
same($lrBody['data']['completed'],false,'the partial activity keeps completed false');
same((float)$lrBody['data']['progress_percent'],40.0,'the recorded partial progress is returned');
$lrProgressRow=q('SELECT percentage,completed,status FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$lrLearnerAId,$lrLesson1])->fetch();
same((float)$lrProgressRow['percentage'],40.0,'the real lesson_progress row stores the organization progress');
same((int)$lrProgressRow['completed'],0,'the real lesson_progress row is not completed yet');
$lrEventRow=q('SELECT * FROM organization_learning_events WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrOrgAId,$lrLearnerAMembership,$lrLesson1])->fetch();
truthy($lrEventRow,'the organization learning event row is created');
same((string)$lrEventRow['origin'],'organization_api','the event origin is the explicit organization API');
same((string)$lrEventRow['membership_status_at_event'],'active','the event freezes the active membership status');
same((int)$lrEventRow['course_id'],$lrCourseId,'the event freezes the course id');
same((int)$lrEventRow['role_id'],$lrEmployeeRoleA,'the event freezes the member role');
same((string)$lrEventRow['activity_type'],'lesson_progress','a partial activity is typed as lesson_progress');
$lrResourceRow=q('SELECT course_id FROM organization_learning_resources WHERE organization_id=? AND lesson_id=?',[$lrOrgAId,$lrLesson1])->fetch();
same((int)$lrResourceRow['course_id'],$lrCourseId,'the tenant-scoped learning resource binding is created with the activity');

$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],1,'one organization activity is reported');
same($lrReportA['totals']['learners'],1,'one learner has organization activity');
same($lrReportA['totals']['completed_activities'],0,'no completed activity yet');
same($lrReportA['totals']['average_progress_percent'],40.0,'the average progress reflects the partial activity');
same($lrReportA['totals']['completion_rate_percent'],0.0,'the completion rate reflects zero completions');

// Completing the same lesson updates the same event id and the real progress total.
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson1,'completed'=>true]);
same($lrStatus,201,'completing an organization activity answers 201');
$lrEventAfterComplete=q('SELECT id,activity_type,completed,progress_percent FROM organization_learning_events WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrOrgAId,$lrLearnerAMembership,$lrLesson1])->fetch();
same((int)$lrEventAfterComplete['id'],(int)$lrEventRow['id'],'completion updates the same event row rather than duplicating it');
same((string)$lrEventAfterComplete['activity_type'],'lesson_completed','completion changes the activity type');
same((int)$lrEventAfterComplete['completed'],1,'completion marks the event completed');
same((float)$lrEventAfterComplete['progress_percent'],100.0,'completion forces progress to 100');
$lrProgressDone=q('SELECT percentage,completed,status,completed_at FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$lrLearnerAId,$lrLesson1])->fetch();
same((int)$lrProgressDone['completed'],1,'the real lesson_progress row is completed');
same((string)$lrProgressDone['status'],'completed','the real lesson_progress status is completed');
truthy($lrProgressDone['completed_at']!==null,'the real lesson_progress row stores completed_at');
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],1,'completion does not double-count the activity');
same($lrReportA['totals']['completed_activities'],1,'the completed activity is counted');
same($lrReportA['totals']['completion_rate_percent'],100.0,'a single completed activity yields a 100% completion rate');

[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson2,'progress_percent'=>30,'completed'=>0]);
same($lrStatus,201,'a second lesson activity is recorded');
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],2,'two activities are reported');
same($lrReportA['totals']['learners'],1,'the same learner is counted once');
same($lrReportA['totals']['completed_activities'],1,'one of two activities is completed');
same($lrReportA['totals']['average_progress_percent'],65.0,'the average progress is (100+30)/2');
same($lrReportA['totals']['completion_rate_percent'],50.0,'one of two activities is a 50% completion rate');

// Invalid inputs and inactive memberships are refused without writing.
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson2,'completed'=>'maybe']),422,'validation_error','a non-boolean completed value is refused');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson2,'progress_percent'=>101]),422,'validation_error','progress above 100 is refused');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson2,'progress_percent'=>-1]),422,'validation_error','negative progress is refused');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrDraftLesson,'completed'=>true]),404,'learning_resource_not_found','a draft lesson cannot be an organization learning resource');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>999999,'completed'=>true]),404,'learning_resource_not_found','an unknown lesson cannot be an organization learning resource');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrSuspendedAMembership,'lesson_id'=>$lrLesson2,'completed'=>true]),404,'member_not_found','a suspended membership cannot receive an organization activity');
same((int)q('SELECT COUNT(*) FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$lrSuspendedAId,$lrLesson2])->fetchColumn(),0,'the refused suspended-member activity writes no lesson_progress');
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],2,'the refused writes leave the report unchanged');

// Another organization has its own origin activity and never sees org A's.
$_SESSION=['uid'=>$lrOwnerBUserId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/activities','POST',['membership_id'=>$lrLearnerBMembership,'lesson_id'=>$lrLesson1,'completed'=>true]);
same($lrStatus,201,'org B records its own organization activity');
$lrReportB=b2b_learning_report($lrCtxOwnerB);
same($lrReportB['totals']['activities'],1,'org B reports only its own activity');
same($lrReportB['totals']['completed_activities'],1,'org B reports its own completion');
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],2,'org A report is unchanged by org B activity');
same(b2b_learning_report($lrCtxOwnerA)['totals']['completed_activities'],1,'org A completions are unchanged by org B');

expect_b2b_error(fn()=>b2b_context_require(user_row($lrOwnerBUserId),$lrOrgAId),404,'organization_not_found','a non-member cannot obtain org A context');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/report','GET'),404,'organization_not_found','org B owner cannot read org A report through the API');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerBMembership,'lesson_id'=>$lrLesson1,'completed'=>true]),404,'organization_not_found','org B owner cannot write org A activities through the API');
$_SESSION=['uid'=>$lrOwnerAUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerBMembership,'lesson_id'=>$lrLesson1,'completed'=>true]),404,'member_not_found','a membership id from org B is refused on an org A path');

// One user may belong to two organizations; each organization reports only its
// own membership-scoped events and the same user is never double-counted.
$lrInvLearnerAInB=b2b_invitation_create($lrCtxOwnerB,['role_id'=>$lrOrgB['roles']['employee'],'invited_user_id'=>$lrLearnerAId]);
$lrLearnerAMembershipB=(int)b2b_invitation_accept(user_row($lrLearnerAId),$lrInvLearnerAInB['token'])['membership']['id'];
truthy($lrLearnerAMembershipB!==$lrLearnerAMembership,'the multi-org membership has its own membership id');
$_SESSION=['uid'=>$lrOwnerBUserId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembershipB,'lesson_id'=>$lrLesson2,'progress_percent'=>50,'completed'=>false]);
same($lrStatus,201,'the multi-org user records activity in org B');
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],2,'org B activity of the same user does not appear in org A');
same($lrReportA['totals']['learners'],1,'org A still counts only its own membership');
$lrReportB=b2b_learning_report($lrCtxOwnerB);
same($lrReportB['totals']['activities'],2,'org B reports both of its own activities');
same($lrReportB['totals']['learners'],2,'org B counts both distinct learner memberships');
same($lrReportB['totals']['completed_activities'],1,'org B completions stay scoped to org B');
$lrBLearnerIds=array_column($lrReportB['learners'],'membership_id');
truthy(in_array($lrLearnerAMembershipB,$lrBLearnerIds,true),'org B learner row uses the org B membership id');
truthy(!in_array($lrLearnerAMembership,$lrBLearnerIds,true),'the org A membership id does not appear in org B rows');

// Suspended organizations remain readable and refuse new activity writes.
$lrCtxOwnerBFresh=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);
b2b_organization_set_status($lrCtxOwnerBFresh,'suspended');
$lrCtxOwnerBSuspended=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);
same(b2b_learning_report($lrCtxOwnerBSuspended)['totals']['activities'],2,'a suspended organization keeps its report readable');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/activities','POST',['membership_id'=>$lrLearnerBMembership,'lesson_id'=>$lrLesson2,'completed'=>true]),409,'organization_not_writable','a suspended organization refuses new organization activity');
b2b_organization_set_status($lrCtxOwnerBSuspended,'active');
same((string)b2b_organization_row($lrOrgBId)['status'],'active','the fixture organization is restored to active');

// Invalid origin cannot even be written, and damaged rows are excluded on read.
$lrActorMembershipA=(int)$lrCtxOwnerA['membership']['id'];
$lrBadRejected=function(array $event) use ($lrActorMembershipA): bool {
    try {
        q('INSERT INTO organization_learning_events(organization_id,membership_id,member_user_id,actor_membership_id,actor_user_id,role_id,membership_joined_at,membership_status_at_event,origin,course_id,lesson_id,activity_type,progress_percent,completed,occurred_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$event);
        return false;
    } catch (Throwable $e) { return true; }
};
$lrBaseRow=[$lrOrgAId,$lrLearnerAMembership,$lrLearnerAId,$lrActorMembershipA,$lrOwnerAUserId,$lrEmployeeRoleA,b2b_now(),'active','organization_api',$lrCourseId,$lrLesson1,'lesson_progress',0,0,b2b_now(),b2b_now()];
$lrBaseRow[10]=$lrLesson2; // unique(org, membership, lesson) slot for each probe
$lrPersonalOriginRow=$lrBaseRow; $lrPersonalOriginRow[8]='personal';
truthy($lrBadRejected($lrPersonalOriginRow),'the schema refuses an event with a non-organization origin');
$lrSuspendedStatusRow=$lrBaseRow; $lrSuspendedStatusRow[7]='suspended';
truthy($lrBadRejected($lrSuspendedStatusRow),'the schema refuses an event with an inactive status at event');
$lrMismatchTypeRow=$lrBaseRow; $lrMismatchTypeRow[11]='lesson_completed'; $lrMismatchTypeRow[12]=50;
truthy($lrBadRejected($lrMismatchTypeRow),'the schema refuses a completed type without completion');

// A directly inserted event for a draft lesson and resource is not reported.
q('INSERT INTO organization_learning_resources(organization_id,course_id,lesson_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$lrCourseId,$lrDraftLesson,$lrOwnerAUserId,b2b_now()]);
$lrDraftEventSql='INSERT INTO organization_learning_events(organization_id,membership_id,member_user_id,actor_membership_id,actor_user_id,role_id,membership_joined_at,membership_status_at_event,origin,course_id,lesson_id,activity_type,progress_percent,completed,occurred_at,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
$lrDraftRow=[$lrOrgAId,$lrLearnerAMembership,$lrLearnerAId,$lrActorMembershipA,$lrOwnerAUserId,$lrEmployeeRoleA,b2b_now(),'active','organization_api',$lrCourseId,$lrDraftLesson,'lesson_completed',100,1,b2b_now(),b2b_now()];
q($lrDraftEventSql,$lrDraftRow);
$lrDraftEventId=(int)db()->lastInsertId();
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],2,'an event pointing at a draft lesson is excluded fail-closed');
q('DELETE FROM organization_learning_events WHERE organization_id=? AND id=?',[$lrOrgAId,$lrDraftEventId]);
q('DELETE FROM organization_learning_resources WHERE organization_id=? AND lesson_id=?',[$lrOrgAId,$lrDraftLesson]);

// A mismatch between the event and its membership is also excluded.
q('UPDATE organization_learning_events SET member_user_id=? WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrOwnerAUserId,$lrOrgAId,$lrLearnerAMembership,$lrLesson2]);
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],1,'an event whose member user does not match its membership is excluded');
q('UPDATE organization_learning_events SET member_user_id=? WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrLearnerAId,$lrOrgAId,$lrLearnerAMembership,$lrLesson2]);
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],2,'the report returns to its correct totals after the damaged row is restored');
same($lrReportA['totals']['completed_activities'],1,'completed totals stay correct after restoration');
same($lrReportA['totals']['average_progress_percent'],65.0,'average progress stays correct after restoration');
same($lrReportA['totals']['completion_rate_percent'],50.0,'completion rate stays correct after restoration');
same((int)q('SELECT COUNT(*) FROM organization_learning_resources WHERE organization_id=? AND lesson_id=?',[$lrOrgAId,$lrDraftLesson])->fetchColumn(),0,'the temporary draft resource row is removed');

// Employee self-recording is separate from learning management: an active
// employee may record only their own activity, while recording for another
// member still requires the explicit learning.manage permission.
$lrOtherEmployeeId=account('09129991015','کارمند دیگر الف');
$lrInvOtherEmployee=b2b_invitation_create($lrCtxOwnerA,['role_id'=>$lrEmployeeRoleA,'invited_user_id'=>$lrOtherEmployeeId]);
$lrOtherEmployeeMembership=(int)b2b_invitation_accept(user_row($lrOtherEmployeeId),$lrInvOtherEmployee['token'])['membership']['id'];
$_SESSION=['uid'=>$lrLearnerAId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson5,'progress_percent'=>75,'completed'=>false]);
same($lrStatus,201,'an active employee can record their own organization activity without learning.manage');
same((int)$lrBody['data']['membership_id'],$lrLearnerAMembership,'the employee self-activity belongs to their own membership');
$lrSelfEvent=q('SELECT member_user_id,actor_membership_id,actor_user_id,origin FROM organization_learning_events WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrOrgAId,$lrLearnerAMembership,$lrLesson5])->fetch();
truthy($lrSelfEvent,'the employee self-activity creates an organization event');
same((int)$lrSelfEvent['member_user_id'],$lrLearnerAId,'the self-activity learner is the employee themselves');
same((int)$lrSelfEvent['actor_user_id'],$lrLearnerAId,'the self-activity actor is the employee themselves');
same((int)$lrSelfEvent['actor_membership_id'],$lrLearnerAMembership,'the self-activity actor membership is their own membership');
same((string)$lrSelfEvent['origin'],'organization_api','the self-activity keeps the explicit organization origin');
$lrSelfProgress=q('SELECT percentage,completed FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$lrLearnerAId,$lrLesson5])->fetch();
same((float)$lrSelfProgress['percentage'],75.0,'the self-activity writes the real lesson_progress row');
same((int)$lrSelfProgress['completed'],0,'the self partial progress stays incomplete');
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],3,'the employee self-activity appears in the organization report');
same($lrReportA['totals']['learners'],1,'the employee self-activity keeps one learner');
same($lrReportA['totals']['average_progress_percent'],68.33,'the report average includes the self-activity');
same($lrReportA['totals']['completion_rate_percent'],33.33,'the report completion rate includes the self-activity');

$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrOtherEmployeeMembership,'lesson_id'=>$lrLesson4,'completed'=>true]),403,'forbidden','an employee cannot record activity for another employee');
same((int)q('SELECT COUNT(*) FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$lrOtherEmployeeId,$lrLesson4])->fetchColumn(),0,'the forbidden activity writes no lesson_progress for the other employee');
same((int)q('SELECT COUNT(*) FROM organization_learning_events WHERE organization_id=? AND lesson_id=?',[$lrOrgAId,$lrLesson4])->fetchColumn(),0,'the forbidden activity creates no organization event');
same((int)q('SELECT COUNT(*) FROM organization_learning_resources WHERE organization_id=? AND lesson_id=?',[$lrOrgAId,$lrLesson4])->fetchColumn(),0,'the forbidden activity binds no learning resource');
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],3,'the forbidden activity leaves the organization report unchanged');

expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerBMembership,'lesson_id'=>$lrLesson4,'completed'=>true]),404,'member_not_found','an employee cannot use another organization membership id on their own organization path');
$_SESSION=['uid'=>$lrOtherEmployeeId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/activities','POST',['membership_id'=>$lrOtherEmployeeMembership,'lesson_id'=>$lrLesson4,'completed'=>true]),404,'organization_not_found','an employee cannot write another organization through its path');

// A learning manager keeps the administrative ability to record on behalf of
// another employee in the same organization, but that permission never
// crosses the organization boundary.
$_SESSION=['uid'=>$lrLmUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/activities','POST',['membership_id'=>$lrOtherEmployeeMembership,'lesson_id'=>$lrLesson4,'completed'=>true]),404,'organization_not_found','a learning manager cannot record activity in another organization');
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrOtherEmployeeMembership,'lesson_id'=>$lrLesson4,'completed'=>true]);
same($lrStatus,201,'a learning manager can still record activity for another employee');
$lrManagedEvent=q('SELECT member_user_id,actor_user_id,origin FROM organization_learning_events WHERE organization_id=? AND membership_id=? AND lesson_id=?',[$lrOrgAId,$lrOtherEmployeeMembership,$lrLesson4])->fetch();
truthy($lrManagedEvent,'the learning manager activity creates an organization event for the other employee');
same((int)$lrManagedEvent['member_user_id'],$lrOtherEmployeeId,'the managed activity belongs to the target employee');
same((int)$lrManagedEvent['actor_user_id'],$lrLmUserId,'the managed activity records the learning manager as actor');
same((string)$lrManagedEvent['origin'],'organization_api','the managed activity keeps the explicit organization origin');
$lrReportA=b2b_learning_report($lrCtxOwnerA);
same($lrReportA['totals']['activities'],4,'the managed activity appears in the organization report');
same($lrReportA['totals']['learners'],2,'the managed activity adds the target employee as a learner');
same($lrReportA['totals']['completed_activities'],2,'the managed completion is counted');
same($lrReportA['totals']['average_progress_percent'],76.25,'the report average includes the managed completion');
same($lrReportA['totals']['completion_rate_percent'],50.0,'the report completion rate includes the managed completion');

// ---------------------------------------------------------------------------
echo "employee dashboard — self-scoped organization learning only\n";

$lrCtxLearnerAFresh=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$lrEmpA=b2b_employee_learning_dashboard($lrCtxLearnerAFresh);
same($lrEmpA['organization_id'],$lrOrgAId,'the employee dashboard is scoped to the requested organization');
same($lrEmpA['membership_id'],$lrLearnerAMembership,'the employee dashboard uses the caller own membership id');
same($lrEmpA['summary']['activities'],3,'the employee sees their three organization activities');
same($lrEmpA['summary']['completed_activities'],1,'the employee sees their own completed count');
same($lrEmpA['summary']['in_progress_activities'],2,'the employee sees their own in-progress count');
same($lrEmpA['summary']['average_progress_percent'],68.33,'the employee average progress matches their own events');
same($lrEmpA['summary']['completion_rate_percent'],33.33,'the employee completion rate matches their own events');
truthy($lrEmpA['summary']['last_activity_at']!==null,'the employee dashboard carries a real last activity time');
same(count($lrEmpA['courses']),1,'the employee course breakdown groups their own one course');
same($lrEmpA['courses'][0]['course_id'],$lrCourseId,'the employee course row references the real course');
same($lrEmpA['courses'][0]['course_title'],'دوره گزارش‌گیری','the employee course row carries the real course title');
same($lrEmpA['courses'][0]['activities'],3,'the employee course row counts only their own activities');
same($lrEmpA['courses'][0]['completed_activities'],1,'the employee course row counts only their own completions');
same($lrEmpA['courses'][0]['average_progress_percent'],68.33,'the employee course row averages their own progress');
same($lrEmpA['courses'][0]['completion_rate_percent'],33.33,'the employee course row rate matches their own events');
same(count($lrEmpA['activities']),3,'the employee timeline returns their own three events');
$lrEmpLessonIds=array_column($lrEmpA['activities'],'lesson_id');
truthy(!in_array($lrPersonalLesson,$lrEmpLessonIds,true),'personal B2C lesson progress never enters the employee organization timeline');
$lrEmpProgressById=[];
foreach ($lrEmpA['activities'] as $lrEmpActivity) {
    same(array_keys($lrEmpActivity),['id','lesson_id','lesson_title','course_id','course_title','activity_type','progress_percent','completed','occurred_at'],'each timeline row exposes only safe learning fields');
    $lrEmpProgressById[$lrEmpActivity['lesson_id']]=$lrEmpActivity;
}
same($lrEmpProgressById[$lrLesson1]['completed'],true,'the completed organization lesson is marked completed in the timeline');
same($lrEmpProgressById[$lrLesson1]['progress_percent'],100.0,'the completed lesson shows 100% progress');
same($lrEmpProgressById[$lrLesson1]['activity_type'],'lesson_completed','the completed lesson keeps its activity type');
same($lrEmpProgressById[$lrLesson2]['progress_percent'],30.0,'the partial org A lesson keeps its real 30% progress');
same($lrEmpProgressById[$lrLesson5]['progress_percent'],75.0,'the employee self-recorded lesson keeps its real 75% progress');
falsy(isset($lrEmpA['learners'])||isset($lrEmpA['totals']),'the employee dashboard exposes no organization-wide aggregate or learner rows');

// A colleague with zero organization events sees an empty dashboard, even
// with a completed personal B2C lesson, so membership alone is never origin.
$lrZeroId=account('09129991016','کارمند بدون فعالیت');
$lrInvZero=b2b_invitation_create($lrCtxOwnerA,['role_id'=>$lrEmployeeRoleA,'invited_user_id'=>$lrZeroId]);
b2b_invitation_accept(user_row($lrZeroId),$lrInvZero['token']);
q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?)",[$lrZeroId,$lrPersonalLesson,600,600,b2b_now()]);
$lrEmpOther=b2b_employee_learning_dashboard(b2b_context_require(user_row($lrZeroId),$lrOrgAId));
same($lrEmpOther['summary']['activities'],0,'an employee with no organization event gets zero activities despite personal B2C progress');
same($lrEmpOther['summary']['completed_activities'],0,'an employee with no organization event gets zero completions');
same($lrEmpOther['summary']['last_activity_at'],null,'an employee with no organization event has no last activity time');
same($lrEmpOther['courses'],[],'an employee with no organization event has no course rows');
same($lrEmpOther['activities'],[],'an employee with no organization event has no timeline rows');

// Self-scope for every role: managers and owners also only see their own
// employee activity here, while the management report stays unchanged.
$lrEmpOwner=b2b_employee_learning_dashboard($lrCtxOwnerA);
same($lrEmpOwner['summary']['activities'],0,'the owner dashboard shows only the owner own activity');
same($lrEmpOwner['activities'],[],'the owner timeline contains no other member activity');
$lrEmpManager=b2b_employee_learning_dashboard($lrCtxLmA);
same($lrEmpManager['summary']['activities'],0,'the learning manager dashboard shows only their own activity');
same($lrEmpManager['activities'],[],'activity recorded by a manager for another member is not the manager own activity');
same(b2b_learning_report($lrCtxOwnerA)['totals']['activities'],4,'the management report still counts all organization activities');

// Multi-organization membership stays tenant-scoped: the same user in org B
// sees only org B events, never org A progress for the same lesson.
$lrEmpAInB=b2b_employee_learning_dashboard(b2b_context_require(user_row($lrLearnerAId),$lrOrgBId));
same($lrEmpAInB['organization_id'],$lrOrgBId,'the org B dashboard is scoped to org B');
same($lrEmpAInB['membership_id'],$lrLearnerAMembershipB,'the org B dashboard uses the org B membership id');
same($lrEmpAInB['summary']['activities'],1,'the org B dashboard shows only the org B activity');
same($lrEmpAInB['activities'][0]['lesson_id'],$lrLesson2,'the org B activity is the org B lesson');
same($lrEmpAInB['activities'][0]['progress_percent'],50.0,'the org B activity keeps the org B progress, not org A 30%');
same($lrEmpAInB['courses'][0]['average_progress_percent'],50.0,'the org B course average uses only org B events');

// API: the employee reads only their own dashboard through the guarded route.
$_SESSION=['uid'=>$lrLearnerAId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET');
same($lrStatus,200,'an active employee reads their own dashboard through the API');
same($lrBody['ok'],true,'the employee dashboard API answers ok');
same($lrBody['data']['organization_id'],$lrOrgAId,'the API dashboard is scoped to the path organization');
same($lrBody['data']['membership_id'],$lrLearnerAMembership,'the API derives learner identity from the validated context');
same($lrBody['data']['summary']['activities'],3,'the API returns the employee own real activity count');
$_SESSION=['uid'=>$lrLearnerAId];
[$lrStatus,$lrBody]=api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/me','GET');
same($lrStatus,200,'the same user reads a separate dashboard in the second organization');
same($lrBody['data']['summary']['activities'],1,'the second organization dashboard returns only its own activity');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','POST',['membership_id'=>$lrLearnerAMembership]),405,'method_not_allowed','the employee dashboard route is read-only');
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/report','GET'),403,'forbidden','the employee still cannot read the management report');
same((int)q('SELECT COUNT(*) FROM organization_learning_events WHERE organization_id=?',[$lrOrgAId])->fetchColumn(),4,'an employee dashboard read never writes organization events');

// Fail-closed access: unknown tenant, foreign employee and inactive membership.
$_SESSION=['uid'=>$lrLearnerBId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET'),404,'organization_not_found','a non-member employee gets a concealed 404 from the dashboard API');
$_SESSION=['uid'=>$lrOtherEmployeeId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/me','GET'),404,'organization_not_found','an employee of org A cannot read org B dashboard through its path');
$_SESSION=['uid'=>$lrSuspendedAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET'),403,'membership_inactive','a suspended membership cannot read the employee dashboard');
$_SESSION=[];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET'),401,'auth_required','an unauthenticated caller is refused the employee dashboard API');
expect_b2b_error(fn()=>b2b_employee_learning_dashboard(['organization_id'=>$lrOrgAId,'user_id'=>$lrOwnerAUserId,'membership'=>['id'=>$lrLearnerAMembership],'role'=>['id'=>$lrEmployeeRoleA]]),404,'organization_not_found','a membership that does not belong to the caller fails closed');
expect_b2b_error(fn()=>b2b_employee_learning_dashboard(['organization_id'=>$lrOrgAId,'user_id'=>$lrLearnerAId]),401,'auth_required','a context without a membership fails closed');
if ($lrSessionBefore===null) unset($_SESSION); else $_SESSION=$lrSessionBefore;

// ---------------------------------------------------------------------------
echo "Task 07-G-1 — professional tracks and profiles stay separate from roles\n";

$ppCtxOwner=b2b_context_require(user_row($lrOwnerAUserId),$lrOrgAId);
$ppBeforeRole=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$ppBeforeRow=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();

$ppTrack=b2b_professional_track_create($ppCtxOwner,['name'=>'تحلیل داده','track_key'=>'data-analysis','description'=>'مسیر تحلیل داده']);
same($ppTrack['organization_id'],$lrOrgAId,'the created track belongs to the caller organization');
same($ppTrack['track_key'],'data-analysis','the track key is preserved');
same($ppTrack['status'],'active','a new track starts active');
same(count(b2b_professional_track_list($ppCtxOwner)),1,'the active track list returns the created track');
expect_b2b_error(fn()=>b2b_professional_track_create($ppCtxOwner,['name'=>'تکراری','track_key'=>'data-analysis']),409,'professional_track_key_taken','a duplicate track key in the same organization is refused');
expect_b2b_error(fn()=>b2b_professional_track_create($ppCtxOwner,['name'=>'کلید بد','track_key'=>'Bad Key!']),422,'validation_error','an invalid track key is refused');
expect_b2b_error(fn()=>b2b_authorization_require($ppBeforeRole,'members.manage'),403,'forbidden','an employee has no members.manage permission');
$ppCtxOther=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);
$ppTrackB=b2b_professional_track_create($ppCtxOther,['name'=>'تخصص ب','track_key'=>'sales-track']);
same($ppTrackB['organization_id'],$lrOrgBId,'org B track is scoped to org B');
$ppListA=b2b_professional_track_list($ppCtxOwner,true);
same(count($ppListA),1,'org A list never includes org B tracks');

$ppProfile=b2b_professional_profile_update($ppCtxOwner,$lrLearnerAMembership,['job_title'=>'کارشناس تحلیل','professional_track_id'=>$ppTrack['id']]);
same($ppProfile['job_title'],'کارشناس تحلیل','the job title is stored on the member profile');
same($ppProfile['professional_track_id'],$ppTrack['id'],'the professional track is assigned to the member');
same($ppProfile['professional_track']['name'],'تحلیل داده','the assigned track is returned with the profile');
$ppAfterRow=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$ppAfterRow['role_id'],(int)$ppBeforeRow['role_id'],'updating a professional profile never changes the membership role');
same((string)$ppAfterRow['status'],(string)$ppBeforeRow['status'],'updating a professional profile never changes the membership status');
$ppAfterRole=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
same($ppAfterRole['permissions'],$ppBeforeRole['permissions'],'updating a professional profile never changes effective permissions');
expect_b2b_error(fn()=>b2b_professional_profile_update($ppCtxOwner,$lrLearnerAMembership,['professional_track_id'=>$ppTrackB['id']]),404,'professional_track_not_found','assigning another organization track is concealed as not found');
expect_b2b_error(fn()=>b2b_professional_track_update($ppCtxOwner,$ppTrackB['id'],['name'=>'دست‌کاری']),404,'professional_track_not_found','updating another organization track is concealed as not found');
expect_b2b_error(fn()=>b2b_professional_profile_update($ppBeforeRole,$lrLearnerAMembership,['job_title'=>'خودت']),403,'forbidden','an employee cannot update member profiles even in their own organization');

$ppArchived=b2b_professional_track_update($ppCtxOwner,$ppTrack['id'],['status'=>'archived']);
same($ppArchived['status'],'archived','a track can be archived');
same(count(b2b_professional_track_list($ppCtxOwner)),0,'archived tracks leave the active list by default');
same(count(b2b_professional_track_list($ppCtxOwner,true)),1,'archived tracks remain readable with include_archived');
expect_b2b_error(fn()=>b2b_professional_profile_update($ppCtxOwner,$lrLearnerAMembership,['professional_track_id'=>$ppTrack['id']]),409,'professional_track_archived','an archived track cannot be newly assigned');
$ppStill=b2b_professional_profile_get($ppCtxOwner,$lrLearnerAMembership);
same($ppStill['professional_track']['name'],'تحلیل داده','an existing archived assignment stays readable on the profile');

$ppCtxLearner=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$ppMe=b2b_professional_profile_me($ppCtxLearner);
same($ppMe['membership_id'],$lrLearnerAMembership,'the own-profile endpoint resolves the caller membership');
same($ppMe['job_title'],'کارشناس تحلیل','the employee reads their own job title');
$_SESSION=['uid'=>$lrLearnerAId];
[$ppStatus,$ppBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/profile/me','GET');
same($ppStatus,200,'the employee reads own profile through the API');
same($ppBody['data']['membership_id'],$lrLearnerAMembership,'the API own profile is self-scoped');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/members/'.$lrLearnerAMembership.'/professional-profile','POST',['job_title'=>'تغییر']),403,'forbidden','the employee profile API write is refused for an employee');
$_SESSION=['uid'=>$lrOwnerAUserId];
[$ppStatus,$ppBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/professional-tracks','GET',[],['include_archived'=>'1']);
same($ppStatus,200,'the owner lists tracks through the API');
same(count($ppBody['data']['items']),1,'the management track list includes archived tracks on request');
$_SESSION=['uid'=>$lrOwnerAUserId];
[$ppStatus,$ppBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/members/'.$lrLearnerAMembership.'/professional-profile','GET');
same($ppStatus,200,'the owner reads a member profile through the API');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/members/'.$lrLearnerAMembership.'/professional-profile','GET'),404,'organization_not_found','another tenant owner cannot read org A member profile');
$_SESSION=['uid'=>$lrOwnerAUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/professional-tracks/'.$ppTrackB['id'],'POST',['status'=>'archived']),404,'professional_track_not_found','the API conceals cross-tenant track updates');
unset($_SESSION);

// ---------------------------------------------------------------------------
echo "Task 07-G-2 — organization professional learning catalog\n";

$catCtxLm=b2b_context_require(user_row($lrLmUserId),$lrOrgAId);
$catCtxB=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);
$catBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
$catBeforeCtx=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);

q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['catalog-draft-course','دوره پیش‌نویس','شرح','draft']);
q('INSERT INTO projects(id,user_id,catalog_index) VALUES (?,?,?)',[101,$lrLearnerAId,100]);

$catTrackTwo=b2b_professional_track_create($ppCtxOwner,['name'=>'تخصص دوم','track_key'=>'catalog-second-track']);
$catTrackOne=b2b_professional_track_create($ppCtxOwner,['name'=>'تخصص کاتالوگ','track_key'=>'catalog-track']);

$catCourse=b2b_catalog_resource_create($catCtxLm,['resource_type'=>'course','resource_ref'=>'learn-report-course','title'=>'مسیر گزارش‌گیری سازمانی','description'=>'منبع کاتالوگ سازمانی']);
same($catCourse['organization_id'],$lrOrgAId,'the catalog resource belongs to the caller organization');
same($catCourse['resource_type'],'course','the course source type is stored');
same($catCourse['resource_ref'],'learn-report-course','the public course slug is stored');
same($catCourse['publish_status'],'draft','a new catalog resource starts as draft');
same($catCourse['status'],'active','a new catalog resource starts active');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'course','resource_ref'=>'learn-report-course','title'=>'تکراری']),409,'catalog_resource_exists','a duplicate source in the same organization is refused');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'lesson','resource_ref'=>'learn-report-course','title'=>'نوع بد']),422,'validation_error','an unsupported resource type is refused');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'course','resource_ref'=>'catalog-draft-course','title'=>'پیش‌نویس']),422,'catalog_source_unpublished','an unpublished course cannot enter the catalog');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'course','resource_ref'=>'no-such-course','title'=>'ناموجود']),422,'catalog_source_not_found','an unknown course slug is refused');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'project','resource_ref'=>'101','title'=>'پروژه خصوصی']),422,'catalog_source_not_found','a private per-user B2C project id is never accepted as a catalog source');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catCtxLm,['resource_type'=>'project','resource_ref'=>'no-such-project','title'=>'ناموجود']),422,'catalog_source_not_found','an unknown project key is refused');

$catProject=b2b_catalog_resource_create($catCtxLm,['resource_type'=>'project','resource_ref'=>'calculator','title'=>'پروژه مقدماتی تحلیل داده','publish_status'=>'published']);
same($catProject['resource_type'],'project','the public project key source is stored');
same($catProject['publish_status'],'published','the catalog resource can be created published');

expect_b2b_error(fn()=>b2b_catalog_resource_list($catBeforeCtx),403,'forbidden','an employee without members.view cannot list the catalog');
expect_b2b_error(fn()=>b2b_catalog_resource_create($catBeforeCtx,['resource_type'=>'project','resource_ref'=>'grades','title'=>'کارمند']),403,'forbidden','an employee without learning.manage cannot create catalog resources');
same(count(b2b_catalog_resource_list($catCtxLm)),2,'the learning manager reads the organization catalog');

$catUpdated=b2b_catalog_resource_update($catCtxLm,$catCourse['id'],['title'=>'عنوان تازه کاتالوگ','publish_status'=>'published']);
same($catUpdated['title'],'عنوان تازه کاتالوگ','the catalog resource title is updated');
same($catUpdated['publish_status'],'published','the publish status is updated');
same($catUpdated['resource_ref'],'learn-report-course','the source reference stays immutable on update');
expect_b2b_error(fn()=>b2b_catalog_resource_update($catCtxB,$catCourse['id'],['title'=>'دست‌کاری']),404,'catalog_resource_not_found','another tenant cannot update the catalog resource');
same(count(b2b_catalog_resource_list($catCtxB,true)),0,'org B list never includes org A catalog resources');

$catLinked=b2b_catalog_resource_track_link($catCtxLm,$catProject['id'],$catTrackOne['id']);
same(count($catLinked['tracks']),1,'the resource is linked to one professional track');
same($catLinked['tracks'][0]['track_key'],'catalog-track','the linked track is returned with the resource');
$catLinkedTwo=b2b_catalog_resource_track_link($catCtxLm,$catProject['id'],$catTrackTwo['id']);
same(count($catLinkedTwo['tracks']),2,'one resource can link to multiple professional tracks');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catCtxLm,$catProject['id'],$catTrackOne['id']),409,'catalog_track_already_linked','a duplicate track link is refused');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catCtxLm,$catProject['id'],$ppTrack['id']),409,'professional_track_archived','an archived track cannot be linked');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catCtxLm,$catProject['id'],$ppTrackB['id']),404,'professional_track_not_found','another organization track is concealed as not found');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catCtxB,$catProject['id'],$ppTrackB['id']),404,'catalog_resource_not_found','another tenant resource cannot be linked');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catBeforeCtx,$catProject['id'],$catTrackOne['id']),403,'forbidden','an employee cannot link catalog resources');
$catUnlinked=b2b_catalog_resource_track_unlink($catCtxLm,$catProject['id'],$catTrackOne['id']);
same(count($catUnlinked['tracks']),1,'unlinking removes only the selected track link');
expect_b2b_error(fn()=>b2b_catalog_resource_track_unlink($catCtxLm,$catProject['id'],$catTrackOne['id']),404,'catalog_track_link_not_found','unlinking a missing link is concealed as not found');

$catAfterCtx=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$catAfterRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$catAfterRole['role_id'],(int)$catBeforeRole['role_id'],'linking catalog resources to tracks never changes the membership role');
same((string)$catAfterRole['status'],(string)$catBeforeRole['status'],'linking catalog resources to tracks never changes the membership status');
same($catAfterCtx['permissions'],$catBeforeCtx['permissions'],'linking catalog resources to tracks never changes effective permissions');

$catArchived=b2b_catalog_resource_update($catCtxLm,$catCourse['id'],['status'=>'archived']);
same($catArchived['status'],'archived','a catalog resource can be archived');
same(count(b2b_catalog_resource_list($catCtxLm)),1,'archived catalog resources leave the default list');
same(count(b2b_catalog_resource_list($catCtxLm,true)),2,'archived catalog resources stay readable with include_archived');
expect_b2b_error(fn()=>b2b_catalog_resource_track_link($catCtxLm,$catCourse['id'],$catTrackOne['id']),409,'catalog_resource_archived','an archived catalog resource cannot be linked');
$catRestored=b2b_catalog_resource_update($catCtxLm,$catCourse['id'],['status'=>'active']);
same($catRestored['status'],'active','an archived catalog resource can be restored');

expect_pdo(fn()=>q('INSERT INTO organization_catalog_resource_tracks(organization_id,resource_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$catProject['id'],$ppTrackB['id'],$lrOwnerAUserId,b2b_now()]),'a catalog link cannot cross organizations');
expect_pdo(fn()=>q('INSERT INTO organization_catalog_resources(organization_id,resource_type,resource_ref,title,description,publish_status,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',[$lrOrgAId,'project','calculator','تکراری در سطح سازمان','', 'draft','active',$lrOwnerAUserId,b2b_now(),b2b_now()]),'a duplicate source for the same organization is refused by the database');

$catTables=q("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
truthy(in_array('organization_catalog_resources',$catTables,true),'the catalog resource table exists');
truthy(in_array('organization_catalog_resource_tracks',$catTables,true),'the catalog track link table exists');
$catSqlite=(string)file_get_contents(ROOT.'/database/migrations/053_organization_professional_catalog.sqlite.sql');
$catMysql=(string)file_get_contents(ROOT.'/database/migrations/053_organization_professional_catalog.mysql.sql');
foreach (['organization_catalog_resources','organization_catalog_resource_tracks'] as $catTable) {
    truthy(str_contains($catSqlite,'CREATE TABLE IF NOT EXISTS '.$catTable.' ('),'SQLite migration 053 declares '.$catTable);
    truthy(str_contains($catMysql,'CREATE TABLE IF NOT EXISTS '.$catTable.' ('),'MySQL migration 053 declares '.$catTable);
}
truthy(str_contains($catSqlite,'FOREIGN KEY(organization_id, resource_id)'),'SQLite migration 053 declares the tenant-composite resource key');
truthy(str_contains($catSqlite,'FOREIGN KEY(organization_id, track_id)'),'SQLite migration 053 declares the tenant-composite track key');
truthy(str_contains($catMysql,'UNIQUE KEY uq_org_catalog_resource_tracks_res_track (organization_id, resource_id, track_id)'),'MySQL migration 053 declares the tenant-composite link uniqueness');
truthy(str_contains($catMysql,'REFERENCES organization_professional_tracks(organization_id, id)'),'MySQL migration 053 keeps the track foreign key tenant-scoped');

$_SESSION=['uid'=>$lrLmUserId];
[$catStatus,$catBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources','GET');
same($catStatus,200,'the learning manager lists catalog resources through the API');
same(count($catBody['data']['items']),2,'the API list returns only active catalog resources');
$_SESSION=['uid'=>$lrLmUserId];
[$catStatus,$catBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources','POST',['resource_type'=>'project','resource_ref'=>'grades','title'=>'پروژه نمرات']);
same($catStatus,201,'the catalog create API answers 201');
same($catBody['data']['resource_ref'],'grades','the API create keeps the public source');
$catApiId=(int)$catBody['data']['id'];
$_SESSION=['uid'=>$lrLmUserId];
[$catStatus,$catBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources/'.$catApiId,'POST',['publish_status'=>'published']);
same($catStatus,200,'the catalog update API answers 200');
$_SESSION=['uid'=>$lrLmUserId];
[$catStatus,$catBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources/'.$catApiId.'/tracks/'.$catTrackOne['id'],'POST');
same($catStatus,201,'the catalog track link API answers 201');
same(count($catBody['data']['tracks']),1,'the API link returns the linked track');
$_SESSION=['uid'=>$lrLmUserId];
[$catStatus,$catBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources/'.$catApiId.'/tracks/'.$catTrackOne['id'].'/remove','POST');
same($catStatus,200,'the catalog track unlink API answers 200');
same(count($catBody['data']['tracks']),0,'the API unlink removes the link');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources','GET'),403,'forbidden','the catalog list API refuses an employee without members.view');
$_SESSION=['uid'=>$lrLmUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources/999999','GET'),404,'catalog_resource_not_found','the catalog read API conceals an unknown or foreign resource');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/catalog-resources/'.$catApiId,'POST',['title'=>'نفوذ']),404,'organization_not_found','another tenant cannot reach the org A catalog API');
unset($_SESSION);

// ---------------------------------------------------------------------------
echo "Task 07-G-3 — personalized professional learning content\n";

// Reuses the G-1 profile/track and G-2 catalog fixtures. At this point learner A
// (org A) still has the archived G-1 track, learner B (org B) and the other
// org A employee have no professional profile.
$lcCtxLm=b2b_context_require(user_row($lrLmUserId),$lrOrgAId);
$lcCtxOwner=$ppCtxOwner;
$lcCtxB=$catCtxB;
$lcBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
$lcBeforePerms=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId)['permissions'];

// Fail-closed helpers: invalid input and unknown keys never invent a URL.
same(b2b_learning_content_url('course','Bad Slug'),null,'a course slug with invalid characters never becomes a link');
same(b2b_learning_content_url('project','no-such-project-key'),null,'an unknown project key never becomes a link');
same(b2b_learning_content_url('lesson','anything'),null,'an unsupported resource type never becomes a link');
$lcInvalid=b2b_learning_content_resolve(0,0);
same($lcInvalid['state'],'no_track','invalid scope resolves fail-closed to no_track');
same($lcInvalid['items'],[],'invalid scope resolves to no content items');

// 1. No track: honest no_track state and no content.
$lcNoTrack=b2b_learning_content_resolve($lrOrgAId,$lrOtherEmployeeMembership);
same($lcNoTrack['state'],'no_track','a member without a professional track resolves to no_track');
same($lcNoTrack['track'],null,'a member without a professional track has no track summary');
same($lcNoTrack['items'],[],'a member without a professional track receives no content items');

// 2. Archived track: readable summary, never resolves content.
$lcArchived=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same($lcArchived['state'],'track_archived','an assigned archived track resolves to track_archived');
same($lcArchived['track']['id'],$ppTrack['id'],'the archived assignment stays readable on the content payload');
same($lcArchived['track']['status'],'archived','the archived track status is surfaced honestly');
same($lcArchived['items'],[],'an archived track never resolves catalog content');

// 3. Active assignment resolves only active, published, linked resources.
$lcTrack=b2b_professional_track_create($lcCtxOwner,['name'=>'مسیر مالی','track_key'=>'g3-finance-track']);
$lcAssigned=b2b_professional_profile_update($lcCtxOwner,$lrLearnerAMembership,['job_title'=>'کارشناس مالی','professional_track_id'=>$lcTrack['id']]);
same($lcAssigned['professional_track_id'],$lcTrack['id'],'an active track is assigned to the employee profile');
b2b_catalog_resource_track_link($lcCtxLm,$catProject['id'],$lcTrack['id']);
b2b_catalog_resource_track_link($lcCtxLm,$catCourse['id'],$lcTrack['id']);

$lcReady=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same($lcReady['state'],'ready','an active assigned track with linked published content is ready');
same($lcReady['track']['id'],$lcTrack['id'],'the ready payload carries the active assigned track');
same(count($lcReady['items']),2,'only resources linked to the assigned active track are returned');
$lcIds=array_column($lcReady['items'],'id');
$lcSorted=$lcIds; sort($lcSorted);
same($lcIds,$lcSorted,'content items keep a deterministic catalog order');
$lcByType=[];
foreach ($lcReady['items'] as $lcItem) { $lcByType[$lcItem['resource_type']]=$lcItem; }
same($lcByType['course']['url'],'/course/learn-report-course','a course item points at the shipped public course route');
same($lcByType['project']['url'],'/project/0','a project key maps to the 0-based public project route');
same(array_keys($lcByType['course']),['id','resource_type','resource_ref','title','description','url'],'each content item exposes catalog fields only and no personal progress');
same($lcByType['course']['title'],'عنوان تازه کاتالوگ','the catalog title is returned as the real title');
same($lcByType['course']['description'],'منبع کاتالوگ سازمانی','the catalog description is returned as the real description');

// Multiple active tracks exist, but only the one assigned to the membership
// contributes content.
b2b_catalog_resource_track_link($lcCtxLm,$catApiId,$catTrackTwo['id']);
$lcOtherTrack=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same(count($lcOtherTrack['items']),2,'resources linked to a different active track are not returned for this assignment');

// Draft publication, archived resource and dead public source are all excluded.
$lcSales=b2b_catalog_resource_create($lcCtxLm,['resource_type'=>'project','resource_ref'=>'sales','title'=>'پروژه فروش','publish_status'=>'published']);
b2b_catalog_resource_track_link($lcCtxLm,$lcSales['id'],$lcTrack['id']);
$lcWithSales=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same(count($lcWithSales['items']),3,'a published active linked resource is included');
same(end($lcWithSales['items'])['url'],'/project/2','the next project key maps to its own public index');
b2b_catalog_resource_update($lcCtxLm,$lcSales['id'],['status'=>'archived']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),2,'an archived catalog resource is excluded');
b2b_catalog_resource_update($lcCtxLm,$lcSales['id'],['status'=>'active']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),3,'a restored catalog resource returns to the content');
b2b_catalog_resource_update($lcCtxLm,$lcSales['id'],['publish_status'=>'draft']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),2,'a draft catalog resource is excluded');

q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['lc-g3-course','دوره شخصی‌سازی','شرح','published']);
$lcCourseRes=b2b_catalog_resource_create($lcCtxLm,['resource_type'=>'course','resource_ref'=>'lc-g3-course','title'=>'دوره تخصصی','publish_status'=>'published']);
b2b_catalog_resource_track_link($lcCtxLm,$lcCourseRes['id'],$lcTrack['id']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),3,'a linked published course resource is included');
q('UPDATE courses SET status=? WHERE slug=?',['draft','lc-g3-course']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),2,'a resource whose public course was unpublished is excluded');
q('UPDATE courses SET status=? WHERE slug=?',['published','lc-g3-course']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),3,'the resource returns when the public course is published again');
q('UPDATE courses SET slug=? WHERE slug=?',['lc-g3-course-moved','lc-g3-course']);
same(count(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['items']),2,'a resource whose public source disappeared is excluded');

// Tenant isolation: org B gets its own track and catalog resource, never org A.
$lcTrackB=b2b_professional_track_create($lcCtxB,['name'=>'مسیر فروش','track_key'=>'g3-sales-track']);
b2b_professional_profile_update($lcCtxB,$lrLearnerBMembership,['professional_track_id'=>$lcTrackB['id']]);
$lcBEmpty=b2b_learning_content_resolve($lrOrgBId,$lrLearnerBMembership);
same($lcBEmpty['state'],'ready','org B employee with an active track is ready');
same($lcBEmpty['items'],[],'org B has no catalog links yet and receives an honest empty list');
$lcSaleB=b2b_catalog_resource_create($lcCtxB,['resource_type'=>'project','resource_ref'=>'sales','title'=>'پروژه فروش ب','publish_status'=>'published']);
b2b_catalog_resource_track_link($lcCtxB,$lcSaleB['id'],$lcTrackB['id']);
$lcReadyB=b2b_learning_content_resolve($lrOrgBId,$lrLearnerBMembership);
same(array_column($lcReadyB['items'],'id'),[$lcSaleB['id']],'org B employee sees only the org B catalog link');
same(b2b_learning_content_resolve($lrOrgBId,$lrLearnerAMembership)['state'],'no_track','an org A membership id resolves to no_track under org B scope');
$lcLearnerAInB=b2b_learning_content_resolve($lrOrgBId,$lrLearnerAMembershipB);
same($lcLearnerAInB['state'],'no_track','the same user in org B has no org A track assignment');
$lcReadyA=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
truthy(!in_array($lcSaleB['id'],array_column($lcReadyA['items'],'id'),true),'org A content never includes an org B catalog resource');

// B2C privacy: personal lesson progress and personal projects are never read
// into the payload, and the resolver writes nothing.
$lcProgressBefore=(int)q('SELECT COUNT(*) FROM lesson_progress')->fetchColumn();
$lcProjectsBefore=(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$lrLearnerAId])->fetchColumn();
$lcAgain=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same((int)q('SELECT COUNT(*) FROM lesson_progress')->fetchColumn(),$lcProgressBefore,'resolving content never writes personal lesson progress');
same((int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$lrLearnerAId])->fetchColumn(),$lcProjectsBefore,'resolving content never writes personal B2C projects');
foreach ($lcAgain['items'] as $lcItem) {
    truthy(str_starts_with($lcItem['url'],'/course/')||str_starts_with($lcItem['url'],'/project/'),'every content link stays on an existing public route');
    truthy(!array_key_exists('progress',$lcItem)&&!array_key_exists('completed',$lcItem)&&!array_key_exists('user_id',$lcItem),'content items carry no personal progress or owner data');
}
truthy(!in_array('101',array_column($lcAgain['items'],'resource_ref'),true),'a private per-user B2C project is never a content item');

// Role and permission separation holds before, during and after resolution.
$lcAfterRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$lcAfterRole['role_id'],(int)$lcBeforeRole['role_id'],'learning content resolution never changes the membership role');
same((string)$lcAfterRole['status'],(string)$lcBeforeRole['status'],'learning content resolution never changes the membership status');
same(b2b_context_require(user_row($lrLearnerAId),$lrOrgAId)['permissions'],$lcBeforePerms,'learning content resolution never changes effective permissions');

// API: the existing learning/me route carries the resolved content.
$_SESSION=['uid'=>$lrLearnerAId];
[$lcStatus,$lcBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET');
same($lcStatus,200,'the employee reads personalized content through the existing dashboard API');
same($lcBody['data']['content']['state'],'ready','the API content state is ready for the active assignment');
same(count($lcBody['data']['content']['items']),2,'the API returns the real active linked resources');
same($lcBody['data']['professional_track']['id'],$lcTrack['id'],'the API carries the assigned professional track');
same($lcBody['data']['professional_track']['name'],'مسیر مالی','the API carries the real track name');
$_SESSION=['uid'=>$lrLearnerBId];
[$lcStatus,$lcBody]=api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/me','GET');
same($lcStatus,200,'an employee with no track reads the dashboard API');
same($lcBody['data']['content']['state'],'ready','org B employee with an active track is ready through the API');
same(count($lcBody['data']['content']['items']),1,'org B dashboard returns only its own catalog content');
$_SESSION=['uid'=>$lrOtherEmployeeId];
[$lcStatus,$lcBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET');
same($lcStatus,200,'an employee without any track reads the dashboard API');
same($lcBody['data']['content']['state'],'no_track','the API reports the honest no_track state');
same($lcBody['data']['content']['items'],[],'the no_track API state returns no content items');
unset($_SESSION);

// Archiving the assigned track again stops content, restoring brings it back.
b2b_professional_track_update($lcCtxOwner,$lcTrack['id'],['status'=>'archived']);
$lcAfterArchive=b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership);
same($lcAfterArchive['state'],'track_archived','archiving the assigned track stops content resolution');
same($lcAfterArchive['items'],[],'the archived assigned track returns no items');
b2b_professional_track_update($lcCtxOwner,$lcTrack['id'],['status'=>'active']);
same(b2b_learning_content_resolve($lrOrgAId,$lrLearnerAMembership)['state'],'ready','reactivating the assigned track restores content resolution');

// ---------------------------------------------------------------------------
echo "Task 07-G-4-A — organization professional tools catalog\n";

$tlCtxLm=b2b_context_require(user_row($lrLmUserId),$lrOrgAId);
$tlCtxOwner=b2b_context_require(user_row($lrOwnerAUserId),$lrOrgAId);
$tlCtxEmp=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$tlCtxB=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);

$tlBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
$tlBeforePerms=$tlCtxEmp['permissions'];

$tlTrackOne=b2b_professional_track_create($tlCtxOwner,['name'=>'تخصص مالی','track_key'=>'tools-track-finance']);
$tlTrackTwo=b2b_professional_track_create($tlCtxOwner,['name'=>'تخصص مهندسی','track_key'=>'tools-track-engineering']);
$tlTrackB=b2b_professional_track_create($tlCtxB,['name'=>'تخصص فروش ب','track_key'=>'tools-track-b']);

// 1. Create, defaults, validation and duplicate-name refusal.
$tlTool=b2b_tool_create($tlCtxLm,['name'=>'ابزار گزارش مالی','description'=>'تولید گزارش‌های مالی سازمانی','category'=>'finance','tool_type'=>'software']);
same($tlTool['organization_id'],$lrOrgAId,'the created tool belongs to the caller organization');
same($tlTool['name'],'ابزار گزارش مالی','the tool name is preserved');
same($tlTool['description'],'تولید گزارش‌های مالی سازمانی','the tool description is preserved');
same($tlTool['category'],'finance','the finance category is stored');
same($tlTool['tool_type'],'software','the tool type is stored');
same($tlTool['status'],'active','a new tool starts active');
same($tlTool['tracks'],[],'a new tool has no track links');
same($tlTool['created_by_user_id'],$lrLmUserId,'the creator is recorded');
truthy(audit_has($lrOrgAId,'professional_tool.created'),'creating a tool is audited');

$tlToolTwo=b2b_tool_create($tlCtxLm,['name'=>'ابزار پشتیبانی برنامه‌نویسی','category'=>'programming']);
same($tlToolTwo['tool_type'],'software','an omitted tool type defaults to software');
same($tlToolTwo['description'],null,'an omitted description stays null');
same($tlToolTwo['category'],'programming','an engineering/programming category is accepted');
same(count(b2b_tool_list($tlCtxLm)),2,'the active tool list returns both created tools');

expect_b2b_error(fn()=>b2b_tool_create($tlCtxLm,['name'=>'ابزار دسته بد','category'=>'unknown_category']),422,'validation_error','an unknown category is refused');
expect_b2b_error(fn()=>b2b_tool_create($tlCtxLm,['name'=>'ابزار نوع بد','category'=>'finance','tool_type'=>'robot']),422,'validation_error','an unknown tool type is refused');
expect_b2b_error(fn()=>b2b_tool_create($tlCtxLm,['name'=>'x','category'=>'finance']),422,'validation_error','a one-character tool name is refused');
expect_b2b_error(fn()=>b2b_tool_create($tlCtxLm,['category'=>'finance']),422,'validation_error','a tool without a name is refused');
expect_b2b_error(fn()=>b2b_tool_create($tlCtxLm,['name'=>'ابزار گزارش مالی','category'=>'finance']),409,'professional_tool_exists','a duplicate tool name in the same organization is refused');

// 2. Read single tool; edit fields; refusal of unknown ids.
$tlRead=b2b_tool_get($tlCtxLm,$tlTool['id']);
same($tlRead['id'],$tlTool['id'],'the learning manager reads the created tool');
same($tlRead['name'],'ابزار گزارش مالی','the read payload carries the real name');
expect_b2b_error(fn()=>b2b_tool_get($tlCtxLm,999999),404,'professional_tool_not_found','an unknown tool id is concealed as not found');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxLm,999999,['name'=>'ناموجود']),404,'professional_tool_not_found','updating an unknown tool is concealed as not found');

$tlUpdated=b2b_tool_update($tlCtxLm,$tlTool['id'],['name'=>'ابزار گزارش مالی پیشرفته','description'=>'شرح تازه','category'=>'project_management','tool_type'=>'integration']);
same($tlUpdated['name'],'ابزار گزارش مالی پیشرفته','the tool name is updated');
same($tlUpdated['description'],'شرح تازه','the tool description is updated');
same($tlUpdated['category'],'project_management','the tool category is updated');
same($tlUpdated['tool_type'],'integration','the tool type is updated');
same($tlUpdated['status'],'active','an edit leaves the status untouched');
truthy(audit_has($lrOrgAId,'professional_tool.updated'),'updating a tool is audited');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxLm,$tlTool['id'],['category'=>'bad']),422,'validation_error','an invalid category on update is refused');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxLm,$tlToolTwo['id'],['name'=>'ابزار گزارش مالی پیشرفته']),409,'professional_tool_exists','renaming a tool to an existing name is refused');

// 3. Archive and reactivate; archived tools stay readable but hidden by default.
$tlArchived=b2b_tool_update($tlCtxLm,$tlTool['id'],['status'=>'archived']);
same($tlArchived['status'],'archived','the tool can be archived');
same(array_column(b2b_tool_list($tlCtxLm),'id'),[$tlToolTwo['id']],'the default list hides an archived tool');
same(count(b2b_tool_list($tlCtxLm,true)),2,'the include-archived list still returns the archived tool');
same(b2b_tool_get($tlCtxLm,$tlTool['id'])['status'],'archived','an archived tool stays readable with its status');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackOne['id']),409,'professional_tool_archived','an archived tool cannot be linked to a track');
$tlRestored=b2b_tool_update($tlCtxLm,$tlTool['id'],['status'=>'active']);
same($tlRestored['status'],'active','an archived tool can be reactivated');
same(count(b2b_tool_list($tlCtxLm)),2,'a reactivated tool returns to the default list');

// 4. Many-to-many links between tools and tracks.
$tlLinked=b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackOne['id']);
same(array_column($tlLinked['tracks'],'id'),[$tlTrackOne['id']],'the tool is linked to one professional track');
same($tlLinked['tracks'][0]['track_key'],'tools-track-finance','the linked track is returned with the tool');
$tlLinkedTwo=b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackTwo['id']);
same(count($tlLinkedTwo['tracks']),2,'one tool can link to multiple tracks');
$tlToolTwoLinked=b2b_tool_track_link($tlCtxLm,$tlToolTwo['id'],$tlTrackOne['id']);
same(array_column($tlToolTwoLinked['tracks'],'id'),[$tlTrackOne['id']],'a second tool links to the same track');
same((int)q('SELECT COUNT(*) FROM organization_professional_tool_tracks WHERE organization_id=? AND track_id=?',[$lrOrgAId,$tlTrackOne['id']])->fetchColumn(),2,'one track can link to multiple tools');
truthy(audit_has($lrOrgAId,'professional_tool_track.linked'),'linking a tool to a track is audited');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackOne['id']),409,'tool_track_already_linked','a duplicate tool-track link is refused');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxLm,$tlTool['id'],$ppTrack['id']),409,'professional_track_archived','an archived track cannot be linked');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackB['id']),404,'professional_track_not_found','another organization track is concealed as not found');
$tlUnlinked=b2b_tool_track_unlink($tlCtxLm,$tlTool['id'],$tlTrackOne['id']);
same(array_column($tlUnlinked['tracks'],'id'),[$tlTrackTwo['id']],'unlinking removes only the selected track link');
same((int)q('SELECT COUNT(*) FROM organization_professional_tool_tracks WHERE organization_id=? AND track_id=?',[$lrOrgAId,$tlTrackOne['id']])->fetchColumn(),1,'the track keeps its other tool link');
truthy(audit_has($lrOrgAId,'professional_tool_track.unlinked'),'unlinking a tool from a track is audited');
expect_b2b_error(fn()=>b2b_tool_track_unlink($tlCtxLm,$tlTool['id'],$tlTrackOne['id']),404,'tool_track_link_not_found','unlinking a missing link is concealed as not found');

// 5. Permissions: reads need members.view, writes need learning.manage.
expect_b2b_error(fn()=>b2b_tool_list($tlCtxEmp),403,'forbidden','an employee without members.view cannot list tools');
expect_b2b_error(fn()=>b2b_tool_get($tlCtxEmp,$tlTool['id']),403,'forbidden','an employee without members.view cannot read a tool');
expect_b2b_error(fn()=>b2b_tool_create($tlCtxEmp,['name'=>'ابزار کارمند','category'=>'finance']),403,'forbidden','an employee cannot create tools');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxEmp,$tlTool['id'],['name'=>'دست‌کاری']),403,'forbidden','an employee cannot update tools');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxEmp,$tlTool['id'],$tlTrackOne['id']),403,'forbidden','an employee cannot link tools to tracks');
expect_b2b_error(fn()=>b2b_tool_track_unlink($tlCtxEmp,$tlTool['id'],$tlTrackTwo['id']),403,'forbidden','an employee cannot unlink tools from tracks');
same(count(b2b_tool_list($tlCtxOwner)),2,'the organization owner may read the active tool catalog');

// 6. Tenant isolation: org B tools are separate and org A resources are 404.
$tlToolB=b2b_tool_create($tlCtxB,['name'=>'ابزار فروش ب','category'=>'sales']);
same($tlToolB['organization_id'],$lrOrgBId,'a tool created by org B belongs to org B');
same(array_column(b2b_tool_list($tlCtxB),'id'),[$tlToolB['id']],'org B lists only its own tool');
truthy(!in_array($tlTool['id'],array_column(b2b_tool_list($tlCtxB,true),'id'),true),'org B list never includes an org A tool');
truthy(!in_array($tlToolB['id'],array_column(b2b_tool_list($tlCtxLm,true),'id'),true),'org A list never includes an org B tool');
expect_b2b_error(fn()=>b2b_tool_get($tlCtxB,$tlTool['id']),404,'professional_tool_not_found','another tenant tool is concealed on read');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxB,$tlTool['id'],['name'=>'دست‌کاری']),404,'professional_tool_not_found','another tenant tool is concealed on update');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxB,$tlTool['id'],$tlTrackB['id']),404,'professional_tool_not_found','another tenant tool is concealed on link');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxB,$tlToolB['id'],$tlTrackOne['id']),404,'professional_track_not_found','an org A track cannot be linked into org B');
expect_b2b_error(fn()=>b2b_tool_track_unlink($tlCtxB,$tlTool['id'],$tlTrackTwo['id']),404,'professional_tool_not_found','another tenant tool is concealed on unlink');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxLm,$tlTool['id'],$tlTrackB['id']),404,'professional_track_not_found','org A cannot link to an org B track');
expect_pdo(fn()=>q('INSERT INTO organization_professional_tool_tracks (organization_id,tool_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$tlTool['id'],$tlTrackB['id'],$lrLmUserId,b2b_now()]),'the database refuses a cross-tenant tool-track link');
expect_pdo(fn()=>q('INSERT INTO organization_professional_tool_tracks (organization_id,tool_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$tlToolB['id'],$tlTrackOne['id'],$lrLmUserId,b2b_now()]),'the database refuses a cross-tenant tool in a link');
expect_pdo(fn()=>q('INSERT INTO organization_professional_tools (organization_id,name,category,tool_type,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',[99999999,'ابزار یتیم','finance','software','active',$lrLmUserId,b2b_now(),b2b_now()]),'the database refuses a tool for an unknown organization');

// 7. Role and permission independence: linking never touches memberships.
$tlAfterRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$tlAfterRole['role_id'],(int)$tlBeforeRole['role_id'],'tool and track management never changes the membership role');
same((string)$tlAfterRole['status'],(string)$tlBeforeRole['status'],'tool and track management never changes the membership status');
same(b2b_context_require(user_row($lrLearnerAId),$lrOrgAId)['permissions'],$tlBeforePerms,'tool and track management never changes effective permissions');
same((int)q('SELECT COUNT(*) FROM organization_professional_tool_tracks WHERE organization_id=? AND created_by_user_id=?',[$lrOrgAId,$lrLmUserId])->fetchColumn()>=1,true,'the link rows remain after the role check');

// 8. Non-writable organizations: suspended and closed refuse every write.
$tlOrgC=capacity_org_fixture('09129991030','tool-catalog-c',10,10);
$tlOrgCId=$tlOrgC['id'];
$tlOwnerCId=(int)$tlOrgC['context']['user_id'];
$tlCtxC=$tlOrgC['context'];
$tlToolC=b2b_tool_create($tlCtxC,['name'=>'ابزار سازمان ج','category'=>'hr']);
$tlTrackC=b2b_professional_track_create($tlCtxC,['name'=>'تخصص سازمان ج','track_key'=>'tools-track-c']);
b2b_organization_set_status($tlCtxC,'suspended');
$tlCtxC=b2b_context_require(user_row($tlOwnerCId),$tlOrgCId);
expect_b2b_error(fn()=>b2b_tool_create($tlCtxC,['name'=>'ابزار معلق','category'=>'hr']),409,'organization_not_writable','a suspended organization cannot create tools');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxC,$tlToolC['id'],['name'=>'دست‌کاری']),409,'organization_not_writable','a suspended organization cannot update tools');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxC,$tlToolC['id'],$tlTrackC['id']),409,'organization_not_writable','a suspended organization cannot link tools');
expect_b2b_error(fn()=>b2b_tool_track_unlink($tlCtxC,$tlToolC['id'],$tlTrackC['id']),409,'organization_not_writable','a suspended organization cannot unlink tools');
same(b2b_tool_get($tlCtxC,$tlToolC['id'])['name'],'ابزار سازمان ج','a suspended organization tool stays readable');
b2b_organization_set_status($tlCtxC,'active');
$tlCtxC=b2b_context_require(user_row($tlOwnerCId),$tlOrgCId);
b2b_organization_set_status($tlCtxC,'closed');
$tlCtxC=b2b_context_require(user_row($tlOwnerCId),$tlOrgCId);
expect_b2b_error(fn()=>b2b_tool_create($tlCtxC,['name'=>'ابزار بسته','category'=>'hr']),409,'organization_not_writable','a closed organization cannot create tools');
expect_b2b_error(fn()=>b2b_tool_update($tlCtxC,$tlToolC['id'],['name'=>'دست‌کاری']),409,'organization_not_writable','a closed organization cannot update tools');
expect_b2b_error(fn()=>b2b_tool_track_link($tlCtxC,$tlToolC['id'],$tlTrackC['id']),409,'organization_not_writable','a closed organization cannot link tools');
same(count(b2b_tool_list($tlCtxC)),1,'a closed organization tool catalog stays readable');

// 9. API: tools routes through the B2B dispatcher.
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','GET');
same($tlStatus,200,'the learning manager lists tools through the API');
truthy(in_array($tlToolTwo['id'],array_column($tlBody['data']['items'],'id'),true),'the API tool list returns the active org A tools');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','POST',['name'=>'ابزار API','description'=>'ساخت از API','category'=>'marketing','tool_type'=>'template']);
same($tlStatus,201,'the tool create API answers 201');
same($tlBody['data']['name'],'ابزار API','the API create returns the stored name');
same($tlBody['data']['category'],'marketing','the API create returns the stored category');
$tlApiId=(int)$tlBody['data']['id'];
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId,'GET');
same($tlStatus,200,'the tool read API answers 200');
same($tlBody['data']['id'],$tlApiId,'the API read returns the requested tool');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId,'POST',['name'=>'ابزار API ویرایش‌شده','status'=>'archived']);
same($tlStatus,200,'the tool update API answers 200');
same($tlBody['data']['status'],'archived','the API update can archive the tool');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','GET');
truthy(!in_array($tlApiId,array_column($tlBody['data']['items'],'id'),true),'the API default list hides the archived tool');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','GET',[],['include_archived'=>'1']);
truthy(in_array($tlApiId,array_column($tlBody['data']['items'],'id'),true),'the API include_archived list returns the archived tool');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId,'POST',['status'=>'active']);
same($tlStatus,200,'the API can reactivate an archived tool');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId.'/tracks/'.$tlTrackTwo['id'],'POST');
same($tlStatus,201,'the tool track link API answers 201');
same(array_column($tlBody['data']['tracks'],'id'),[$tlTrackTwo['id']],'the API link returns the linked track');
$_SESSION=['uid'=>$lrLmUserId];
[$tlStatus,$tlBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId.'/tracks/'.$tlTrackTwo['id'].'/remove','POST');
same($tlStatus,200,'the tool track unlink API answers 200');
same($tlBody['data']['tracks'],[],'the API unlink removes the link');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','GET'),403,'forbidden','the tool list API refuses an employee without members.view');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/tools','POST',['name'=>'ابزار کارمند','category'=>'finance']),403,'forbidden','the tool create API refuses an employee without learning.manage');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/tools/'.$tlApiId,'GET'),404,'organization_not_found','another tenant cannot reach the org A tools API');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/tools/'.$tlApiId,'GET'),404,'professional_tool_not_found','the org B tools API conceals an org A tool');
unset($_SESSION);

// 10. Migration 054 declares both tables and the tenant-composite keys in
// both drivers and is registered in connection.php for the existing system.
$tlSqlite=(string)file_get_contents(ROOT.'/database/migrations/054_organization_professional_tools.sqlite.sql');
$tlMysql=(string)file_get_contents(ROOT.'/database/migrations/054_organization_professional_tools.mysql.sql');
$tlConnection=(string)file_get_contents(ROOT.'/database/connection.php');
truthy(str_contains($tlSqlite,'CREATE TABLE IF NOT EXISTS organization_professional_tools ('),'SQLite migration 054 declares organization_professional_tools');
truthy(str_contains($tlSqlite,'CREATE TABLE IF NOT EXISTS organization_professional_tool_tracks ('),'SQLite migration 054 declares organization_professional_tool_tracks');
truthy(str_contains($tlMysql,'CREATE TABLE IF NOT EXISTS organization_professional_tools ('),'MySQL migration 054 declares organization_professional_tools');
truthy(str_contains($tlMysql,'CREATE TABLE IF NOT EXISTS organization_professional_tool_tracks ('),'MySQL migration 054 declares organization_professional_tool_tracks');
truthy(str_contains($tlSqlite,'FOREIGN KEY(organization_id, tool_id)'),'SQLite migration 054 declares the tenant-composite tool key');
truthy(str_contains($tlSqlite,'FOREIGN KEY(organization_id, track_id)'),'SQLite migration 054 declares the tenant-composite track key');
truthy(str_contains($tlMysql,'UNIQUE KEY uq_org_professional_tool_tracks_tool_track (organization_id, tool_id, track_id)'),'MySQL migration 054 declares the tenant-composite link uniqueness');
truthy(str_contains($tlMysql,'REFERENCES organization_professional_tracks(organization_id, id)'),'MySQL migration 054 keeps the track foreign key tenant-scoped');
truthy(str_contains($tlConnection,'054_organization_professional_tools'),'connection.php registers migration 054 with the existing migration system');

// ---------------------------------------------------------------------------
echo "Task 07-G-4-C — organization professional automations catalog\n";

$auCtxLm=b2b_context_require(user_row($lrLmUserId),$lrOrgAId);
$auCtxOwner=b2b_context_require(user_row($lrOwnerAUserId),$lrOrgAId);
$auCtxEmp=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$auCtxB=b2b_context_require(user_row($lrOwnerBUserId),$lrOrgBId);

$auBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
$auBeforePerms=$auCtxEmp['permissions'];

$auTrackOne=b2b_professional_track_create($auCtxOwner,['name'=>'تخصص خودکارسازی مالی','track_key'=>'auto-track-finance']);
$auTrackTwo=b2b_professional_track_create($auCtxOwner,['name'=>'تخصص خودکارسازی مهندسی','track_key'=>'auto-track-engineering']);
$auTrackB=b2b_professional_track_create($auCtxB,['name'=>'تخصص خودکارسازی ب','track_key'=>'auto-track-b']);

// 1. Create, defaults, validation and duplicate-name refusal.
$auAuto=b2b_automation_create($auCtxLm,['name'=>'خودکارسازی گزارش مالی','description'=>'دسته‌بندی خودکار گزارش‌های مالی','category'=>'finance']);
same($auAuto['organization_id'],$lrOrgAId,'the created automation belongs to the caller organization');
same($auAuto['name'],'خودکارسازی گزارش مالی','the automation name is preserved');
same($auAuto['description'],'دسته‌بندی خودکار گزارش‌های مالی','the automation description is preserved');
same($auAuto['category'],'finance','the finance category is stored');
same($auAuto['status'],'active','a new automation starts active');
same($auAuto['tracks'],[],'a new automation has no track links');
same($auAuto['created_by_user_id'],$lrLmUserId,'the automation creator is recorded');
truthy(audit_has($lrOrgAId,'professional_automation.created'),'creating an automation is audited');

$auAutoTwo=b2b_automation_create($auCtxLm,['name'=>'خودکارسازی پشتیبانی برنامه‌نویسی','category'=>'programming']);
same($auAutoTwo['category'],'programming','the programming category is stored on a second automation');
same($auAutoTwo['description'],null,'a missing description is stored as null');
same(count(b2b_automation_list($auCtxLm)),2,'the active automation list returns both created automations');

expect_b2b_error(fn()=>b2b_automation_create($auCtxLm,['name'=>'خودکارسازی دسته بد','category'=>'unknown_category']),422,'validation_error','an unknown automation category is refused');
expect_b2b_error(fn()=>b2b_automation_create($auCtxLm,['name'=>'خودکارسازی بی دسته']),422,'validation_error','an automation without a category is refused');
expect_b2b_error(fn()=>b2b_automation_create($auCtxLm,['name'=>'x','category'=>'finance']),422,'validation_error','a one-character automation name is refused');
expect_b2b_error(fn()=>b2b_automation_create($auCtxLm,['category'=>'finance']),422,'validation_error','an automation without a name is refused');
expect_b2b_error(fn()=>b2b_automation_create($auCtxLm,['name'=>'خودکارسازی گزارش مالی','category'=>'finance']),409,'professional_automation_exists','a duplicate automation name in the same organization is refused');

// 2. Detail retrieval.
$auRead=b2b_automation_get($auCtxLm,$auAuto['id']);
same($auRead['id'],$auAuto['id'],'the automation detail returns the requested automation');
same($auRead['name'],'خودکارسازی گزارش مالی','the automation detail keeps the name');
expect_b2b_error(fn()=>b2b_automation_get($auCtxLm,999999),404,'professional_automation_not_found','an unknown automation id is concealed as not found');
expect_b2b_error(fn()=>b2b_automation_update($auCtxLm,999999,['name'=>'ناموجود']),404,'professional_automation_not_found','updating an unknown automation is concealed as not found');

// 3. Update, validation and duplicate handling.
$auUpdated=b2b_automation_update($auCtxLm,$auAuto['id'],['name'=>'خودکارسازی گزارش مالی پیشرفته','description'=>'شرح تازه','category'=>'project_management']);
same($auUpdated['name'],'خودکارسازی گزارش مالی پیشرفته','updating the automation stores the new name');
same($auUpdated['description'],'شرح تازه','updating the automation stores the new description');
same($auUpdated['category'],'project_management','updating the automation stores the new category');
truthy(audit_has($lrOrgAId,'professional_automation.updated'),'updating an automation is audited');
expect_b2b_error(fn()=>b2b_automation_update($auCtxLm,$auAuto['id'],['category'=>'bad']),422,'validation_error','an invalid category on update is refused');
expect_b2b_error(fn()=>b2b_automation_update($auCtxLm,$auAuto['id'],['status'=>'paused']),422,'validation_error','an invalid status on update is refused');
expect_b2b_error(fn()=>b2b_automation_update($auCtxLm,$auAutoTwo['id'],['name'=>'خودکارسازی گزارش مالی پیشرفته']),409,'professional_automation_exists','renaming an automation to an existing name is refused');

// 4. Archive and reactivation.
$auArchived=b2b_automation_update($auCtxLm,$auAuto['id'],['status'=>'archived']);
same($auArchived['status'],'archived','updating the automation can archive it');
same(array_column(b2b_automation_list($auCtxLm),'id'),[$auAutoTwo['id']],'the default automation list hides an archived automation');
same(count(b2b_automation_list($auCtxLm,true)),2,'the include-archived automation list still returns the archived automation');
same(b2b_automation_get($auCtxLm,$auAuto['id'])['status'],'archived','an archived automation stays readable with its status');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackOne['id']),409,'professional_automation_archived','an archived automation cannot be linked to a track');
$auRestored=b2b_automation_update($auCtxLm,$auAuto['id'],['status'=>'active']);
same($auRestored['status'],'active','updating the automation can reactivate it');
same(count(b2b_automation_list($auCtxLm)),2,'a reactivated automation returns to the default list');

// 5. Track association and removal (many-to-many).
$auLinked=b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackOne['id']);
same(array_column($auLinked['tracks'],'id'),[$auTrackOne['id']],'linking an automation to a track returns the linked track');
same((int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks WHERE organization_id=? AND automation_id=?',[$lrOrgAId,$auAuto['id']])->fetchColumn(),1,'the automation-track link row is stored');
$auLinkedTwo=b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackTwo['id']);
same(array_column($auLinkedTwo['tracks'],'id'),[$auTrackOne['id'],$auTrackTwo['id']],'one automation can link to multiple tracks');
$auAutoTwoLinked=b2b_automation_track_link($auCtxLm,$auAutoTwo['id'],$auTrackOne['id']);
same(array_column($auAutoTwoLinked['tracks'],'id'),[$auTrackOne['id']],'a second automation can link to the same track');
same((int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks WHERE organization_id=? AND track_id=?',[$lrOrgAId,$auTrackOne['id']])->fetchColumn(),2,'one track can link to multiple automations');
truthy(audit_has($lrOrgAId,'professional_automation_track.linked'),'linking an automation to a track is audited');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackOne['id']),409,'automation_track_already_linked','a duplicate automation-track link is refused');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxLm,$auAuto['id'],$ppTrack['id']),409,'professional_track_archived','an archived track cannot be linked to an automation');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackB['id']),404,'professional_track_not_found','another organization track is concealed as not found');
$auUnlinked=b2b_automation_track_unlink($auCtxLm,$auAuto['id'],$auTrackOne['id']);
same(array_column($auUnlinked['tracks'],'id'),[$auTrackTwo['id']],'unlinking removes only the requested automation-track link');
same((int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks WHERE organization_id=? AND track_id=?',[$lrOrgAId,$auTrackOne['id']])->fetchColumn(),1,'the track keeps its other automation link');
truthy(audit_has($lrOrgAId,'professional_automation_track.unlinked'),'unlinking an automation from a track is audited');
expect_b2b_error(fn()=>b2b_automation_track_unlink($auCtxLm,$auAuto['id'],$auTrackOne['id']),404,'automation_track_link_not_found','unlinking a missing automation-track link is concealed as not found');

// 6. Permission enforcement.
expect_b2b_error(fn()=>b2b_automation_list($auCtxEmp),403,'forbidden','an employee without members.view cannot list automations');
expect_b2b_error(fn()=>b2b_automation_get($auCtxEmp,$auAuto['id']),403,'forbidden','an employee without members.view cannot read an automation');
expect_b2b_error(fn()=>b2b_automation_create($auCtxEmp,['name'=>'خودکارسازی کارمند','category'=>'finance']),403,'forbidden','an employee cannot create automations');
expect_b2b_error(fn()=>b2b_automation_update($auCtxEmp,$auAuto['id'],['name'=>'دست‌کاری']),403,'forbidden','an employee cannot update automations');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxEmp,$auAuto['id'],$auTrackOne['id']),403,'forbidden','an employee cannot link automations to tracks');
expect_b2b_error(fn()=>b2b_automation_track_unlink($auCtxEmp,$auAuto['id'],$auTrackTwo['id']),403,'forbidden','an employee cannot unlink automations from tracks');
same(count(b2b_automation_list($auCtxOwner)),2,'the organization owner may read the active automation catalog');

// 7. Tenant isolation and database constraints.
$auAutoB=b2b_automation_create($auCtxB,['name'=>'خودکارسازی فروش ب','category'=>'sales']);
same(array_column(b2b_automation_list($auCtxB),'id'),[$auAutoB['id']],'org B lists only its own automation');
truthy(!in_array($auAuto['id'],array_column(b2b_automation_list($auCtxB,true),'id'),true),'org B list never includes an org A automation');
truthy(!in_array($auAutoB['id'],array_column(b2b_automation_list($auCtxLm,true),'id'),true),'org A list never includes an org B automation');
expect_b2b_error(fn()=>b2b_automation_get($auCtxB,$auAuto['id']),404,'professional_automation_not_found','another tenant automation is concealed on read');
expect_b2b_error(fn()=>b2b_automation_update($auCtxB,$auAuto['id'],['name'=>'دست‌کاری']),404,'professional_automation_not_found','another tenant automation is concealed on update');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxB,$auAuto['id'],$auTrackB['id']),404,'professional_automation_not_found','another tenant automation is concealed on link');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxB,$auAutoB['id'],$auTrackOne['id']),404,'professional_track_not_found','an org A track cannot be linked into org B');
expect_b2b_error(fn()=>b2b_automation_track_unlink($auCtxB,$auAuto['id'],$auTrackTwo['id']),404,'professional_automation_not_found','another tenant automation is concealed on unlink');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxLm,$auAuto['id'],$auTrackB['id']),404,'professional_track_not_found','org A cannot link an automation to an org B track');
expect_pdo(fn()=>q('INSERT INTO organization_professional_automation_tracks (organization_id,automation_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$auAuto['id'],$auTrackB['id'],$lrLmUserId,b2b_now()]),'the database refuses a cross-tenant automation-track link');
expect_pdo(fn()=>q('INSERT INTO organization_professional_automation_tracks (organization_id,automation_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',[$lrOrgAId,$auAutoB['id'],$auTrackOne['id'],$lrLmUserId,b2b_now()]),'the database refuses a cross-tenant automation in a link');
expect_pdo(fn()=>q('INSERT INTO organization_professional_automations (organization_id,name,category,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',[$lrOrgAId,'خودکارسازی گزارش مالی پیشرفته','finance','active',$lrLmUserId,b2b_now(),b2b_now()]),'the database refuses a duplicate automation name in one organization');
expect_pdo(fn()=>q('INSERT INTO organization_professional_automations (organization_id,name,category,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',[99999999,'خودکارسازی یتیم','finance','active',$lrLmUserId,b2b_now(),b2b_now()]),'the database refuses an automation for an unknown organization');
expect_pdo(fn()=>q('INSERT INTO organization_professional_automations (organization_id,name,category,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',[$lrOrgAId,'خودکارسازی وضعیت بد','finance','paused',$lrLmUserId,b2b_now(),b2b_now()]),'the database refuses an unknown automation status');

// 8. Role and permission independence: linking never touches memberships.
$auAfterRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$auAfterRole['role_id'],(int)$auBeforeRole['role_id'],'automation and track management never changes the membership role');
same((string)$auAfterRole['status'],(string)$auBeforeRole['status'],'automation and track management never changes the membership status');
same(b2b_context_require(user_row($lrLearnerAId),$lrOrgAId)['permissions'],$auBeforePerms,'automation and track management never changes effective permissions');
same((int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks WHERE organization_id=? AND created_by_user_id=?',[$lrOrgAId,$lrLmUserId])->fetchColumn()>=1,true,'the automation link rows remain after the role check');

// 9. Non-writable organizations: suspended and closed refuse every write.
$auOrgC=capacity_org_fixture('09129991040','automation-catalog-c',10,10);
$auOrgCId=$auOrgC['id'];
$auOwnerCId=(int)$auOrgC['context']['user_id'];
$auCtxC=$auOrgC['context'];
$auAutoC=b2b_automation_create($auCtxC,['name'=>'خودکارسازی سازمان ج','category'=>'hr']);
$auTrackC=b2b_professional_track_create($auCtxC,['name'=>'تخصص سازمان ج','track_key'=>'auto-track-c']);
b2b_organization_set_status($auCtxC,'suspended');
$auCtxC=b2b_context_require(user_row($auOwnerCId),$auOrgCId);
expect_b2b_error(fn()=>b2b_automation_create($auCtxC,['name'=>'خودکارسازی معلق','category'=>'hr']),409,'organization_not_writable','a suspended organization cannot create automations');
expect_b2b_error(fn()=>b2b_automation_update($auCtxC,$auAutoC['id'],['name'=>'دست‌کاری']),409,'organization_not_writable','a suspended organization cannot update automations');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxC,$auAutoC['id'],$auTrackC['id']),409,'organization_not_writable','a suspended organization cannot link automations');
expect_b2b_error(fn()=>b2b_automation_track_unlink($auCtxC,$auAutoC['id'],$auTrackC['id']),409,'organization_not_writable','a suspended organization cannot unlink automations');
same(b2b_automation_get($auCtxC,$auAutoC['id'])['name'],'خودکارسازی سازمان ج','a suspended organization automation stays readable');
b2b_organization_set_status($auCtxC,'active');
$auCtxC=b2b_context_require(user_row($auOwnerCId),$auOrgCId);
b2b_organization_set_status($auCtxC,'closed');
$auCtxC=b2b_context_require(user_row($auOwnerCId),$auOrgCId);
expect_b2b_error(fn()=>b2b_automation_create($auCtxC,['name'=>'خودکارسازی بسته','category'=>'hr']),409,'organization_not_writable','a closed organization cannot create automations');
expect_b2b_error(fn()=>b2b_automation_update($auCtxC,$auAutoC['id'],['name'=>'دست‌کاری']),409,'organization_not_writable','a closed organization cannot update automations');
expect_b2b_error(fn()=>b2b_automation_track_link($auCtxC,$auAutoC['id'],$auTrackC['id']),409,'organization_not_writable','a closed organization cannot link automations');
same(count(b2b_automation_list($auCtxC)),1,'a closed organization automation catalog stays readable');

// 10. API: automations routes through the B2B dispatcher.
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','GET');
same($auStatus,200,'the learning manager lists automations through the API');
truthy(in_array($auAutoTwo['id'],array_column($auBody['data']['items'],'id'),true),'the API automation list returns the active org A automations');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','POST',['name'=>'خودکارسازی API','description'=>'ساخت از API','category'=>'marketing']);
same($auStatus,201,'the automation create API answers 201');
same($auBody['data']['name'],'خودکارسازی API','the API create returns the stored name');
same($auBody['data']['category'],'marketing','the API create returns the stored category');
$auApiId=(int)$auBody['data']['id'];
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId,'GET');
same($auStatus,200,'the automation read API answers 200');
same($auBody['data']['id'],$auApiId,'the API read returns the requested automation');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId,'POST',['name'=>'خودکارسازی API ویرایش‌شده','status'=>'archived']);
same($auStatus,200,'the automation update API answers 200');
same($auBody['data']['status'],'archived','the API update can archive the automation');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','GET');
truthy(!in_array($auApiId,array_column($auBody['data']['items'],'id'),true),'the API default automation list hides the archived automation');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','GET',[],['include_archived'=>'1']);
truthy(in_array($auApiId,array_column($auBody['data']['items'],'id'),true),'the API include_archived automation list returns the archived automation');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId,'POST',['status'=>'active']);
same($auStatus,200,'the API can reactivate an archived automation');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId.'/tracks/'.$auTrackTwo['id'],'POST');
same($auStatus,201,'the automation track link API answers 201');
same(array_column($auBody['data']['tracks'],'id'),[$auTrackTwo['id']],'the API automation link returns the linked track');
$_SESSION=['uid'=>$lrLmUserId];
[$auStatus,$auBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId.'/tracks/'.$auTrackTwo['id'].'/remove','POST');
same($auStatus,200,'the automation track unlink API answers 200');
same($auBody['data']['tracks'],[],'the API automation unlink removes the link');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','GET'),403,'forbidden','the automation list API refuses an employee without members.view');
$_SESSION=['uid'=>$lrLearnerAId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/automations','POST',['name'=>'خودکارسازی کارمند','category'=>'finance']),403,'forbidden','the automation create API refuses an employee without learning.manage');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgAId.'/automations/'.$auApiId,'GET'),404,'organization_not_found','another tenant cannot reach the org A automations API');
$_SESSION=['uid'=>$lrOwnerBUserId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$lrOrgBId.'/automations/'.$auApiId,'GET'),404,'professional_automation_not_found','the org B automations API conceals an org A automation');
unset($_SESSION);

// 11. Migration 055 declares both tables, tenant-composite keys and no
// executable-workflow columns, in both drivers and registration.
$auSqlite=(string)file_get_contents(ROOT.'/database/migrations/055_organization_professional_automations.sqlite.sql');
$auMysql=(string)file_get_contents(ROOT.'/database/migrations/055_organization_professional_automations.mysql.sql');
$auConnection=(string)file_get_contents(ROOT.'/database/connection.php');
truthy(str_contains($auSqlite,'CREATE TABLE IF NOT EXISTS organization_professional_automations ('),'SQLite migration 055 declares organization_professional_automations');
truthy(str_contains($auSqlite,'CREATE TABLE IF NOT EXISTS organization_professional_automation_tracks ('),'SQLite migration 055 declares organization_professional_automation_tracks');
truthy(str_contains($auMysql,'CREATE TABLE IF NOT EXISTS organization_professional_automations ('),'MySQL migration 055 declares organization_professional_automations');
truthy(str_contains($auMysql,'CREATE TABLE IF NOT EXISTS organization_professional_automation_tracks ('),'MySQL migration 055 declares organization_professional_automation_tracks');
truthy(str_contains($auSqlite,'FOREIGN KEY(organization_id, automation_id)'),'SQLite migration 055 declares the tenant-composite automation key');
truthy(str_contains($auSqlite,'FOREIGN KEY(organization_id, track_id)'),'SQLite migration 055 declares the tenant-composite track key');
truthy(str_contains($auMysql,'UNIQUE KEY uq_org_professional_automation_tracks_auto_track (organization_id, automation_id, track_id)'),'MySQL migration 055 declares the tenant-composite link uniqueness');
truthy(str_contains($auMysql,'REFERENCES organization_professional_tracks(organization_id, id)'),'MySQL migration 055 keeps the track foreign key tenant-scoped');
truthy(str_contains($auConnection,'055_organization_professional_automations'),'connection.php registers migration 055 with the existing migration system');
$auSqliteDdl=preg_replace('/^--.*$/m','',$auSqlite);
$auMysqlDdl=preg_replace('/^--.*$/m','',$auMysql);
foreach (['trigger_config','script','payload','credential','workflow'] as $auForbidden) {
    truthy(preg_match('/\b'.$auForbidden.'\b/',$auSqliteDdl)!==1&&preg_match('/\b'.$auForbidden.'\b/',$auMysqlDdl)!==1,'migration 055 DDL stores no '.$auForbidden.' field');
}

// ---------------------------------------------------------------------------
echo "wiring — the router and CSRF guards are in the request path\n";

$appSource=(string)file_get_contents(ROOT.'/src/app.php');
$routerSource=(string)file_get_contents(ROOT.'/src/router.php');
truthy(str_contains($appSource,"require_once __DIR__.'/b2b_api.php'"),'app.php loads the B2B API module');
$handlePost=strpos($appSource,'function handle_post(');
truthy($handlePost!==false,'app.php declares handle_post');
$csrfPos=strpos($appSource,'validate_csrf();',$handlePost);
$b2bPostPos=strpos($appSource,'b2b_api_post($path)',$handlePost);
truthy($csrfPos!==false&&$b2bPostPos!==false,'handle_post calls validate_csrf and the B2B POST dispatcher');
truthy($csrfPos<$b2bPostPos,'the B2B POST dispatcher runs only after CSRF validation');
truthy(str_contains($routerSource,'b2b_api_get($path)'),'router.php dispatches B2B GET paths');
truthy(str_contains($routerSource,'support_api_get($path)'),'the existing support GET dispatch is preserved');
truthy(str_contains($appSource,'support_api_post($path)'),'the existing support POST dispatch is preserved');

// ---------------------------------------------------------------------------
echo "Task 07-G-5 — professional development insights and track-aware progress\n";

// Reuses the G-1 track/profile, G-2 catalog and G-3 content fixtures. At this
// point learner A (org A) has the active track $lcTrack with exactly two
// linked published resources (course catalog row + project), and three
// organization-origin events on the linked public course.
$pdCtxLearnerA=b2b_context_require(user_row($lrLearnerAId),$lrOrgAId);
$pdCtxLm=$lcCtxLm;
$pdCtxOwner=$lcCtxOwner;
$pdCtxB=$lcCtxB;
$pdBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
$pdBeforePerms=$pdCtxLearnerA['permissions'];
$pdProgressBefore=(int)q('SELECT COUNT(*) FROM lesson_progress')->fetchColumn();
$pdEventsBefore=(int)q('SELECT COUNT(*) FROM organization_learning_events')->fetchColumn();

$pdBaseline=b2b_professional_development_insights($pdCtxLearnerA);
same($pdBaseline['state'],'ready','an active track with linked published resources resolves to ready');
same($pdBaseline['professional_track']['id'],$lcTrack['id'],'insights carry the employee own professional track');
same($pdBaseline['professional_track']['track_key'],'g3-finance-track','insights carry the real track key');
same($pdBaseline['professional_track']['status'],'active','insights surface the track status');
same((int)q('SELECT COUNT(*) FROM lesson_progress')->fetchColumn(),$pdProgressBefore,'reading insights never writes personal lesson progress');
same((int)q('SELECT COUNT(*) FROM organization_learning_events')->fetchColumn(),$pdEventsBefore,'reading insights never writes organization learning events');
same(count($pdBaseline['resources']),2,'insights list exactly the track-linked active catalog resources');

$pdResById=[];
foreach ($pdBaseline['resources'] as $pdResource) $pdResById[$pdResource['id']]=$pdResource;
truthy(isset($pdResById[$catCourse['id']]),'the linked course catalog resource appears in the insights');
truthy(isset($pdResById[$catProject['id']]),'the linked project catalog resource appears in the insights');
$pdCourseRes=$pdResById[$catCourse['id']];
same($pdCourseRes['resource_type'],'course','the course resource keeps its source type');
same($pdCourseRes['resource_ref'],'learn-report-course','the course resource keeps its public slug');
same($pdCourseRes['title'],'عنوان تازه کاتالوگ','the course resource carries the real catalog title');
truthy(str_starts_with($pdCourseRes['url'],'/course/'),'the course resource links to the existing public course route');
same($pdCourseRes['status'],'in_progress','a course with recorded activity but no completion is in progress');
same($pdCourseRes['activities'],3,'all three organization events of the linked course are counted');
same($pdCourseRes['completed_activities'],1,'only the completed event counts as completed activity');
same($pdCourseRes['average_progress_percent'],68.33,'the average progress is derived from the real event percentages');
truthy($pdCourseRes['last_activity_at']!==null,'the course resource carries the last real activity time');
$pdProjectRes=$pdResById[$catProject['id']];
same($pdProjectRes['resource_type'],'project','the project resource keeps its source type');
same($pdProjectRes['status'],'not_started','a project resource with no recorded progress is available without progress');
same($pdProjectRes['activities'],0,'a project resource has no organization events');
same($pdProjectRes['completed_activities'],0,'a project resource has no completed organization events');
same($pdProjectRes['average_progress_percent'],0.0,'a project resource reports a zero average, not an invented score');
same($pdProjectRes['last_activity_at'],null,'a project resource has no last activity time');
truthy(str_starts_with($pdProjectRes['url'],'/project/'),'the project resource links to the existing public project route');

same($pdBaseline['summary'],[
    'resources_total'=>2,
    'completed_resources'=>0,
    'in_progress_resources'=>1,
    'available_without_progress'=>1,
    'gap_resources'=>2,
    'progress_percent'=>0.0,
    'activities'=>3,
    'completed_activities'=>1,
    'history_available'=>true,
],'the summary counts only real track resources and real organization events');
same(count($pdBaseline['recent_activities']),3,'the recent history lists the three real track events');
$pdRecentLessons=array_column($pdBaseline['recent_activities'],'lesson_id');
truthy(in_array($lrLesson1,$pdRecentLessons,true)&&in_array($lrLesson2,$pdRecentLessons,true)&&in_array($lrLesson5,$pdRecentLessons,true),'the recent history contains the real organization lessons');
truthy(!in_array($lrPersonalLesson,$pdRecentLessons,true),'personal B2C lesson progress never becomes a professional development activity');
truthy(!in_array($lrDraftLesson,$pdRecentLessons,true),'an unpublished draft lesson never becomes a professional development activity');
foreach ($pdBaseline['recent_activities'] as $pdActivity) {
    same($pdActivity['course_id'],$lrCourseId,'every recent professional activity belongs to the linked catalog course');
    truthy(!array_key_exists('user_id',$pdActivity)&&!array_key_exists('membership_id',$pdActivity),'recent professional activities carry no owner identifiers');
}

// Completing a further lesson of the linked course through the existing API
// turns the course resource completed; nothing else changes.
$_SESSION=['uid'=>$lrLmUserId];
[$pdStatus,$pdBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$lrLesson4,'completed'=>true]);
same($pdStatus,201,'the existing activity API records the additional linked-course completion');
unset($_SESSION);
$pdAfter=b2b_professional_development_insights($pdCtxLearnerA);
same($pdAfter['summary'],[
    'resources_total'=>2,
    'completed_resources'=>1,
    'in_progress_resources'=>0,
    'available_without_progress'=>1,
    'gap_resources'=>1,
    'progress_percent'=>50.0,
    'activities'=>4,
    'completed_activities'=>2,
    'history_available'=>true,
],'a completed linked course resource is counted from the real event');
$pdAfterResById=[];
foreach ($pdAfter['resources'] as $pdResource) $pdAfterResById[$pdResource['id']]=$pdResource;
same($pdAfterResById[$catCourse['id']]['status'],'completed','the linked course resource becomes completed after a real completion');
same($pdAfterResById[$catCourse['id']]['activities'],4,'the linked course resource counts the new event');
same($pdAfterResById[$catCourse['id']]['completed_activities'],2,'the linked course resource counts the new completion');
same($pdAfterResById[$catCourse['id']]['average_progress_percent'],76.25,'the average progress reflects the fourth real event');
same($pdAfterResById[$catProject['id']]['status'],'not_started','the project resource stays available without progress');
same(count($pdAfter['recent_activities']),4,'the recent history grows by the real new event');

// Unrelated B2C progress: a personal lesson_progress row on the same linked
// public course without an organization event is never read into insights.
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$lrCourseId,'درس شخصی بی‌رابطه','محتوا',7,'published']);
$pdPersonalLesson=(int)db()->lastInsertId();
q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage,completed,status,completed_at) VALUES (?,?,?,?,100,1,'completed',?)",[$lrLearnerAId,$pdPersonalLesson,600,600,b2b_now()]);
$pdPersonalRow=b2b_professional_development_insights($pdCtxLearnerA);
same($pdPersonalRow['summary'],$pdAfter['summary'],'a personal B2C lesson_progress row never changes professional development insights');
same($pdPersonalRow['resources'],$pdAfter['resources'],'a personal B2C lesson_progress row never changes resource status');
same($pdPersonalRow['recent_activities'],$pdAfter['recent_activities'],'a personal B2C lesson_progress row never enters the activity history');

// An organization event on a course outside the employee's track catalog is
// valid organization learning but not related to this track, so it is excluded.
q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['g5-unrelated-course','دوره نامرتبط','شرح','published']);
$pdUnrelatedCourseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$pdUnrelatedCourseId,'درس نامرتبط','محتوا',1,'published']);
$pdUnrelatedLesson=(int)db()->lastInsertId();
$_SESSION=['uid'=>$lrLmUserId];
[$pdStatus,$pdBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/activities','POST',['membership_id'=>$lrLearnerAMembership,'lesson_id'=>$pdUnrelatedLesson,'completed'=>true]);
same($pdStatus,201,'the existing API records a real organization activity on an unrelated course');
unset($_SESSION);
$pdUnrelated=b2b_professional_development_insights($pdCtxLearnerA);
same($pdUnrelated['summary'],$pdAfter['summary'],'an unrelated organization course activity never enters track progress counts');
same($pdUnrelated['resources'],$pdAfter['resources'],'an unrelated organization course activity never changes track resources');
same($pdUnrelated['recent_activities'],$pdAfter['recent_activities'],'an unrelated organization course activity never enters the track history');

// Explicit empty states: missing profile, missing track, empty catalog and an
// archived assigned track each answer honestly with a zeroed summary and a
// null progress percentage (never 0% or an invented total).
$pdEmptySummary=[
    'resources_total'=>0,
    'completed_resources'=>0,
    'in_progress_resources'=>0,
    'available_without_progress'=>0,
    'gap_resources'=>0,
    'progress_percent'=>null,
    'activities'=>0,
    'completed_activities'=>0,
    'history_available'=>false,
];

$pdCtxOther=b2b_context_require(user_row($lrOtherEmployeeId),$lrOrgAId);
$pdNoProfile=b2b_professional_development_insights($pdCtxOther);
same($pdNoProfile['state'],'no_profile','a member without a professional profile resolves to no_profile');
same($pdNoProfile['professional_track'],null,'a missing profile carries no professional track');
same($pdNoProfile['summary'],$pdEmptySummary,'a missing profile reports a zeroed summary and a null percentage');
same($pdNoProfile['resources'],[],'a missing profile lists no professional resources');
same($pdNoProfile['recent_activities'],[],'a missing profile lists no professional activity history');

$pdNoTrackProfile=b2b_professional_profile_update($pdCtxOwner,$lrOtherEmployeeMembership,['job_title'=>'کارشناس پشتیبانی']);
same($pdNoTrackProfile['professional_track_id'],null,'a profile saved without a track keeps no track assignment');
$pdNoTrack=b2b_professional_development_insights($pdCtxOther);
same($pdNoTrack['state'],'no_track','a profile without an assigned track resolves to no_track');
same($pdNoTrack['professional_track'],null,'a missing track assignment carries no track');
same($pdNoTrack['summary'],$pdEmptySummary,'a missing track assignment reports a zeroed summary');
same($pdNoTrack['resources'],[],'a missing track assignment lists no resources');

$pdEmptyTrack=b2b_professional_track_create($pdCtxOwner,['name'=>'مسیر بدون منبع','track_key'=>'g5-empty-track']);
$pdEmptyAssigned=b2b_professional_profile_update($pdCtxOwner,$lrOtherEmployeeMembership,['professional_track_id'=>$pdEmptyTrack['id']]);
same($pdEmptyAssigned['professional_track_id'],$pdEmptyTrack['id'],'the assignment to the empty track is stored');
$pdEmptyCatalog=b2b_professional_development_insights($pdCtxOther);
same($pdEmptyCatalog['state'],'empty_catalog','an active track with no linked published catalog resource resolves to empty_catalog');
same($pdEmptyCatalog['professional_track']['id'],$pdEmptyTrack['id'],'the empty_catalog state still carries the real track');
same($pdEmptyCatalog['professional_track']['status'],'active','the empty_catalog state surfaces the active track status');
same($pdEmptyCatalog['summary'],$pdEmptySummary,'an empty catalog reports a zeroed summary and a null percentage');
same($pdEmptyCatalog['resources'],[],'an empty catalog lists no resources');
same($pdEmptyCatalog['recent_activities'],[],'an empty catalog has no professional activity history');

b2b_professional_track_update($pdCtxOwner,$pdEmptyTrack['id'],['status'=>'archived']);
$pdOtherArchived=b2b_professional_development_insights($pdCtxOther);
same($pdOtherArchived['state'],'track_archived','an archived assigned track resolves to track_archived');
same($pdOtherArchived['professional_track']['id'],$pdEmptyTrack['id'],'track_archived keeps the archived track readable');
same($pdOtherArchived['professional_track']['status'],'archived','track_archived surfaces the archived status honestly');
same($pdOtherArchived['summary'],$pdEmptySummary,'track_archived reports a zeroed summary and a null percentage');
same($pdOtherArchived['resources'],[],'track_archived lists no resources');
b2b_professional_track_update($pdCtxOwner,$pdEmptyTrack['id'],['status'=>'active']);
same(b2b_professional_development_insights($pdCtxOther)['state'],'empty_catalog','reactivating the empty track restores the honest empty_catalog state');

// Archiving the track with real progress hides that progress instead of
// reporting it under an archived track; reactivating restores the same facts.
b2b_professional_track_update($pdCtxOwner,$lcTrack['id'],['status'=>'archived']);
$pdArchived=b2b_professional_development_insights($pdCtxLearnerA);
same($pdArchived['state'],'track_archived','archiving the employee track resolves to track_archived');
same($pdArchived['professional_track']['id'],$lcTrack['id'],'the archived track stays attached to the insights payload');
same($pdArchived['professional_track']['status'],'archived','the archived status is surfaced for the employee track');
same($pdArchived['summary'],$pdEmptySummary,'an archived track never reports its progress as active professional development');
same($pdArchived['resources'],[],'an archived track lists no resources');
same($pdArchived['recent_activities'],[],'an archived track lists no professional activity history');
b2b_professional_track_update($pdCtxOwner,$lcTrack['id'],['status'=>'active']);
$pdRestored=b2b_professional_development_insights($pdCtxLearnerA);
same($pdRestored['state'],'ready','reactivating the track restores the ready state');
same($pdRestored['summary'],$pdUnrelated['summary'],'reactivating the track restores the same real summary');
same($pdRestored['resources'],$pdUnrelated['resources'],'reactivating the track restores the same real resources');
same($pdRestored['recent_activities'],$pdUnrelated['recent_activities'],'reactivating the track restores the same real history');

// Server-side identity only: malformed contexts fail closed and a context
// whose membership does not belong to the given user is refused.
expect_b2b_error(fn()=>b2b_professional_development_insights(['organization_id'=>0,'user_id'=>$lrLearnerAId,'membership'=>['id'=>$lrLearnerAMembership]]),404,'organization_not_found','a missing organization id fails closed');
expect_b2b_error(fn()=>b2b_professional_development_insights(['organization_id'=>$lrOrgAId,'user_id'=>$lrLearnerAId]),401,'auth_required','a context without a membership fails closed');
expect_b2b_error(fn()=>b2b_professional_development_insights(['organization_id'=>$lrOrgAId,'user_id'=>$lrLearnerAId,'membership'=>['id'=>$lrLearnerAMembershipB]]),404,'organization_not_found','a membership id from another organization fails closed');
expect_b2b_error(fn()=>b2b_professional_development_insights(['organization_id'=>$lrOrgAId,'user_id'=>$lrOtherEmployeeId,'membership'=>['id'=>$lrLearnerAMembership]]),404,'organization_not_found','a membership that belongs to another user fails closed');
expect_b2b_error(fn()=>b2b_professional_development_insights(['organization_id'=>$lrOrgAId,'user_id'=>$lrSuspendedAId,'membership'=>['id'=>$lrSuspendedAMembership],'role'=>['id'=>$lrEmployeeRoleA]]),403,'membership_inactive','a suspended membership is refused professional development insights');

// Request globals are never read: client-supplied identifiers change nothing.
$_GET=['membership_id'=>$lrOtherEmployeeMembership,'track_id'=>$pdEmptyTrack['id'],'user_id'=>$lrOtherEmployeeId,'organization_id'=>$lrOrgBId];
$pdGlobals=b2b_professional_development_insights($pdCtxLearnerA);
same($pdGlobals['summary'],$pdUnrelated['summary'],'client-supplied request identifiers never change the summary');
same($pdGlobals['resources'],$pdUnrelated['resources'],'client-supplied request identifiers never change the resources');
same($pdGlobals['professional_track']['id'],$lcTrack['id'],'client-supplied request identifiers never change the resolved track');
unset($_GET);

// Employee ownership: another member assigned to the same track sees the same
// catalog resources but only their own organization event (the single managed
// completion of $lrLesson4 recorded in the earlier 07-F section), never the
// first employee's four track events or their activity history.
b2b_professional_profile_update($pdCtxOwner,$lrOtherEmployeeMembership,['professional_track_id'=>$lcTrack['id']]);
$pdOtherOwn=b2b_professional_development_insights($pdCtxOther);
same($pdOtherOwn['state'],'ready','another employee on the same track resolves to ready');
same($pdOtherOwn['summary'],[
    'resources_total'=>2,
    'completed_resources'=>1,
    'in_progress_resources'=>0,
    'available_without_progress'=>1,
    'gap_resources'=>1,
    'progress_percent'=>50.0,
    'activities'=>1,
    'completed_activities'=>1,
    'history_available'=>true,
],'another employee on the same track counts only their own single organization event');
same(count($pdOtherOwn['recent_activities']),1,'another employee sees only their own one activity in history');
same($pdOtherOwn['recent_activities'][0]['lesson_id'],$lrLesson4,'another employee history row is their own lesson, not the first employee lessons');
$pdOtherRecentLessons=array_column($pdOtherOwn['recent_activities'],'lesson_id');
truthy(!in_array($lrLesson1,$pdOtherRecentLessons,true)&&!in_array($lrLesson2,$pdOtherRecentLessons,true)&&!in_array($lrLesson5,$pdOtherRecentLessons,true),'another employee never sees the first employee activities');
$pdOtherStatuses=array_column($pdOtherOwn['resources'],'status','id');
same($pdOtherStatuses[$catCourse['id']],'completed','another employee sees the course resource completed by their own event');
same($pdOtherStatuses[$catProject['id']],'not_started','another employee sees the project resource available without progress');
$pdOtherCourseRes=null;
foreach ($pdOtherOwn['resources'] as $pdOtherRes) if ($pdOtherRes['id']===(int)$catCourse['id']) $pdOtherCourseRes=$pdOtherRes;
same($pdOtherCourseRes['activities'],1,'another employee course resource counts only their own one activity');
same($pdOtherCourseRes['completed_activities'],1,'another employee course resource counts only their own one completion');
same($pdOtherCourseRes['average_progress_percent'],100.0,'another employee course resource averages only their own event');
truthy($pdOtherCourseRes['last_activity_at']!==null,'another employee course resource carries their own last activity time');
truthy($pdOtherOwn['summary']['activities']!==$pdUnrelated['summary']['activities'],'two employees on the same track keep separate activity counts');
same(b2b_professional_development_insights($pdCtxLearnerA)['summary'],$pdUnrelated['summary'],'the first employee insights stay unchanged after another assignment');
b2b_professional_profile_update($pdCtxOwner,$lrOtherEmployeeMembership,['professional_track_id'=>$pdEmptyTrack['id']]);

// Tenant isolation: org B uses only its own track, catalog resource and events.
$pdCtxLearnerB=b2b_context_require(user_row($lrLearnerBId),$lrOrgBId);
$pdOwnB=b2b_professional_development_insights($pdCtxLearnerB);
same($pdOwnB['state'],'ready','org B employee with an active org B track resolves to ready');
same($pdOwnB['professional_track']['id'],$lcTrackB['id'],'org B insights carry only the org B track');
same(count($pdOwnB['resources']),1,'org B insights list only the org B catalog resource');
same($pdOwnB['resources'][0]['id'],(int)$lcSaleB['id'],'org B insights carry the org B sales resource id');
same($pdOwnB['resources'][0]['resource_type'],'project','org B resource is the linked project resource');
same($pdOwnB['resources'][0]['status'],'not_started','the org B project resource has no recorded progress');
same($pdOwnB['summary']['resources_total'],1,'org B total resource count excludes every org A resource');
same($pdOwnB['summary']['completed_resources'],0,'org B reports no completions borrowed from org A');
same($pdOwnB['summary']['in_progress_resources'],0,'org B reports no in-progress resource borrowed from org A');
same($pdOwnB['summary']['available_without_progress'],1,'org B reports its single resource as available without progress');
same($pdOwnB['summary']['gap_resources'],1,'org B gap is derived from its own one resource');
same($pdOwnB['summary']['progress_percent'],0.0,'org B reports a real zero completed percent from its own catalog');
same($pdOwnB['summary']['activities'],0,'org B insights count no org A course event on an unlinked course');
same($pdOwnB['summary']['completed_activities'],0,'org B insights count no org A completion');
same($pdOwnB['summary']['history_available'],false,'org B has no track-related history yet');
same($pdOwnB['recent_activities'],[],'org B history is empty and never includes org A events');
truthy(!in_array((int)$catCourse['id'],array_column($pdOwnB['resources'],'id'),true),'an org A catalog resource id never appears in org B insights');
truthy(!in_array((int)$catProject['id'],array_column($pdOwnB['resources'],'id'),true),'the org A project resource id never appears in org B insights');

$pdCtxAInB=b2b_context_require(user_row($lrLearnerAId),$lrOrgBId);
$pdAInB=b2b_professional_development_insights($pdCtxAInB);
same($pdAInB['state'],'no_profile','the same user in org B has no org A professional profile and resolves to no_profile');
same($pdAInB['professional_track'],null,'an org A track never appears for the same user in org B');
same($pdAInB['summary'],$pdEmptySummary,'a user without an org B profile reports a zeroed summary');
same($pdAInB['resources'],[],'a user without an org B profile lists no resources');
same($pdAInB['recent_activities'],[],'a user without an org B profile lists no history');
same(b2b_professional_development_insights($pdCtxLearnerA)['summary'],$pdUnrelated['summary'],'org A insights stay unchanged after reading org B');

// Role, status and permission separation holds across every read.
$pdAfterRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$lrOrgAId,$lrLearnerAMembership])->fetch();
same((int)$pdAfterRole['role_id'],(int)$pdBeforeRole['role_id'],'professional development insights never change the membership role');
same((string)$pdAfterRole['status'],(string)$pdBeforeRole['status'],'professional development insights never change the membership status');
same(b2b_context_require(user_row($lrLearnerAId),$lrOrgAId)['permissions'],$pdBeforePerms,'professional development insights never change effective permissions');
$pdLmBeforePerms=b2b_context_require(user_row($lrLmUserId),$lrOrgAId)['permissions'];
$pdLmBeforeRole=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND user_id=?',[$lrOrgAId,$lrLmUserId])->fetch();
b2b_professional_development_insights(b2b_context_require(user_row($lrLmUserId),$lrOrgAId));
same(b2b_context_require(user_row($lrLmUserId),$lrOrgAId)['permissions'],$pdLmBeforePerms,'a learning manager keeps the same permissions after insights');
same((array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND user_id=?',[$lrOrgAId,$lrLmUserId])->fetch(),$pdLmBeforeRole,'a learning manager membership row is unchanged by insights');

// API: the existing learning/me route carries professional development next to
// the untouched 07-F summary, timeline, courses, track and content payload.
$_SESSION=['uid'=>$lrLearnerAId];
[$pdStatus,$pdBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET');
same($pdStatus,200,'the employee reads professional development through the existing dashboard API');
truthy(isset($pdBody['data']['professional_development']),'the learning/me payload carries professional_development');
same($pdBody['data']['professional_development']['state'],'ready','the API professional development state is ready');
same($pdBody['data']['professional_development']['summary'],$pdUnrelated['summary'],'the API summary matches the service summary exactly');
same($pdBody['data']['professional_development']['resources'],$pdUnrelated['resources'],'the API resources match the service resources exactly');
same($pdBody['data']['professional_development']['recent_activities'],$pdUnrelated['recent_activities'],'the API history matches the service history exactly');
same($pdBody['data']['professional_development']['professional_track']['id'],$lcTrack['id'],'the API professional development carries the assigned track');
truthy(isset($pdBody['data']['summary'])&&isset($pdBody['data']['courses'])&&isset($pdBody['data']['activities']),'the existing dashboard summary, courses and timeline keys remain present');
same($pdBody['data']['content']['state'],'ready','the existing content state remains unchanged alongside insights');
same($pdBody['data']['professional_track']['id'],$lcTrack['id'],'the existing professional_track key remains unchanged alongside insights');
$_SESSION=['uid'=>$lrLearnerBId];
[$pdStatus,$pdBody]=api_call('api/b2b/organizations/'.$lrOrgBId.'/learning/me','GET');
same($pdStatus,200,'the org B employee reads the dashboard API with insights');
same($pdBody['data']['professional_development']['state'],'ready','org B API professional development is ready');
same(count($pdBody['data']['professional_development']['resources']),1,'org B API returns only its own single catalog resource');
same($pdBody['data']['professional_development']['summary']['activities'],0,'org B API reports no borrowed activity count');
$_SESSION=['uid'=>$lrOtherEmployeeId];
[$pdStatus,$pdBody]=api_call('api/b2b/organizations/'.$lrOrgAId.'/learning/me','GET');
same($pdStatus,200,'an employee on the empty track reads the dashboard API with insights');
same($pdBody['data']['professional_development']['state'],'empty_catalog','the API reports the honest empty_catalog state');
same($pdBody['data']['professional_development']['summary']['progress_percent'],null,'the API empty_catalog state reports no invented percentage');
same($pdBody['data']['professional_development']['resources'],[],'the API empty_catalog state returns no resources');
unset($_SESSION);
same(b2b_professional_development_insights($pdCtxLearnerA)['summary'],$pdUnrelated['summary'],'reading through the API writes no learning state');

// ---------------------------------------------------------------------------
echo "Task 07-H — employee-scoped professional tools and automations\n";

$hSessionBefore=$_SESSION ?? null;
$hOrgA=capacity_org_fixture('09129994001','h-tools-a',10,10);
$hOrgB=capacity_org_fixture('09129994002','h-tools-b',10,10);
$hOrgAId=(int)$hOrgA['id']; $hOrgBId=(int)$hOrgB['id'];
$hCtxOwnerA=$hOrgA['context']; $hCtxOwnerB=$hOrgB['context'];

$hTrackReady=b2b_professional_track_create($hCtxOwnerA,['name'=>'تخصص آماده','track_key'=>'h-ready']);
$hTrackEmpty=b2b_professional_track_create($hCtxOwnerA,['name'=>'تخصص خالی','track_key'=>'h-empty']);
$hTrackOther=b2b_professional_track_create($hCtxOwnerA,['name'=>'تخصص دیگر','track_key'=>'h-other']);
$hTrackArchived=b2b_professional_track_create($hCtxOwnerA,['name'=>'تخصص بایگانی','track_key'=>'h-archived']);
$hTrackB=b2b_professional_track_create($hCtxOwnerB,['name'=>'تخصص ب','track_key'=>'h-b']);

$hEmpReadyId=account('09129994003','کارمند آماده');
$hEmpNoProfileId=account('09129994004','کارمند بدون پروفایل');
$hEmpNoTrackId=account('09129994005','کارمند بدون تخصص');
$hEmpArchivedId=account('09129994006','کارمند تخصص بایگانی');
$hEmpEmptyId=account('09129994007','کارمند تخصص خالی');
$hEmpBId=account('09129994008','کارمند سازمان ب');

$hEmpReadyMembership=(int)capacity_invitation_accept($hOrgA,'employee',$hEmpReadyId)['membership']['id'];
$hEmpNoProfileMembership=(int)capacity_invitation_accept($hOrgA,'employee',$hEmpNoProfileId)['membership']['id'];
$hEmpNoTrackMembership=(int)capacity_invitation_accept($hOrgA,'employee',$hEmpNoTrackId)['membership']['id'];
$hEmpArchivedMembership=(int)capacity_invitation_accept($hOrgA,'employee',$hEmpArchivedId)['membership']['id'];
$hEmpEmptyMembership=(int)capacity_invitation_accept($hOrgA,'employee',$hEmpEmptyId)['membership']['id'];
$hEmpBMembership=(int)capacity_invitation_accept($hOrgB,'employee',$hEmpBId)['membership']['id'];

// Tools: two active on the ready track, one archived after linking, one
// active but unlinked, one linked to another active track, one belonging to
// org B, and one linked to the track that will later be archived.
$hTool1=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار مالی یک','description'=>'توضیح ابزار یک','category'=>'finance','tool_type'=>'software']);
$hTool2=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار مهندسی دو','category'=>'engineering','tool_type'=>'template']);
$hToolArchived=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار بایگانی','category'=>'hr','tool_type'=>'service']);
$hToolUnlinked=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار بی‌تخصص','category'=>'sales','tool_type'=>'software']);
$hToolOtherTrack=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار تخصص دیگر','category'=>'marketing','tool_type'=>'software']);
$hToolArchivedTrack=b2b_tool_create($hCtxOwnerA,['name'=>'ابزار تخصص بایگانی','category'=>'programming','tool_type'=>'integration']);
$hToolB=b2b_tool_create($hCtxOwnerB,['name'=>'ابزار سازمان ب','category'=>'finance','tool_type'=>'integration']);
b2b_tool_track_link($hCtxOwnerA,(int)$hTool1['id'],(int)$hTrackReady['id']);
b2b_tool_track_link($hCtxOwnerA,(int)$hTool2['id'],(int)$hTrackReady['id']);
b2b_tool_track_link($hCtxOwnerA,(int)$hToolArchived['id'],(int)$hTrackReady['id']);
b2b_tool_update($hCtxOwnerA,(int)$hToolArchived['id'],['status'=>'archived']);
b2b_tool_track_link($hCtxOwnerA,(int)$hToolOtherTrack['id'],(int)$hTrackOther['id']);
b2b_tool_track_link($hCtxOwnerA,(int)$hToolArchivedTrack['id'],(int)$hTrackArchived['id']);
b2b_tool_track_link($hCtxOwnerB,(int)$hToolB['id'],(int)$hTrackB['id']);

// Automations mirror the same fixture shape.
$hAuto1=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی گزارش','description'=>'توضیح خودکارسازی','category'=>'finance']);
$hAuto2=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی استخدام','category'=>'hr']);
$hAutoArchived=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی بایگانی','category'=>'sales']);
$hAutoUnlinked=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی بی‌تخصص','category'=>'marketing']);
$hAutoOtherTrack=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی تخصص دیگر','category'=>'engineering']);
$hAutoArchivedTrack=b2b_automation_create($hCtxOwnerA,['name'=>'خودکارسازی تخصص بایگانی','category'=>'programming']);
$hAutoB=b2b_automation_create($hCtxOwnerB,['name'=>'خودکارسازی سازمان ب','category'=>'finance']);
b2b_automation_track_link($hCtxOwnerA,(int)$hAuto1['id'],(int)$hTrackReady['id']);
b2b_automation_track_link($hCtxOwnerA,(int)$hAuto2['id'],(int)$hTrackReady['id']);
b2b_automation_track_link($hCtxOwnerA,(int)$hAutoArchived['id'],(int)$hTrackReady['id']);
b2b_automation_update($hCtxOwnerA,(int)$hAutoArchived['id'],['status'=>'archived']);
b2b_automation_track_link($hCtxOwnerA,(int)$hAutoOtherTrack['id'],(int)$hTrackOther['id']);
b2b_automation_track_link($hCtxOwnerA,(int)$hAutoArchivedTrack['id'],(int)$hTrackArchived['id']);
b2b_automation_track_link($hCtxOwnerB,(int)$hAutoB['id'],(int)$hTrackB['id']);

// Profiles: one per state. The empty track has no linked catalog entries at
// all; the archived track is archived only after its profile was assigned.
b2b_professional_profile_update($hCtxOwnerA,$hEmpReadyMembership,['professional_track_id'=>(int)$hTrackReady['id']]);
b2b_professional_profile_update($hCtxOwnerA,$hEmpNoTrackMembership,['job_title'=>'کارشناس']);
b2b_professional_profile_update($hCtxOwnerA,$hEmpArchivedMembership,['professional_track_id'=>(int)$hTrackArchived['id']]);
b2b_professional_profile_update($hCtxOwnerA,$hEmpEmptyMembership,['professional_track_id'=>(int)$hTrackEmpty['id']]);
b2b_professional_track_update($hCtxOwnerA,(int)$hTrackArchived['id'],['status'=>'archived']);
b2b_professional_profile_update($hCtxOwnerB,$hEmpBMembership,['professional_track_id'=>(int)$hTrackB['id']]);

$hCtxEmpReady=b2b_context_require(user_row($hEmpReadyId),$hOrgAId);
$hRoleBefore=(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$hOrgAId,$hEmpReadyMembership])->fetch();
$hPermBefore=$hCtxEmpReady['permissions'];
$hCountsBefore=[
    (int)q('SELECT COUNT(*) FROM organization_professional_tools')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_automations')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_tool_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_member_professional_profiles')->fetchColumn(),
];

// 1. Active tools: only active entries linked to the employee's active track,
// ordered by id and carrying only the informational fields.
$hToolsReady=b2b_employee_tools_resolve($hOrgAId,$hEmpReadyMembership);
same($hToolsReady['state'],'ready','the ready track resolves its active tools');
same(array_column($hToolsReady['items'],'id'),[(int)$hTool1['id'],(int)$hTool2['id']],'only active tools linked to the assigned active track are returned in id order');
same(array_keys($hToolsReady['items'][0]),['id','name','description','category','tool_type'],'the employee tool item exposes only the informational fields');
same($hToolsReady['items'][0]['description'],'توضیح ابزار یک','the employee tool item carries the real description');
same($hToolsReady['items'][1]['description'],null,'a tool without a description keeps an empty description');
same($hToolsReady['items'][1]['tool_type'],'template','the employee tool item carries the real tool type');
falsy(in_array((int)$hToolArchived['id'],array_column($hToolsReady['items'],'id'),true),'an archived tool linked to the track is excluded');
falsy(in_array((int)$hToolUnlinked['id'],array_column($hToolsReady['items'],'id'),true),'an active unlinked tool is excluded');
falsy(in_array((int)$hToolOtherTrack['id'],array_column($hToolsReady['items'],'id'),true),'a tool linked only to another active track is excluded');
falsy(in_array((int)$hToolArchivedTrack['id'],array_column($hToolsReady['items'],'id'),true),'a tool linked to the archived track is excluded');
falsy(in_array((int)$hToolB['id'],array_column($hToolsReady['items'],'id'),true),'a tool from another organization is never exposed');

// 2. Active automations: same restriction and informational shape.
$hAutosReady=b2b_employee_automations_resolve($hOrgAId,$hEmpReadyMembership);
same($hAutosReady['state'],'ready','the ready track resolves its active automations');
same(array_column($hAutosReady['items'],'id'),[(int)$hAuto1['id'],(int)$hAuto2['id']],'only active automations linked to the assigned active track are returned in id order');
same(array_keys($hAutosReady['items'][0]),['id','name','description','category'],'the employee automation item exposes only the informational fields');
same($hAutosReady['items'][0]['description'],'توضیح خودکارسازی','the employee automation item carries the real description');
same($hAutosReady['items'][1]['description'],null,'an automation without a description keeps an empty description');
falsy(in_array((int)$hAutoArchived['id'],array_column($hAutosReady['items'],'id'),true),'an archived automation linked to the track is excluded');
falsy(in_array((int)$hAutoUnlinked['id'],array_column($hAutosReady['items'],'id'),true),'an active unlinked automation is excluded');
falsy(in_array((int)$hAutoOtherTrack['id'],array_column($hAutosReady['items'],'id'),true),'an automation linked only to another active track is excluded');
falsy(in_array((int)$hAutoArchivedTrack['id'],array_column($hAutosReady['items'],'id'),true),'an automation linked to the archived track is excluded');
falsy(in_array((int)$hAutoB['id'],array_column($hAutosReady['items'],'id'),true),'an automation from another organization is never exposed');

// 3. States: missing profile, missing track, archived track, empty catalog.
same(b2b_employee_tools_resolve($hOrgAId,$hEmpNoProfileMembership),['state'=>'no_profile','items'=>[]],'a membership without a profile resolves no_profile with no tools');
same(b2b_employee_automations_resolve($hOrgAId,$hEmpNoProfileMembership),['state'=>'no_profile','items'=>[]],'a membership without a profile resolves no_profile with no automations');
same(b2b_employee_tools_resolve($hOrgAId,$hEmpNoTrackMembership),['state'=>'no_track','items'=>[]],'a profile without a track resolves no_track with no tools');
same(b2b_employee_automations_resolve($hOrgAId,$hEmpNoTrackMembership),['state'=>'no_track','items'=>[]],'a profile without a track resolves no_track with no automations');
same(b2b_employee_tools_resolve($hOrgAId,$hEmpArchivedMembership),['state'=>'track_archived','items'=>[]],'an archived track resolves track_archived with no tools even when active entries are linked');
same(b2b_employee_automations_resolve($hOrgAId,$hEmpArchivedMembership),['state'=>'track_archived','items'=>[]],'an archived track resolves track_archived with no automations even when active entries are linked');
same(b2b_employee_tools_resolve($hOrgAId,$hEmpEmptyMembership),['state'=>'empty_catalog','items'=>[]],'an active track with no linked tools resolves empty_catalog');
same(b2b_employee_automations_resolve($hOrgAId,$hEmpEmptyMembership),['state'=>'empty_catalog','items'=>[]],'an active track with no linked automations resolves empty_catalog');
same(b2b_employee_tools_resolve(0,0),['state'=>'no_track','items'=>[]],'an invalid organization and membership scope resolves nothing');

// 4. Tenant isolation: a membership id used under the wrong organization and
// an org B employee resolve only their own tenant.
same(b2b_employee_tools_resolve($hOrgBId,$hEmpReadyMembership),['state'=>'no_profile','items'=>[]],'an org A membership id resolves no_profile under org B');
same(b2b_employee_automations_resolve($hOrgBId,$hEmpReadyMembership),['state'=>'no_profile','items'=>[]],'an org A membership id resolves no_profile under org B for automations');
same(b2b_employee_tools_resolve($hOrgAId,$hEmpBMembership),['state'=>'no_profile','items'=>[]],'an org B membership id resolves no_profile under org A');
$hToolsB=b2b_employee_tools_resolve($hOrgBId,$hEmpBMembership);
same($hToolsB['state'],'ready','the org B employee resolves its own active track tools');
same(array_column($hToolsB['items'],'id'),[(int)$hToolB['id']],'the org B employee sees only the org B active tool');
$hAutosB=b2b_employee_automations_resolve($hOrgBId,$hEmpBMembership);
same($hAutosB['state'],'ready','the org B employee resolves its own active track automations');
same(array_column($hAutosB['items'],'id'),[(int)$hAutoB['id']],'the org B employee sees only the org B active automation');

// 5. Employee permissions: an employee without learning.manage reads its own
// lists, and reading never writes roles, permissions, memberships or catalogs.
falsy(in_array('learning.manage',$hPermBefore,true),'the employee role has no learning.manage permission');
$_SESSION=['uid'=>$hEmpReadyId];
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET');
same($hStatus,200,'the employee reads tools and automations through the existing learning/me API');
same($hBody['data']['tools']['state'],'ready','the API payload carries the resolved tools state');
same(array_column($hBody['data']['tools']['items'],'id'),[(int)$hTool1['id'],(int)$hTool2['id']],'the API payload carries only the employee own active tools');
same($hBody['data']['automations']['state'],'ready','the API payload carries the resolved automations state');
same(array_column($hBody['data']['automations']['items'],'id'),[(int)$hAuto1['id'],(int)$hAuto2['id']],'the API payload carries only the employee own active automations');
truthy(isset($hBody['data']['summary'],$hBody['data']['courses'],$hBody['data']['activities'],$hBody['data']['content'],$hBody['data']['professional_development'],$hBody['data']['professional_track']),'existing learning/me payload keys remain present alongside tools and automations');
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET',[],['membership_id'=>(string)$hEmpEmptyMembership,'track_id'=>(string)$hTrackEmpty['id'],'organization_id'=>(string)$hOrgBId]);
same($hStatus,200,'a request with extra client-supplied ids is still served from the validated context');
same(array_column($hBody['data']['tools']['items'],'id'),[(int)$hTool1['id'],(int)$hTool2['id']],'client-supplied membership, track and organization ids are ignored for tools');
same(array_column($hBody['data']['automations']['items'],'id'),[(int)$hAuto1['id'],(int)$hAuto2['id']],'client-supplied membership, track and organization ids are ignored for automations');

// API states in both branches.
$_SESSION=['uid'=>$hEmpNoProfileId];
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET');
same($hStatus,200,'an employee without a profile still reads the learning/me API');
same($hBody['data']['tools']['state'],'no_profile','the API reports no_profile for tools');
same($hBody['data']['tools']['items'],[],'the no_profile API state returns no tools');
same($hBody['data']['automations']['state'],'no_profile','the API reports no_profile for automations');
$_SESSION=['uid'=>$hEmpArchivedId];
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET');
same($hStatus,200,'an employee on an archived track still reads the learning/me API');
same($hBody['data']['tools']['state'],'track_archived','the API reports track_archived for tools');
same($hBody['data']['tools']['items'],[],'the track_archived API state returns no tools');
same($hBody['data']['automations']['state'],'track_archived','the API reports track_archived for automations');
same($hBody['data']['automations']['items'],[],'the track_archived API state returns no automations');
$_SESSION=['uid'=>$hEmpEmptyId];
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET');
same($hStatus,200,'an employee on an active empty track still reads the learning/me API');
same($hBody['data']['tools']['state'],'empty_catalog','the API reports empty_catalog for tools');
same($hBody['data']['tools']['items'],[],'the empty_catalog API state returns no tools');
same($hBody['data']['automations']['state'],'empty_catalog','the API reports empty_catalog for automations');
same($hBody['data']['automations']['items'],[],'the empty_catalog API state returns no automations');
$_SESSION=['uid'=>$hEmpBId];
[$hStatus,$hBody]=api_call('api/b2b/organizations/'.$hOrgBId.'/learning/me','GET');
same($hStatus,200,'the org B employee reads the learning/me API');
same(array_column($hBody['data']['tools']['items'],'id'),[(int)$hToolB['id']],'the org B API payload carries only its own tool');
same(array_column($hBody['data']['automations']['items'],'id'),[(int)$hAutoB['id']],'the org B API payload carries only its own automation');
unset($_SESSION);
$_SESSION=['uid'=>$hEmpBId];
expect_b2b_error(fn()=>api_call('api/b2b/organizations/'.$hOrgAId.'/learning/me','GET'),404,'organization_not_found','an org B employee cannot read org A tools and automations through the org A path');
unset($_SESSION);
if ($hSessionBefore===null) unset($_SESSION); else $_SESSION=$hSessionBefore;

// 6. Read-only guarantee.
same($hRoleBefore,(array)q('SELECT role_id,status FROM organization_memberships WHERE organization_id=? AND id=?',[$hOrgAId,$hEmpReadyMembership])->fetch(),'reading tools and automations leaves the membership role and status unchanged');
same($hPermBefore,b2b_context_require(user_row($hEmpReadyId),$hOrgAId)['permissions'],'reading tools and automations leaves the employee permissions unchanged');
same($hCountsBefore,[
    (int)q('SELECT COUNT(*) FROM organization_professional_tools')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_automations')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_tool_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_automation_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_professional_tracks')->fetchColumn(),
    (int)q('SELECT COUNT(*) FROM organization_member_professional_profiles')->fetchColumn(),
],'reading tools and automations writes no catalog, link, track or profile row');

echo "\nB2B BACKEND SUITE PASSED\n";
