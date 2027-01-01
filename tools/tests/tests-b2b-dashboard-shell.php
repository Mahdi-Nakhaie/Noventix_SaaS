<?php
declare(strict_types=1);

/* Acceptance checks for the B2B organization panel shell — Task 07-B.
 *
 * The shell is rendered from its real view (no browser, no HTTP). Access is
 * decided by b2b_context_require(): an outsider gets the same 404 as an id
 * that does not exist, an inactive membership gets 403, and a suspended or
 * closed organization renders read-only. The shell prints only facts from the
 * validated context, carries its own head (no student panel assets), and
 * every CSS value in b2b-panel.css is an existing design-system token.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('B2B_SHELL_DB') ?: '/tmp/nv-b2b-dashboard-shell/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/b2b_dashboard_views.php';
require_once ROOT.'/src/b2b_learning_report.php';

$pass=0; $fail=0;
// Keep test progress out of the response stream: header() calls in the views
// must not see prior test output and pollute the rendered document buffer.
ob_start();
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); try { $fn(); } finally { $out=(string)ob_get_clean(); } return $out; }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));
$GLOBALS['me']=null;
$GLOBALS['path']='';
$_SESSION=[];

function shell_user(string $name,string $phone): array {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,'student']);
    return q('SELECT * FROM users WHERE id=?',[(int)db()->lastInsertId()])->fetch(PDO::FETCH_ASSOC);
}
function shell_org(string $name,string $slug,string $status,int $ownerId): int {
    q('INSERT INTO organizations(name,slug,status,owner_user_id) VALUES (?,?,?,?)',[$name,$slug,$status,$ownerId]);
    return (int)db()->lastInsertId();
}
function shell_role(int $orgId,string $key,string $title): int {
    q('INSERT INTO organization_roles(organization_id,role_key,title) VALUES (?,?,?)',[$orgId,$key,$title]);
    return (int)db()->lastInsertId();
}
function shell_membership(int $orgId,int $userId,int $roleId,string $status): int {
    q('INSERT INTO organization_memberships(organization_id,user_id,role_id,status,joined_at) VALUES (?,?,?,?,?)',[$orgId,$userId,$roleId,$status,$status==='invited'?null:'2026-01-01 00:00:00']);
    return (int)db()->lastInsertId();
}
function expect_b2b(callable $fn,int $status,string $code,string $what): void {
    try { $fn(); } catch (B2BError $e) {
        ok($e->status===$status && $e->errorCode===$code,$what.' ('.$status.' '.$code.')');
        return;
    }
    ok(false,$what.': expected B2BError');
}

$owner=shell_user('مریم احمدی','09120000001');
$outsider=shell_user('کاربر بیگانه','09120000002');
$pendingUser=shell_user('کاربر معلق','09120000003');
$orgId=shell_org('شرکت نمونه نوآور','sample-org','active',(int)$owner['id']);
$roleId=shell_role($orgId,'owner','مالک سازمان');
shell_membership($orgId,(int)$owner['id'],$roleId,'active');
shell_membership($orgId,(int)$pendingUser['id'],$roleId,'suspended');

$otherOrgId=shell_org('سازمان دوم','second-org','active',(int)$outsider['id']);
$otherRoleId=shell_role($otherOrgId,'owner','مالک سازمان');
shell_membership($otherOrgId,(int)$outsider['id'],$otherRoleId,'active');

$suspendedOrgId=shell_org('سازمان معلق','suspended-org','suspended',(int)$owner['id']);
$suspendedRoleId=shell_role($suspendedOrgId,'owner','مالک سازمان');
shell_membership($suspendedOrgId,(int)$owner['id'],$suspendedRoleId,'active');

$closedOrgId=shell_org('سازمان بسته','closed-org','closed',(int)$owner['id']);
$closedRoleId=shell_role($closedOrgId,'owner','مالک سازمان');
shell_membership($closedOrgId,(int)$owner['id'],$closedRoleId,'active');

echo "\nthe route is wired with the shared auth and context guards\n";
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
$view=(string)file_get_contents(ROOT.'/src/b2b_dashboard_views.php');
ok(strpos($app,"require_once __DIR__.'/b2b_dashboard_views.php';")!==false,'app.php loads the B2B dashboard view');
$routePos=strpos($router,"preg_match('~^org/([1-9][0-9]*)$~D',\$path,\$orgMatch)");
ok($routePos!==false,'the /org/{organization_id} route exists');
$block=substr($router,(int)$routePos,900);
ok($routePos<strrpos($router,'page_not_found();'),'the route is matched before the dispatcher falls through to 404');
ok(strpos($block,'$u=require_user();')!==false,'the route authenticates with require_user()');
ok(strpos($block,'b2b_context_require($u,(int)$orgMatch[1])')!==false,'the route validates membership with b2b_context_require()');
ok(strpos($block,'$_SESSION')===false,'the route never trusts a session value for organization access');
ok(strpos($block,'page_org_dashboard($context,$u)')!==false,'the route renders the shell with the validated context');
$viewCode=(string)preg_replace('~/\*.*?\*/~s','',$view);
ok(strpos($viewCode,'head_page(')===false,'the shell does not reuse the student head_page() document');
ok(strpos($router,"if (\$path==='dashboard' || str_starts_with(\$path,'dashboard/'))")!==false,'the student dashboard route block is untouched');

echo "\ncontext access and tenant isolation\n";
$ownerCtx=b2b_context_require($owner,$orgId);
ok((int)$ownerCtx['organization_id']===$orgId && $ownerCtx['organization']['name']==='شرکت نمونه نوآور','an active member gets the organization context');
expect_b2b(static fn()=>b2b_context_require($outsider,$orgId),404,'organization_not_found','a member of another organization is denied');
expect_b2b(static fn()=>b2b_context_require($owner,999999),404,'organization_not_found','an unknown organization is denied');
$outsiderUnknown=null; $outsiderForeign=null;
try { b2b_context_require($outsider,999999); } catch (B2BError $e) { $outsiderUnknown=$e->getMessage(); }
try { b2b_context_require($outsider,$orgId); } catch (B2BError $e) { $outsiderForeign=$e->getMessage(); }
ok($outsiderUnknown!==null && $outsiderUnknown===$outsiderForeign,'foreign and non-existent organizations are indistinguishable');
expect_b2b(static fn()=>b2b_context_require($pendingUser,$orgId),403,'membership_inactive','an inactive membership is denied');
expect_b2b(static fn()=>b2b_context_require(['id'=>0],$orgId),401,'auth_required','a request without a user is refused by the context');
$suspendedCtx=b2b_context_require($owner,$suspendedOrgId);
$closedCtx=b2b_context_require($owner,$closedOrgId);
$writableOk=true;
try { b2b_context_require_writable($ownerCtx); } catch (B2BError $e) { $writableOk=false; }
ok($writableOk,'an active organization is writable');
expect_b2b(static fn()=>b2b_context_require_writable($suspendedCtx),409,'organization_not_writable','a suspended organization refuses mutations');
expect_b2b(static fn()=>b2b_context_require_writable($closedCtx),409,'organization_not_writable','a closed organization refuses mutations');

echo "\nthe shell renders real data from the validated context\n";
$html=render(static fn()=>page_org_dashboard($ownerCtx,$owner));
ok(str_starts_with($html,'<!doctype html>') && str_contains($html,'<html lang="fa" dir="rtl"'),'a standalone RTL Persian document');
ok(substr_count($html,'<h1')===1 && str_contains($html,'<h1 class="b2b-topbar__title">نمای کلی سازمان</h1>'),'the current page title is the single h1');
ok(str_contains($html,'شرکت نمونه نوآور'),'the organization name is shown');
ok(str_contains($html,'مریم احمدی'),'the logged-in user name is shown');
ok(str_contains($html,'مالک سازمان'),'the organization role title is shown');
ok(str_contains($html,'name="robots" content="noindex,nofollow"'),'the panel is marked noindex');
ok(str_contains($html,'href="/org/'.$orgId.'"'),'the sidebar links to the organization overview');
ok(str_contains($html,'href="/dashboard"'),'the sidebar links back to the personal panel');
ok(str_contains($html,'aria-current="page"'),'the current overview link is marked');
ok(str_contains($html,'lang="en" dir="ltr">Noventix<'),'the Noventix brand is present');
ok(str_contains($html,'<form action="/logout" method="post"'),'logout posts to the shared logout handler');
ok(preg_match('~<form action="/logout" method="post" class="[^"]*"><input type="hidden" name="csrf" value="[^"]+">~',$html)===1,'logout carries the CSRF token');
ok(str_contains($html,'/assets/typography.css?v=') && str_contains($html,'/assets/design-system.css?v=') && str_contains($html,'/assets/b2b-panel.css?v='),'the B2B head loads the design system and its own stylesheet');
ok(str_contains($html,'/assets/b2b-panel.js?v='),'the shell loads its own script');
ok(strpos($html,'/assets/panel.css')===false && strpos($html,'/assets/panel.js')===false && strpos($html,'/assets/admin')===false,'no student-panel or admin-console assets leak in');
ok(str_contains($html,'data-b2b-drawer-toggle') && str_contains($html,'aria-controls="b2b-sidebar"'),'the mobile drawer toggle is wired to the sidebar');
ok(str_contains($html,'nv-alert--warning')===false,'an active organization shows no read-only warning');

echo "\nsuspended and closed organizations are read-only\n";
foreach ([['معلق',$suspendedCtx],['بسته',$closedCtx]] as [$label,$ctx]) {
    $ro=render(static fn()=>page_org_dashboard($ctx,$owner));
    ok(str_contains($ro,'nv-alert--warning') && str_contains($ro,'سازمان در وضعیت فعلی قابل تغییر نیست'),$label.' organization shows the read-only notice');
    ok(substr_count($ro,'<form ')==2 && substr_count($ro,'action="/logout"')===2,$label.' organization offers only the logout form');
}

echo "\nvalues are escaped and nothing leaks between tenants\n";
q('UPDATE organizations SET name=? WHERE id=?',['<script>alert(1)</script>',$orgId]);
q('UPDATE organization_roles SET title=? WHERE id=?',['<img src=x onerror=alert(1)>',$roleId]);
q('UPDATE users SET name=? WHERE id=?',['<b>مریم</b>',(int)$owner['id']]);
$ownerEsc=b2b_context_require($owner,$orgId);
$esc=render(static fn()=>page_org_dashboard($ownerEsc,$owner));
ok(strpos($esc,'<script>alert(1)</script>')===false && str_contains($esc,'&lt;script&gt;alert(1)&lt;/script&gt;'),'the organization name is HTML-escaped');
ok(strpos($esc,'<img src=x onerror')===false,'the role title is HTML-escaped');
ok(strpos($esc,'<b>مریم</b>')===false,'the user name is HTML-escaped');
$_SESSION['organization_id']=$otherOrgId;
$still=render(static fn()=>page_org_dashboard($ownerCtx,$owner));
ok(str_contains($still,'شرکت نمونه نوآور') && strpos($still,'سازمان دوم')===false,'a session organization value is ignored by the shell');
unset($_SESSION['organization_id']);

echo "\nerror pages reveal nothing about other tenants\n";
$err404=render(static fn()=>page_org_panel_error(404,'سازمان پیدا نشد.'));
ok(str_contains($err404,'سازمان پیدا نشد') && str_contains($err404,'noindex,nofollow'),'the 404 page is noindex and carries the neutral message');
ok(strpos($err404,'شرکت نمونه نوآور')===false && strpos($err404,'/org/')===false,'the 404 page names no organization and links to no organization');
ok(str_contains($err404,'/assets/b2b-panel.css?v=') && strpos($err404,'/assets/panel.css')===false && strpos($err404,'/assets/admin')===false,'the error page uses the B2B stylesheet only');
$err403=render(static fn()=>page_org_panel_error(403,'عضویت شما در این سازمان فعال نیست.'));
ok(str_contains($err403,'عضویت شما در این سازمان فعال نیست.'),'the 403 page states the membership problem');
$err401=render(static fn()=>page_org_panel_error(401,'برای استفاده از این بخش وارد حساب خود شوید.'));
ok(str_contains($err401,'href="/login"'),'the 401 page offers the login link');

echo "\nb2b-panel.css is scoped and uses only existing tokens\n";
$css=(string)file_get_contents(ROOT.'/public/assets/b2b-panel.css');
$ds=(string)file_get_contents(ROOT.'/public/assets/design-system.css');
$ty=(string)file_get_contents(ROOT.'/public/assets/typography.css');
$tokens=array_unique(array_merge(
    array_map(static fn($m)=>$m,(array)preg_match_all('/--[a-z0-9-]+(?=\s*:)/i',$ds,$mm)?$mm[0]:[]),
    array_map(static fn($m)=>$m,(array)preg_match_all('/--[a-z0-9-]+(?=\s*:)/i',$ty,$tm)?$tm[0]:[])
));
ok(strpos($css,':root')===false,'the B2B stylesheet declares no new root tokens');
ok(strpos($css,'!important')===false,'the B2B stylesheet uses no !important');
preg_match_all('/var\((--[a-z0-9-]+)/i',$css,$uses);
$missing=array_values(array_diff(array_unique($uses[1]),$tokens));
ok($missing===[],'every token referenced by b2b-panel.css is defined ('.implode(', ',array_slice($missing,0,5)).')');
preg_match_all('/(^|\})([^{}]+)\{/',preg_replace('~/\*.*?\*/~s','',$css),$rules);
$badSel=[];
foreach ($rules[2] as $sel) {
    foreach (explode(',',$sel) as $one) {
        $one=trim($one);
        if ($one==='') continue;
        if (!preg_match('~^(\.b2b|html:has\(body\.b2b\)|html\.no-js \.b2b|body\.b2b|\.nv-|@)~',$one)) $badSel[]=$one;
    }
}
ok($badSel===[],'every selector is scoped to the B2B shell ('.implode(', ',array_slice($badSel,0,3)).')');
ok(str_contains($css,'@media (max-width:767.98px)'),'the mobile breakpoint matches the design system');
ok(str_contains($css,'overflow-x:clip'),'horizontal overflow is clipped');
$cssNoComments=(string)preg_replace('~/\*.*?\*/~s','',$css);
ok(!preg_match('~(?<![^}])\.nv-(btn|card|alert|badge)\{~',$cssNoComments),'the B2B stylesheet does not redefine design-system components');

echo "\nb2b-panel.js is independent and degrades safely\n";
$js=(string)file_get_contents(ROOT.'/public/assets/b2b-panel.js');
$jsCode=(string)preg_replace('~/\*.*?\*/~s',"",(string)preg_replace('~//[^\n]*~','',$js));
ok(strpos($jsCode,'panel.js')===false && strpos($jsCode,'admin.js')===false,'the script does not depend on the student or admin script');
ok(strpos($js,'b2b-nav-open')!==false && strpos($js,'Escape')!==false,'the drawer and Escape handling live here');
ok(substr_count($js,'{')===substr_count($js,'}') && substr_count($js,'(')===substr_count($js,')'),'the script has balanced braces and parentheses');

echo "\nTask 07-C — organization overview dashboard\n";
function dash_grant(int $orgId,int $roleId,array $permissions): void {
    foreach ($permissions as $permission) {
        q('INSERT OR IGNORE INTO organization_role_permissions(organization_id,role_id,permission_key) VALUES (?,?,?)',[$orgId,$roleId,$permission]);
    }
}
function dash_subscription(int $orgId,string $planKey,string $status,string $startsAt,?string $expiresAt,int $employees,int $managers,int $storageBytes,int $codeLimit,int $autoRenew): int {
    q('INSERT INTO organization_subscriptions(organization_id,plan_key,status,starts_at,expires_at,auto_renew,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$orgId,$planKey,$status,$startsAt,$expiresAt,$autoRenew,$employees,$managers,$storageBytes,$codeLimit,180]);
    return (int)db()->lastInsertId();
}
foreach (['organization.view','members.view','billing.view','teams.view'] as $permission) {
    q('INSERT OR IGNORE INTO organization_permissions(permission_key,title) VALUES (?,?)',[$permission,$permission]);
}
q("INSERT OR IGNORE INTO organization_plans(plan_key,title,description,employee_capacity,manager_capacity,storage_bytes,code_execution_limit,code_execution_window_minutes,active,sort_order) VALUES ('pro','Pro','',NULL,NULL,NULL,0,180,1,1)");

$dashOwner=shell_user('هدی رضایی','09121110001');
$dashAdmin=shell_user('سعید کریمی','09121110002');
$dashLm=shell_user('نگار موسوی','09121110003');
$dashEmp1=shell_user('علی نوری','09121110004');
$dashEmp2=shell_user('زهرا شریفی','09121110005');
$dashInvited=shell_user('حسین امیدی','09121110006');
$dashCustom=shell_user('بیننده سفارشی','09121110007');
$dashNoOrgView=shell_user('مدیر بدون نمای سازمان','09121110008');

$dashOrg=shell_org('شرکت آزمایشی آلفا','dash-alpha','active',(int)$dashOwner['id']);
q('UPDATE organizations SET legal_name=?,contact_email=?,contact_phone=?,created_at=? WHERE id=?',
    ['شرکت آزمایشی آلفا سهامی خاص','info@alpha.example','021-55550000','2020-01-05 10:00:00',$dashOrg]);
$dashOwnerRole=shell_role($dashOrg,'owner','مالک آلفا');
$dashAdminRole=shell_role($dashOrg,'admin','مدیر سازمان');
$dashLmRole=shell_role($dashOrg,'learning_manager','مدیر آموزشی');
$dashEmpRole=shell_role($dashOrg,'employee','کارمند');
$dashCustomRole=shell_role($dashOrg,'custom_viewer','بیننده سفارشی');
$dashNoOrgRole=shell_role($dashOrg,'billing_only','مسئول مالی');
dash_grant($dashOrg,$dashOwnerRole,['organization.view','members.view','billing.view']);
dash_grant($dashOrg,$dashAdminRole,['organization.view','members.view','billing.view','teams.view']);
dash_grant($dashOrg,$dashLmRole,['organization.view','members.view','teams.view']);
dash_grant($dashOrg,$dashEmpRole,['organization.view','teams.view']);
dash_grant($dashOrg,$dashCustomRole,['organization.view']);
dash_grant($dashOrg,$dashNoOrgRole,['members.view','billing.view']);
shell_membership($dashOrg,(int)$dashOwner['id'],$dashOwnerRole,'active');
shell_membership($dashOrg,(int)$dashAdmin['id'],$dashAdminRole,'active');
shell_membership($dashOrg,(int)$dashLm['id'],$dashLmRole,'active');
shell_membership($dashOrg,(int)$dashEmp1['id'],$dashEmpRole,'active');
shell_membership($dashOrg,(int)$dashEmp2['id'],$dashEmpRole,'active');
shell_membership($dashOrg,(int)$dashInvited['id'],$dashEmpRole,'invited');
shell_membership($dashOrg,(int)$dashCustom['id'],$dashCustomRole,'active');
shell_membership($dashOrg,(int)$dashNoOrgView['id'],$dashNoOrgRole,'active');
dash_subscription($dashOrg,'pro','active','2020-01-01 00:00:00','2035-01-01 00:00:00',3,1,2*1073741824,2000,1);

$dashNullOrg=shell_org('سازمان بدون تاریخ پایان','dash-null','active',(int)$dashOwner['id']);
$dashNullRole=shell_role($dashNullOrg,'owner','مالک بدون پایان');
dash_grant($dashNullOrg,$dashNullRole,['organization.view','members.view','billing.view']);
shell_membership($dashNullOrg,(int)$dashOwner['id'],$dashNullRole,'active');
dash_subscription($dashNullOrg,'pro','active','2020-05-05 00:00:00',null,5,2,1048576,50,0);

$dashNoSubOrg=shell_org('سازمان بدون اشتراک','dash-nosub','active',(int)$dashOwner['id']);
$dashNoSubRole=shell_role($dashNoSubOrg,'owner','مالک بدون اشتراک');
dash_grant($dashNoSubOrg,$dashNoSubRole,['organization.view','members.view','billing.view']);
shell_membership($dashNoSubOrg,(int)$dashOwner['id'],$dashNoSubRole,'active');

$dashOwnerCtx=b2b_context_require($dashOwner,$dashOrg);
$dashHtml=render(static fn()=>page_org_dashboard($dashOwnerCtx,$dashOwner));
ok(str_contains($dashHtml,'نام سازمان') && str_contains($dashHtml,'شرکت آزمایشی آلفا'),'the overview prints the real organization name');
ok(str_contains($dashHtml,'<dt>وضعیت سازمان</dt>') && str_contains($dashHtml,'nv-badge--success"><span class="nv-badge__dot" aria-hidden="true"></span>فعال'),'the organization status is shown');
ok(str_contains($dashHtml,'نام حقوقی') && str_contains($dashHtml,'شرکت آزمایشی آلفا سهامی خاص'),'the legal name is shown when present');
ok(str_contains($dashHtml,'info@alpha.example') && str_contains($dashHtml,'021-55550000'),'contact details are shown when present');
ok(str_contains($dashHtml,'تاریخ ایجاد سازمان') && str_contains($dashHtml,h(jdate('2020-01-05 10:00:00'))),'the organization creation date is shown');
ok(str_contains($dashHtml,'نقش شما') && str_contains($dashHtml,'مالک آلفا'),'the current user role is shown');
ok(str_contains($dashHtml,'کاربر واردشده') && str_contains($dashHtml,'هدی رضایی'),'the current user name is shown');
ok(str_contains($dashHtml,'<span class="nv-metric__label">اعضای فعال</span><span class="nv-metric__value">'.h(fa(7)).'</span>'),'active member count includes every active membership');
ok(str_contains($dashHtml,'<span class="nv-metric__label">کارمندان فعال</span><span class="nv-metric__value">'.h(fa(2)).'</span>'),'employee usage counts only the employee bucket');
ok(str_contains($dashHtml,'<span class="nv-metric__label">مدیران فعال</span><span class="nv-metric__value">'.h(fa(2)).'</span>'),'manager usage counts admin and learning_manager memberships');
ok(str_contains($dashHtml,'<dt>ظرفیت مجاز اعضا (کارمندان و مدیران)</dt><dd>'.h(fa(4)).'</dd>'),'total allowed capacity is employee plus manager capacity');
ok(str_contains($dashHtml,'<dt>ظرفیت باقی‌ماندهٔ اعضا</dt><dd>تکمیل‌شده</dd>'),'a full total capacity reports completed');
ok(str_contains($dashHtml,'<dt>ظرفیت مجاز کارمندان</dt><dd>'.h(fa(3)).'</dd>') && str_contains($dashHtml,'<dt>ظرفیت باقی‌ماندهٔ کارمندان</dt><dd>'.h(fa(1).' نفر').'</dd>'),'employee capacity and remaining capacity are exact');
ok(str_contains($dashHtml,'<dt>ظرفیت مجاز مدیران</dt><dd>'.h(fa(1)).'</dd>') && str_contains($dashHtml,'<dt>ظرفیت باقی‌ماندهٔ مدیران</dt><dd>بیش از ظرفیت ثبت‌شده</dd>'),'manager over-capacity is reported without a negative number');
ok(str_contains($dashHtml,'مصرف فعلی اعضا از ظرفیت ثبت‌شده در اشتراک بیشتر است.'),'over-capacity shows an informational notice');
ok(str_contains($dashHtml,'نقش مالک و نقش‌های سفارشی در ظرفیت کارمندان و مدیران شمرده نمی‌شوند.'),'the capacity hint explains which roles are excluded');
ok(str_contains($dashHtml,'<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-members-title">اعضای سازمان</h2>'),'the members section is rendered for members.view');
ok(str_contains($dashHtml,'<div class="b2b-overview__head"><h2 class="b2b-overview__title" id="b2b-subscription-title">اشتراک سازمان</h2>'),'the subscription section is rendered for billing.view');
ok(str_contains($dashHtml,'<dt>پلن فعال</dt><dd><span class="nv-badge nv-badge--brand">پرو</span></dd>'),'the active plan uses its Persian product name');
ok(str_contains($dashHtml,'<dt>وضعیت اشتراک</dt><dd><span class="nv-badge nv-badge--success">فعال</span></dd>'),'the subscription status is labelled and toned');
ok(str_contains($dashHtml,'<dt>تاریخ شروع</dt><dd>'.h(jdate('2020-01-01 00:00:00')).'</dd>'),'the subscription start date is formatted in Jalali');
ok(str_contains($dashHtml,'<dt>تاریخ پایان</dt><dd>'.h(jdate('2035-01-01 00:00:00')).'</dd>'),'the subscription end date is formatted in Jalali');
ok(str_contains($dashHtml,'<dt>ظرفیت کارمندان</dt><dd>'.h(fa(3)).'</dd>') && str_contains($dashHtml,'<dt>ظرفیت مدیران</dt><dd>'.h(fa(1)).'</dd>'),'subscription capacities are printed from the subscription row');
ok(str_contains($dashHtml,'<dt>فضای ذخیره‌سازی</dt><dd>'.h(b2b_price_bytes_to_size(2*1073741824)).'</dd>'),'subscription storage is formatted from bytes');
ok(str_contains($dashHtml,'<dt>سقف اجرای کد</dt><dd>'.h(b2b_price_count(2000).' در هر '.b2b_price_window(180)).'</dd>'),'the code execution ceiling and window are shown');
ok(str_contains($dashHtml,'<dt>تمدید خودکار</dt><dd>فعال</dd>'),'auto-renew reflects the stored flag');
ok(substr_count($dashHtml,'<form ')==2 && substr_count($dashHtml,'action="/logout"')===2,'the overview adds no forms beyond the shell logout');
ok(strpos($dashHtml,'سازمان بدون تاریخ پایان')===false && strpos($dashHtml,'سازمان بدون اشتراک')===false,'another tenant organization never appears');

echo "\nTask 07-C — permission-gated sections\n";
$dashAdminCtx=b2b_context_require($dashAdmin,$dashOrg);
$dashAdminHtml=render(static fn()=>page_org_dashboard($dashAdminCtx,$dashAdmin));
ok(str_contains($dashAdminHtml,'id="b2b-members-title"') && str_contains($dashAdminHtml,'id="b2b-subscription-title"'),'an admin sees both members and subscription overviews');
$dashLmCtx=b2b_context_require($dashLm,$dashOrg);
$dashLmHtml=render(static fn()=>page_org_dashboard($dashLmCtx,$dashLm));
ok(str_contains($dashLmHtml,'id="b2b-members-title"'),'a learning manager sees the members overview');
ok(strpos($dashLmHtml,'id="b2b-subscription-title"')===false && strpos($dashLmHtml,'اشتراک سازمان')===false && strpos($dashLmHtml,'پلن فعال')===false,'a learning manager without billing.view gets no subscription section at all');
$dashEmpCtx=b2b_context_require($dashEmp1,$dashOrg);
$dashEmpHtml=render(static fn()=>page_org_dashboard($dashEmpCtx,$dashEmp1));
ok(str_contains($dashEmpHtml,'نام حقوقی') && str_contains($dashEmpHtml,'کارمند'),'an employee still sees the base organization facts and their role');
ok(strpos($dashEmpHtml,'id="b2b-members-title"')===false && strpos($dashEmpHtml,'id="b2b-subscription-title"')===false,'an employee without management permissions gets neither management section');
ok(strpos($dashEmpHtml,'ظرفیت مجاز')===false && strpos($dashEmpHtml,'پلن فعال')===false,'no member capacity or subscription values leak to an employee');
$dashCustomCtx=b2b_context_require($dashCustom,$dashOrg);
$dashCustomHtml=render(static fn()=>page_org_dashboard($dashCustomCtx,$dashCustom));
ok(strpos($dashCustomHtml,'id="b2b-members-title"')===false && strpos($dashCustomHtml,'id="b2b-subscription-title"')===false,'a custom role with only organization.view gets no management sections');
$dashNoOrgCtx=b2b_context_require($dashNoOrgView,$dashOrg);
$dashNoOrgHtml=render(static fn()=>page_org_dashboard($dashNoOrgCtx,$dashNoOrgView));
ok(str_contains($dashNoOrgHtml,'اطلاعات سازمان') && str_contains($dashNoOrgHtml,'شما دسترسی مشاهدهٔ اطلاعات این سازمان را ندارید.'),'a role without organization.view gets a generic no-access empty state');
ok(strpos($dashNoOrgHtml,'نام حقوقی')===false && strpos($dashNoOrgHtml,'info@alpha.example')===false && strpos($dashNoOrgHtml,'021-55550000')===false,'base organization facts are not printed without organization.view');
ok(str_contains($dashNoOrgHtml,'id="b2b-members-title"') && str_contains($dashNoOrgHtml,'id="b2b-subscription-title"'),'a role that only has members.view and billing.view still sees those authorized sections');
expect_b2b(static fn()=>b2b_membership_active_count($dashEmpCtx),403,'forbidden','the active member count service enforces members.view');
ok(b2b_membership_active_count($dashNoOrgCtx)===7,'the active member count service serves a context that holds members.view even without organization.view');
expect_b2b(static fn()=>b2b_membership_active_count($dashCustomCtx),403,'forbidden','the active member count service refuses a context without members.view');

echo "\nTask 07-C — empty and open-ended subscription states\n";
$dashNullCtx=b2b_context_require($dashOwner,$dashNullOrg);
$dashNullHtml=render(static fn()=>page_org_dashboard($dashNullCtx,$dashOwner));
ok(str_contains($dashNullHtml,'<dt>تاریخ پایان</dt><dd>بدون تاریخ پایان</dd>'),'a null expiry renders as an open-ended subscription');
ok(str_contains($dashNullHtml,'<dt>تاریخ شروع</dt><dd>'.h(jdate('2020-05-05 00:00:00')).'</dd>'),'an open-ended subscription still shows its start date');
ok(str_contains($dashNullHtml,'<dt>تمدید خودکار</dt><dd>غیرفعال</dd>'),'auto-renew off is shown accurately');
$dashNoSubCtx=b2b_context_require($dashOwner,$dashNoSubOrg);
$dashNoSubHtml=render(static fn()=>page_org_dashboard($dashNoSubCtx,$dashOwner));
ok(str_contains($dashNoSubHtml,'اشتراک فعالی برای این سازمان وجود ندارد؛ ظرفیت مجاز و ظرفیت باقی‌مانده قابل نمایش نیست.'),'members section renders an empty state without an active subscription');
ok(str_contains($dashNoSubHtml,'اشتراک فعالی برای این سازمان ثبت نشده است.'),'subscription section renders an empty state without an active subscription');
ok(str_contains($dashNoSubHtml,'<span class="nv-metric__label">اعضای فعال</span><span class="nv-metric__value">'.h(fa(1)).'</span>'),'the active member count still renders without a subscription');
ok(strpos($dashNoSubHtml,'ظرفیت مجاز اعضا')===false,'no capacity facts are invented without an active subscription');

echo "\nTask 07-C — overview styles are scoped and responsive\n";
ok(str_contains($css,'.b2b-overview > * + *{margin-block-start:var(--nv-s4)}'),'overview sections are spaced with an existing token');
ok(str_contains($css,'.b2b-metrics{gap:var(--nv-s3)}'),'the metric grid uses the design-system grid and spacing token');
ok(str_contains($css,'.b2b-overview__empty{padding:var(--nv-s5) var(--nv-s4)}'),'the empty state has its own scoped spacing');
ok(str_contains($css,'.b2b-facts__row{grid-template-columns:minmax(0,1fr);gap:var(--nv-s1)}'),'facts collapse to one column on mobile');

echo "\nTask 07-D — management overview with real data and per-section permissions\n";
foreach (['roles.view','organization.manage'] as $permission) {
    q('INSERT OR IGNORE INTO organization_permissions(permission_key,title) VALUES (?,?)',[$permission,$permission]);
}
function dash_access_section(string $html): string {
    $start=strpos($html,'id="b2b-management-title"');
    if ($start===false) return '';
    $end=strpos($html,'id="b2b-members-title"',$start);
    return $end===false ? substr($html,$start) : substr($html,$start,$end-$start);
}
function dash_team(int $orgId,string $name,string $status): int {
    q('INSERT INTO organization_teams(organization_id,name,description,status) VALUES (?,?,?,?)',[$orgId,$name,'',$status]);
    return (int)db()->lastInsertId();
}
function dash_invitation(int $orgId,int $roleId,string $status,string $phone,string $email,string $token,string $expiresAt): int {
    q('INSERT INTO organization_invitations(organization_id,role_id,invited_phone,invited_email,token_hash,status,expires_at) VALUES (?,?,?,?,?,?,?)',
        [$orgId,$roleId,$phone,$email,$token,$status,$expiresAt]);
    return (int)db()->lastInsertId();
}
$d7Owner=shell_user('مدیر ارشد هفت دی','09123330001');
$d7Admin=shell_user('مدیر سازمان هفت دی','09123330002');
$d7Lm=shell_user('مدیر آموزشی هفت دی','09123330003');
$d7Emp=shell_user('کارمند هفت دی','09123330004');
$d7RoleOnly=shell_user('ناظر نقش‌ها','09123330005');
$d7NoBilling=shell_user('مدیر بدون مالی','09123330006');
$d7Foreign=shell_user('مالک سازمان بیگانه','09123330007');
$d7Org=shell_org('سازمان مدیریت هفت دی','dash-management-d','active',(int)$d7Owner['id']);
$d7OwnerRole=shell_role($d7Org,'owner','مالک هفت دی');
$d7AdminRole=shell_role($d7Org,'admin','مدیر هفت دی');
$d7LmRole=shell_role($d7Org,'learning_manager','مدیر آموزشی هفت دی');
$d7EmpRole=shell_role($d7Org,'employee','کارمند هفت دی');
$d7RoleOnlyRole=shell_role($d7Org,'role_viewer','ناظر نقش‌ها');
$d7NoBillingRole=shell_role($d7Org,'no_billing','مدیر بدون مالی');
q('UPDATE organization_roles SET is_system=1 WHERE id IN (?,?,?,?)',[$d7OwnerRole,$d7AdminRole,$d7LmRole,$d7EmpRole]);
dash_grant($d7Org,$d7OwnerRole,['organization.view','organization.manage','members.view','roles.view','teams.view','billing.view']);
dash_grant($d7Org,$d7AdminRole,['organization.view','organization.manage','members.view','roles.view','teams.view','billing.view']);
dash_grant($d7Org,$d7LmRole,['organization.view','members.view','teams.view']);
dash_grant($d7Org,$d7EmpRole,['organization.view','teams.view']);
dash_grant($d7Org,$d7RoleOnlyRole,['roles.view']);
dash_grant($d7Org,$d7NoBillingRole,['organization.view','members.view','roles.view','teams.view']);
shell_membership($d7Org,(int)$d7Owner['id'],$d7OwnerRole,'active');
shell_membership($d7Org,(int)$d7Admin['id'],$d7AdminRole,'active');
shell_membership($d7Org,(int)$d7Lm['id'],$d7LmRole,'active');
shell_membership($d7Org,(int)$d7Emp['id'],$d7EmpRole,'active');
shell_membership($d7Org,(int)$d7RoleOnly['id'],$d7RoleOnlyRole,'active');
shell_membership($d7Org,(int)$d7NoBilling['id'],$d7NoBillingRole,'active');
dash_subscription($d7Org,'pro','active','2020-01-01 00:00:00','2035-01-01 00:00:00',3,1,1073741824,100,1);
dash_team($d7Org,'تیم فنی هفت دی','active');
dash_team($d7Org,'تیم بایگانی هفت دی','archived');
dash_invitation($d7Org,(int)$d7EmpRole,'pending','09129998877','secret-invite@d7.example',str_repeat('d',64),'2035-01-01 00:00:00');
dash_invitation($d7Org,(int)$d7EmpRole,'pending','09129998878','second-invite@d7.example',str_repeat('e',64),'2035-01-01 00:00:00');
dash_invitation($d7Org,(int)$d7EmpRole,'canceled','09129998879','canceled-invite@d7.example',str_repeat('f',64),'2035-01-01 00:00:00');

$d7ForeignOrg=shell_org('سازمان بیگانه هفت دی','dash-foreign-d','active',(int)$d7Foreign['id']);
$d7ForeignRole=shell_role($d7ForeignOrg,'owner','مالک بیگانه');
dash_grant($d7ForeignOrg,$d7ForeignRole,['organization.view','organization.manage','members.view','roles.view','teams.view','billing.view']);
shell_membership($d7ForeignOrg,(int)$d7Foreign['id'],$d7ForeignRole,'active');
dash_subscription($d7ForeignOrg,'pro','active','2020-01-01 00:00:00','2035-01-01 00:00:00',99,99,1073741824,100,1);
dash_team($d7ForeignOrg,'تیم بیگانه هفت دی','active');
dash_invitation($d7ForeignOrg,(int)$d7ForeignRole,'pending','09129990000','foreign-invite@d7.example',str_repeat('9',64),'2035-01-01 00:00:00');

$d7OwnerCtx=b2b_context_require($d7Owner,$d7Org);
$d7OwnerHtml=render(static fn()=>page_org_dashboard($d7OwnerCtx,$d7Owner));
$d7OwnerMgmt=dash_access_section($d7OwnerHtml);
ok(str_contains($d7OwnerHtml,'id="b2b-management-title"') && str_contains($d7OwnerMgmt,'نمای مدیریتی سازمان'),'the owner gets the management overview section');
ok(str_contains($d7OwnerMgmt,'<span class="nv-metric__label">اعضای فعال</span><span class="nv-metric__value">'.h(fa(6)).'</span>'),'the management summary shows the real active member count');
ok(str_contains($d7OwnerMgmt,'<span class="nv-metric__label">ظرفیت باقی‌ماندهٔ اعضا</span><span class="nv-metric__value">'.h(fa(1).' نفر').'</span><span class="nv-metric__note">'.h('از '.fa(4).' ظرفیت ثبت‌شده').'</span>'),'the management summary shows the real remaining capacity');
ok(str_contains($d7OwnerMgmt,'<span class="nv-metric__label">وضعیت اشتراک</span><span class="nv-metric__value">فعال</span><span class="nv-metric__note">'.h('پلن پرو').'</span>'),'the management summary shows the real subscription status and plan');
ok(str_contains($d7OwnerMgmt,'<span class="nv-metric__label">وضعیت سازمان</span><span class="nv-metric__value">'.h('فعال').'</span><span class="nv-metric__note">'.h('سازمان مدیریت هفت دی').'</span>'),'the management summary shows the base organization facts');
ok(str_contains($d7OwnerMgmt,'<h3 class="b2b-overview__subtitle">دسترسی مدیریتی</h3>'),'the management access section is present');
ok(str_contains($d7OwnerMgmt,'اعضا') && str_contains($d7OwnerMgmt,h(fa(6).' عضو فعال')),'the members access card shows its real count');
ok(str_contains($d7OwnerMgmt,h(fa(6).' نقش')) && str_contains($d7OwnerMgmt,h(fa(4).' نقش سیستمی و '.fa(2).' نقش سفارشی')),'the roles access card shows real role totals');
ok(str_contains($d7OwnerMgmt,h(fa(1).' تیم فعال')) && str_contains($d7OwnerMgmt,h(fa(1).' تیم بایگانی‌شده')),'the teams access card shows real team totals');
ok(str_contains($d7OwnerMgmt,h(fa(2).' دعوت در انتظار')),'the invitations access card shows the pending count');
ok(strpos($d7OwnerMgmt,'<a ')===false && strpos($d7OwnerMgmt,'href=')===false,'sections without standalone pages carry no fake links');
ok(strpos($d7OwnerMgmt,'09129998877')===false && strpos($d7OwnerMgmt,'secret-invite@d7.example')===false,'invitation recipients are never printed');
ok(strpos($d7OwnerMgmt,'سازمان بیگانه هفت دی')===false && strpos($d7OwnerMgmt,'تیم بیگانه هفت دی')===false,'another tenant organization never appears in the management summary');
ok(str_contains($d7OwnerHtml,'id="b2b-members-title"') && str_contains($d7OwnerHtml,'id="b2b-subscription-title"'),'the 07-C overview sections are unchanged for the owner');

$d7AdminCtx=b2b_context_require($d7Admin,$d7Org);
$d7AdminHtml=render(static fn()=>page_org_dashboard($d7AdminCtx,$d7Admin));
$d7AdminMgmt=dash_access_section($d7AdminHtml);
ok(b2b_authorization_can($d7AdminCtx,'billing.view') && !b2b_authorization_can($d7AdminCtx,'billing.manage'),'the admin holds billing.view but not billing.manage');
ok(str_contains($d7AdminMgmt,'id="b2b-management-title"'),'the admin gets the management overview section');
ok(str_contains($d7AdminMgmt,'<span class="nv-metric__label">وضعیت اشتراک</span>') && str_contains($d7AdminMgmt,'اعضای سازمان') && str_contains($d7AdminMgmt,'نقش‌های سازمان') && str_contains($d7AdminMgmt,'تیم‌های سازمان') && str_contains($d7AdminMgmt,'دعوت‌های در انتظار'),'the admin sees all authorized access cards');
ok(str_contains($d7AdminMgmt,'<span class="nv-metric__label">وضعیت سازمان</span>') && str_contains($d7AdminMgmt,'<span class="nv-metric__label">اعضای فعال</span>'),'the admin sees the real management summary metrics');

$d7LmCtx=b2b_context_require($d7Lm,$d7Org);
$d7LmHtml=render(static fn()=>page_org_dashboard($d7LmCtx,$d7Lm));
$d7LmMgmt=dash_access_section($d7LmHtml);
ok(str_contains($d7LmHtml,'id="b2b-management-title"') && str_contains($d7LmMgmt,'اعضای سازمان') && str_contains($d7LmMgmt,'تیم‌های سازمان') && str_contains($d7LmMgmt,'دعوت‌های در انتظار'),'a learning manager sees only the authorized access cards');
ok(str_contains($d7LmMgmt,'نقش‌های سازمان')===false,'a learning manager without roles.view gets no roles card');
ok(strpos($d7LmMgmt,'<span class="nv-metric__label">وضعیت اشتراک</span>')===false && strpos($d7LmMgmt,'پلن پرو')===false && strpos($d7LmMgmt,'ظرفیت ثبت‌شده')!==false,'a learning manager without billing.view gets no subscription status or plan');

$d7EmpCtx=b2b_context_require($d7Emp,$d7Org);
$d7EmpHtml=render(static fn()=>page_org_dashboard($d7EmpCtx,$d7Emp));
ok(str_contains($d7EmpHtml,'id="b2b-management-title"')===false && str_contains($d7EmpHtml,'دسترسی مدیریتی')===false,'an employee gets no management overview, even with teams.view');
ok(strpos($d7EmpHtml,'تیم فنی هفت دی')===false && strpos($d7EmpHtml,'دعوت در انتظار')===false,'no management data leaks to an employee');

$d7RoleOnlyCtx=b2b_context_require($d7RoleOnly,$d7Org);
$d7RoleOnlyHtml=render(static fn()=>page_org_dashboard($d7RoleOnlyCtx,$d7RoleOnly));
$d7RoleOnlyMgmt=dash_access_section($d7RoleOnlyHtml);
ok(str_contains($d7RoleOnlyHtml,'id="b2b-management-title"') && str_contains($d7RoleOnlyMgmt,h(fa(6).' نقش')),'a role with only roles.view sees the roles summary');
ok(str_contains($d7RoleOnlyMgmt,'اعضای سازمان')===false && str_contains($d7RoleOnlyMgmt,'تیم‌های سازمان')===false && str_contains($d7RoleOnlyMgmt,'دعوت‌های در انتظار')===false,'a role with only roles.view gets no other access card');
ok(strpos($d7RoleOnlyMgmt,'<span class="nv-metric__label">اعضای فعال</span>')===false && strpos($d7RoleOnlyMgmt,'وضعیت اشتراک')===false && strpos($d7RoleOnlyMgmt,'وضعیت سازمان')===false,'a role with only roles.view gets no management metrics');

$d7NoBillingCtx=b2b_context_require($d7NoBilling,$d7Org);
$d7NoBillingHtml=render(static fn()=>page_org_dashboard($d7NoBillingCtx,$d7NoBilling));
$d7NoBillingMgmt=dash_access_section($d7NoBillingHtml);
ok(str_contains($d7NoBillingMgmt,'<span class="nv-metric__label">اعضای فعال</span>') && str_contains($d7NoBillingMgmt,'ظرفیت ثبت‌شده'),'a manager without billing.view still gets member and capacity summary');
ok(strpos($d7NoBillingMgmt,'<span class="nv-metric__label">وضعیت اشتراک</span>')===false && strpos($d7NoBillingHtml,'id="b2b-subscription-title"')===false,'a manager without billing.view gets no subscription status or plan');

expect_b2b(static fn()=>b2b_role_list($d7EmpCtx),403,'forbidden','the role list service enforces roles.view');
expect_b2b(static fn()=>b2b_team_list($d7RoleOnlyCtx,[]),403,'forbidden','the team list service enforces teams.view');
expect_b2b(static fn()=>b2b_invitation_list($d7EmpCtx,[]),403,'forbidden','the invitation list service enforces members.view');

$d7ForeignCtx=b2b_context_require($d7Foreign,$d7ForeignOrg);
$d7ForeignHtml=render(static fn()=>page_org_dashboard($d7ForeignCtx,$d7Foreign));
ok(strpos($d7ForeignHtml,'سازمان مدیریت هفت دی')===false && strpos($d7ForeignHtml,'تیم فنی هفت دی')===false && strpos($d7ForeignHtml,'secret-invite@d7.example')===false,'another tenant owner sees none of this organization data');

echo "\nTask 07-D — management styles are scoped and use existing tokens\n";
ok(str_contains($css,'.b2b-access-card{') && str_contains($css,'.b2b-access-card__title{'),'the access cards have scoped styles');
ok(str_contains($css,'.b2b-access-grid{gap:var(--nv-s3)}'),'the access card grid uses the design-system spacing token');

echo "\nTask 07-E-3 — organization learning dashboard with real report data\n";
function dash_learning_section(string $html): string {
    $start=strpos($html,'id="b2b-learning-title"');
    if ($start===false) return '';
    $end=strpos($html,'id="b2b-members-title"',$start);
    return $end===false ? substr($html,$start) : substr($html,$start,$end-$start);
}
$l8Owner=shell_user('مالک یادگیری هشت','09124440001');
$l8Manager=shell_user('مدیر یادگیری هشت','09124440002');
$l8Emp=shell_user('کارمند یادگیری هشت','09124440003');
$l8Foreign=shell_user('مالک بیگانه یادگیری','09124440004');
$l8Org=shell_org('سازمان یادگیری هشت','learning-eight','active',(int)$l8Owner['id']);
$l8OwnerRole=shell_role($l8Org,'owner','مالک یادگیری');
$l8ManagerRole=shell_role($l8Org,'learning_manager','مدیر یادگیری');
$l8EmpRole=shell_role($l8Org,'employee','کارمند یادگیری');
q('UPDATE organization_roles SET is_system=1 WHERE id IN (?,?,?)',[$l8OwnerRole,$l8ManagerRole,$l8EmpRole]);
dash_grant($l8Org,$l8OwnerRole,['organization.view','members.view','members.manage','learning.manage']);
dash_grant($l8Org,$l8ManagerRole,['organization.view','members.view','learning.manage']);
dash_grant($l8Org,$l8EmpRole,['organization.view']);
$l8OwnerMembership=shell_membership($l8Org,(int)$l8Owner['id'],$l8OwnerRole,'active');
shell_membership($l8Org,(int)$l8Manager['id'],$l8ManagerRole,'active');
$l8EmpMembership=shell_membership($l8Org,(int)$l8Emp['id'],$l8EmpRole,'active');
$l8ForeignOrg=shell_org('سازمان بیگانه یادگیری','learning-foreign','active',(int)$l8Foreign['id']);
$l8ForeignRole=shell_role($l8ForeignOrg,'owner','مالک بیگانه یادگیری');
dash_grant($l8ForeignOrg,$l8ForeignRole,['organization.view','members.view','learning.manage']);
shell_membership($l8ForeignOrg,(int)$l8Foreign['id'],$l8ForeignRole,'active');

$l8OwnerCtx=b2b_context_require($l8Owner,$l8Org);
$l8OwnerHtml=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
$l8OwnerLearning=dash_learning_section($l8OwnerHtml);
ok(str_contains($l8OwnerHtml,'id="b2b-learning-title"') && str_contains($l8OwnerLearning,'مدیریت یادگیری سازمان'),'an owner with learning.manage gets the learning section');
ok(str_contains($l8OwnerLearning,'data-b2b-learning') && str_contains($l8OwnerLearning,'data-endpoint="'.h(url('api/b2b/organizations/'.$l8Org.'/learning/report')).'"'),'the section reads the existing report endpoint for the validated organization only');
ok(str_contains($l8OwnerLearning,'aria-busy="true"') && str_contains($l8OwnerLearning,'role="status"') && str_contains($l8OwnerLearning,'در حال دریافت گزارش یادگیری سازمان…'),'the initial markup is a loading state with a status cue');
ok(substr_count($l8OwnerLearning,'nv-skeleton--text b2b-learning__skeleton-line')===6 && substr_count($l8OwnerLearning,'nv-skeleton--title b2b-learning__skeleton-value')===6,'the loading state uses six design-system metric skeletons');
ok(str_contains($l8OwnerLearning,'<noscript>') && str_contains($l8OwnerLearning,'جاوااسکریپت مرورگر باید فعال باشد'),'a no-script fallback explains why the report cannot load');
$l8OwnerLearningLower=$l8OwnerLearning;
ok(strpos($l8OwnerLearningLower,'09124440003')===false && strpos($l8OwnerLearningLower,'کارمند یادگیری هشت')===false,'the learning section markup prints no personal learner data');
ok(strpos($l8OwnerHtml,'id="b2b-management-title"')!==false && strpos($l8OwnerHtml,'id="b2b-learning-title"')<strpos($l8OwnerHtml,'id="b2b-members-title"'),'the learning section sits between management and members without removing earlier sections');

$l8ManagerCtx=b2b_context_require($l8Manager,$l8Org);
$l8ManagerHtml=render(static fn()=>page_org_dashboard($l8ManagerCtx,$l8Manager));
ok(str_contains($l8ManagerHtml,'id="b2b-learning-title"'),'a learning manager with learning.manage gets the learning section');
ok(str_contains($l8ManagerHtml,'data-endpoint="'.h(url('api/b2b/organizations/'.$l8Org.'/learning/report')).'"'),'a learning manager gets the same organization report endpoint');

$l8EmpCtx=b2b_context_require($l8Emp,$l8Org);
$l8EmpHtml=render(static fn()=>page_org_dashboard($l8EmpCtx,$l8Emp));
ok(str_contains($l8EmpHtml,'id="b2b-learning-title"')===false && str_contains($l8EmpHtml,'data-b2b-learning')===false,'an employee without learning.manage gets no learning section');
ok(strpos($l8EmpHtml,'/learning/report')===false,'the report endpoint is not exposed in markup to an employee');
ok(str_contains($l8EmpHtml,'id="b2b-management-title"')===false && str_contains($l8EmpHtml,'سازمان یادگیری هشت')!==false,'the 07-C and 07-D sections remain unchanged for an employee');
expect_b2b(static fn()=>b2b_learning_report($l8EmpCtx),403,'forbidden','the report service still enforces learning.manage for an employee');
expect_b2b(static fn()=>b2b_learning_activity_record($l8EmpCtx,['membership_id'=>$l8OwnerMembership,'lesson_id'=>1]),403,'forbidden','an employee still cannot record activity for another member');

$l8OwnerReport=b2b_learning_report($l8OwnerCtx);
ok($l8OwnerReport['organization_id']===$l8Org,'the report is scoped to the validated organization');
ok($l8OwnerReport['totals']===['activities'=>0,'learners'=>0,'completed_activities'=>0,'completed_learners'=>0,'average_progress_percent'=>0.0,'completion_rate_percent'=>0.0],'a real empty organization reports explicit zeros, not an error');
ok($l8OwnerReport['learners']===[],'no learner rows exist before any organization activity');

$l8ForeignCtx=b2b_context_require($l8Foreign,$l8ForeignOrg);
q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['learning-eight-course','دوره یادگیری هشت','', 'published']);
$l8CourseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$l8CourseId,'درس یک','',1,'published']);
$l8Lesson1=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$l8CourseId,'درس دو','',2,'published']);
$l8Lesson2=(int)db()->lastInsertId();
b2b_learning_activity_record($l8OwnerCtx,['membership_id'=>$l8EmpMembership,'lesson_id'=>$l8Lesson1,'completed'=>false,'progress_percent'=>40]);
b2b_learning_activity_record($l8OwnerCtx,['membership_id'=>$l8EmpMembership,'lesson_id'=>$l8Lesson2,'completed'=>true]);
$l8ReportA=b2b_learning_report($l8OwnerCtx);
ok($l8ReportA['totals']===['activities'=>2,'learners'=>1,'completed_activities'=>1,'completed_learners'=>1,'average_progress_percent'=>70.0,'completion_rate_percent'=>50.0],'the report returns the backend-computed totals for real organization activity');
$l8LearnerKeys=array_keys($l8ReportA['learners'][0]);
sort($l8LearnerKeys);
ok($l8LearnerKeys===['activities','average_progress_percent','completed_activities','membership_id'],'learner rows contain membership aggregates only, with no personal identity fields');
ok($l8ReportA['learners'][0]['average_progress_percent']===70.0 && $l8ReportA['learners'][0]['completed_activities']===1,'the per-learner aggregates are computed by the backend');
$l8ReportB=b2b_learning_report($l8ForeignCtx);
ok($l8ReportB['organization_id']===$l8ForeignOrg && $l8ReportB['totals']['activities']===0 && $l8ReportB['totals']['average_progress_percent']===0.0,'another tenant organization sees none of this organization\'s learning activity');
$l8ForeignHtml=render(static fn()=>page_org_dashboard($l8ForeignCtx,$l8Foreign));
ok(str_contains($l8ForeignHtml,'data-endpoint="'.h(url('api/b2b/organizations/'.$l8ForeignOrg.'/learning/report')).'"') && str_contains($l8ForeignHtml,url('api/b2b/organizations/'.$l8Org.'/learning/report'))===false,'a foreign dashboard points only at its own organization report endpoint');

echo "\nTask 07-E-3 — client states, number formatting and privacy contract\n";
$learningMarker='/* Noventix B2B organization learning report — Task 07-E-3.';
$learningStart=strpos($js,$learningMarker);
$learningJs=$learningStart===false ? '' : substr($js,$learningStart);
ok($learningJs!=='' && str_contains($learningJs,"'use strict'"),'the learning report script is an isolated strict-mode block');
ok(strpos($learningJs,'totals.activities')!==false && strpos($learningJs,'totals.learners')!==false && strpos($learningJs,'totals.completed_activities')!==false && strpos($learningJs,'totals.completed_learners')!==false && strpos($learningJs,'totals.average_progress_percent')!==false && strpos($learningJs,'totals.completion_rate_percent')!==false,'all six report totals are read from the existing API response');
ok(str_contains($learningJs,'payload.data.totals') && strpos($learningJs,'data.learners')===false && strpos($learningJs,'membership_id')===false,'the script never reads or displays the per-learner report array');
ok(strpos($learningJs,'innerHTML')===false && strpos($learningJs,'insertAdjacentHTML')===false && str_contains($learningJs,'textContent'),'report and API text is inserted only through text nodes');
ok(str_contains($learningJs,"credentials: 'same-origin'") && str_contains($learningJs,"headers: { Accept: 'application/json' }"),'the report request stays same-origin and expects JSON');
ok(str_contains($learningJs,'response.status === 401') && str_contains($learningJs,'response.status === 403') && str_contains($learningJs,'شما به گزارش یادگیری این سازمان دسترسی ندارید.'),'401 and 403 responses map to generic auth and no-access states');
$genericErrorNeedle='دریافت گزارش یادگیری سازمان ممکن نشد. لطفاً دوباره تلاش کنید.';
ok(str_contains($learningJs,$genericErrorNeedle) && str_contains($learningJs,"'nv-alert nv-alert--' + (kind === 'report' ? 'danger' : 'warning')") && str_contains($learningJs,'تلاش دوباره') && str_contains($learningJs,'nv-btn nv-btn--secondary b2b-learning__retry'),'a failed report shows a dashboard-aligned generic error with a retry control');
ok(strpos($learningJs,'response.statusText')===false && strpos($learningJs,'payload.message')===false,'error messages never echo server error details');
ok(str_contains($learningJs,'nv-skeleton--text b2b-learning__skeleton-line') && str_contains($learningJs,'renderLoading'),'the script reuses the same loading state for retries');
$renderAt=strpos($learningJs,'panel.appendChild(grid);');
$emptyAt=strpos($learningJs,'if (activities === 0)');
ok($renderAt!==false && $emptyAt!==false && $renderAt<$emptyAt,'zero totals are rendered as real metric values before the empty state is added');
ok(str_contains($learningJs,'nv-empty b2b-overview__empty') && str_contains($learningJs,'هنوز فعالیت آموزشی سازمانی ثبت نشده است'),'an organization with no activity gets a professional empty state');
ok(str_contains($learningJs,'nv-progress b2b-learning__progress') && str_contains($learningJs,'nv-progress__bar') && str_contains($learningJs,'bar.style.width = clamped') && str_contains($learningJs,'Math.max(0, Math.min(100,'),'percentage metrics render a clamped progress bar');
ok(str_contains($learningJs,'aria-label') && str_contains($learningJs,'nv-metric__label') && str_contains($learningJs,'nv-metric__value'),'each metric uses design-system metric markup with accessible progress labels');
$learningDataNeedles=['phone','email','user_id','member_user_id','full_name','national_code','father_name','avatar'];
$learningPersonalLeaks=0;
foreach ($learningDataNeedles as $needle) { if (strpos($learningJs,$needle)!==false) $learningPersonalLeaks++; }
ok($learningPersonalLeaks===0,'the learning script references no personal or B2C identity fields');
ok(strpos($learningJs,'noventix_student')===false && strpos($learningJs,'panel.js')===false && strpos($learningJs,'admin.js')===false,'the learning script does not depend on student or admin panel scripts');

echo "\nTask 07-E-3 — styles are scoped, responsive and use existing tokens\n";
$cssStart=strpos($css,'/* ---------- Learning management — Task 07-E-3 ---------- */');
$cssEnd=$cssStart===false ? false : strpos($css,'/* ---------- Error page ---------- */',$cssStart);
$learningCss=($cssStart!==false && $cssEnd!==false) ? substr($css,$cssStart,$cssEnd-$cssStart) : '';
ok($learningCss!=='' && strpos($learningCss,'.b2b-learning__panel{')!==false && strpos($learningCss,'.b2b-learning__state{')!==false, 'the learning section has its own scoped styles');
ok(str_contains($learningCss,'.b2b-learning__skeleton{') && str_contains($learningCss,'.b2b-learning__skeleton-line{') && str_contains($learningCss,'.b2b-learning__empty{') && str_contains($learningCss,'.b2b-learning__error{'),'loading, empty and error wrappers are styled to match the dashboard');
ok(str_contains($learningCss,'var(--nv-') && strpos($learningCss,'#')===false && strpos($learningCss,'rgb(')===false, 'the learning styles use design-system tokens and no hard-coded colors');
ok(str_contains($learningCss,'min-width:0') && str_contains($css,'.b2b-learning .nv-progress__bar{transition:none}'),'the learning layout avoids overflow and respects reduced motion');
ok(str_contains($l8OwnerLearning,'nv-grid-auto b2b-metrics') && str_contains($learningJs,'nv-grid-auto b2b-metrics'),'the metrics reuse the responsive design-system grid on desktop and mobile');
ok(str_contains($css,'.b2b-metrics{gap:var(--nv-s3)}') && strpos($learningCss,'.nv-metric{')===false && strpos($learningCss,'.nv-empty{')===false,'the section extends the existing metric and empty components instead of redefining them');

echo "\nTask 07-F — employee learning dashboard markup, service scope and client contract\n";
function dash_employee_section(string $html): string {
    $start=strpos($html,'<section class="b2b-employee"');
    if ($start===false) return '';
    $end=strpos($html,'</section>',$start);
    return $end===false ? substr($html,$start) : substr($html,$start,($end+10)-$start);
}
$l9EmpSection=dash_employee_section($l8EmpHtml);
ok($l9EmpSection!=='' && str_contains($l9EmpSection,'id="b2b-employee-title"') && str_contains($l9EmpSection,'داشبورد یادگیری من'),'an employee without learning.manage gets the dedicated employee learning dashboard section');
ok(str_contains($l9EmpSection,'data-b2b-employee') && str_contains($l9EmpSection,'data-endpoint="'.h(url('api/b2b/organizations/'.$l8Org.'/learning/me')).'"'),'the employee dashboard reads the self-scoped learning/me endpoint for the validated organization only');
ok(str_contains($l9EmpSection,'aria-labelledby="b2b-employee-title"') && str_contains($l9EmpSection,'aria-live="polite"') && str_contains($l9EmpSection,'aria-busy="true"') && str_contains($l9EmpSection,'role="status"'),'the employee panel has accessible live and busy initial states');
ok(substr_count($l9EmpSection,'nv-metric b2b-employee__skeleton')===4 && substr_count($l9EmpSection,'b2b-employee__skeleton-card')===2,'the employee loading skeleton matches the final metric and two-card layout');
ok(str_contains($l9EmpSection,'data-b2b-employee-state="loading"') && str_contains($l9EmpSection,'در حال دریافت فعالیت‌های آموزشی شما…') && str_contains($l9EmpSection,'<noscript>'),'the initial employee markup is a loading state with a no-script fallback');
ok(str_contains($l9EmpSection,'<dt>کارمند</dt><dd>'.h((string)$l8Emp['name']).'</dd>') && str_contains($l9EmpSection,'<dt>نقش سازمانی</dt><dd>کارمند یادگیری</dd>'),'the employee identity block prints only the signed-in employee name and role from the validated context');
ok(strpos($l9EmpSection,'0912444')===false && strpos($l9EmpSection,'value="')===false && strpos($l9EmpSection,'٪')===false,'the employee section ships no invented figures or contact data before real data loads');
ok(strpos($l9EmpSection,'/learning/report')===false && strpos($l8EmpHtml,'/learning/report')===false,'the management report endpoint is never exposed to an employee');
ok(strpos($l8OwnerHtml,'data-b2b-employee')===false && strpos($l8OwnerHtml,'/learning/me')===false,'an owner with learning.manage keeps the management dashboard and no employee section');
ok(strpos($l8ManagerHtml,'data-b2b-employee')===false && strpos($l8ManagerHtml,'/learning/me')===false,'a learning manager keeps the management dashboard and no employee section');
ok(dash_employee_section($l8OwnerHtml)==='' && dash_employee_section($l8ManagerHtml)==='','the employee section markup is absent for management roles');
ok(strpos($l8EmpHtml,'id="b2b-employee-title"')!==false && strpos($l8EmpHtml,'id="b2b-management-title"')===false && strpos($l8EmpHtml,'id="b2b-learning-title"')===false,'the employee dashboard replaces only the management-only sections in the existing shell');

$l9EmpDash=b2b_employee_learning_dashboard($l8EmpCtx);
ok($l9EmpDash['organization_id']===$l8Org && $l9EmpDash['membership_id']===$l8EmpMembership,'the employee dashboard service derives its scope from the validated employee context');
ok($l9EmpDash['summary']===['activities'=>2,'completed_activities'=>1,'in_progress_activities'=>1,'average_progress_percent'=>70.0,'completion_rate_percent'=>50.0,'last_activity_at'=>$l9EmpDash['summary']['last_activity_at']],'the employee dashboard returns the real aggregates of the employee own organization activity');
ok($l9EmpDash['summary']['last_activity_at']!==null && count($l9EmpDash['courses'])===1 && count($l9EmpDash['activities'])===2,'the employee dashboard returns the real course breakdown and timeline');
ok($l9EmpDash['courses'][0]['course_title']==='دوره یادگیری هشت' && $l9EmpDash['courses'][0]['activities']===2,'the employee course row carries the real course title and counts');
$l9EmpLessons=array_column($l9EmpDash['activities'],'lesson_id');
sort($l9EmpLessons);
$l9ExpectLessons=[$l8Lesson1,$l8Lesson2];
sort($l9ExpectLessons);
ok($l9EmpLessons===$l9ExpectLessons,'the employee timeline contains only the employee own two lessons');
foreach ($l9EmpDash['activities'] as $l9Activity) {
    ok(array_keys($l9Activity)===['id','lesson_id','lesson_title','course_id','course_title','activity_type','progress_percent','completed','occurred_at'],'timeline rows expose only safe learning fields with no learner identity');
}
ok(b2b_employee_learning_dashboard($l8OwnerCtx)['summary']['activities']===0,'the owner own employee dashboard shows none of the employee activity');
ok(b2b_employee_learning_dashboard($l8OwnerCtx)['activities']===[],'the owner employee timeline is empty while the management report counts the employee');
ok(b2b_employee_learning_dashboard($l8ManagerCtx)['summary']['activities']===0,'the learning manager own employee dashboard shows none of the employee activity');
$l9ReportBefore=b2b_learning_report($l8OwnerCtx);
ok($l9ReportBefore['totals']['activities']===2,'the management report is unchanged by the employee dashboard reads');
expect_b2b(static fn()=>b2b_employee_learning_dashboard(['organization_id'=>$l8ForeignOrg,'user_id'=>(int)$l8Owner['id'],'membership'=>['id'=>$l8OwnerMembership],'role'=>['id'=>$l8OwnerRole]]),404,'organization_not_found','a membership id from another organization fails closed');
expect_b2b(static fn()=>b2b_employee_learning_dashboard(['organization_id'=>$l8Org,'user_id'=>(int)$l8Owner['id'],'membership'=>['id'=>$l8EmpMembership]]),404,'organization_not_found','a forged membership id belonging to another user fails closed');
try {
    b2b_employee_learning_dashboard($l8EmpCtx);
    b2b_learning_report(b2b_context_require($l8Foreign,$l8ForeignOrg));
    ok(strpos(json_encode(b2b_employee_learning_dashboard($l8EmpCtx),JSON_UNESCAPED_UNICODE),$l8Owner['name'])===false,'the employee dashboard payload contains no other member name');
} catch (Throwable $e) { ok(false,'employee dashboard payload encodes without leaking other names: '.$e->getMessage()); }

$l9EmpJsStart=strpos($js,'/* Noventix B2B employee learning dashboard — Task 07-F.');
$l9EmpJs=$l9EmpJsStart===false ? '' : substr($js,$l9EmpJsStart);
ok($l9EmpJs!=='' && str_contains($l9EmpJs,"'use strict'") && str_contains($l9EmpJs,"document.querySelector('[data-b2b-employee]')"),'the employee dashboard script is an isolated strict-mode block bound to the employee panel');
ok(str_contains($l9EmpJs,"/^\\/api\\/b2b\\/organizations\\/[1-9][0-9]{0,17}\\/learning\\/me$/") && str_contains($l9EmpJs,"credentials: 'same-origin'") && str_contains($l9EmpJs,"headers: { Accept: 'application/json' }"),'the employee script validates the self-scoped endpoint and stays same-origin JSON');
ok(strpos($l9EmpJs,'payload.data.summary')!==false && strpos($l9EmpJs,'payload.data.activities')!==false && strpos($l9EmpJs,'payload.data.courses')!==false && strpos($l9EmpJs,'totals')===false && strpos($l9EmpJs,'learners')===false && strpos($l9EmpJs,'membership_id')===false,'the employee script reads only the self-scoped summary, courses and timeline payload');
ok(strpos($l9EmpJs,'innerHTML')===false && strpos($l9EmpJs,'insertAdjacentHTML')===false && str_contains($l9EmpJs,'node.textContent = text'),'employee API text is inserted only through text nodes');
ok(str_contains($l9EmpJs,'response.status === 401') && str_contains($l9EmpJs,'response.status === 403') && str_contains($l9EmpJs,'شما به فعالیت‌های آموزشی این سازمان دسترسی ندارید.'),'401 and 403 responses map to generic auth and no-access states without a retry loop');
ok(str_contains($l9EmpJs,'دریافت فعالیت‌های آموزشی شما ممکن نشد. لطفاً دوباره تلاش کنید.') && str_contains($l9EmpJs,"kind === 'dashboard'") && str_contains($l9EmpJs,'تلاش دوباره') && str_contains($l9EmpJs,'b2b-employee__retry'),'only a failed dashboard request offers a retry control');
ok(strpos($l9EmpJs,'response.statusText')===false && strpos($l9EmpJs,'payload.message')===false,'the employee script never echoes server error details');
ok(str_contains($l9EmpJs,'if (activities === 0)') && str_contains($l9EmpJs,'nv-empty b2b-employee__empty') && str_contains($l9EmpJs,'هنوز فعالیت آموزشی سازمانی برای شما ثبت نشده است'),'an employee with no organization activity gets a dedicated empty state');
ok(str_contains($l9EmpJs,'function renderLoading') && str_contains($l9EmpJs,'function renderError') && str_contains($l9EmpJs,'function renderDashboard'),'loading, error and dashboard states are all driven from the same self-scoped response');
ok(str_contains($l9EmpJs,'nv-progress b2b-employee__progress') && str_contains($l9EmpJs,'nv-progress__bar') && str_contains($l9EmpJs,'bar.style.width = clamped') && str_contains($l9EmpJs,'Math.max(0, Math.min(100,'),'progress metrics render clamped design-system progress bars with accessible labels');
ok(str_contains($l9EmpJs,'nv-grid-auto b2b-employee__metrics') && str_contains($l9EmpJs,'b2b-employee__layout') && str_contains($l9EmpJs,'b2b-employee__timeline') && str_contains($l9EmpJs,'b2b-employee__course'),'the employee dashboard renders the metric grid, course breakdown and activity timeline in the designed regions');
ok(str_contains($l9EmpJs,"Intl.DateTimeFormat('fa-IR-u-ca-persian'") && str_contains($l9EmpJs,'dateText(item.occurred_at)'),'timeline dates are formatted in the Persian calendar from the real occurred_at value');
$l9EmpLeaks=0;
foreach (['phone','email','user_id','member_user_id','full_name','national_code','father_name','avatar','noventix_student','panel.js','admin.js'] as $l9Needle) {
    if (strpos($l9EmpJs,$l9Needle)!==false) $l9EmpLeaks++;
}
ok($l9EmpLeaks===0,'the employee script references no personal, B2C, student or admin fields');

$l9EmpCssStart=strpos($css,'.b2b-employee{');
$l9EmpCssEnd=$l9EmpCssStart===false ? false : strpos($css,'/* ---------- Error page ---------- */',$l9EmpCssStart);
$l9EmpCss=($l9EmpCssStart!==false && $l9EmpCssEnd!==false) ? substr($css,$l9EmpCssStart,$l9EmpCssEnd-$l9EmpCssStart) : '';
ok($l9EmpCss!=='' && str_contains($l9EmpCss,'.b2b-employee__hero{') && str_contains($l9EmpCss,'.b2b-employee__card{') && str_contains($l9EmpCss,'.b2b-employee__timeline-item{'),'the employee dashboard has its own scoped layout styles');
ok(str_contains($l9EmpCss,'var(--nv-') && strpos($l9EmpCss,'#')===false && strpos($l9EmpCss,'rgb(')===false && strpos($l9EmpCss,'gradient')===false,'the employee styles use existing design-system tokens and no hard-coded colors or decorative gradients');
ok(str_contains($l9EmpCss,'min-width:0') && str_contains($l9EmpCss,'overflow-wrap:anywhere'),'the employee layout avoids overflow and long-text breakage');
ok(str_contains($css,'.b2b-employee__hero{grid-template-columns:minmax(0,1fr);gap:var(--nv-s4);padding:var(--nv-s4)}') && str_contains($css,'.b2b-employee__layout{grid-template-columns:minmax(0,1fr)}'),'the employee mobile layout is redesigned for the narrow viewport, not only shrunk');
ok(str_contains($css,'.b2b-employee__progress .nv-progress__bar,.b2b-employee__course,.b2b-employee__retry{transition:none}') && str_contains($css,'.b2b-employee__retry:active{transform:none}'),'the employee transitions respect reduced motion');
ok(str_contains($css,'.b2b-employee__hero,.b2b-employee__identity,.b2b-employee__card,.b2b-employee__skeleton-card{border-color:CanvasText}') && str_contains($css,'.b2b-employee__progress .nv-progress__bar{forced-color-adjust:none}'),'the employee dashboard stays readable in forced-colors mode');
ok(str_contains($l9EmpCss,'.b2b-employee__retry:focus-visible{outline:var(--nv-focus-ring)') && str_contains($l9EmpCss,'.b2b-employee__retry:disabled{opacity:.6') && str_contains($l9EmpCss,'.b2b-employee__course:hover{border-color:var(--nv-purple-line)}'),'interactive employee elements define hover, focus and disabled states');


// Task 07-G-1 — professional tracks and member profile UI.
$l10Js=strpos($js,'/* Task 07-G-1 — professional tracks and member professional profiles. */');
$l10Css=strpos($css,'/* Task 07-G-1 — professional tracks and member professional profiles. */');
ok(str_contains($l8OwnerHtml,'data-b2b-professional') && str_contains($l8OwnerHtml,'تخصص‌های حرفه‌ای و پروفایل کارمندان'),'a member manager gets the professional tracks and profile section');
ok(str_contains($l8OwnerHtml,'data-b2b-track-create') && str_contains($l8OwnerHtml,'data-b2b-member-profile'),'the writable management section offers track creation and member profile forms');
ok(str_contains($l8OwnerHtml,'عنوان شغلی') && str_contains($l8OwnerHtml,'تخصص حرفه‌ای') && str_contains($l8OwnerHtml,'نقش سازمانی'),'the management UI keeps organization role, job title and professional track visually separate');
ok(strpos($l8EmpHtml,'data-b2b-professional')===false,'an employee without members.view gets no management professional section');
ok(str_contains($l8ManagerHtml,'data-b2b-professional') && strpos($l8ManagerHtml,'data-b2b-track-create')===false && strpos($l8ManagerHtml,'data-b2b-profile-save')===false,'a learning manager without members.manage sees the section read-only with no track creation or profile save controls');
ok(str_contains($l8ManagerHtml,'name="job_title" maxlength="120" value="" disabled') && substr_count($l8ManagerHtml,'name="professional_track_id"')>=1 && strpos($l8ManagerHtml,'</select>')!==false,'read-only member profile controls are disabled for a viewer without members.manage');
ok(str_contains($l9EmpSection,'data-b2b-profile-title') && str_contains($l9EmpSection,'data-b2b-profile-track') && str_contains($l9EmpSection,'<dt>عنوان شغلی</dt>') && str_contains($l9EmpSection,'<dt>تخصص حرفه‌ای</dt>'),'the employee dashboard shows job title and professional track separately from organization role');
ok(strpos($l9EmpSection,'data-b2b-professional')===false,'the employee dashboard never embeds the management profile forms');
ok($l10Js!==false && str_contains(substr($js,$l10Js),'X-CSRF-Token') && str_contains(substr($js,$l10Js),'/professional-tracks'),'the professional profile script sends CSRF-protected management requests');
ok($l10Js!==false && strpos(substr($js,$l10Js),'role_id')===false && strpos(substr($js,$l10Js),'permissions')===false,'the professional profile script never sends role or permission fields');
ok($l10Css!==false && str_contains(substr($css,$l10Css),'var(--nv-') && strpos(substr($css,$l10Css),'#')===false && strpos(substr($css,$l10Css),'gradient')===false,'the professional profile styles reuse design-system tokens');

// Task 07-G-3 — personalized professional learning content inside the existing
// employee dashboard. The card reuses the employee panel, design-system empty
// and badge components, and renders only server-resolved catalog items.
$l11Content=strpos($l9EmpJs,'function renderContent');
$l11Call=strpos($l9EmpJs,'var content = renderContent(data);');
$l11Zero=strpos($l9EmpJs,'if (activities === 0)');
ok($l11Content!==false && $l11Call!==false && str_contains($l9EmpJs,"document.querySelector('[data-b2b-employee]')"),'the professional content card lives in the existing employee dashboard script, with no parallel layout');
ok($l11Call!==false && $l11Zero!==false && $l11Call<$l11Zero,'the personalized content is rendered before the zero-activity branch, so it also shows to employees with no organization activity');
ok(substr_count($l9EmpJs,'if (content) panel.appendChild(content);')===2,'the content card is appended in both the zero-activity and normal dashboard branches');
ok(str_contains($l9EmpJs,'محتوای یادگیری تخصص حرفه‌ای شما') && str_contains($l9EmpJs,'b2b-employee__card b2b-employee__content'),'the content card reuses the existing employee card component and title');
ok(str_contains($l9EmpJs,'هنوز تخصص حرفه‌ای برای شما تعیین نشده است') && str_contains($l9EmpJs,'تخصص حرفه‌ای شما بایگانی شده است') && str_contains($l9EmpJs,'هنوز محتوای آموزشی برای تخصص حرفه‌ای شما منتشر نشده است'),'no track, archived track and empty catalog each show an honest empty state instead of invented content');
ok(str_contains($l9EmpJs,"if (track.status === 'archived')") && str_contains($l9EmpJs,'nv-badge--warning') && str_contains($l9EmpJs,'بایگانی‌شده'),'an archived track is labelled as archived rather than hidden');
ok(str_contains($l9EmpJs,'/^\\/(course\\/[a-z0-9-]{2,120}|project\\/[0-9]{1,9})$/') && strpos($l9EmpJs,"'/course/")===false && strpos($l9EmpJs,"'/project/")===false,'the script accepts only server-resolved relative course and project routes and never builds a link itself');
ok(str_contains($l9EmpJs,'nv-badge--brand') && str_contains($l9EmpJs,"type === 'course' ? 'دوره' : 'پروژه'"),'course and project badges use the existing design-system badge component');
ok(substr_count($l9EmpJs,'b2b-employee__content-link')>=1 && str_contains($l9EmpJs,'link.href = url;'),'each catalog item is a real link to its shipped public page');
foreach (['recommend','توصیه','هوش مصنوعی','ai-','AI ','score','امتیاز'] as $l11Fake) {
    ok(strpos($l9EmpJs,$l11Fake)===false,'the personalized content script contains no fake recommendation feature ('.$l11Fake.')');
}
$l11CssStart=strpos($css,'.b2b-employee__content-track{');
$l11Css=$l11CssStart===false ? '' : substr($css,$l11CssStart,strpos($css,'/* ---------- Error page ---------- */',$l11CssStart)-$l11CssStart);
ok($l11Css!=='' && str_contains($l11Css,'.b2b-employee__content-list{') && str_contains($l11Css,'.b2b-employee__content-link{') && str_contains($l11Css,'.b2b-employee__content-desc{'),'the personalized content card has its own scoped layout styles');
ok($l11Css!=='' && strpos($l11Css,'#')===false && strpos($l11Css,'rgb(')===false && strpos($l11Css,'gradient')===false && str_contains($l11Css,'var(--nv-'),'the personalized content styles reuse existing tokens with no hard-coded colors');
ok(str_contains($l11Css,'.b2b-employee__content-link:focus-visible{outline:var(--nv-focus-ring)') && str_contains($l11Css,'.b2b-employee__content-link:hover{'),'content links define hover and focus states');
ok(str_contains($css,'.b2b-employee__content') && strpos($css,':root')===false && strpos($css,'!important')===false,'the employee stylesheet stays scoped with no global overrides');
ok(strpos($l9EmpSection,'سایدبار')===false && strpos($l9EmpSection,'b2b-sidebar')===false,'the employee dashboard markup creates no parallel sidebar or layout');

// Task 07-G-4-B — professional tools catalog management UI.
echo "\nTask 07-G-4-B — professional tools catalog management UI\n";
$l12Viewer=shell_user('بیننده ابزارهای یادگیری','09124440005');
$l12ViewerRole=shell_role($l8Org,'tools_viewer','بیننده ابزارها');
dash_grant($l8Org,$l12ViewerRole,['organization.view','members.view']);
shell_membership($l8Org,(int)$l12Viewer['id'],$l12ViewerRole,'active');
$l12ViewerCtx=b2b_context_require($l12Viewer,$l8Org);

$l12Track=b2b_professional_track_create($l8OwnerCtx,['name'=>'تخصص مالی ابزارها','description'=>'','track_key'=>'tool-finance-track']);
$l12TrackId=(int)$l12Track['id'];
$l12ToolA=b2b_tool_create($l8OwnerCtx,['name'=>'ابزار مالی تست','description'=>'توضیح ابزار مالی','category'=>'finance','tool_type'=>'software']);
$l12ToolAId=(int)$l12ToolA['id'];
$l12ToolB=b2b_tool_create($l8OwnerCtx,['name'=>'ابزار منابع انسانی تست','description'=>'','category'=>'hr','tool_type'=>'template']);
$l12ToolBId=(int)$l12ToolB['id'];
b2b_tool_track_link($l8OwnerCtx,$l12ToolAId,$l12TrackId);
b2b_tool_update($l8OwnerCtx,$l12ToolBId,['status'=>'archived']);

$l12OwnerHtml=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
$l12ToolsBase=h(url('api/b2b/organizations/'.$l8Org));
ok(str_contains($l12OwnerHtml,'id="b2b-tools-title"') && str_contains($l12OwnerHtml,'کاتالوگ ابزارهای حرفه‌ای سازمان'),'a learning manager with learning.manage gets the tools catalog section');
ok(str_contains($l12OwnerHtml,'data-b2b-tools data-base="'.$l12ToolsBase.'"') && str_contains($l12OwnerHtml,'data-can-manage="1"') && str_contains($l12OwnerHtml,'data-csrf="'.h(csrf()).'"'),'the tools root points only at the validated organization API with CSRF and manager capability');
ok(str_contains($l12OwnerHtml,'data-b2b-tools-search') && str_contains($l12OwnerHtml,'data-b2b-tools-status-filter') && str_contains($l12OwnerHtml,'data-b2b-tools-category-filter'),'search and status/category filters are rendered');
ok(str_contains($l12OwnerHtml,'<option value="active">فعال</option>') && str_contains($l12OwnerHtml,'<option value="archived">بایگانی‌شده</option>') && str_contains($l12OwnerHtml,'<option value="finance">مالی</option>'),'status and category filter options come from the real catalog enums');
ok(str_contains($l12OwnerHtml,'data-b2b-tool-create') && str_contains($l12OwnerHtml,'افزودن ابزار حرفه‌ای'),'a manager gets the create control');
ok(str_contains($l12OwnerHtml,'ابزار مالی تست') && str_contains($l12OwnerHtml,'توضیح ابزار مالی') && str_contains($l12OwnerHtml,'<td>مالی</td>'),'each row shows the real name, description and localized category label');
ok(str_contains($l12OwnerHtml,'nv-badge--success">فعال</span>') && str_contains($l12OwnerHtml,'nv-badge--info">بایگانی‌شده</span>'),'active and archived tools are distinguished with design-system badges');
ok(str_contains($l12OwnerHtml,'تخصص مالی ابزارها</td>') && str_contains($l12OwnerHtml,'متصل به تخصصی نیست'),'linked tracks are listed and an unlinked tool says so honestly');
ok(str_contains($l12OwnerHtml,'data-tool-action="detail" data-tool-id="'.$l12ToolAId.'"') && str_contains($l12OwnerHtml,'data-tool-action="edit" data-tool-id="'.$l12ToolAId.'"') && str_contains($l12OwnerHtml,'data-tool-action="archive" data-tool-id="'.$l12ToolAId.'"'),'a manager gets detail, edit and archive actions for an active tool');
ok(str_contains($l12OwnerHtml,'data-tool-action="reactivate" data-tool-id="'.$l12ToolBId.'"') && str_contains($l12OwnerHtml,'>فعال‌سازی</button>'),'an archived tool offers reactivation instead of archiving');
ok(str_contains($l12OwnerHtml,'data-b2b-tool-dialog') && str_contains($l12OwnerHtml,'name="tool_type"') && str_contains($l12OwnerHtml,'نام ابزار') && str_contains($l12OwnerHtml,'ذخیرهٔ ابزار'),'the create/edit modal reuses the design-system dialog and the real tool fields');
ok(str_contains($l12OwnerHtml,'data-b2b-tool-detail-dialog') && str_contains($l12OwnerHtml,'data-b2b-tool-detail-body'),'the read-only detail dialog is rendered for every viewer');
ok(preg_match('~<script type="application/json" data-b2b-tools-state>(.*?)</script>~s',$l12OwnerHtml,$l12StateMatch)===1,'the initial catalog state is embedded as escaped JSON');
$l12State=json_decode($l12StateMatch[1] ?? '',true);
ok(is_array($l12State) && count($l12State['tools'] ?? [])===2 && count($l12State['tracks'] ?? [])>=1 && ($l12State['categories']['finance'] ?? '')==='مالی','the embedded state carries the real organization tools, tracks and enums only');
$l12StateRaw=$l12StateMatch[1] ?? '';
ok(strpos($l12StateRaw,'<')===false && strpos($l12StateRaw,'09124440002')===false,'the embedded tool state contains no raw markup and no member personal data');

$l12ViewerHtml=render(static fn()=>page_org_dashboard($l12ViewerCtx,$l12Viewer));
ok(str_contains($l12ViewerHtml,'data-b2b-tools data-base="'.$l12ToolsBase.'"') && str_contains($l12ViewerHtml,'data-can-manage="0"'),'a member viewer with members.view gets the catalog read-only');
ok(str_contains($l12ViewerHtml,'ابزار مالی تست') && str_contains($l12ViewerHtml,'data-tool-action="detail"'),'the viewer can still see real tools and open details');
ok(strpos($l12ViewerHtml,'data-b2b-tool-create')===false && strpos($l12ViewerHtml,'data-b2b-tool-dialog')===false,'a viewer gets no create control and no create/edit modal');
ok(strpos($l12ViewerHtml,'data-tool-action="edit"')===false && strpos($l12ViewerHtml,'data-tool-action="archive"')===false && strpos($l12ViewerHtml,'data-tool-action="reactivate"')===false,'a viewer gets no edit, archive or reactivate controls');
ok(count(b2b_tool_list($l12ViewerCtx,true))===2,'the viewer read path is allowed by the backend');
expect_b2b(static fn()=>b2b_tool_create($l12ViewerCtx,['name'=>'ابزار غیرمجاز','category'=>'finance']),403,'forbidden','a viewer cannot create a tool');
expect_b2b(static fn()=>b2b_tool_update($l12ViewerCtx,$l12ToolAId,['name'=>'تغییر غیرمجاز']),403,'forbidden','a viewer cannot edit a tool');
expect_b2b(static fn()=>b2b_tool_update($l12ViewerCtx,$l12ToolAId,['status'=>'archived']),403,'forbidden','a viewer cannot archive a tool');
expect_b2b(static fn()=>b2b_tool_track_link($l12ViewerCtx,$l12ToolAId,$l12TrackId),403,'forbidden','a viewer cannot change track links');

$l12EmpHtml=render(static fn()=>page_org_dashboard($l8EmpCtx,$l8Emp));
ok(strpos($l12EmpHtml,'data-b2b-tools')===false && strpos($l12EmpHtml,'id="b2b-tools-title"')===false,'an ordinary employee gets no tools management UI');
ok(strpos($l12EmpHtml,$l12ToolsBase.'/tools')===false,'the tools endpoint is not exposed in markup to an employee');
expect_b2b(static fn()=>b2b_tool_list($l8EmpCtx,true),403,'forbidden','an employee cannot list tools through the service');
expect_b2b(static fn()=>b2b_tool_get($l8EmpCtx,$l12ToolAId),403,'forbidden','an employee cannot read a tool through the service');

$l12Track2=b2b_professional_track_create($l8OwnerCtx,['name'=>'تخصص فناوری ابزارها','description'=>'','track_key'=>'tool-tech-track']);
$l12Track2Id=(int)$l12Track2['id'];
expect_b2b(static fn()=>b2b_tool_track_link($l8OwnerCtx,$l12ToolBId,$l12Track2Id),409,'professional_tool_archived','linking an archived tool is a 409 conflict');
expect_b2b(static fn()=>b2b_tool_track_link($l8OwnerCtx,$l12ToolAId,$l12TrackId),409,'tool_track_already_linked','a duplicate link is a 409 conflict');
b2b_tool_update($l8OwnerCtx,$l12ToolBId,['status'=>'active']);
b2b_tool_track_link($l8OwnerCtx,$l12ToolBId,$l12Track2Id);
b2b_tool_track_unlink($l8OwnerCtx,$l12ToolAId,$l12TrackId);
$l12AfterLinks=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
ok(str_contains($l12AfterLinks,'data-tool-action="archive" data-tool-id="'.$l12ToolBId.'"') && strpos($l12AfterLinks,'nv-badge--info">بایگانی‌شده</span>')===false,'reactivated tools are rendered as active again');
ok(str_contains($l12AfterLinks,'تخصص فناوری ابزارها</td>') && strpos($l12AfterLinks,'تخصص مالی ابزارها</td>')===false,'unlinking and relinking tracks is reflected in the rendered catalog');
$l12RolePermsBefore=q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=?',[$l8Org])->fetchColumn();
$l12RolesBefore=q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$l8Org])->fetchColumn();
$l12EmpRoleBefore=q('SELECT role_id FROM organization_memberships WHERE id=?',[$l8EmpMembership])->fetchColumn();
ok($l12RolePermsBefore!==false && $l12RolesBefore!==false && $l12EmpRoleBefore!==false,'the organization role fixtures are intact before the link check');
ok($l12RolePermsBefore===q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=?',[$l8Org])->fetchColumn()
    && $l12RolesBefore===q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$l8Org])->fetchColumn()
    && $l12EmpRoleBefore===q('SELECT role_id FROM organization_memberships WHERE id=?',[$l8EmpMembership])->fetchColumn(),
    'linking or unlinking tools to tracks changes no role, permission or membership');

// Archived track: still shown with an archive label and refused by the link service.
b2b_professional_track_update($l8OwnerCtx,$l12TrackId,['status'=>'archived']);
expect_b2b(static fn()=>b2b_tool_track_link($l8OwnerCtx,$l12ToolAId,$l12TrackId),409,'professional_track_archived','linking an archived track is a 409 conflict');
b2b_tool_track_link($l8OwnerCtx,$l12ToolAId,$l12Track2Id);
b2b_professional_track_update($l8OwnerCtx,$l12Track2Id,['status'=>'archived']);
$l12ArchivedTrackHtml=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
ok(str_contains($l12ArchivedTrackHtml,'تخصص فناوری ابزارها (بایگانی‌شده)'),'an archived linked track is shown with an explicit archive label');

// Tenant isolation and the suspended read-only organization.
$l12ForeignHtml=render(static fn()=>page_org_dashboard($l8ForeignCtx,$l8Foreign));
ok(strpos($l12ForeignHtml,'ابزار مالی تست')===false && strpos($l12ForeignHtml,'ابزار منابع انسانی تست')===false,'another tenant dashboard shows none of this organization\'s tools');
ok(strpos($l12ForeignHtml,'data-base="'.h(url('api/b2b/organizations/'.$l8ForeignOrg)).'"')!==false || strpos($l12ForeignHtml,'data-b2b-tools')===false,'the foreign dashboard never points at this organization\'s tools endpoint');
expect_b2b(static fn()=>b2b_tool_get($l8ForeignCtx,$l12ToolAId),404,'professional_tool_not_found','a foreign tenant cannot read this organization\'s tool');
$l12SuspendedOrg=shell_org('سازمان تعلیق ابزار','tools-suspended','suspended',(int)$l12Viewer['id']);
$l12SuspendedRole=shell_role($l12SuspendedOrg,'owner','مالک تعلیق ابزار');
dash_grant($l12SuspendedOrg,$l12SuspendedRole,['organization.view','members.view','learning.manage']);
shell_membership($l12SuspendedOrg,(int)$l12Viewer['id'],$l12SuspendedRole,'active');
$l12SuspendedCtx=b2b_context_require($l12Viewer,$l12SuspendedOrg);
$l12SuspendedHtml=render(static fn()=>page_org_dashboard($l12SuspendedCtx,$l12Viewer));
ok(str_contains($l12SuspendedHtml,'data-b2b-tools') && str_contains($l12SuspendedHtml,'data-can-manage="0"') && strpos($l12SuspendedHtml,'data-b2b-tool-create')===false,'a suspended organization renders the catalog read-only with no management controls');
expect_b2b(static fn()=>b2b_tool_create($l12SuspendedCtx,['name'=>'ابزار تعلیق','category'=>'hr']),409,'organization_not_writable','the backend refuses tool writes in a suspended organization');

// Static checks for the G-4-B client script and stylesheet.
$l12JsStart=strpos($js,'/* Task 07-G-4-B');
$l12JsBlock=$l12JsStart===false ? '' : substr($js,$l12JsStart);
ok($l12JsBlock!=='' && strpos($l12JsBlock,'prompt(')===false && strpos($l12JsBlock,'confirm(')===false && strpos($l12JsBlock,'alert(')===false,'the tools client script avoids browser-native prompt, confirm and alert dialogs');
ok(str_contains($l12JsBlock,'X-CSRF-Token') && str_contains($l12JsBlock,"credentials: 'same-origin'"),'the tools script sends CSRF and same-origin credentials on every request');
ok(str_contains($l12JsBlock,"send('/tools', 'POST'") && str_contains($l12JsBlock,"'/tracks/'") && str_contains($l12JsBlock,"'/remove'"),'the tools script uses only the existing catalog endpoints');
ok(str_contains($l12JsBlock,'response.status === 401') && str_contains($l12JsBlock,'response.status === 403') && str_contains($l12JsBlock,'response.status === 404') && str_contains($l12JsBlock,'response.status === 409'),'the tools script maps 401, 403, 404 and 409 to clear messages');
ok(strpos($l12JsBlock,'innerHTML')===false && strpos($l12JsBlock,'insertAdjacentHTML')===false && strpos($l12JsBlock,'document.write')===false,'the tools script never injects HTML strings');
ok(str_contains($l12JsBlock,'canManage') && strpos($l12JsBlock,'role_id')===false && strpos($l12JsBlock,'permissions')===false,'the tools script gates actions by server-rendered capability and never touches roles or permissions');
$l12CssStart=strpos($css,'/* Task 07-G-4-B');
$l12CssBlock=$l12CssStart===false ? '' : substr($css,$l12CssStart);
ok($l12CssBlock!=='' && str_contains($l12CssBlock,'.b2b-tools__table') && str_contains($l12CssBlock,'.b2b-tools__panel'),'the tools stylesheet block is present');
ok(preg_match('/#[0-9a-f]{3,8}\b|rgb\(|rgba\(|linear-gradient/i',$l12CssBlock)===0 && str_contains($l12CssBlock,'var(--nv-'),'the tools styles use only design-system tokens');
ok(str_contains($l12CssBlock,'prefers-reduced-motion') && str_contains($l12CssBlock,'forced-colors') && str_contains($l12CssBlock,'@media (max-width:640px)'),'the tools styles respect reduced motion, forced colors and a mobile breakpoint');

// Task 07-G-4-D — professional automations catalog management UI.
echo "\nTask 07-G-4-D — professional automations catalog management UI\n";
$l13Viewer=shell_user('بیننده خودکارسازی‌ها','09124440006');
$l13ViewerRole=shell_role($l8Org,'automations_viewer','بیننده خودکارسازی‌ها');
dash_grant($l8Org,$l13ViewerRole,['organization.view','members.view']);
shell_membership($l8Org,(int)$l13Viewer['id'],$l13ViewerRole,'active');
$l13ViewerCtx=b2b_context_require($l13Viewer,$l8Org);

$l13Track=b2b_professional_track_create($l8OwnerCtx,['name'=>'تخصص مالی خودکارسازی','description'=>'','track_key'=>'auto-finance-track']);
$l13TrackId=(int)$l13Track['id'];
$l13AutoA=b2b_automation_create($l8OwnerCtx,['name'=>'خودکارسازی مالی تست','description'=>'توضیح خودکارسازی مالی','category'=>'finance']);
$l13AutoAId=(int)$l13AutoA['id'];
$l13AutoB=b2b_automation_create($l8OwnerCtx,['name'=>'خودکارسازی منابع انسانی تست','description'=>'','category'=>'hr']);
$l13AutoBId=(int)$l13AutoB['id'];
b2b_automation_track_link($l8OwnerCtx,$l13AutoAId,$l13TrackId);
b2b_automation_update($l8OwnerCtx,$l13AutoBId,['status'=>'archived']);

$l13OwnerHtml=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
$l13Base=h(url('api/b2b/organizations/'.$l8Org));
$l13Rows=static function(string $html): string {
    $start=strpos($html,'<tbody data-b2b-automations-rows>');
    if ($start===false) return '';
    $end=strpos($html,'</tbody>',$start);
    return $end===false ? '' : substr($html,$start,$end-$start);
};
ok(str_contains($l13OwnerHtml,'id="b2b-automations-title"') && str_contains($l13OwnerHtml,'کاتالوگ خودکارسازی‌های حرفه‌ای سازمان'),'a learning manager with learning.manage gets the automations catalog section');
ok(str_contains($l13OwnerHtml,'data-b2b-automations data-base="'.$l13Base.'"') && str_contains($l13OwnerHtml,'data-can-manage="1"') && str_contains($l13OwnerHtml,'data-csrf="'.h(csrf()).'"'),'the automations root points only at the validated organization API with CSRF and manager capability');
ok(str_contains($l13OwnerHtml,'data-b2b-automations-search') && str_contains($l13OwnerHtml,'data-b2b-automations-status-filter') && str_contains($l13OwnerHtml,'data-b2b-automations-category-filter'),'search and status/category filters are rendered');
ok(str_contains($l13OwnerHtml,'<option value="active">فعال</option>') && str_contains($l13OwnerHtml,'<option value="archived">بایگانی‌شده</option>') && str_contains($l13OwnerHtml,'<option value="finance">مالی</option>'),'status and category filter options come from the real catalog enums');
ok(str_contains($l13OwnerHtml,'data-b2b-automation-create') && str_contains($l13OwnerHtml,'افزودن خودکارسازی حرفه‌ای'),'a manager gets the create control');
ok(str_contains($l13OwnerHtml,'خودکارسازی مالی تست') && str_contains($l13OwnerHtml,'توضیح خودکارسازی مالی') && str_contains($l13OwnerHtml,'<td>مالی</td>'),'each row shows the real name, description and localized category label');
ok(str_contains($l13Rows($l13OwnerHtml),'nv-badge--success">فعال</span>') && str_contains($l13Rows($l13OwnerHtml),'nv-badge--info">بایگانی‌شده</span>'),'active and archived automations are distinguished with design-system badges');
ok(str_contains($l13Rows($l13OwnerHtml),'تخصص مالی خودکارسازی</td>') && str_contains($l13Rows($l13OwnerHtml),'متصل به تخصصی نیست'),'linked tracks are listed and an unlinked automation says so honestly');
ok(str_contains($l13OwnerHtml,'data-automation-action="detail" data-automation-id="'.$l13AutoAId.'"') && str_contains($l13OwnerHtml,'data-automation-action="edit" data-automation-id="'.$l13AutoAId.'"') && str_contains($l13OwnerHtml,'data-automation-action="archive" data-automation-id="'.$l13AutoAId.'"'),'a manager gets detail, edit and archive actions for an active automation');
ok(str_contains($l13OwnerHtml,'data-automation-action="reactivate" data-automation-id="'.$l13AutoBId.'"') && str_contains($l13OwnerHtml,'>فعال‌سازی</button>'),'an archived automation offers reactivation instead of archiving');
ok(str_contains($l13OwnerHtml,'data-b2b-automation-dialog') && str_contains($l13OwnerHtml,'name="category"') && str_contains($l13OwnerHtml,'نام خودکارسازی') && str_contains($l13OwnerHtml,'ذخیرهٔ خودکارسازی'),'the create/edit modal reuses the design-system dialog and the real automation fields');
$l13DialogStart=strpos($l13OwnerHtml,'data-b2b-automation-dialog');
$l13DialogEnd=$l13DialogStart===false ? false : strpos($l13OwnerHtml,'</dialog>',$l13DialogStart);
$l13Dialog=$l13DialogStart===false || $l13DialogEnd===false ? '' : substr($l13OwnerHtml,$l13DialogStart,$l13DialogEnd-$l13DialogStart);
ok($l13Dialog!=='' && strpos($l13Dialog,'name="tool_type"')===false && strpos($l13Dialog,'name="status"')===false && strpos($l13Dialog,'name="trigger')===false,'the catalog dialog exposes no execution, trigger or status fields');
ok(str_contains($l13OwnerHtml,'data-b2b-automation-detail-dialog') && str_contains($l13OwnerHtml,'data-b2b-automation-detail-body'),'the read-only detail dialog is rendered for every viewer');
ok(preg_match('~<script type="application/json" data-b2b-automations-state>(.*?)</script>~s',$l13OwnerHtml,$l13StateMatch)===1,'the initial catalog state is embedded as escaped JSON');
$l13State=json_decode($l13StateMatch[1] ?? '',true);
ok(is_array($l13State) && count($l13State['automations'] ?? [])===2 && count($l13State['tracks'] ?? [])>=1 && ($l13State['categories']['finance'] ?? '')==='مالی','the embedded state carries the real organization automations, tracks and enums only');
$l13StateRaw=$l13StateMatch[1] ?? '';
ok(strpos($l13StateRaw,'<')===false && strpos($l13StateRaw,'09124440002')===false,'the embedded automation state contains no raw markup and no member personal data');

$l13ViewerHtml=render(static fn()=>page_org_dashboard($l13ViewerCtx,$l13Viewer));
ok(str_contains($l13ViewerHtml,'data-b2b-automations data-base="'.$l13Base.'"') && str_contains($l13ViewerHtml,'data-can-manage="0"'),'a member viewer with members.view gets the catalog read-only');
ok(str_contains($l13ViewerHtml,'خودکارسازی مالی تست') && str_contains($l13ViewerHtml,'data-automation-action="detail"'),'the viewer can still see real automations and open details');
ok(strpos($l13ViewerHtml,'data-b2b-automation-create')===false && strpos($l13ViewerHtml,'data-b2b-automation-dialog')===false,'a viewer gets no create control and no create/edit modal');
ok(strpos($l13ViewerHtml,'data-automation-action="edit"')===false && strpos($l13ViewerHtml,'data-automation-action="archive"')===false && strpos($l13ViewerHtml,'data-automation-action="reactivate"')===false,'a viewer gets no edit, archive or reactivate controls');
ok(count(b2b_automation_list($l13ViewerCtx,true))===2,'the viewer read path is allowed by the backend');
expect_b2b(static fn()=>b2b_automation_create($l13ViewerCtx,['name'=>'خودکارسازی غیرمجاز','category'=>'finance']),403,'forbidden','a viewer cannot create an automation');
expect_b2b(static fn()=>b2b_automation_update($l13ViewerCtx,$l13AutoAId,['name'=>'تغییر غیرمجاز']),403,'forbidden','a viewer cannot edit an automation');
expect_b2b(static fn()=>b2b_automation_update($l13ViewerCtx,$l13AutoAId,['status'=>'archived']),403,'forbidden','a viewer cannot archive an automation');
expect_b2b(static fn()=>b2b_automation_track_link($l13ViewerCtx,$l13AutoAId,$l13TrackId),403,'forbidden','a viewer cannot change track links');
expect_b2b(static fn()=>b2b_automation_track_unlink($l13ViewerCtx,$l13AutoAId,$l13TrackId),403,'forbidden','a viewer cannot remove track links');

$l13EmpHtml=render(static fn()=>page_org_dashboard($l8EmpCtx,$l8Emp));
ok(strpos($l13EmpHtml,'data-b2b-automations')===false && strpos($l13EmpHtml,'id="b2b-automations-title"')===false,'an ordinary employee gets no automations management UI');
ok(strpos($l13EmpHtml,$l13Base.'/automations')===false,'the automations endpoint is not exposed in markup to an employee');
expect_b2b(static fn()=>b2b_automation_list($l8EmpCtx,true),403,'forbidden','an employee cannot list automations through the service');
expect_b2b(static fn()=>b2b_automation_get($l8EmpCtx,$l13AutoAId),403,'forbidden','an employee cannot read an automation through the service');

$l13Track2=b2b_professional_track_create($l8OwnerCtx,['name'=>'تخصص فناوری خودکارسازی','description'=>'','track_key'=>'auto-tech-track']);
$l13Track2Id=(int)$l13Track2['id'];
expect_b2b(static fn()=>b2b_automation_track_link($l8OwnerCtx,$l13AutoBId,$l13Track2Id),409,'professional_automation_archived','linking an archived automation is a 409 conflict');
expect_b2b(static fn()=>b2b_automation_track_link($l8OwnerCtx,$l13AutoAId,$l13TrackId),409,'automation_track_already_linked','a duplicate link is a 409 conflict');
expect_b2b(static fn()=>b2b_automation_create($l8OwnerCtx,['name'=>'خودکارسازی مالی تست','category'=>'hr']),409,'professional_automation_exists','a duplicate automation name is a 409 conflict');
expect_b2b(static fn()=>b2b_automation_track_unlink($l8OwnerCtx,$l13AutoBId,$l13Track2Id),404,'automation_track_link_not_found','unlinking a missing link is a 404');
b2b_automation_update($l8OwnerCtx,$l13AutoBId,['status'=>'active']);
b2b_automation_track_link($l8OwnerCtx,$l13AutoBId,$l13Track2Id);
b2b_automation_track_unlink($l8OwnerCtx,$l13AutoAId,$l13TrackId);
$l13AfterLinks=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
$l13AfterRows=$l13Rows($l13AfterLinks);
ok(str_contains($l13AfterRows,'data-automation-action="archive" data-automation-id="'.$l13AutoBId.'"') && strpos($l13AfterRows,'nv-badge--info">بایگانی‌شده</span>')===false,'reactivated automations are rendered as active again');
ok(str_contains($l13AfterRows,'تخصص فناوری خودکارسازی</td>') && strpos($l13AfterRows,'تخصص مالی خودکارسازی</td>')===false,'unlinking and relinking tracks is reflected in the rendered catalog');
$l13RolePermsBefore=q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=?',[$l8Org])->fetchColumn();
$l13RolesBefore=q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$l8Org])->fetchColumn();
$l13EmpRoleBefore=q('SELECT role_id FROM organization_memberships WHERE id=?',[$l8EmpMembership])->fetchColumn();
ok($l13RolePermsBefore!==false && $l13RolesBefore!==false && $l13EmpRoleBefore!==false,'the organization role fixtures are intact before the link check');
ok($l13RolePermsBefore===q('SELECT COUNT(*) FROM organization_role_permissions WHERE organization_id=?',[$l8Org])->fetchColumn()
    && $l13RolesBefore===q('SELECT COUNT(*) FROM organization_roles WHERE organization_id=?',[$l8Org])->fetchColumn()
    && $l13EmpRoleBefore===q('SELECT role_id FROM organization_memberships WHERE id=?',[$l8EmpMembership])->fetchColumn(),
    'linking or unlinking automations to tracks changes no role, permission or membership');

// Archived track: still shown with an archive label and refused by the link service.
b2b_professional_track_update($l8OwnerCtx,$l13TrackId,['status'=>'archived']);
expect_b2b(static fn()=>b2b_automation_track_link($l8OwnerCtx,$l13AutoAId,$l13TrackId),409,'professional_track_archived','linking an archived track is a 409 conflict');
b2b_automation_track_link($l8OwnerCtx,$l13AutoAId,$l13Track2Id);
b2b_professional_track_update($l8OwnerCtx,$l13Track2Id,['status'=>'archived']);
$l13ArchivedTrackHtml=render(static fn()=>page_org_dashboard($l8OwnerCtx,$l8Owner));
ok(str_contains($l13ArchivedTrackHtml,'تخصص فناوری خودکارسازی (بایگانی‌شده)'),'an archived linked track is shown with an explicit archive label');

// Tenant isolation and the suspended read-only organization.
$l13ForeignHtml=render(static fn()=>page_org_dashboard($l8ForeignCtx,$l8Foreign));
ok(strpos($l13ForeignHtml,'خودکارسازی مالی تست')===false && strpos($l13ForeignHtml,'خودکارسازی منابع انسانی تست')===false,'another tenant dashboard shows none of this organization\'s automations');
ok(strpos($l13ForeignHtml,'data-base="'.h(url('api/b2b/organizations/'.$l8ForeignOrg)).'"')!==false || strpos($l13ForeignHtml,'data-b2b-automations')===false,'the foreign dashboard never points at this organization\'s automations endpoint');
expect_b2b(static fn()=>b2b_automation_get($l8ForeignCtx,$l13AutoAId),404,'professional_automation_not_found','a foreign tenant cannot read this organization\'s automation');
expect_b2b(static fn()=>b2b_automation_update($l8ForeignCtx,$l13AutoAId,['status'=>'archived']),404,'professional_automation_not_found','a foreign tenant cannot change this organization\'s automation');
$l13SuspendedOrg=shell_org('سازمان تعلیق خودکارسازی','automations-suspended','suspended',(int)$l13Viewer['id']);
$l13SuspendedRole=shell_role($l13SuspendedOrg,'owner','مالک تعلیق خودکارسازی');
dash_grant($l13SuspendedOrg,$l13SuspendedRole,['organization.view','members.view','learning.manage']);
shell_membership($l13SuspendedOrg,(int)$l13Viewer['id'],$l13SuspendedRole,'active');
$l13SuspendedCtx=b2b_context_require($l13Viewer,$l13SuspendedOrg);
$l13SuspendedHtml=render(static fn()=>page_org_dashboard($l13SuspendedCtx,$l13Viewer));
ok(str_contains($l13SuspendedHtml,'data-b2b-automations') && str_contains($l13SuspendedHtml,'data-can-manage="0"') && strpos($l13SuspendedHtml,'data-b2b-automation-create')===false,'a suspended organization renders the catalog read-only with no management controls');
expect_b2b(static fn()=>b2b_automation_create($l13SuspendedCtx,['name'=>'خودکارسازی تعلیق','category'=>'hr']),409,'organization_not_writable','the backend refuses automation writes in a suspended organization');

// Static checks for the G-4-D client script and stylesheet.
$l13JsStart=strpos($js,'/* Task 07-G-4-D');
$l13JsBlock=$l13JsStart===false ? '' : substr($js,$l13JsStart);
ok($l13JsBlock!=='' && strpos($l13JsBlock,'prompt(')===false && strpos($l13JsBlock,'confirm(')===false && strpos($l13JsBlock,'alert(')===false,'the automations client script avoids browser-native prompt, confirm and alert dialogs');
ok(str_contains($l13JsBlock,'X-CSRF-Token') && str_contains($l13JsBlock,"credentials: 'same-origin'"),'the automations script sends CSRF and same-origin credentials on every request');
ok(str_contains($l13JsBlock,"send('/automations', 'POST'") && str_contains($l13JsBlock,"'/tracks/'") && str_contains($l13JsBlock,"'/remove'"),'the automations script uses only the existing catalog endpoints');
ok(str_contains($l13JsBlock,'response.status === 401') && str_contains($l13JsBlock,'response.status === 403') && str_contains($l13JsBlock,'response.status === 404') && str_contains($l13JsBlock,'response.status === 409'),'the automations script maps 401, 403, 404 and 409 to clear messages');
ok(strpos($l13JsBlock,'innerHTML')===false && strpos($l13JsBlock,'insertAdjacentHTML')===false && strpos($l13JsBlock,'document.write')===false,'the automations script never injects HTML strings');
ok(str_contains($l13JsBlock,'canManage') && strpos($l13JsBlock,'role_id')===false && strpos($l13JsBlock,'permissions')===false,'the automations script gates actions by server-rendered capability and never touches roles or permissions');
$l13CssStart=strpos($css,'/* Task 07-G-4-D');
$l13CssBlock=$l13CssStart===false ? '' : substr($css,$l13CssStart);
ok($l13CssBlock!=='' && str_contains($l13CssBlock,'.b2b-automations__table') && str_contains($l13CssBlock,'.b2b-automations__panel'),'the automations stylesheet block is present');
ok(preg_match('/#[0-9a-f]{3,8}\b|rgb\(|rgba\(|linear-gradient/i',$l13CssBlock)===0 && str_contains($l13CssBlock,'var(--nv-'),'the automations styles use only design-system tokens');
ok(str_contains($l13CssBlock,'prefers-reduced-motion') && str_contains($l13CssBlock,'forced-colors') && str_contains($l13CssBlock,'@media (max-width:640px)'),'the automations styles respect reduced motion, forced colors and a mobile breakpoint');

// Task 07-G-5 — professional development insights inside the existing
// employee dashboard. The card is nested in the 07-F dashboard script and
// reuses its card, metric, list, badge, timeline and empty components; every
// number comes from the server and no recommendation, score or trend is made.
$l14Fn=strpos($l9EmpJs,'function renderDevelopment');
$l14Call=strpos($l9EmpJs,'var development = renderDevelopment(data);');
$l14Zero=strpos($l9EmpJs,'if (activities === 0)');
ok($l14Fn!==false && $l14Call!==false && $l14Zero!==false && $l14Call<$l14Zero,'the development insights are rendered inside the existing employee dashboard before the zero-activity branch');
ok(substr_count($l9EmpJs,'if (development) panel.appendChild(development);')===2,'the development insights are appended in both the zero-activity and normal dashboard branches');
ok(substr_count($l9EmpJs,"document.querySelector('[data-b2b-employee]')")===1,'the development insights add no second employee dashboard script or root');
ok(str_contains($l9EmpJs,'b2b-employee__card b2b-employee__development') && str_contains($l9EmpJs,'b2b-employee__metrics') && str_contains($l9EmpJs,'b2b-employee__timeline'),'the development card reuses the existing employee card, metric grid and timeline components');
ok(str_contains($l9EmpJs,'پیشرفت توسعه حرفه‌ای در تخصص شما') && str_contains($l9EmpJs,'هنوز تخصص حرفه‌ای برای شما تعیین نشده است') && str_contains($l9EmpJs,'تخصص حرفه‌ای شما بایگانی شده است') && str_contains($l9EmpJs,'هنوز منبع آموزشی فعالی به تخصص شما متصل نشده است'),'missing profile, missing track, archived track and empty catalog each have an explicit honest state');
ok(str_contains($l9EmpJs,"state === 'no_profile' || state === 'no_track'") && str_contains($l9EmpJs,"state === 'track_archived' || state === 'empty_catalog'") && str_contains($l9EmpJs,"if (state !== 'ready') return null;"),'unknown development states fail closed instead of rendering invented data');
ok(str_contains($l9EmpJs,'summary.progress_percent !== null && summary.progress_percent !== undefined') && str_contains($l9EmpJs,'summary.history_available === true'),'a missing progress percent and an empty history are omitted rather than faked');
ok(str_contains($l9EmpJs,'/^\\/(course\\/[a-z0-9-]{2,120}|project\\/[0-9]{1,9})$/'),'development resource links accept only server-resolved relative course and project routes');
ok(strpos(substr($l9EmpJs,$l14Fn===false?0:$l14Fn),'innerHTML')===false && strpos(substr($l9EmpJs,$l14Fn===false?0:$l14Fn),'insertAdjacentHTML')===false,'the development renderer inserts every server value through text nodes');
foreach (['recommend','توصیه','هوش مصنوعی','ai-','AI ','score','امتیاز'] as $l14Fake) {
    ok(strpos(substr($l9EmpJs,$l14Fn===false?0:$l14Fn),$l14Fake)===false,'the development insights contain no invented recommendation or score ('.$l14Fake.')');
}
$l14CssStart=strpos($css,'/* Task 07-G-5');
$l14CssBlock=$l14CssStart===false ? '' : substr($css,$l14CssStart);
ok($l14CssBlock!=='' && str_contains($l14CssBlock,'.b2b-employee__development{') && str_contains($l14CssBlock,'.b2b-employee__development-list{'),'the development insights have their own scoped styles');
ok(preg_match('/#[0-9a-f]{3,8}\b|rgb\(|rgba\(|linear-gradient/i',$l14CssBlock)===0 && str_contains($l14CssBlock,'var(--nv-'),'the development styles use design-system tokens with no hard-coded colors');
ok(str_contains($l14CssBlock,'prefers-reduced-motion') && str_contains($l14CssBlock,'forced-colors') && str_contains($l14CssBlock,'@media (max-width:640px)'),'the development styles respect reduced motion, forced colors and a mobile breakpoint');

// Task 07-H — employee-scoped tools and automations inside the existing
// employee dashboard, rendered on both the zero-activity and normal branches.
$l15Fn=strpos($l9EmpJs,'function renderCatalog');
$l15ToolsFn=strpos($l9EmpJs,'function renderTools');
$l15AutosFn=strpos($l9EmpJs,'function renderAutomations');
$l15CallTools=strpos($l9EmpJs,'var tools = renderTools(data);');
$l15CallAutos=strpos($l9EmpJs,'var automations = renderAutomations(data);');
$l15Zero=strpos($l9EmpJs,'if (activities === 0)');
$l15Dash=strpos($l9EmpJs,'function renderDashboard');
ok($l15Fn!==false && $l15ToolsFn!==false && $l15AutosFn!==false && strpos($l9EmpJs,'/* Task 07-H')!==false,'the employee tools and automations renderer lives in the existing employee dashboard script');
ok($l15Dash!==false && $l15Fn>$l9EmpJsStart && $l15CallTools!==false && $l15CallAutos!==false && $l15CallTools<$l15Zero && $l15CallAutos<$l15Zero,'tools and automations are resolved inside renderDashboard before the zero-activity branch');
ok(substr_count($l9EmpJs,'if (tools) panel.appendChild(tools);')===2,'the tools card is appended in both the zero-activity and normal dashboard branches');
ok(substr_count($l9EmpJs,'if (automations) panel.appendChild(automations);')===2,'the automations card is appended in both the zero-activity and normal dashboard branches');
ok(substr_count($l9EmpJs,"document.querySelector('[data-b2b-employee]')")===1,'the tools and automations add no second employee dashboard script or root');
ok(str_contains($l9EmpJs,'b2b-employee__card b2b-employee__catalog') && str_contains($l9EmpJs,'b2b-employee__card-title') && str_contains($l9EmpJs,'nv-empty__title'),'the tools and automations cards reuse the existing employee card and empty components');
ok(str_contains($l9EmpJs,'ابزارهای حرفه‌ای تخصص شما') && str_contains($l9EmpJs,'خودکارسازی‌های حرفه‌ای تخصص شما'),'each section has its own employee-facing title');
ok(str_contains($l9EmpJs,'هنوز تخصص حرفه‌ای برای شما تعیین نشده است') && str_contains($l9EmpJs,'تخصص حرفه‌ای شما بایگانی شده است') && str_contains($l9EmpJs,'هنوز ابزار حرفه‌ای فعالی به تخصص شما متصل نشده است') && str_contains($l9EmpJs,'هنوز خودکارسازی حرفه‌ای فعالی به تخصص شما متصل نشده است'),'missing profile, missing track, archived track and an empty catalog each have an explicit honest state');
ok(str_contains($l9EmpJs,"state === 'no_profile' || state === 'no_track'") && str_contains($l9EmpJs,"state === 'track_archived' || state === 'empty_catalog'") && str_contains($l9EmpJs,"if (state !== 'ready') return null;") && str_contains($l9EmpJs,"if (!catalog || typeof catalog !== 'object' || !Array.isArray(catalog.items)) return null;"),'unknown catalog states and malformed payloads fail closed instead of rendering invented data');
ok(str_contains($l9EmpJs,'if (items.length === 0) return null;') && str_contains($l9EmpJs,'if (list.childNodes.length === 0) return null;'),'an empty ready list renders nothing instead of an empty shell');
$l15RenderStart=$l15Fn===false ? 0 : $l15Fn;
$l15RenderBlock=$l15Fn===false ? '' : substr($l9EmpJs,$l15RenderStart,($l15Dash===false ? strlen($l9EmpJs) : $l15Dash)-$l15RenderStart);
ok($l15RenderBlock!=='' && strpos($l15RenderBlock,'innerHTML')===false && strpos($l15RenderBlock,'insertAdjacentHTML')===false && str_contains($l15RenderBlock,"el('span', 'b2b-employee__catalog-name'") && str_contains($l15RenderBlock,"el('p', 'b2b-employee__content-desc', description)"),'the tools and automations renderer inserts every server value through the shared text-node helper');
ok(strpos($l15RenderBlock,'addEventListener')===false && strpos($l15RenderBlock,'setTimeout')===false && strpos($l15RenderBlock,'setInterval')===false && strpos($l15RenderBlock,'fetch(')===false && strpos($l15RenderBlock,'<button')===false && strpos($l15RenderBlock,'onclick')===false,'the tools and automations sections expose no execution, scheduling, trigger or mutation control');
ok(str_contains($l9EmpJs,'این فهرست فقط اطلاعات توصیفی خودکارسازی‌های فعال متصل به تخصص حرفه‌ای شماست و هیچ خودکارسازی را اجرا، زمان‌بندی یا فعال نمی‌کند.'),'the automations section states explicitly that these entries are informational only');
$l15CssStart=strpos($css,'/* Task 07-H');
$l15CssBlock=$l15CssStart===false ? '' : substr($css,$l15CssStart);
ok($l15CssBlock!=='' && str_contains($l15CssBlock,'.b2b-employee__catalog{') && str_contains($l15CssBlock,'.b2b-employee__catalog-list{') && str_contains($l15CssBlock,'.b2b-employee__catalog-item{'),'the tools and automations have their own scoped styles');
ok(preg_match('/#[0-9a-f]{3,8}\b|rgb\(|rgba\(|linear-gradient/i',$l15CssBlock)===0 && str_contains($l15CssBlock,'var(--nv-'),'the tools and automations styles use design-system tokens with no hard-coded colors');
ok(str_contains($l15CssBlock,'prefers-reduced-motion') && str_contains($l15CssBlock,'forced-colors') && str_contains($l15CssBlock,'@media (max-width:640px)'),'the tools and automations styles respect reduced motion, forced colors and a mobile breakpoint');

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0?0:1);
