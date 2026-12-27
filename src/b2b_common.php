<?php
declare(strict_types=1);

// Task 00-B — Noventix B2B foundation: shared building blocks.
//
// This file carries only what every B2B service needs: the typed error the
// HTTP layer maps to a status code, the transaction helper, and small pure
// validators. Nothing here reads a tenant row; the organization-scoped
// repository functions live in their own service files and every one of them
// filters by organization_id.
//
// The four service modules built on top of this file are:
//   b2b_context.php        organization context + tenant-scoped lookups
//   b2b_authorization.php  permission resolution and checks (RBAC)
//   b2b_audit.php          organization_audit_logs writer
//   b2b_organizations.php  organization + membership + invitation services

final class B2BError extends RuntimeException {
    public int $status;
    public string $errorCode;
    public array $fields;

    public function __construct(int $status,string $errorCode,string $message,array $fields=[]) {
        parent::__construct($message);
        $this->status=$status;
        $this->errorCode=$errorCode;
        $this->fields=$fields;
    }
}

// When every UTC timestamp is gmdate('Y-m-d H:i:s'), a string comparison in SQL
// is a chronological comparison; the schema CHECKS and expires_at lookups rely
// on that format. One helper keeps every service on it.
function b2b_now(?int $timestamp=null): string {
    return gmdate('Y-m-d H:i:s',$timestamp ?? time());
}

// SQLite rejects more than one writer at a time with SQLITE_BUSY instead of
// waiting. A short retry turns two near-simultaneous requests into a queue
// rather than a failed one, which is what the double-submit paths expect.
function b2b_is_busy(Throwable $error): bool {
    $message=strtolower($error->getMessage());
    return str_contains($message,'database is locked')
        || str_contains($message,'database table is locked')
        || str_contains($message,'deadlock')
        || str_contains($message,'lock wait timeout');
}

// The schema marks state columns with CHECK constraints; a violation (a
// transition the service should already have rejected) surfaces as a driver
// error rather than a silent bad row. It is mapped to a 409 for the caller.
function b2b_is_constraint_violation(Throwable $error): bool {
    if (!$error instanceof PDOException) return false;
    $message=strtolower($error->getMessage());
    return str_contains($message,'constraint failed')
        || str_contains($message,'check constraint')
        || str_contains($message,'foreign key constraint')
        || str_contains($message,'duplicate entry')
        || str_contains($message,'unique constraint');
}

// Runs the callback inside a transaction. An outer transaction is joined, not
// replaced (PDO cannot nest beginTransaction), so a service can be called both
// directly and from a larger operation without changing its guarantees.
function b2b_transaction(callable $callback): mixed {
    return b2b_transaction_impl($callback,true);
}

// The audit read path is the only operation that runs outside a write
// transaction; it keeps the same busy-retry without opening a write lock.
function b2b_read_retry(callable $callback): mixed {
    return b2b_transaction_impl($callback,false);
}

function b2b_transaction_impl(callable $callback,bool $transactional): mixed {
    $db=db();
    $attempt=0;
    while (true) {
        try {
            if ($db->inTransaction()) return $callback($db);
            if ($transactional) $db->beginTransaction();
            $result=$callback($db);
            if ($transactional && $db->inTransaction()) $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($transactional && $db->inTransaction()) $db->rollBack();
            $attempt++;
            if ($attempt>=3 || !b2b_is_busy($e)) throw $e;
            usleep(random_int(20000,60000));
        }
    }
}

function b2b_is_int(mixed $value): bool {
    return is_int($value) || (is_string($value) && preg_match('/^[0-9]{1,18}$/D',$value)===1);
}

function b2b_int(mixed $value): int {
    if (!b2b_is_int($value)) throw new B2BError(422,'validation_error','شناسهٔ عددی معتبر نیست.');
    $int=(int)$value;
    if ($int<1) throw new B2BError(422,'validation_error','شناسهٔ عددی معتبر نیست.');
    return $int;
}

// A string field: the value must be present, scalar, trimmed of edge
// whitespace, and within the character bounds the schema is sized for.
function b2b_field_string(array $input,string $field,int $min,int $max,string $label,bool $required=true): ?string {
    $raw=$input[$field] ?? null;
    if ($raw===null) {
        if ($required) throw new B2BError(422,'validation_error','فیلد '.$label.' الزامی است.',[$field=>'این فیلد الزامی است.']);
        return null;
    }
    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
        throw new B2BError(422,'validation_error','مقدار '.$label.' معتبر نیست.',[$field=>'مقدار معتبر نیست.']);
    }
    $value=trim((string)$raw);
    if ($value==='') {
        if ($required) throw new B2BError(422,'validation_error','فیلد '.$label.' الزامی است.',[$field=>'این فیلد الزامی است.']);
        return null;
    }
    $length=mb_strlen($value);
    if ($length<$min || $length>$max) {
        throw new B2BError(422,'validation_error','طول '.$label.' باید بین '.$min.' و '.$max.' نویسه باشد.',[$field=>'طول مقدار معتبر نیست.']);
    }
    return $value;
}

function b2b_normalize_email(?string $email): ?string {
    if ($email===null) return null;
    $email=strtolower(trim($email));
    if ($email==='') return null;
    if (strlen($email)>255 || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
        throw new B2BError(422,'validation_error','نشانی ایمیل معتبر نیست.',['invited_email'=>'نشانی ایمیل معتبر نیست.']);
    }
    return $email;
}

function b2b_normalize_phone(?string $phone): ?string {
    if ($phone===null) return null;
    $phone=preg_replace('/[\s\-()]/u','',trim($phone)) ?? '';
    if ($phone==='') return null;
    if (preg_match('/^\+?[0-9]{7,15}$/D',$phone)!==1) {
        throw new B2BError(422,'validation_error','شمارهٔ تماس معتبر نیست.',['invited_phone'=>'شمارهٔ تماس معتبر نیست.']);
    }
    return $phone;
}

// The permission keys are seeded in organization_permissions; a key that is
// not in that table is never valid input, so it is rejected before any write.
function b2b_permission_catalogue(): array {
    static $cache=null;
    if ($cache!==null) return $cache;
    $keys=[];
    foreach (q('SELECT permission_key FROM organization_permissions ORDER BY permission_key')->fetchAll(PDO::FETCH_COLUMN) as $key) {
        $keys[(string)$key]=true;
    }
    return $cache=$keys;
}

function b2b_assert_permission_keys(array $keys): array {
    $valid=b2b_permission_catalogue();
    $clean=[];
    foreach ($keys as $key) {
        if (!is_string($key) || !isset($valid[$key])) {
            throw new B2BError(422,'validation_error','کلید دسترسی نامعتبر است.',['permissions'=>'کلید دسترسی نامعتبر است.']);
        }
        $clean[$key]=true;
    }
    $clean=array_keys($clean);
    sort($clean);
    return $clean;
}

function b2b_slugify(string $value): string {
    $slug=strtolower(trim($value));
    $slug=preg_replace('/[^a-z0-9]+/','-',$slug) ?? '';
    return trim($slug,'-');
}

// Only relative, same-origin API paths are ever handed back in an error; the
// HTTP layer uses this to build the 404/405 answers without echoing a request.
function b2b_api_encode(array $payload): string {
    return json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
}
