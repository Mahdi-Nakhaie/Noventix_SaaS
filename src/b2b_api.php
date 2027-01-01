<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_invitations.php';
require_once __DIR__.'/b2b_teams.php';
require_once __DIR__.'/b2b_orders.php';
require_once __DIR__.'/b2b_learning_report.php';
// Task 06-G: centralized organization feature entitlement check.
require_once __DIR__.'/b2b_feature_access.php';
// Task 07-G-1: professional profiles and learning tracks.
require_once __DIR__.'/b2b_professional_profiles.php';
// Task 07-G-2: organization professional learning catalog.
require_once __DIR__.'/b2b_catalog.php';
// Task 07-G-4-A: organization professional tools catalog.
require_once __DIR__.'/b2b_tools.php';
// Task 07-G-4-C: organization professional automations catalog.
require_once __DIR__.'/b2b_automations.php';

// Task 00-B — JSON contract for the B2B foundation.
//
// The HTTP layer only parses input, resolves the request guard (authenticated
// user → organization context → required permission), calls one service
// function and shapes the answer. No business rule lives here.
//
// Every POST reaches handle_post(), which has already enforced the session CSRF
// token (the JSON client sends it as the X-CSRF-Token header). Every protected
// read resolves the user from the session, never from a request parameter.
//
// Answer shape:
//   success  { "ok": true,  "data": ... }
//   failure  { "ok": false, "error": { "code", "message", "fields"? } }
//
// Status semantics: 401 unauthenticated · 403 authenticated but unauthorized
// (or membership inactive) · 404 not found or intentionally concealed (another
// tenant's organization or record) · 409 state conflict · 422 validation.

function b2b_api_json(int $status,array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo b2b_api_encode($payload);
    exit;
}

function b2b_api_get(string $path): void { b2b_api_run($path,'GET'); }

function b2b_api_post(string $path): void { b2b_api_run($path,'POST'); }

function b2b_api_run(string $path,string $method): void {
    try {
        [$status,$payload]=b2b_api_dispatch($path,$method);
        b2b_api_json($status,$payload);
    } catch (B2BError $e) {
        $error=['code'=>$e->errorCode,'message'=>$e->getMessage()];
        if ($e->fields) $error['fields']=$e->fields;
        b2b_api_json($e->status,['ok'=>false,'error'=>$error]);
    } catch (Throwable $e) {
        // The class is logged; the response never carries SQL, paths or a trace.
        app_error_log('B2B API failed',$e);
        if (b2b_is_constraint_violation($e)) {
            b2b_api_json(409,['ok'=>false,'error'=>['code'=>'state_conflict','message'=>'این عملیات با وضعیت فعلی رکوردها سازگار نیست.']]);
        }
        b2b_api_json(500,['ok'=>false,'error'=>['code'=>'server_error','message'=>'سرویس سازمانی موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.']]);
    }
}

function b2b_api_require_user(): array {
    $u=user();
    if (!$u || (int)($u['id'] ?? 0)<1) throw new B2BError(401,'auth_required','برای استفاده از این بخش وارد حساب خود شوید.');
    return $u;
}

function b2b_api_method(string $method,string $allowed): void {
    if ($method!==$allowed) throw new B2BError(405,'method_not_allowed','این متد برای این مسیر مجاز نیست.');
}

// A JSON client sends a body; a form post sends $_POST. The body is capped
// before decoding so a large payload cannot be turned into memory.
function b2b_api_input(): array {
    $type=strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_contains($type,'application/json')) return $_POST;
    $raw=file_get_contents('php://input');
    if ($raw===false) throw new B2BError(400,'invalid_json','بدنهٔ درخواست خوانده نشد.');
    if (strlen($raw)>65536) throw new B2BError(413,'payload_too_large','بدنهٔ درخواست بیش از حد بزرگ است.');
    if (trim($raw)==='') return [];
    try { $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new B2BError(400,'invalid_json','بدنهٔ درخواست JSON معتبر نیست.'); }
    if (!is_array($data)) throw new B2BError(400,'invalid_json','بدنهٔ درخواست باید یک شیء JSON باشد.');
    return $data;
}

function b2b_api_query_int(string $key,int $default,int $min,int $max): int {
    $raw=$_GET[$key] ?? null;
    if ($raw===null || $raw==='') return $default;
    if (!b2b_is_int($raw)) throw new B2BError(422,'validation_error','پارامتر '.$key.' معتبر نیست.',[$key=>'مقدار معتبر نیست.']);
    return max($min,min($max,(int)$raw));
}

// The request guard: authenticated user, then a validated organization context
// built from the path id. The context is the only authority the services see.
function b2b_api_context(string $organizationId): array {
    $user=b2b_api_require_user();
    return b2b_context_require($user,b2b_request_id($organizationId));
}

// A path id segment is validated before any query runs, so a crafted value can
// never reach SQL as anything but a positive integer.
function b2b_request_id(string $raw): int {
    if (preg_match('/^[1-9][0-9]{0,17}$/D',$raw)!==1) {
        throw new B2BError(404,'not_found','منبع مورد نظر پیدا نشد.');
    }
    return (int)$raw;
}

function b2b_api_dispatch(string $path,string $method): array {
    if ($path==='api/b2b/organizations') {
        if ($method==='GET') {
            $user=b2b_api_require_user();
            return [200,['ok'=>true,'data'=>['items'=>b2b_organization_list_for_user($user)]]];
        }
        b2b_api_method($method,'POST');
        $user=b2b_api_require_user();
        return [201,['ok'=>true,'data'=>b2b_organization_create($user,b2b_api_input())]];
    }

    if ($path==='api/b2b/permissions') {
        b2b_api_method($method,'GET');
        b2b_api_require_user();
        $items=[];
        foreach (q('SELECT permission_key,title,description FROM organization_permissions ORDER BY permission_key')->fetchAll() as $row) {
            $items[]=['key'=>(string)$row['permission_key'],'title'=>(string)$row['title'],'description'=>(string)$row['description']];
        }
        return [200,['ok'=>true,'data'=>['items'=>$items]]];
    }

    if ($path==='api/b2b/invitations/accept') {
        b2b_api_method($method,'POST');
        $user=b2b_api_require_user();
        $input=b2b_api_input();
        $token=$input['token'] ?? '';
        if (!is_string($token)) throw new B2BError(422,'validation_error','کد دعوت معتبر نیست.',['token'=>'کد دعوت معتبر نیست.']);
        return [200,['ok'=>true,'data'=>b2b_invitation_accept($user,$token)]];
    }

    $organizationPattern='~^api/b2b/organizations/([1-9][0-9]{0,17})(?:/(.*))?$~D';
    if (preg_match($organizationPattern,$path,$match)!==1) {
        throw new B2BError(404,'not_found','مسیر مورد نظر پیدا نشد.');
    }
    $organizationId=b2b_request_id($match[1]);
    $rest=$match[2] ?? '';

    if ($rest==='') {
        if ($method==='GET') return [200,['ok'=>true,'data'=>b2b_organization_get(b2b_api_context((string)$organizationId))]];
        throw new B2BError(405,'method_not_allowed','این متد برای این مسیر مجاز نیست.');
    }

    if ($rest==='update') {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_organization_update(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    if ($rest==='status') {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $status=$input['status'] ?? '';
        if (!is_string($status)) throw new B2BError(422,'validation_error','وضعیت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        return [200,['ok'=>true,'data'=>b2b_organization_set_status(b2b_api_context((string)$organizationId),$status)]];
    }

    if ($rest==='transfer-ownership') {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $membershipId=b2b_int($input['membership_id'] ?? null);
        return [200,['ok'=>true,'data'=>b2b_organization_transfer_ownership(b2b_api_context((string)$organizationId),$membershipId)]];
    }

    if ($rest==='members') {
        b2b_api_method($method,'GET');
        $context=b2b_api_context((string)$organizationId);
        $beforeId=b2b_api_query_int('before_id',0,0,2147483647);
        $items=b2b_membership_list($context,['status'=>(string)($_GET['status'] ?? '')],b2b_api_query_int('limit',100,1,200),$beforeId>0 ? $beforeId : null);
        return [200,['ok'=>true,'data'=>['items'=>$items]]];
    }

    if (preg_match('~^members/([1-9][0-9]{0,17})$~D',$rest,$memberMatch)===1) {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_membership_get(b2b_api_context((string)$organizationId),b2b_request_id($memberMatch[1]))]];
    }

    if (preg_match('~^members/([1-9][0-9]{0,17})/status$~D',$rest,$memberMatch)===1) {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $status=$input['status'] ?? '';
        if (!is_string($status)) throw new B2BError(422,'validation_error','وضعیت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        return [200,['ok'=>true,'data'=>b2b_membership_change_status(b2b_api_context((string)$organizationId),b2b_request_id($memberMatch[1]),$status)]];
    }

    if (preg_match('~^members/([1-9][0-9]{0,17})/role$~D',$rest,$memberMatch)===1) {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $roleId=b2b_int($input['role_id'] ?? null);
        return [200,['ok'=>true,'data'=>b2b_membership_assign_role(b2b_api_context((string)$organizationId),b2b_request_id($memberMatch[1]),$roleId)]];
    }

    if ($rest==='invitations') {
        $context=b2b_api_context((string)$organizationId);
        if ($method==='GET') {
            return [200,['ok'=>true,'data'=>['items'=>b2b_invitation_list($context,['status'=>(string)($_GET['status'] ?? '')],b2b_api_query_int('limit',100,1,200))]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_invitation_create($context,b2b_api_input())]];
    }

    if (preg_match('~^invitations/([1-9][0-9]{0,17})/deliver$~D',$rest,$invitationMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_invitation_deliver(b2b_api_context((string)$organizationId),b2b_request_id($invitationMatch[1]))]];
    }

    if (preg_match('~^invitations/([1-9][0-9]{0,17})/revoke$~D',$rest,$invitationMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_invitation_revoke(b2b_api_context((string)$organizationId),b2b_request_id($invitationMatch[1]))]];
    }

    if ($rest==='teams') {
        $context=b2b_api_context((string)$organizationId);
        if ($method==='GET') {
            $beforeId=b2b_api_query_int('before_id',0,0,2147483647);
            $items=b2b_team_list($context,['status'=>(string)($_GET['status'] ?? '')],b2b_api_query_int('limit',100,1,200),$beforeId>0 ? $beforeId : null);
            return [200,['ok'=>true,'data'=>['items'=>$items]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_team_create($context,b2b_api_input())]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})$~D',$rest,$teamMatch)===1) {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_team_get(b2b_api_context((string)$organizationId),b2b_request_id($teamMatch[1]))]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})/update$~D',$rest,$teamMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_team_update(b2b_api_context((string)$organizationId),b2b_request_id($teamMatch[1]),b2b_api_input())]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})/status$~D',$rest,$teamMatch)===1) {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $status=$input['status'] ?? '';
        if (!is_string($status)) throw new B2BError(422,'validation_error','وضعیت معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
        return [200,['ok'=>true,'data'=>b2b_team_set_status(b2b_api_context((string)$organizationId),b2b_request_id($teamMatch[1]),$status)]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})/manager$~D',$rest,$teamMatch)===1) {
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        $membershipId=b2b_int($input['membership_id'] ?? null);
        return [200,['ok'=>true,'data'=>b2b_team_manager_assign(b2b_api_context((string)$organizationId),b2b_request_id($teamMatch[1]),$membershipId)]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})/members$~D',$rest,$teamMatch)===1) {
        $context=b2b_api_context((string)$organizationId);
        $teamId=b2b_request_id($teamMatch[1]);
        if ($method==='GET') {
            $items=b2b_team_member_list($context,$teamId,['status'=>(string)($_GET['status'] ?? '')],b2b_api_query_int('limit',200,1,200));
            return [200,['ok'=>true,'data'=>['items'=>$items]]];
        }
        b2b_api_method($method,'POST');
        $input=b2b_api_input();
        return [201,['ok'=>true,'data'=>b2b_team_member_add($context,$teamId,b2b_int($input['membership_id'] ?? null))]];
    }

    if (preg_match('~^teams/([1-9][0-9]{0,17})/members/([1-9][0-9]{0,17})/remove$~D',$rest,$teamMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_team_member_remove(b2b_api_context((string)$organizationId),b2b_request_id($teamMatch[1]),b2b_request_id($teamMatch[2]))]];
    }

    if ($rest==='roles') {
        $context=b2b_api_context((string)$organizationId);
        if ($method==='GET') return [200,['ok'=>true,'data'=>['items'=>b2b_role_list($context)]]];
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_role_create($context,b2b_api_input())]];
    }

    if (preg_match('~^roles/([1-9][0-9]{0,17})$~D',$rest,$roleMatch)===1) {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_role_get(b2b_api_context((string)$organizationId),b2b_request_id($roleMatch[1]))]];
    }

    if (preg_match('~^roles/([1-9][0-9]{0,17})/permissions$~D',$rest,$roleMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_role_update_permissions(b2b_api_context((string)$organizationId),b2b_request_id($roleMatch[1]),b2b_api_input())]];
    }

    if ($rest==='audit') {
        b2b_api_method($method,'GET');
        $context=b2b_api_context((string)$organizationId);
        $beforeId=b2b_api_query_int('before_id',0,0,2147483647);
        $items=b2b_audit_list($context,['event_type'=>(string)($_GET['event_type'] ?? '')],b2b_api_query_int('limit',50,1,100),$beforeId>0 ? $beforeId : null);
        return [200,['ok'=>true,'data'=>['items'=>$items]]];
    }

    // Task 05-A: create one pending organization order. A replayed request
    // key returns the existing order with 200; a new order answers 201.
    if ($rest==='orders') {
        b2b_api_method($method,'POST');
        $result=b2b_order_create(b2b_api_context((string)$organizationId),b2b_api_input());
        return [$result['created'] ? 201 : 200,['ok'=>true,'data'=>$result['order']]];
    }

    // Task 05-B: open a ZarinPal payment for one pending organization order.
    // A new payment answers 201; an existing pending payment is returned with
    // 200 and its gateway URL.
    if (preg_match('~^orders/([1-9][0-9]{0,17})/pay$~D',$rest,$orderPayMatch)===1) {
        b2b_api_method($method,'POST');
        $result=b2b_order_start_payment(b2b_api_context((string)$organizationId),b2b_request_id($orderPayMatch[1]));
        return [$result['created'] ? 201 : 200,['ok'=>true,'data'=>['payment'=>$result['payment'],'checkout_url'=>$result['checkout_url']]]];
    }

    // Task 07-F: self-scoped employee learning dashboard. The learner identity
    // comes only from the validated organization context; any active member may
    // read their own dashboard and no one else's.
    // Task 07-G-1: professional tracks and member professional profile. These
    // routes never touch role_id or permissions; profile data is separate from
    // authorization.
    if ($rest==='professional-tracks') {
        if ($method==='GET') {
            $context=b2b_api_context((string)$organizationId);
            $includeArchived=(string)($_GET['include_archived'] ?? '')==='1';
            return [200,['ok'=>true,'data'=>['items'=>b2b_professional_track_list($context,$includeArchived)]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_professional_track_create(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    if (preg_match('~^professional-tracks/([1-9][0-9]{0,17})$~D',$rest,$trackMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_professional_track_update(b2b_api_context((string)$organizationId),b2b_request_id($trackMatch[1]),b2b_api_input())]];
    }

    if (preg_match('~^members/([1-9][0-9]{0,17})/professional-profile$~D',$rest,$profileMatch)===1) {
        if ($method==='GET') {
            return [200,['ok'=>true,'data'=>b2b_professional_profile_get(b2b_api_context((string)$organizationId),b2b_request_id($profileMatch[1]))]];
        }
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_professional_profile_update(b2b_api_context((string)$organizationId),b2b_request_id($profileMatch[1]),b2b_api_input())]];
    }

    if ($rest==='profile/me') {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_professional_profile_me(b2b_api_context((string)$organizationId))]];
    }

    // Task 07-G-2: organization professional learning catalog. Reads need
    // members.view, writes need learning.manage and a writable organization;
    // track links never change roles or permissions.
    if ($rest==='catalog-resources') {
        if ($method==='GET') {
            $context=b2b_api_context((string)$organizationId);
            $includeArchived=(string)($_GET['include_archived'] ?? '')==='1';
            return [200,['ok'=>true,'data'=>['items'=>b2b_catalog_resource_list($context,$includeArchived)]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_catalog_resource_create(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    if (preg_match('~^catalog-resources/([1-9][0-9]{0,17})$~D',$rest,$catalogMatch)===1) {
        if ($method==='GET') {
            return [200,['ok'=>true,'data'=>b2b_catalog_resource_get(b2b_api_context((string)$organizationId),b2b_request_id($catalogMatch[1]))]];
        }
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_catalog_resource_update(b2b_api_context((string)$organizationId),b2b_request_id($catalogMatch[1]),b2b_api_input())]];
    }

    if (preg_match('~^catalog-resources/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})/remove$~D',$rest,$catalogUnlinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_catalog_resource_track_unlink(b2b_api_context((string)$organizationId),b2b_request_id($catalogUnlinkMatch[1]),b2b_request_id($catalogUnlinkMatch[2]))]];
    }

    if (preg_match('~^catalog-resources/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})$~D',$rest,$catalogLinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_catalog_resource_track_link(b2b_api_context((string)$organizationId),b2b_request_id($catalogLinkMatch[1]),b2b_request_id($catalogLinkMatch[2]))]];
    }

    // Task 07-G-4-A: organization professional tools catalog. Reads need
    // members.view, writes need learning.manage and a writable organization;
    // track links never change roles or permissions.
    if ($rest==='tools') {
        if ($method==='GET') {
            $context=b2b_api_context((string)$organizationId);
            $includeArchived=(string)($_GET['include_archived'] ?? '')==='1';
            return [200,['ok'=>true,'data'=>['items'=>b2b_tool_list($context,$includeArchived)]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_tool_create(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    if (preg_match('~^tools/([1-9][0-9]{0,17})$~D',$rest,$toolMatch)===1) {
        if ($method==='GET') {
            return [200,['ok'=>true,'data'=>b2b_tool_get(b2b_api_context((string)$organizationId),b2b_request_id($toolMatch[1]))]];
        }
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_tool_update(b2b_api_context((string)$organizationId),b2b_request_id($toolMatch[1]),b2b_api_input())]];
    }

    if (preg_match('~^tools/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})/remove$~D',$rest,$toolUnlinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_tool_track_unlink(b2b_api_context((string)$organizationId),b2b_request_id($toolUnlinkMatch[1]),b2b_request_id($toolUnlinkMatch[2]))]];
    }

    if (preg_match('~^tools/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})$~D',$rest,$toolLinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_tool_track_link(b2b_api_context((string)$organizationId),b2b_request_id($toolLinkMatch[1]),b2b_request_id($toolLinkMatch[2]))]];
    }

    // Task 07-G-4-C: organization professional automations catalog. Reads need
    // members.view, writes need learning.manage and a writable organization;
    // track links never change roles or permissions.
    if ($rest==='automations') {
        if ($method==='GET') {
            $context=b2b_api_context((string)$organizationId);
            $includeArchived=(string)($_GET['include_archived'] ?? '')==='1';
            return [200,['ok'=>true,'data'=>['items'=>b2b_automation_list($context,$includeArchived)]]];
        }
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_automation_create(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    if (preg_match('~^automations/([1-9][0-9]{0,17})$~D',$rest,$automationMatch)===1) {
        if ($method==='GET') {
            return [200,['ok'=>true,'data'=>b2b_automation_get(b2b_api_context((string)$organizationId),b2b_request_id($automationMatch[1]))]];
        }
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_automation_update(b2b_api_context((string)$organizationId),b2b_request_id($automationMatch[1]),b2b_api_input())]];
    }

    if (preg_match('~^automations/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})/remove$~D',$rest,$automationUnlinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [200,['ok'=>true,'data'=>b2b_automation_track_unlink(b2b_api_context((string)$organizationId),b2b_request_id($automationUnlinkMatch[1]),b2b_request_id($automationUnlinkMatch[2]))]];
    }

    if (preg_match('~^automations/([1-9][0-9]{0,17})/tracks/([1-9][0-9]{0,17})$~D',$rest,$automationLinkMatch)===1) {
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_automation_track_link(b2b_api_context((string)$organizationId),b2b_request_id($automationLinkMatch[1]),b2b_request_id($automationLinkMatch[2]))]];
    }

    if ($rest==='learning/me') {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_employee_learning_dashboard(b2b_api_context((string)$organizationId))]];
    }

    // Task 07-E-2: read-only organization learning report and the explicit
    // organization-origin write path for a real learning activity.
    if ($rest==='learning/report') {
        b2b_api_method($method,'GET');
        return [200,['ok'=>true,'data'=>b2b_learning_report(b2b_api_context((string)$organizationId))]];
    }

    if ($rest==='learning/activities') {
        b2b_api_method($method,'POST');
        return [201,['ok'=>true,'data'=>b2b_learning_activity_record(b2b_api_context((string)$organizationId),b2b_api_input())]];
    }

    throw new B2BError(404,'not_found','مسیر مورد نظر پیدا نشد.');
}
