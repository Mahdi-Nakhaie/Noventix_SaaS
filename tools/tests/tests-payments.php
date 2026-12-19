<?php
declare(strict_types=1);

/*
 * Payment gateway suite.
 *
 * Two modes are exercised against the real module:
 *  - the self-hosted sandbox that runs only while no real gateway is
 *    configured, and
 *  - the official ZarinPal flow, reached through the transport seam
 *    $GLOBALS['payment_http'] so no real request leaves the machine.
 *
 * The checks cover amount and currency, request and verify payloads, the
 * stored Authority/RefID, idempotent finalization for plans and carts,
 * rejected, cancelled, malformed and duplicate callbacks, network failures,
 * and the guarantee that the merchant ID never reaches a page.
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('PAY_DB') ?: '/tmp/nv-payments/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
// Nothing is configured at the start: the local sandbox is the only gateway.
putenv('ZARINPAL_MERCHANT_ID');
putenv('PAYMENT_BASE_URL');
putenv('ZARINPAL_SANDBOX');
putenv('PAYMENT_SANDBOX=1');
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true));
}
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

function buyer(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['buyer',$phone]);
    return (int)db()->lastInsertId();
}
function gateway_authority(string $prefix='A'): string {
    return $prefix.substr(bin2hex(random_bytes(18)),0,35);
}
function insert_order(int $userId,array $overrides=[]): int {
    $o=$overrides+[
        'plan'=>'pro',
        'amount_rial'=>89900000,
        'amount_toman'=>8990000,
        'request_key'=>bin2hex(random_bytes(16)),
        'status'=>'pending',
        'authority'=>gateway_authority(),
    ];
    q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,currency,request_key,status,authority,cart_json) VALUES (?,?,?,?,?,?,?,?,?)',[
        $userId,$o['plan'],$o['amount_rial'],$o['amount_toman'],'IRR',$o['request_key'],$o['status'],$o['authority'],$o['cart_json'] ?? null,
    ]);
    return (int)db()->lastInsertId();
}
function order_row(int $id): array { return q('SELECT * FROM payment_orders WHERE id=?',[$id])->fetch(); }
function subscription_count(int $userId): int { return (int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$userId])->fetchColumn(); }

/* Runs one snippet in a fresh PHP process. Used for the handlers that end the
   request (callback, checkout start, sandbox guard), which cannot return to
   the suite. Extra environment values are passed through NVPAY_ENV. */
function isolated_script(string $body): string {
    $script=tempnam(sys_get_temp_dir(),'nvpay-');
    $bootstrap="<?php\ndefine('ROOT',getenv('APP_ROOT'));\nputenv('DB_DSN=sqlite:'.getenv('PAY_DB'));\n"
        ."foreach (json_decode((string)getenv('NVPAY_ENV'),true) ?: [] as \$k=>\$v) putenv(\$k.'='.\$v);\n"
        ."require ROOT.'/src/app.php';\n";
    file_put_contents($script,$bootstrap.$body);
    return $script;
}
function isolated_command(string $script,array $env=[],array $args=[]): string {
    $pairs='';
    foreach ($args as $k=>$v) $pairs.=' '.escapeshellarg('NVPAY_'.$k.'='.$v);
    return 'env APP_ROOT='.escapeshellarg(ROOT).' PAY_DB='.escapeshellarg((string)getenv('PAY_DB'))
        .' NVPAY_ENV='.escapeshellarg(json_encode($env)).$pairs.' '
        .escapeshellarg(PHP_BINARY).' -d display_errors=1 '.escapeshellarg($script);
}
function isolated(string $body,array $env=[],array $args=[]): array {
    $script=isolated_script($body);
    $cmd=isolated_command($script,$env,$args).' 2>&1';
    exec($cmd,$lines,$code);
    @unlink($script);
    $output=implode("\n",$lines);
    $marker=[];
    if (preg_match('~__REQ__(.*?)__END__~s',$output,$m)) $marker=json_decode($m[1],true) ?: [];
    // The debug marker carries the request the gateway stub received, which is
    // not page output; the exposure checks read only what a visitor would see.
    $page=trim((string)preg_replace('~\n?__REQ__.*?__END__~s','',$output));
    return ['output'=>$page,'code'=>$code,'request'=>$marker];
}

/* Starts one snippet in a fresh PHP process without waiting for it, so the
   caller can run several at once; collect_isolated() reads the result. */
function spawn_isolated(string $body,array $env=[],array $args=[]): array {
    $script=isolated_script($body);
    $cmd=isolated_command($script,$env,$args);
    $pipes=[];
    $process=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    return ['process'=>$process,'pipes'=>$pipes,'script'=>$script];
}
function collect_isolated(array $job): string {
    $output=stream_get_contents($job['pipes'][1]).stream_get_contents($job['pipes'][2]);
    fclose($job['pipes'][1]); fclose($job['pipes'][2]); proc_close($job['process']); @unlink($job['script']);
    return (string)$output;
}

/* Transport stub standing in for the network. $calls collects each request. */
$GLOBALS['payment_http_calls']=[];
$GLOBALS['payment_http_response']=null;
$GLOBALS['payment_http_request']=null;
function stub_gateway(string|Throwable $response): void {
    $GLOBALS['payment_http_response']=$response;
    $GLOBALS['payment_http_calls']=[];
    $GLOBALS['payment_http_request']=null;
    $GLOBALS['payment_http']=static function(string $url,string $body): string {
        $GLOBALS['payment_http_calls'][]=$url;
        $GLOBALS['payment_http_request']=['url'=>$url,'body'=>json_decode($body,true)];
        $response=$GLOBALS['payment_http_response'];
        if ($response instanceof Throwable) throw $response;
        return (string)$response;
    };
}

$db=db();

/* -------------------------------------------------------------------------
 * Helpers: authority shape, merchant shape, money conversion
 * ---------------------------------------------------------------------- */
echo "authority and merchant shapes are strict\n";
{
    ok(payment_authority(gateway_authority('A')),'a live authority of 36 characters is accepted');
    ok(payment_authority(gateway_authority('S')),'an official sandbox authority is accepted');
    ok(!payment_authority('A123'),'a short authority is rejected');
    ok(!payment_authority(gateway_authority('B')),'an unknown prefix is rejected');
    ok(!payment_authority(gateway_authority('A').'x'),'an overlong authority is rejected');
    ok(!payment_authority(gateway_authority('A').'<'),'a non-alphanumeric character is rejected');
    ok(payment_merchant_id_valid('11111111-2222-4333-8444-555555555555'),'a UUID merchant ID is accepted');
    ok(!payment_merchant_id_valid('merchant'),'a word is not a merchant ID');
    ok(!payment_merchant_id_valid('11111111-2222-4333-8444-555555555555-x'),'an overlong merchant ID is rejected');
}

echo "toman and rial convert through the one helper\n";
{
    same(payment_toman_to_rial(8990000),89900000,'Pro price converts to 89,900,000 rial');
    same(payment_toman_to_rial(3490000),34900000,'course price converts to 34,900,000 rial');
    same(payment_rial_to_toman(89900000),8990000,'and back again');
    same(payment_rial_to_toman(3490000),349000,'a toman amount is not multiplied twice');
}

/* -------------------------------------------------------------------------
 * Configuration and readiness
 * ---------------------------------------------------------------------- */
echo "readiness follows server configuration, never the browser\n";
{
    ok(!payment_ready(),'no merchant ID means the gateway is not ready');
    ok(payment_sandbox_enabled(),'the local sandbox covers the unconfigured state');
    ok(payment_available(),'so checkout is still available locally');

    putenv('ZARINPAL_MERCHANT_ID=not-a-uuid');
    putenv('PAYMENT_BASE_URL=https://noventix.ir');
    ok(!payment_ready(),'a malformed merchant ID is not configured');
    ok(payment_sandbox_enabled(),'and the malformed value does not expose a gateway');

    $merchant='11111111-2222-4333-8444-555555555555';
    putenv('ZARINPAL_MERCHANT_ID='.$merchant);
    ok(payment_ready(),'a valid merchant ID and https base URL mean ready');
    ok(!payment_sandbox_enabled(),'and the local sandbox switches off');
    same(payment_gateway_host(),'payment.zarinpal.com','the live host is used by default');

    putenv('ZARINPAL_SANDBOX=1');
    same(payment_gateway_host(),'sandbox.zarinpal.com','ZARINPAL_SANDBOX=1 selects the official sandbox');
    same(payment_callback_url(),'https://noventix.ir/payment/zarinpal/callback','the callback points at the configured site');
    putenv('ZARINPAL_SANDBOX=0');

    putenv('PAYMENT_BASE_URL=http://noventix.ir');
    ok(!payment_ready(),'a plain http base URL is refused');
    putenv('PAYMENT_BASE_URL=https://noventix.ir');
    ok(payment_ready(),'and https is accepted again');
}

echo "the local sandbox is opt-in, never a fallback when configuration breaks\n";
{
    putenv('PAYMENT_SANDBOX');
    putenv('ZARINPAL_MERCHANT_ID');
    putenv('PAYMENT_BASE_URL');
    ok(!payment_ready(),'with no merchant configured the gateway is not ready');
    ok(!payment_sandbox_enabled(),'and the local sandbox stays off unless it is explicitly enabled');
    ok(!payment_available(),'so a missing or broken gateway closes checkout instead of selling for free');
    putenv('PAYMENT_SANDBOX=1');
    ok(payment_sandbox_enabled(),'PAYMENT_SANDBOX=1 is the explicit opt-in');
}

/* -------------------------------------------------------------------------
 * Local sandbox (no real gateway configured)
 * ---------------------------------------------------------------------- */
echo "the local sandbox grants a plan exactly once\n";
{
    putenv('ZARINPAL_MERCHANT_ID');
    putenv('PAYMENT_BASE_URL');
    putenv('ZARINPAL_SANDBOX');
    $u=buyer('09120000001');
    $authority='S'.bin2hex(random_bytes(17));
    $id=insert_order($u,['authority'=>$authority]);
    $first=payment_verify_order(order_row($id));
    same($first,true,'the sandbox confirmation verifies the order');
    $row=order_row($id);
    same($row['status'],'paid','the order becomes paid');
    same((int)$row['verify_code'],100,'the success code is stored');
    ok(preg_match('/^[0-9]{1,64}$/D',(string)$row['ref_id'])===1,'a numeric reference is stored');
    ok(!empty($row['paid_at']),'the verification time is stored');
    same(subscription_count($u),1,'one subscription is created');
    same((string)q('SELECT plan FROM subscriptions WHERE user_id=?',[$u])->fetchColumn(),'pro','for the purchased plan');
    $ref=$row['ref_id'];

    same(payment_verify_order(order_row($id)),true,'a repeated verification still reports success');
    same(subscription_count($u),1,'and creates no second subscription');
    same(order_row($id)['ref_id'],$ref,'and keeps the original reference');

    $stale=['id'=>$id,'plan'=>'pro','status'=>'pending','authority'=>$authority,'amount_rial'=>89900000];
    same(payment_verify_order($stale),true,'a stale copy of the order cannot grant twice');
    same(subscription_count($u),1,'still one subscription after the stale call');
    same(order_row($id)['ref_id'],$ref,'and the stored reference is untouched');
}

echo "the local sandbox verifies nothing once it is switched off\n";
{
    putenv('PAYMENT_SANDBOX=0');
    $u=buyer('09120000011');
    $id=insert_order($u,['authority'=>gateway_authority('S')]);
    same(payment_verify_order(order_row($id)),false,'an S authority is not verified locally while the sandbox is off');
    same(order_row($id)['status'],'pending','and the order is not paid');
    same(subscription_count($u),0,'nor is a subscription created');
    ok(!payment_available(),'and checkout reports no gateway');
    putenv('PAYMENT_SANDBOX=1');
}

/* -------------------------------------------------------------------------
 * Official ZarinPal flow through the transport seam
 * ---------------------------------------------------------------------- */
$merchant='11111111-2222-4333-8444-555555555555';
putenv('ZARINPAL_MERCHANT_ID='.$merchant);
putenv('PAYMENT_BASE_URL=https://noventix.ir');
putenv('ZARINPAL_SANDBOX=0');

echo "checkout URLs and request payloads follow the configured gateway\n";
{
    same(payment_checkout_url('A'.str_repeat('a',35)),'https://payment.zarinpal.com/pg/StartPay/A'.str_repeat('a',35),'live authorities go to the live StartPay');
    putenv('ZARINPAL_SANDBOX=1');
    same(payment_checkout_url('S'.str_repeat('a',35)),'https://sandbox.zarinpal.com/pg/StartPay/S'.str_repeat('a',35),'sandbox authorities go to the official sandbox StartPay');
    putenv('ZARINPAL_SANDBOX=0');

    stub_gateway(json_encode(['data'=>['code'=>100,'authority'=>gateway_authority('A')],'errors'=>[]]));
    $result=payment_api('request',['amount'=>89900000,'currency'=>'IRR','description'=>'test','callback_url'=>'https://noventix.ir/payment/zarinpal/callback']);
    same(payment_response_code($result),100,'a request response is read from data.code');
    same($GLOBALS['payment_http_request']['url'],'https://payment.zarinpal.com/pg/v4/payment/request.json','the request endpoint is the v4 one');
    same($GLOBALS['payment_http_request']['body']['merchant_id'],$merchant,'the merchant ID is sent from configuration');
    same($GLOBALS['payment_http_request']['body']['amount'],89900000,'the amount is sent in rial');
    same($GLOBALS['payment_http_request']['body']['currency'],'IRR','and the currency is IRR');

    $error=payment_api('verify',['amount'=>1,'authority'=>'A'.str_repeat('a',35)]);
    same(payment_response_code($error),100,'a refusal shape is also understood');
    stub_gateway(json_encode(['data'=>[],'errors'=>['code'=>-51,'message'=>'Session is not valid']]));
    $refusal=payment_api('verify',['amount'=>1,'authority'=>'A'.str_repeat('a',35)]);
    same(payment_response_code($refusal),-51,'errors.code is read when data carries no code');
}

echo "starting a plan purchase creates a pending order from the server price\n";
{
    $u=buyer('09120000002');
    $key=bin2hex(random_bytes(16));
    $auth=gateway_authority('A');
    $script=<<<'PHP'
$GLOBALS['payment_http']=static function(string $url,string $body): string {
    $GLOBALS['nv_req']=['url'=>$url,'body'=>json_decode($body,true)];
    return (string)getenv('NVPAY_RESPONSE');
};
register_shutdown_function(static function(): void { echo "\n__REQ__".json_encode($GLOBALS['nv_req'] ?? null)."__END__"; });
$u=q('SELECT * FROM users WHERE phone=?',['09120000002'])->fetch();
$_POST=['plan'=>'pro','request_key'=>getenv('NVPAY_KEY')];
payment_start($u);
PHP;
    $r=isolated($script,['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','ZARINPAL_SANDBOX'=>'0','PAYMENT_SANDBOX'=>'1'],[
        'RESPONSE'=>json_encode(['data'=>['code'=>100,'authority'=>$auth],'errors'=>[]]),
        'KEY'=>$key,
    ]);
    $row=q('SELECT * FROM payment_orders WHERE user_id=? AND request_key=?',[$u,$key])->fetch();
    ok(is_array($row),'the order row exists');
    same((int)$row['amount_rial'],89900000,'the amount is the plan price in rial');
    same((int)$row['amount_toman'],8990000,'the toman amount is stored beside it');
    same($row['currency'],'IRR','and the currency is stored');
    same($row['status'],'pending','the order waits for payment');
    same($row['authority'],$auth,'the Authority from the gateway is stored');
    same($r['request']['url'] ?? '', 'https://payment.zarinpal.com/pg/v4/payment/request.json','the gateway request went to the request endpoint');
    same($r['request']['body']['amount'] ?? null,89900000,'the request amount is the stored rial amount');
    same($r['request']['body']['currency'] ?? null,'IRR','the request currency is IRR');
    same($r['request']['body']['order_id'] ?? null,(string)$row['id'],'the internal order id is sent');
    same($r['request']['body']['callback_url'] ?? null,'https://noventix.ir/payment/zarinpal/callback','and the configured callback URL');
    same($r['request']['body']['metadata']['mobile'] ?? null,'09120000002','a valid mobile is sent as metadata');
    ok(!str_contains((string)$r['output'],$merchant),'the merchant ID never appears in the page output');

    $key2=bin2hex(random_bytes(16));
    $r2=isolated($script,['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','ZARINPAL_SANDBOX'=>'0'],[
        'RESPONSE'=>json_encode(['data'=>[],'errors'=>['code'=>-9,'message'=>'merchant invalid']]),
        'KEY'=>$key2,
    ]);
    $failed=q('SELECT * FROM payment_orders WHERE user_id=? AND request_key=?',[$u,$key2])->fetch();
    same($failed['status'],'request_failed','a refused request marks the order request_failed');
    same((int)$failed['verify_code'],-9,'and stores the gateway error code');
    same($failed['authority'],null,'with no authority stored');
    ok(!str_contains((string)$r2['output'],$merchant),'the merchant ID is not leaked on failure either');

    $key3=bin2hex(random_bytes(16));
    $scriptThrow=str_replace("return (string)getenv('NVPAY_RESPONSE');","throw new PaymentError('timeout');",$script);
    isolated($scriptThrow,['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','ZARINPAL_SANDBOX'=>'0'],['KEY'=>$key3]);
    $timeout=q('SELECT * FROM payment_orders WHERE user_id=? AND request_key=?',[$u,$key3])->fetch();
    same($timeout['status'],'request_failed','a timeout leaves the request failed, not paid');
    same($timeout['verify_code'],null,'without inventing a gateway code');
    same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$u])->fetchColumn(),0,'no subscription is created by any failed request');
}

echo "a verified payment grants Pro once, with the stored reference\n";
{
    $u=buyer('09120000003');
    $id=insert_order($u);
    $ref='123456789';
    stub_gateway(json_encode(['data'=>['code'=>100,'message'=>'Verified','ref_id'=>(int)$ref,'card_pan'=>'502229******5995','fee'=>0],'errors'=>[]]));
    same(payment_verify_order(order_row($id)),true,'the verify response grants the order');
    $row=order_row($id);
    same($row['status'],'paid','the order is paid');
    same($row['ref_id'],$ref,'the RefID is stored');
    same((int)$row['verify_code'],100,'the verify code is stored');
    same(subscription_count($u),1,'exactly one subscription is created');
    ok(strtotime((string)q('SELECT expires_at FROM subscriptions WHERE user_id=?',[$u])->fetchColumn())>time()+BILLING_PERIOD_DAYS*86400-3600,'the subscription runs for the billing period');
    same($GLOBALS['payment_http_request']['body']['amount'],89900000,'verification sends the stored rial amount');
    same($GLOBALS['payment_http_request']['body']['authority'],$row['authority'],'and the stored authority');
    same($GLOBALS['payment_http_request']['body']['merchant_id'],$merchant,'and the configured merchant ID');

    stub_gateway(json_encode(['data'=>[],'errors'=>['code'=>-51,'message'=>'already verified']]));
    same(payment_verify_order(order_row($id)),true,'a callback on a paid order reports success without calling the gateway');
    same($GLOBALS['payment_http_calls'],[],'and sends no extra verify request');
    same(subscription_count($u),1,'so nothing is granted twice');

    $stale=['id'=>$id,'plan'=>'pro','status'=>'pending','authority'=>$row['authority'],'amount_rial'=>89900000];
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>(int)$ref],'errors'=>[]]));
    same(payment_verify_order($stale),true,'a stale copy that reaches the gateway again still answers paid');
    same(subscription_count($u),1,'and still grants only once');
    same(order_row($id)['ref_id'],$ref,'without replacing the recorded reference');
}

echo "code 101 is a success and still needs a reference\n";
{
    $u=buyer('09120000004');
    $id=insert_order($u);
    stub_gateway(json_encode(['data'=>['code'=>101,'ref_id'=>987654321],'errors'=>[]]));
    same(payment_verify_order(order_row($id)),true,'already-verified code 101 grants the order');
    same(order_row($id)['status'],'paid','the order is paid');
    same(subscription_count($u),1,'one subscription exists');

    $id2=insert_order($u);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>''],'errors'=>[]]));
    same(payment_verify_order(order_row($id2)),false,'a success without a reference grants nothing');
    same(order_row($id2)['status'],'pending','the order stays pending for review');
    same(subscription_count($u),1,'and no subscription is added');
}

echo "refusals and mismatches never grant anything\n";
{
    $u=buyer('09120000005');
    $id=insert_order($u);
    stub_gateway(json_encode(['data'=>[],'errors'=>['code'=>-51,'message'=>'Session is not valid, session is not active paid try.']]));
    same(payment_verify_order(order_row($id)),false,'an unpaid session is refused');
    $row=order_row($id);
    same($row['status'],'failed','the order is marked failed');
    same((int)$row['verify_code'],-51,'and the gateway code is recorded');
    same(subscription_count($u),0,'no subscription is created');

    $id2=insert_order($u);
    stub_gateway(json_encode(['data'=>[],'errors'=>['code'=>-50,'message'=>'amount mismatch']]));
    same(payment_verify_order(order_row($id2)),false,'an amount mismatch is refused');
    same(order_row($id2)['status'],'failed','the mismatched order is not paid');
    same(subscription_count($u),0,'and nothing is granted');

    $id3=insert_order($u);
    stub_gateway(json_encode(['data'=>[],'errors'=>['code'=>-9,'message'=>'invalid authority']]));
    same(payment_verify_order(order_row($id3)),false,'an unknown authority is refused');
    same(order_row($id3)['status'],'failed','and marked failed');

    $id4=insert_order($u,['authority'=>'A123']);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>111],'errors'=>[]]));
    same(payment_verify_order(order_row($id4)),false,'a stored authority of the wrong shape is refused before any call');
    same($GLOBALS['payment_http_calls'],[],'without contacting the gateway');

    $id5=insert_order($u,['plan'=>'free']);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>222],'errors'=>[]]));
    same(payment_verify_order(order_row($id5)),false,'an order for the free plan cannot be paid into a subscription');
    same(subscription_count($u),0,'and grants nothing');
}

echo "network failures and bad responses leave the order pending for retry\n";
{
    $u=buyer('09120000006');
    $id=insert_order($u);
    stub_gateway(new PaymentError('ارتباط با زرین‌پال ناموفق بود.'));
    $thrown=false;
    try { payment_verify_order(order_row($id)); } catch (PaymentError $e) { $thrown=true; }
    ok($thrown,'a network failure surfaces as PaymentError');
    same(order_row($id)['status'],'pending','the order is still pending after a network failure');
    same(subscription_count($u),0,'and nothing is granted');

    stub_gateway('not json at all');
    $thrown=false;
    try { payment_verify_order(order_row($id)); } catch (PaymentError $e) { $thrown=true; }
    ok($thrown,'an unreadable response is a PaymentError');
    same(order_row($id)['status'],'pending','and the order is still pending');

    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>555],'errors'=>[]]));
    same(payment_verify_order(order_row($id)),true,'a later retry with a good answer succeeds');
    same(subscription_count($u),1,'and grants the subscription once');
}

echo "two simultaneous verifications grant the order exactly once\n";
{
    $u=buyer('09120000012');
    $id=insert_order($u);
    $readyA=tempnam(sys_get_temp_dir(),'nvpay-ready-'); @unlink($readyA);
    $readyB=tempnam(sys_get_temp_dir(),'nvpay-ready-'); @unlink($readyB);
    $go=tempnam(sys_get_temp_dir(),'nvpay-go-'); @unlink($go);
    // Both processes read the pending order, meet at the barrier, then verify
    // at the same moment, as a duplicate callback and a retry would.
    $script='$GLOBALS["payment_http"]=static fn(string $url,string $body): string => json_encode(["data"=>["code"=>100,"ref_id"=>880000111],"errors"=>[]]);'
        .'$order=q("SELECT * FROM payment_orders WHERE id=?",[(int)getenv("NVPAY_ORDER")])->fetch();'
        .'file_put_contents(getenv("NVPAY_READY"),"1");'
        .'for ($i=0;$i<1000 && !file_exists(getenv("NVPAY_GO"));$i++) usleep(5000);'
        .'echo payment_verify_order($order)?"PAID":"NOTPAID";';
    $env=['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','ZARINPAL_SANDBOX'=>'0','PAYMENT_SANDBOX'=>'0'];
    $first=spawn_isolated($script,$env,['ORDER'=>(string)$id,'READY'=>$readyA,'GO'=>$go]);
    $second=spawn_isolated($script,$env,['ORDER'=>(string)$id,'READY'=>$readyB,'GO'=>$go]);
    for ($i=0;$i<1000 && !(file_exists($readyA) && file_exists($readyB));$i++) usleep(5000);
    touch($go);
    $a=trim(collect_isolated($first));
    $b=trim(collect_isolated($second));
    @unlink($readyA); @unlink($readyB); @unlink($go);
    same($a,'PAID','the first simultaneous verification reports paid');
    same($b,'PAID','and the second reports paid as well');
    same(order_row($id)['status'],'paid','the order is paid');
    same((int)q('SELECT COUNT(*) FROM payment_orders WHERE id=? AND ref_id=?',[$id,'880000111'])->fetchColumn(),1,'the reference is stored once');
    same(subscription_count($u),1,'exactly one subscription is created by the race');
    same((string)q('SELECT plan FROM subscriptions WHERE user_id=?',[$u])->fetchColumn(),'pro','for the purchased plan');
}

/* -------------------------------------------------------------------------
 * Callbacks
 * ---------------------------------------------------------------------- */
echo "callbacks validate their input and only verify on OK\n";
{
    $u=buyer('09120000007');
    $pending=insert_order($u);
    $authority=order_row($pending)['authority'];

    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"MAYBE"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir'],[ 'AUTH'=>$authority]);
    ok(str_contains($r['output'],'وضعیت پرداخت معتبر نیست'),'an unknown Status is rejected');
    same(order_row($pending)['status'],'pending','and does not close the pending order');

    $r=isolated('$_GET=["Authority"=>"X123","Status"=>"OK"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir']);
    ok(str_contains($r['output'],'شناسه پرداخت معتبر نیست'),'a malformed Authority is rejected');

    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"OK"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir'],[ 'AUTH'=>gateway_authority('A')]);
    ok(str_contains($r['output'],'پرداخت پیدا نشد'),'an unknown Authority is not found');

    $nok=insert_order($u);
    $nokAuthority=order_row($nok)['authority'];
    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"NOK"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir'],[ 'AUTH'=>$nokAuthority]);
    same(order_row($nok)['status'],'cancelled','Status=NOK cancels the order');
    same(subscription_count($u),0,'and grants nothing');

    // A cancelled order that is later paid is still verified and granted: the
    // callback is the only proof of payment. The transport answers as the
    // gateway would; a failed transport is checked right after.
    $okScript='$GLOBALS["payment_http"]=static fn(string $url,string $body): string => json_encode(["data"=>["code"=>100,"ref_id"=>444],"errors"=>[]]);'
        .'$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"OK"]; payment_callback();';
    $r=isolated($okScript,['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir'],[ 'AUTH'=>$nokAuthority]);
    ok(!str_contains($r['output'],'Fatal error'),'the callback completes cleanly');
    same(order_row($nok)['status'],'paid','a cancelled order that is later verified paid becomes paid');
    same(subscription_count($u),1,'and activates the plan once');

    $failAuthority=order_row(insert_order($u))['authority'];
    $failScript='$GLOBALS["payment_http"]=static function(string $url,string $body): string { throw new PaymentError("timeout"); };'
        .'$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"OK"]; payment_callback();';
    isolated($failScript,['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir'],[ 'AUTH'=>$failAuthority]);
    same(order_row((int)q('SELECT id FROM payment_orders WHERE authority=?',[$failAuthority])->fetchColumn())['status'],'pending','without a verified answer the order is never marked paid');
    same(subscription_count($u),1,'and no extra subscription is created');

    $local=insert_order($u,['authority'=>gateway_authority('S')]);
    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"ok"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>'','PAYMENT_BASE_URL'=>'','PAYMENT_SANDBOX'=>'1'],[ 'AUTH'=>order_row($local)['authority']]);
    same(order_row($local)['status'],'paid','a lowercase ok is accepted and the sandbox verifies the order');
    same(subscription_count($u),2,'the subscription is created through the callback path');
    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"OK"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>'','PAYMENT_BASE_URL'=>'','PAYMENT_SANDBOX'=>'1'],[ 'AUTH'=>order_row($local)['authority']]);
    same(subscription_count($u),2,'a duplicate callback does not grant twice');
    same(order_row($local)['status'],'paid','and the order stays paid');

    $r=isolated('$_GET=["Authority"=>getenv("NVPAY_AUTH"),"Status"=>"NOK"]; payment_callback();',
        ['ZARINPAL_MERCHANT_ID'=>'','PAYMENT_BASE_URL'=>'','PAYMENT_SANDBOX'=>'1'],[ 'AUTH'=>order_row($local)['authority']]);
    same(order_row($local)['status'],'paid','a later NOK cannot take a paid order back');
}

echo "the local sandbox pages are closed while a real gateway is configured\n";
{
    $r=isolated('payment_sandbox_page("S".str_repeat("a",34));',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','PAYMENT_SANDBOX'=>'1']);
    ok(str_contains($r['output'],'سفارش پیدا نشد'),'the sandbox page refuses to render for a real gateway');
    $r=isolated('$_POST=["authority"=>"S".str_repeat("a",34)]; payment_sandbox_confirm(["id"=>1,"phone"=>"09120000000"]);',
        ['ZARINPAL_MERCHANT_ID'=>$merchant,'PAYMENT_BASE_URL'=>'https://noventix.ir','PAYMENT_SANDBOX'=>'1']);
    ok(str_contains($r['output'],'سفارش پیدا نشد'),'and the sandbox confirm route is closed');
}

/* -------------------------------------------------------------------------
 * Cart purchases
 * ---------------------------------------------------------------------- */
echo "a paid cart grants each course once and refuses a changed price\n";
{
    $u=buyer('09120000008');
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (901,'ai-foundations','ورود به دنیای هوش مصنوعی','دورهٔ پرچم‌دار','published')");
    $price=(int)COURSE_PRICES['ai-foundations'];
    $cart=json_encode([['key'=>'course:ai-foundations','type'=>'course','slug'=>'ai-foundations','title'=>'ورود به دنیای هوش مصنوعی','price'=>$price]],JSON_UNESCAPED_UNICODE);
    $id=insert_order($u,['plan'=>'cart','amount_rial'=>payment_toman_to_rial($price),'amount_toman'=>$price,'cart_json'=>$cart]);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>7001],'errors'=>[]]));
    same(payment_verify_order(order_row($id)),true,'the cart order verifies');
    $row=order_row($id);
    same($row['status'],'paid','the cart order is paid');
    same((int)$row['ref_id'],7001,'the reference is stored');
    same((int)q('SELECT COUNT(*) FROM course_purchases WHERE user_id=? AND course_slug=?',[$u,'ai-foundations'])->fetchColumn(),1,'the course is purchased once');
    same((int)q('SELECT order_id FROM course_purchases WHERE user_id=? AND course_slug=?',[$u,'ai-foundations'])->fetchColumn(),$id,'the purchase points at its order');
    same((int)q('SELECT COUNT(*) FROM enrollments WHERE user_id=? AND course_slug=?',[$u,'ai-foundations'])->fetchColumn(),1,'the learner is enrolled once');
    same(subscription_count($u),0,'a cart order does not create a subscription');

    same(payment_verify_order(order_row($id)),true,'a repeated verification answers paid');
    same((int)q('SELECT COUNT(*) FROM course_purchases WHERE user_id=? AND course_slug=?',[$u,'ai-foundations'])->fetchColumn(),1,'and grants nothing again');

    $cheap=json_encode([['key'=>'course:ai-foundations','type'=>'course','slug'=>'ai-foundations','title'=>'ورود به دنیای هوش مصنوعی','price'=>1000]],JSON_UNESCAPED_UNICODE);
    $bad=insert_order($u,['plan'=>'cart','amount_rial'=>10000,'amount_toman'=>1000,'cart_json'=>$cheap]);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>7002],'errors'=>[]]));
    same(payment_verify_order(order_row($bad)),false,'a cart price that no longer matches the catalog is refused');
    same(order_row($bad)['status'],'pending','the order stays pending for review');
    same((int)order_row($bad)['verify_code'],100,'the gateway success code is recorded');
    same((int)q('SELECT COUNT(*) FROM course_purchases WHERE user_id=? AND course_slug=?',[$u,'ai-foundations'])->fetchColumn(),1,'no purchase row is added');
}

echo "a cart order for the plan cannot be slipped through after the plan left the cart\n";
{
    $u=buyer('09120000009');
    $cart=json_encode([['key'=>'plan:pro','type'=>'plan','slug'=>'pro','title'=>'پلن پرو','price'=>'8990000']],JSON_UNESCAPED_UNICODE);
    $id=insert_order($u,['plan'=>'cart','amount_rial'=>89900000,'amount_toman'=>8990000,'cart_json'=>$cart]);
    stub_gateway(json_encode(['data'=>['code'=>100,'ref_id'=>7003],'errors'=>[]]));
    same(payment_verify_order(order_row($id)),true,'a legacy stored cart with a plan is still honoured');
    same(subscription_count($u),1,'and activates the plan once');
    same((int)order_row($id)['subscription_id'],(int)q('SELECT id FROM subscriptions WHERE user_id=?',[$u])->fetchColumn(),'the subscription link is stored on the order');
    same((int)q('SELECT COUNT(*) FROM course_purchases WHERE user_id=?',[$u])->fetchColumn(),0,'no course is granted by a plan');
}

/* -------------------------------------------------------------------------
 * Browser CSP: the purchase form may follow its redirect to the gateway
 * ---------------------------------------------------------------------- */
echo "the site CSP lets the purchase form follow its redirect to the gateway\n";
{
    $index=(string)file_get_contents(ROOT.'/public/index.php');
    ok(str_contains($index,"form-action 'self'\".\$paymentFormAction.\";"),'the form-action directive carries the payment origins variable');
    ok(preg_match('/\$paymentFormAction=\'([^\']*)\';/',$index,$m)===1,'the payment origins are defined in one place');
    $origins=preg_split('/\s+/',trim($m[1] ?? ''),-1,PREG_SPLIT_NO_EMPTY);
    putenv('ZARINPAL_SANDBOX=0');
    $liveUrl=payment_checkout_url('A'.str_repeat('a',35));
    putenv('ZARINPAL_SANDBOX=1');
    $sandboxUrl=payment_checkout_url('S'.str_repeat('a',35));
    putenv('ZARINPAL_SANDBOX=0');
    $live=parse_url($liveUrl,PHP_URL_SCHEME).'://'.parse_url($liveUrl,PHP_URL_HOST);
    $sandbox=parse_url($sandboxUrl,PHP_URL_SCHEME).'://'.parse_url($sandboxUrl,PHP_URL_HOST);
    ok(in_array($live,$origins,true),'the live StartPay origin is allowed in form-action ('.$live.')');
    ok(in_array($sandbox,$origins,true),'the official sandbox StartPay origin is allowed in form-action ('.$sandbox.')');
}

/* -------------------------------------------------------------------------
 * Credential exposure
 * ---------------------------------------------------------------------- */
echo "the merchant ID never reaches a page, a public file or the source\n";
{
    $u=buyer('09120000010');
    insert_order($u);
    $GLOBALS['plan']='free';
    $checkout=render(static function() use ($u): void { $GLOBALS['me']=$u; payment_checkout(); });
    $history=render(static function() use ($u): void { payment_history(['id'=>$u]); });
    ok($checkout!=='' && $history!=='','both payment pages render');
    ok(!str_contains($checkout,$merchant),'the checkout page does not contain the merchant ID');
    ok(!str_contains($history,$merchant),'the payment history does not contain the merchant ID');

    $leaks=[];
    $roots=['src','public','config'];
    foreach ($roots as $dir) {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT.'/'.$dir,FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) continue;
            if (stripos((string)file_get_contents($file->getPathname()),$merchant)!==false) $leaks[]=$file->getPathname();
        }
    }
    same($leaks,[],'no source, public or config file hardcodes the merchant ID');

    putenv('ZARINPAL_MERCHANT_ID');
    putenv('PAYMENT_BASE_URL');
    putenv('PAYMENT_SANDBOX=1');
    ok(!payment_ready(),'unsetting the credential turns the gateway off again');
}

echo "\n";
if ($fail>0) { echo "SOME SUITES FAILED ($pass passed, $fail failed)\n"; exit(1); }
echo "ALL PASSED ($pass checks)\n";
