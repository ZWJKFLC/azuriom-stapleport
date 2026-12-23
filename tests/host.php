<?php
declare(strict_types=1);

namespace Azuriom\Plugin\Shop\Payment;

PHP_SAPI === 'cli' or exit;

class PaymentMethod
{
    public function __construct(protected object $gateway) {}
    protected function processPayment($payment): void
    {
        $payment->delivered++;
        if ($GLOBALS['failDelivery'] ?? false) {
            throw new \RuntimeException('Interrupted delivery');
        }
        $payment->status = 'completed';
    }
}

namespace Azuriom\Plugin\Shop\Models;

class Gateway
{
    public static function query(): self { return new self; }
    public function findOrFail(int $id): object { return $GLOBALS['gateway']; }
}

class Payment
{
    public static function query(): self { return $GLOBALS['payment']; }
    public int $id = 1, $user_id = 42, $delivered = 0;
    public string $gateway_type = 'stapleport', $currency = 'USD', $transaction_id = 'test1', $status = 'pending';
    public float $price = 1.00;
    public array $cart = ['sku'=>1];
    public function isPending(): bool { return $this->status === 'pending'; }
    public function isCompleted(): bool { return $this->status === 'completed'; }
    public function fresh(): self { return $GLOBALS['payment']; }
    public function items(): self { return $this; }
    public function orderBy(): self { return $this; }
    public function get(): object { return (object) ['map'=>$this]; }
    public function getRawOriginal(): array { return $this->cart; }
    public static function lockForUpdate(): self { return $GLOBALS['payment']; }
    public function findOrFail(): self { return $this; }
}

namespace Illuminate\Console;

class Command {}

namespace Illuminate\Support\Facades;

class Cache
{
    public static function lock(): self { return new self; }
    public function block($time, $fn) { return $fn(); }
}
class DB
{
    public static function transaction($fn) { return $fn(); }
}

namespace Azuriom\Plugin\Stapleport;

use Azuriom\Plugin\Shop\Models\Payment;

require __DIR__.'/fixture.php';
foreach (['Collect','Quote','Store','Method','Scan'] as $name) {
    require __DIR__.'/../src/'.$name.'.php';
}

function auth(): object { return new class { public function id(): int { return ($GLOBALS['offline'] ?? false) ? 0 : 42; } }; }
function storage_path(string $path): string { return $GLOBALS['dir'].'/'.basename($path); }
function abort_unless(bool $ok, int $code): void
{
    if (!$ok) {
        throw new \RuntimeException((string) $code);
    }
}

$gateway = new class {
    public int $id = 2;
    public string $type = 'stapleport';
    public bool $is_enabled = true;
    public array $data = ['mode'=>'live','treasury'=>TREASURY];
    public function fresh(): object { return $this; }
};
$dir = __DIR__.'/host-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
$file = storage_path('app/stapleport-live.sqlite');
touch($file);
try {
    $payment = new Payment;
    $method = new Method($gateway);
    $terms = (new \ReflectionMethod($method, 'terms'))->invoke($method, $payment);
    prepareOrder(false, 1);
    $key = (new Store($file, TREASURY, false))->order($terms, null)['key'];
    $check = static function () use ($method, &$payment, $key) { return $method->status(clone $payment, $key); };
    expectState($check(), 'pending');
    $initial = clone $payment;
    foreach (['user_id'=>43,'price'=>2.00,'status'=>'completed','cart'=>['sku'=>2],'gateway_type'=>'other'] as $field=>$value) {
        $payment->$field = $value;
        rejected($check);
        $payment = clone $initial;
    }
    $hook = static function () use (&$payment) { $payment->status = 'completed'; };
    rejected($check);
    $hook = null;
    $payment = clone $initial;
    $gateway->data['mode'] = 'test';
    expectState($check(), 'unavailable');
    $gateway->is_enabled = false;
    $order['live_received'] = (string) DUE;
    $rpc = DUE;
    $height = '0x2';
    $hook = static function () use (&$payment) { $payment->gateway_type = 'other'; };
    rejected($check);
    verify(!$payment->delivered, 'different gateway fulfilled');
    $payment = clone $initial;
    $hook = null;
    expectState($check(), 'paid');
    expectState($check(), 'paid');
    verify($payment->delivered === 1, 'duplicate delivery');
    $db = new \PDO('sqlite:'.$file);
    $seed = static function(int $number) use ($method, $file, &$payment): array {
        $payment = new Payment;
        $payment->id = $number;
        $payment->transaction_id = 'test'.$number;
        $terms = (new \ReflectionMethod($method, 'terms'))->invoke($method, $payment);
        prepareOrder(false, $number);
        $store = new Store($file, TREASURY, false);
        $key = $store->order($terms, null)['key'];
        $GLOBALS['order']['live_received'] = (string) DUE;
        $GLOBALS['rpc'] = DUE;
        $GLOBALS['height'] = '0x2';
        return [$store,$key,$terms];
    };
    [$store,$key,$terms] = $seed(2);
    $offline = true;
    $failure = 'rpc';
    verify(Scan::batch(2)['retry']===[2], 'failure must be visible');
    verify(Scan::batch(2)['retry']===[] && !$payment->delivered, 'cooldown');
    $failure = '';
    $db->exec("UPDATE sp_orders SET checked=0 WHERE txn='test2'");
    rejected(static fn()=>$method->status($payment, $key));
    verify(Scan::batch(2)['checked']===1 && $payment->delivered===1, 'no session, disabled gateway');
    verify(Scan::batch(2)['checked']===0 && $payment->delivered===1, 'repeated batch');
    $offline = false;
    expectState($method->status($payment, $key), 'paid');
    verify($payment->delivered===1, 'frontend after scanner');
    [$store,$key,$terms] = $seed(3);
    $payment->gateway_type = 'other';
    verify(Scan::batch(2)['retry']===[3] && !$payment->delivered, 'different channel');
    $payment->gateway_type = 'stapleport';
    expectState($store->view($key, $terms), 'paid');
    $db->exec("UPDATE sp_orders SET checked=0 WHERE txn='test3'");
    verify(Scan::batch(2)['checked']===1 && $payment->delivered===1, 'interruption before fulfillment');
    [$store,$key,$terms] = $seed(4);
    $failDelivery = true;
    verify(Scan::batch(2)['retry']===[4] && $payment->delivered===1, 'delivery interrupted');
    $failDelivery = false;
    $db->exec("UPDATE sp_orders SET checked=0 WHERE txn='test4'");
    verify(Scan::batch(2)['review']===[4], 'manual reconciliation required');
    expectState($method->status($payment, $key), 'review');
    verify($payment->delivered===1, 'uncertain game rewards were replayed');
    [$store,$key,$terms] = $seed(5);
    $db->exec("UPDATE sp_orders SET state='paid' WHERE txn='test5'");
    expectState($method->status($payment, $key), 'review');
    verify(!$payment->delivered, 'legacy paid claim replayed');
    $testFile = storage_path('app/stapleport-test.sqlite');
    touch($testFile);
    prepareOrder(true, 6);
    $payment->id = 6;
    $payment->transaction_id = 'test6';
    $terms = (new \ReflectionMethod($method, 'terms'))->invoke($method, $payment);
    $test = new Store($testFile,TREASURY,true);
    $key = $test->order($terms, null)['key'];
    $order['live_received'] = (string) DUE;
    $rpc = DUE;
    $height = '0x2';
    verify(Scan::batch(2)['checked']===1 && !$payment->delivered, 'test scan must never fulfill');
    expectState($method->status($payment, $key), 'test_paid');
    unlink($testFile);
    [$store, $key, $terms] = $seed(7);
    $db->exec("UPDATE sp_orders SET checked=0 WHERE txn='test7'");
    $GLOBALS['clockOffset'] = 125;
    $order['status'] = 'expired';
    $report = Scan::batch(10);
    verify(in_array(7, $report['review'], true) && $payment->delivered === 0, 'late verification requires review');
    $GLOBALS['clockOffset'] = 0;
    for ($n=10; $n<=15; $n++) {
        $seed($n);
    }
    $db->exec("UPDATE sp_orders SET payload=json_set(payload, '$.invoice.expires', strftime('%s','now')+500) WHERE txn='test12'");
    $badGateway = $gateway->type;
    $gateway->type='other';
    $report = Scan::batch(2);
    verify($report['remaining'] && $report['retry']===[10,12], 'bounded scan must reserve an ordinary slot');
    $report = Scan::batch(2);
    verify($report['remaining'] && $report['retry']===[11,13], 'failed priority checks cannot starve later orders');
    $gateway->type=$badGateway;
    echo "Azuriom host tests passed\n";
} finally {
    if (isset($testFile) && is_file($testFile)) {
        unlink($testFile);
    }
    unlink($file);
    rmdir($dir);
}
