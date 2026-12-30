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

echo "\nB2B BACKEND SUITE PASSED\n";
