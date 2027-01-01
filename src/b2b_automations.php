<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_professional_profiles.php';

// Task 07-G-4-C — organization-scoped professional automations catalog.
//
// An automation entry belongs to exactly one organization and is descriptive
// metadata only. It is a catalog record, not a workflow: this module never
// executes, schedules, triggers or orchestrates anything and never stores
// scripts, credentials, trigger configurations or action payloads. Linking an
// automation to a professional track writes only the link table; it never
// changes role_id, permissions or memberships.

const B2B_AUTOMATION_CATEGORIES=['finance','hr','sales','marketing','project_management','engineering','programming','other'];
const B2B_AUTOMATION_STATUSES=['active','archived'];

function b2b_automation_enum(array $input,string $field,array $allowed,string $label,?string $default=null): string {
    if (!array_key_exists($field,$input) || $input[$field]===null) {
        if ($default!==null) return $default;
        throw new B2BError(422,'validation_error','مقدار '.$label.' معتبر نیست.',[$field=>'مقدار معتبر نیست.']);
    }
    $value=is_string($input[$field]) ? trim($input[$field]) : '';
    if (!in_array($value,$allowed,true)) {
        throw new B2BError(422,'validation_error','مقدار '.$label.' معتبر نیست.',[$field=>'مقدار معتبر نیست.']);
    }
    return $value;
}

function b2b_automation_format(array $row,array $tracks=[]): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'name'=>(string)$row['name'],
        'description'=>$row['description']===null ? null : (string)$row['description'],
        'category'=>(string)$row['category'],
        'status'=>(string)$row['status'],
        'created_by_user_id'=>(int)$row['created_by_user_id'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
        'tracks'=>$tracks,
    ];
}

function b2b_automation_fetch(int $organizationId,int $automationId): ?array {
    $row=b2b_read_retry(fn()=>q('SELECT * FROM organization_professional_automations WHERE organization_id=? AND id=?',[$organizationId,$automationId])->fetch());
    return $row ?: null;
}

function b2b_automation_tracks(int $organizationId,int $automationId): array {
    $rows=b2b_read_retry(fn()=>q(
        'SELECT t.id,t.track_key,t.name,t.status FROM organization_professional_automation_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? AND l.automation_id=? ORDER BY t.id ASC',
        [$organizationId,$automationId])->fetchAll());
    return array_map(fn(array $track): array=>[
        'id'=>(int)$track['id'],
        'track_key'=>(string)$track['track_key'],
        'name'=>(string)$track['name'],
        'status'=>(string)$track['status'],
    ],$rows);
}

function b2b_automation_payload(int $organizationId,int $automationId): array {
    $row=(array)b2b_automation_fetch($organizationId,$automationId);
    return b2b_automation_format($row,b2b_automation_tracks($organizationId,$automationId));
}

// Read path: an active organization member with members.view may list the
// catalog. Archived entries stay readable; the default list hides them so an
// archived automation is never presented as an active one.
function b2b_automation_list(array $context,bool $includeArchived=false): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $sql='SELECT * FROM organization_professional_automations WHERE organization_id=?';
    $params=[$organizationId];
    if (!$includeArchived) { $sql.=" AND status='active'"; }
    $sql.=' ORDER BY status ASC, id ASC';
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $links=b2b_read_retry(fn()=>q(
        'SELECT l.automation_id,t.id,t.track_key,t.name,t.status FROM organization_professional_automation_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? ORDER BY t.id ASC',
        [$organizationId])->fetchAll());
    $byAutomation=[];
    foreach ($links as $link) {
        $byAutomation[(int)$link['automation_id']][]=[
            'id'=>(int)$link['id'],
            'track_key'=>(string)$link['track_key'],
            'name'=>(string)$link['name'],
            'status'=>(string)$link['status'],
        ];
    }
    return array_map(fn(array $row): array=>b2b_automation_format($row,$byAutomation[(int)$row['id']] ?? []),$rows);
}

function b2b_automation_get(array $context,int $automationId): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    b2b_require_scoped(b2b_automation_fetch($organizationId,$automationId),'professional_automation_not_found','خودکارسازی حرفه‌ای پیدا نشد.');
    return b2b_automation_payload($organizationId,$automationId);
}

function b2b_automation_fields(array $input,bool $creating): array {
    $fields=[];
    if ($creating) {
        $fields['name']=(string)b2b_field_string($input,'name',2,120,'نام خودکارسازی',true);
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
        $fields['category']=b2b_automation_enum($input,'category',B2B_AUTOMATION_CATEGORIES,'دسته‌بندی خودکارسازی');
        return $fields;
    }
    if (array_key_exists('name',$input)) {
        $fields['name']=(string)b2b_field_string($input,'name',2,120,'نام خودکارسازی',true);
    }
    if (array_key_exists('description',$input)) {
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
    }
    if (array_key_exists('category',$input) && $input['category']!==null) {
        $fields['category']=b2b_automation_enum($input,'category',B2B_AUTOMATION_CATEGORIES,'دسته‌بندی خودکارسازی');
    }
    if (array_key_exists('status',$input) && $input['status']!==null) {
        $fields['status']=b2b_automation_enum($input,'status',B2B_AUTOMATION_STATUSES,'وضعیت خودکارسازی');
    }
    return $fields;
}

function b2b_automation_create(array $context,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_automation_fields($input,true);
    return b2b_transaction(function() use ($context,$organizationId,$fields): array {
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_automations WHERE organization_id=? AND name=?',[$organizationId,$fields['name']])->fetch());
        if ($existing) {
            throw new B2BError(409,'professional_automation_exists','خودکارسازی حرفه‌ای با این نام قبلاً در این سازمان ثبت شده است.',['name'=>'نام تکراری است.']);
        }
        $now=b2b_now();
        q('INSERT INTO organization_professional_automations (organization_id,name,description,category,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
            [$organizationId,$fields['name'],$fields['description'],$fields['category'],'active',(int)$context['user_id'],$now,$now]);
        $automationId=(int)db()->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_automation.created','professional_automation',$automationId,[
            'category'=>$fields['category'],
        ]);
        return b2b_automation_payload($organizationId,$automationId);
    });
}

function b2b_automation_update(array $context,int $automationId,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_automation_fields($input,false);
    $replaceDescription=array_key_exists('description',$input);
    return b2b_transaction(function() use ($context,$organizationId,$automationId,$fields,$replaceDescription): array {
        $automation=b2b_require_scoped(b2b_automation_fetch($organizationId,$automationId),'professional_automation_not_found','خودکارسازی حرفه‌ای پیدا نشد.');
        $name=$fields['name'] ?? (string)$automation['name'];
        if ($name!==(string)$automation['name']) {
            $conflict=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_automations WHERE organization_id=? AND name=? AND id<>?',[$organizationId,$name,$automationId])->fetch());
            if ($conflict) {
                throw new B2BError(409,'professional_automation_exists','خودکارسازی حرفه‌ای با این نام قبلاً در این سازمان ثبت شده است.',['name'=>'نام تکراری است.']);
            }
        }
        $description=$replaceDescription ? ($fields['description'] ?? null) : $automation['description'];
        $category=$fields['category'] ?? (string)$automation['category'];
        $status=$fields['status'] ?? (string)$automation['status'];
        q('UPDATE organization_professional_automations SET name=?,description=?,category=?,status=?,updated_at=? WHERE organization_id=? AND id=?',
            [$name,$description,$category,$status,b2b_now(),$organizationId,$automationId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_automation.updated','professional_automation',$automationId,[
            'category'=>$category,
            'status'=>$status,
        ]);
        return b2b_automation_payload($organizationId,$automationId);
    });
}

// Linking only touches the automation link table. Active automations and
// active tracks qualify; an archived automation or archived track is a 409
// conflict. Roles, permissions and memberships are never written here.
function b2b_automation_track_link(array $context,int $automationId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$automationId,$trackId): array {
        $automation=b2b_require_scoped(b2b_automation_fetch($organizationId,$automationId),'professional_automation_not_found','خودکارسازی حرفه‌ای پیدا نشد.');
        if ((string)$automation['status']!=='active') {
            throw new B2BError(409,'professional_automation_archived','خودکارسازی حرفه‌ای بایگانی شده و قابل اتصال به تخصص حرفه‌ای نیست.',['automation_id'=>'خودکارسازی بایگانی شده است.']);
        }
        $track=b2b_professional_track_assignable($organizationId,$trackId);
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_automation_tracks WHERE organization_id=? AND automation_id=? AND track_id=?',
            [$organizationId,$automationId,$trackId])->fetch());
        if ($existing) {
            throw new B2BError(409,'automation_track_already_linked','این خودکارسازی قبلاً به این تخصص حرفه‌ای متصل شده است.',['track_id'=>'اتصال تکراری است.']);
        }
        q('INSERT INTO organization_professional_automation_tracks (organization_id,automation_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',
            [$organizationId,$automationId,$trackId,(int)$context['user_id'],b2b_now()]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_automation_track.linked','professional_automation',$automationId,[
            'track_id'=>$trackId,
            'track_key'=>(string)$track['track_key'],
        ]);
        return b2b_automation_payload($organizationId,$automationId);
    });
}

function b2b_automation_track_unlink(array $context,int $automationId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$automationId,$trackId): array {
        b2b_require_scoped(b2b_automation_fetch($organizationId,$automationId),'professional_automation_not_found','خودکارسازی حرفه‌ای پیدا نشد.');
        b2b_require_scoped(b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_automation_tracks WHERE organization_id=? AND automation_id=? AND track_id=?',
            [$organizationId,$automationId,$trackId])->fetch() ?: null),'automation_track_link_not_found','اتصال این خودکارسازی به تخصص حرفه‌ای پیدا نشد.');
        q('DELETE FROM organization_professional_automation_tracks WHERE organization_id=? AND automation_id=? AND track_id=?',[$organizationId,$automationId,$trackId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_automation_track.unlinked','professional_automation',$automationId,[
            'track_id'=>$trackId,
        ]);
        return b2b_automation_payload($organizationId,$automationId);
    });
}
