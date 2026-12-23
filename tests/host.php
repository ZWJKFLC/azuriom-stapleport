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
        $payment->status = 'completed';
    }
}

namespace Azuriom\Plugin\Shop\Models;

class Payment
{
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
foreach (['Collect','Quote','Store','Method'] as $name) {
    require __DIR__.'/../src/'.$name.'.php';
}

function auth(): object { return new class { public function id(): int { return 42; } }; }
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
    echo "Azuriom host tests passed\n";
} finally {
    unlink($file);
    rmdir($dir);
}
