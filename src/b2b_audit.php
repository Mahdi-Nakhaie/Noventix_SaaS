<?php
declare(strict_types=1);

require_once __DIR__.'/b2b_context.php';

// Task 00-B — audit event infrastructure over organization_audit_logs.
//
// The writer runs on the caller's connection and inside the caller's
// transaction, so a security-critical event (invitation acceptance, ownership
// transfer, role change) and the change it describes commit or roll back
// together. A failed insert throws and is never swallowed: the service must
// not report a change that left no audit trail.
//
// Audit rows are tenant-owned. The only reads here filter by organization_id,
// and the metadata scrubber removes anything that looks like a credential so a
// careless caller cannot leak a token or password into history.

const B2B_AUDIT_ACTOR_TYPES=['system','user','admin'];

function b2b_audit_scrub(array $metadata): array {
    $clean=[];
    foreach ($metadata as $key=>$value) {
        $name=(string)$key;
        if (preg_match('/password|passwd|token|secret|credential|authorization|cookie|session|api[_-]?key|private[_-]?key|hash/i',$name)===1) {
            continue;
        }
        if (is_array($value)) {
            $clean[$name]=b2b_audit_scrub($value);
        } elseif (is_scalar($value) || $value===null) {
            $clean[$name]=$value;
        }
    }
    return $clean;
}

function b2b_audit_record(int $organizationId,string $actorType,?int $actorId,string $eventType,string $targetEntityType,?int $targetEntityId,array $metadata=[]): int {
    if ($organizationId<1) throw new InvalidArgumentException('Audit row requires an organization.');
    if (!in_array($actorType,B2B_AUDIT_ACTOR_TYPES,true)) throw new InvalidArgumentException('Invalid audit actor type.');
    if (trim($eventType)==='' || strlen($eventType)>64) throw new InvalidArgumentException('Invalid audit event type.');
    if (trim($targetEntityType)==='' || strlen($targetEntityType)>64) throw new InvalidArgumentException('Invalid audit target type.');
    if ($actorType==='system') $actorId=null;
    if ($actorId!==null && $actorId<1) $actorId=null;

    $metadataJson=$metadata===[] ? null : json_encode(b2b_audit_scrub($metadata),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    q('INSERT INTO organization_audit_logs(organization_id,actor_type,actor_id,event_type,target_entity_type,target_entity_id,metadata_json,created_at) VALUES (?,?,?,?,?,?,?,?)',
        [$organizationId,$actorType,$actorId,$eventType,$targetEntityType,$targetEntityId,$metadataJson,b2b_now()]);
    return (int)db()->lastInsertId();
}

function b2b_audit_format(array $row): array {
    $metadata=null;
    if (isset($row['metadata_json']) && $row['metadata_json']!==null && $row['metadata_json']!=='') {
        try { $decoded=json_decode((string)$row['metadata_json'],true,32,JSON_THROW_ON_ERROR); $metadata=is_array($decoded) ? $decoded : null; }
        catch (JsonException $e) { $metadata=null; }
    }
    return [
        'id'=>(int)$row['id'],
        'actor_type'=>(string)$row['actor_type'],
        'actor_id'=>$row['actor_id']===null ? null : (int)$row['actor_id'],
        'event_type'=>(string)$row['event_type'],
        'target_entity_type'=>(string)$row['target_entity_type'],
        'target_entity_id'=>$row['target_entity_id']===null ? null : (int)$row['target_entity_id'],
        'metadata'=>$metadata,
        'created_at'=>(string)$row['created_at'],
    ];
}

function b2b_audit_list(array $context,array $filters=[],int $limit=50,?int $beforeId=null): array {
    b2b_authorization_require($context,'audit.view');
    $organizationId=(int)$context['organization_id'];
    $limit=max(1,min(100,$limit));
    $sql='SELECT * FROM organization_audit_logs WHERE organization_id=?';
    $params=[$organizationId];
    $eventType=trim((string)($filters['event_type'] ?? ''));
    if ($eventType!=='') {
        if (strlen($eventType)>64) throw new B2BError(422,'validation_error','نام رویداد معتبر نیست.',['event_type'=>'نام رویداد معتبر نیست.']);
        $sql.=' AND event_type=?';
        $params[]=$eventType;
    }
    if ($beforeId!==null && $beforeId>0) {
        $sql.=' AND id<?';
        $params[]=$beforeId;
    }
    $sql.=' ORDER BY id DESC LIMIT '.$limit;
    $rows=b2b_read_retry(fn()=>q($sql,$params)->fetchAll());
    $items=[];
    foreach ($rows as $row) $items[]=b2b_audit_format($row);
    return $items;
}
