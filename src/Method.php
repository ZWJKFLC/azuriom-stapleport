<?php

namespace Azuriom\Plugin\Stapleport;

use Azuriom\Plugin\Shop\Cart\Cart;
use Azuriom\Plugin\Shop\Models\Payment;
use Azuriom\Plugin\Shop\Payment\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Method extends PaymentMethod
{
    protected $id = 'stapleport';
    protected $name = 'Stapleport Collect';

    public function view(): string
    {
        return 'stapleport::config';
    }

    public function rules(): array
    {
        return [
            'mode' => 'required|in:test,live',
            'treasury' => ['required', 'string', function ($attribute, $value, $fail) {
                if (!Collect::valid_treasury((string) $value)) {
                    $fail('Use a public receiving wallet.');
                }
            }],
        ];
    }

    public function image(): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="44"><rect width="160" height="44" rx="10" fill="#102847"/><text x="80" y="29" text-anchor="middle" fill="white" font-family="sans-serif" font-size="20">Stapleport</text></svg>');
    }

    public function notification(Request $request, ?string $paymentId)
    {
        abort(404);
    }

    public function success(Request $request)
    {
        abort(404);
    }

    private function store(): Store
    {
        abort_unless($this->gateway?->is_enabled && $this->gateway->type === $this->id, 403);
        $data = $this->gateway->data;
        abort_unless(in_array($data['mode'] ?? '', ['test', 'live'], true), 503);
        $path = storage_path('app/stapleport-'.$data['mode'].'.sqlite');
        if (!is_file($path) && ($file = @fopen($path, 'x'))) {
            chmod($path, 0600);
            fclose($file);
        }
        return new Store($path, $data['treasury'], $data['mode'] === 'test');
    }

    private function historical(string $key): Store
    {
        $data = $this->gateway->data;
        $wallet = (string) ($data['treasury'] ?? '');
        foreach (['test', 'live'] as $mode) {
            $path = storage_path('app/stapleport-'.$mode.'.sqlite');
            if (!is_file($path)) {
                continue;
            }
            $enabled = $this->gateway->is_enabled && ($data['mode'] ?? '') === $mode
                && Collect::valid_treasury($wallet);
            $store = new Store($path, $wallet, $mode === 'test', $enabled);
            if ($store->contains($key)) {
                return $store;
            }
        }
        throw new \RuntimeException('Unknown order');
    }

    private function terms(Payment $payment, bool $worker = false): array
    {
        abort_unless($payment->gateway_type === $this->id && ($worker || $payment->user_id == auth()->id())
            && ($payment->isPending() || $payment->isCompleted()), 404);
        return [
            'transactionId' => $payment->transaction_id,
            'gateway' => $this->gateway->id,
            'payment' => $payment->id,
            'owner' => $payment->user_id,
            'currency' => $payment->currency,
            'total' => number_format($payment->price, 2, '.', ''),
            'items' => hash('sha256', json_encode($payment->items()->orderBy('id')->get()->map->getRawOriginal(), JSON_THROW_ON_ERROR)),
        ];
    }

    public function startPayment(Cart $cart, float $amount, string $currency)
    {
        abort_unless(auth()->check(), 403);
        abort_if($cart->isEmpty() || $cart->giftcards()->isNotEmpty() || !in_array($currency, ['USD', 'EUR'], true)
            || $amount <= 0 || abs($amount - round($amount, 2)) > 0.000001, 422);
        $store = $this->store();
        $payment = $this->createPayment($cart, $amount, $currency, bin2hex(random_bytes(16)));
        $order = $store->order($this->terms($payment->fresh()), null);
        return redirect()->route('stapleport.checkout', [
            'gateway' => $this->gateway->id, 'payment' => $payment->id, 'sp_checkout' => $order['key'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function status(Payment $payment, string $key): array
    {
        $this->terms($payment);
        return $this->verify($payment, $key, $this->historical($key), false);
    }

    public function reconcile(Payment $payment, string $key, Store $store): string
    {
        abort_unless(PHP_SAPI === 'cli' && $this->gateway->type === $this->id, 403);
        return $this->verify($payment, $key, $store, true)['state'];
    }

    private function verify(Payment $payment, string $key, Store $store, bool $worker): array
    {
        $terms = $this->terms($payment, $worker);
        $view = $store->view($key, $terms);
        $current = $payment->fresh();
        abort_unless($current && $terms === $this->terms($current, $worker)
            && ($current->isPending() || in_array($view['state'], ['paid','review'], true)), 409);
        if ($view['state'] === 'pending') {
            $gateway = $this->gateway->fresh();
            abort_unless($gateway && $gateway->is_enabled && $gateway->type === $this->id
                && $gateway->data === $this->gateway->data, 409);
        }
        if ($view['state'] === 'paid' && $view['invoice']['chainId'] === 56) {
            $complete = Cache::lock('sp-deliver-'.$payment->id, 120)->block(4, function () use ($payment, $terms, $worker, $store, $key) {
                $delivered = DB::transaction(function () use ($payment, $terms, $worker, $store, $key) {
                    $locked = Payment::lockForUpdate()->findOrFail($payment->id);
                    abort_unless($terms === $this->terms($locked, $worker), 409);
                    if ($locked->isCompleted()) {
                        return true;
                    }
                    if (!$store->claim($key)) {
                        return false;
                    }
                    $this->processPayment($locked);
                    return $locked->fresh()->isCompleted();
                });
                if ($delivered) {
                    $store->delivered($key);
                }
                return $delivered;
            });
            if (!$complete) {
                $view['state'] = 'review';
            }
        }
        return $view;
    }
}
