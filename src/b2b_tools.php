<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';
require_once __DIR__.'/b2b_authorization.php';
require_once __DIR__.'/b2b_audit.php';
require_once __DIR__.'/b2b_professional_profiles.php';

// Task 07-G-4-A — organization-scoped professional tools catalog.
//
// A professional tool belongs to exactly one organization and is descriptive
// metadata only: this module never executes, schedules or automates a tool and
// never stores private B2C rows. Linking a tool to a professional track writes
// only the link table; it never changes role_id, permissions or memberships.

const B2B_TOOL_CATEGORIES=['finance','hr','sales','marketing','project_management','engineering','programming','other'];
const B2B_TOOL_TYPES=['software','service','template','integration','other'];
const B2B_TOOL_STATUSES=['active','archived'];

function b2b_tool_enum(array $input,string $field,array $allowed,string $label,?string $default=null): string {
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

function b2b_tool_format(array $row,array $tracks=[]): array {
    return [
        'id'=>(int)$row['id'],
        'organization_id'=>(int)$row['organization_id'],
        'name'=>(string)$row['name'],
        'description'=>$row['description']===null ? null : (string)$row['description'],
        'category'=>(string)$row['category'],
        'tool_type'=>(string)$row['tool_type'],
        'status'=>(string)$row['status'],
        'created_by_user_id'=>(int)$row['created_by_user_id'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
        'tracks'=>$tracks,
    ];
}

function b2b_tool_fetch(int $organizationId,int $toolId): ?array {
    $row=b2b_read_retry(fn()=>q('SELECT * FROM organization_professional_tools WHERE organization_id=? AND id=?',[$organizationId,$toolId])->fetch());
    return $row ?: null;
}

function b2b_tool_tracks(int $organizationId,int $toolId): array {
    $rows=b2b_read_retry(fn()=>q(
        'SELECT t.id,t.track_key,t.name,t.status FROM organization_professional_tool_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? AND l.tool_id=? ORDER BY t.id ASC',
        [$organizationId,$toolId])->fetchAll());
    return array_map(fn(array $track): array=>[
        'id'=>(int)$track['id'],
        'track_key'=>(string)$track['track_key'],
        'name'=>(string)$track['name'],
        'status'=>(string)$track['status'],
    ],$rows);
}

function b2b_tool_payload(int $organizationId,int $toolId): array {
    $row=(array)b2b_tool_fetch($organizationId,$toolId);
    return b2b_tool_format($row,b2b_tool_tracks($organizationId,$toolId));
}

// Read path: an active organization member with members.view may list the
// tools. Archived entries stay readable; the default list hides them so an
// archived tool is never presented as an active one.
function b2b_tool_list(array $context,bool $includeArchived=false): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    $sql='SELECT * FROM organization_professional_tools WHERE organization_id=?';
    $params=[$organizationId];
    if (!$includeArchived) { $sql.=" AND status='active'"; }
    $sql.=' ORDER BY status ASC, id ASC';
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $links=b2b_read_retry(fn()=>q(
        'SELECT l.tool_id,t.id,t.track_key,t.name,t.status FROM organization_professional_tool_tracks l INNER JOIN organization_professional_tracks t ON t.organization_id=l.organization_id AND t.id=l.track_id WHERE l.organization_id=? ORDER BY t.id ASC',
        [$organizationId])->fetchAll());
    $byTool=[];
    foreach ($links as $link) {
        $byTool[(int)$link['tool_id']][]=[
            'id'=>(int)$link['id'],
            'track_key'=>(string)$link['track_key'],
            'name'=>(string)$link['name'],
            'status'=>(string)$link['status'],
        ];
    }
    return array_map(fn(array $row): array=>b2b_tool_format($row,$byTool[(int)$row['id']] ?? []),$rows);
}

function b2b_tool_get(array $context,int $toolId): array {
    b2b_authorization_require($context,'members.view');
    $organizationId=(int)$context['organization_id'];
    b2b_require_scoped(b2b_tool_fetch($organizationId,$toolId),'professional_tool_not_found','ابزار حرفه‌ای پیدا نشد.');
    return b2b_tool_payload($organizationId,$toolId);
}

function b2b_tool_fields(array $input,bool $creating): array {
    $fields=[];
    if ($creating) {
        $fields['name']=(string)b2b_field_string($input,'name',2,120,'نام ابزار',true);
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
        $fields['category']=b2b_tool_enum($input,'category',B2B_TOOL_CATEGORIES,'دسته‌بندی ابزار');
        $fields['tool_type']=b2b_tool_enum($input,'tool_type',B2B_TOOL_TYPES,'نوع ابزار','software');
        return $fields;
    }
    if (array_key_exists('name',$input)) {
        $fields['name']=(string)b2b_field_string($input,'name',2,120,'نام ابزار',true);
    }
    if (array_key_exists('description',$input)) {
        $fields['description']=b2b_field_string($input,'description',0,500,'توضیح',false);
    }
    if (array_key_exists('category',$input) && $input['category']!==null) {
        $fields['category']=b2b_tool_enum($input,'category',B2B_TOOL_CATEGORIES,'دسته‌بندی ابزار');
    }
    if (array_key_exists('tool_type',$input) && $input['tool_type']!==null) {
        $fields['tool_type']=b2b_tool_enum($input,'tool_type',B2B_TOOL_TYPES,'نوع ابزار');
    }
    if (array_key_exists('status',$input) && $input['status']!==null) {
        $fields['status']=b2b_tool_enum($input,'status',B2B_TOOL_STATUSES,'وضعیت ابزار');
    }
    return $fields;
}
function b2b_tool_create(array $context,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_tool_fields($input,true);
    return b2b_transaction(function() use ($context,$organizationId,$fields): array {
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_tools WHERE organization_id=? AND name=?',[$organizationId,$fields['name']])->fetch());
        if ($existing) {
            throw new B2BError(409,'professional_tool_exists','ابزار حرفه‌ای با این نام قبلاً در این سازمان ثبت شده است.',['name'=>'نام تکراری است.']);
        }
        $now=b2b_now();
        q('INSERT INTO organization_professional_tools (organization_id,name,description,category,tool_type,status,created_by_user_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$organizationId,$fields['name'],$fields['description'],$fields['category'],$fields['tool_type'],'active',(int)$context['user_id'],$now,$now]);
        $toolId=(int)db()->lastInsertId();
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_tool.created','professional_tool',$toolId,[
            'category'=>$fields['category'],
            'tool_type'=>$fields['tool_type'],
        ]);
        return b2b_tool_payload($organizationId,$toolId);
    });
}

function b2b_tool_update(array $context,int $toolId,array $input): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    $fields=b2b_tool_fields($input,false);
    $replaceDescription=array_key_exists('description',$input);
    return b2b_transaction(function() use ($context,$organizationId,$toolId,$fields,$replaceDescription): array {
        $tool=b2b_require_scoped(b2b_tool_fetch($organizationId,$toolId),'professional_tool_not_found','ابزار حرفه‌ای پیدا نشد.');
        $name=$fields['name'] ?? (string)$tool['name'];
        if ($name!==(string)$tool['name']) {
            $conflict=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_tools WHERE organization_id=? AND name=? AND id<>?',[$organizationId,$name,$toolId])->fetch());
            if ($conflict) {
                throw new B2BError(409,'professional_tool_exists','ابزار حرفه‌ای با این نام قبلاً در این سازمان ثبت شده است.',['name'=>'نام تکراری است.']);
            }
        }
        $description=$replaceDescription ? ($fields['description'] ?? null) : $tool['description'];
        $category=$fields['category'] ?? (string)$tool['category'];
        $toolType=$fields['tool_type'] ?? (string)$tool['tool_type'];
        $status=$fields['status'] ?? (string)$tool['status'];
        q('UPDATE organization_professional_tools SET name=?,description=?,category=?,tool_type=?,status=?,updated_at=? WHERE organization_id=? AND id=?',
            [$name,$description,$category,$toolType,$status,b2b_now(),$organizationId,$toolId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_tool.updated','professional_tool',$toolId,[
            'category'=>$category,
            'tool_type'=>$toolType,
            'status'=>$status,
        ]);
        return b2b_tool_payload($organizationId,$toolId);
    });
}

// Linking only touches the tool link table. Active tools and active tracks
// qualify; an archived tool or archived track is a 409 conflict. Roles,
// permissions and memberships are never written here.
function b2b_tool_track_link(array $context,int $toolId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$toolId,$trackId): array {
        $tool=b2b_require_scoped(b2b_tool_fetch($organizationId,$toolId),'professional_tool_not_found','ابزار حرفه‌ای پیدا نشد.');
        if ((string)$tool['status']!=='active') {
            throw new B2BError(409,'professional_tool_archived','ابزار حرفه‌ای بایگانی شده و قابل اتصال به تخصص حرفه‌ای نیست.',['tool_id'=>'ابزار بایگانی شده است.']);
        }
        $track=b2b_professional_track_assignable($organizationId,$trackId);
        $existing=b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_tool_tracks WHERE organization_id=? AND tool_id=? AND track_id=?',
            [$organizationId,$toolId,$trackId])->fetch());
        if ($existing) {
            throw new B2BError(409,'tool_track_already_linked','این ابزار قبلاً به این تخصص حرفه‌ای متصل شده است.',['track_id'=>'اتصال تکراری است.']);
        }
        q('INSERT INTO organization_professional_tool_tracks (organization_id,tool_id,track_id,created_by_user_id,created_at) VALUES (?,?,?,?,?)',
            [$organizationId,$toolId,$trackId,(int)$context['user_id'],b2b_now()]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_tool_track.linked','professional_tool',$toolId,[
            'track_id'=>$trackId,
            'track_key'=>(string)$track['track_key'],
        ]);
        return b2b_tool_payload($organizationId,$toolId);
    });
}

function b2b_tool_track_unlink(array $context,int $toolId,int $trackId): array {
    b2b_authorization_require($context,'learning.manage');
    b2b_context_require_writable($context);
    $organizationId=(int)$context['organization_id'];
    return b2b_transaction(function() use ($context,$organizationId,$toolId,$trackId): array {
        b2b_require_scoped(b2b_tool_fetch($organizationId,$toolId),'professional_tool_not_found','ابزار حرفه‌ای پیدا نشد.');
        b2b_require_scoped(b2b_read_retry(fn()=>q('SELECT id FROM organization_professional_tool_tracks WHERE organization_id=? AND tool_id=? AND track_id=?',
            [$organizationId,$toolId,$trackId])->fetch() ?: null),'tool_track_link_not_found','اتصال این ابزار به تخصص حرفه‌ای پیدا نشد.');
        q('DELETE FROM organization_professional_tool_tracks WHERE organization_id=? AND tool_id=? AND track_id=?',[$organizationId,$toolId,$trackId]);
        b2b_audit_record($organizationId,'user',(int)$context['user_id'],'professional_tool_track.unlinked','professional_tool',$toolId,[
            'track_id'=>$trackId,
        ]);
        return b2b_tool_payload($organizationId,$toolId);
    });
}
