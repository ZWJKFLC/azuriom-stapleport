<?php

namespace Azuriom\Plugin\Stapleport;

use Azuriom\Plugin\Shop\Models\Gateway;
use Azuriom\Plugin\Shop\Models\Payment;
use Illuminate\Http\Request;

final class Checkout
{
    public function show(Request $request, Gateway $gateway, Payment $payment)
    {
        abort_unless($gateway->type === 'stapleport' && $payment->gateway_type === 'stapleport'
            && $payment->user_id == auth()->id(), 404);
        $status = $request->has('sp_status');
        $key = $request->query($status ? 'sp_status' : 'sp_checkout');
        abort_unless(is_string($key) && preg_match('/^[a-f0-9]{48}$/D', $key), 404);
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY'];
        if (!$status) {
            return response(file_get_contents(__DIR__.'/../public/checkout.html'), 200, $headers);
        }
        try {
            $view = (new Method($gateway))->status($payment, $key);
            if (in_array($view['state'], ['paid','test_paid','review','expired'], true)) {
                $view['back'] = route('shop.home', [], false);
            }
            return response()->json($view, 200, $headers);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => 'Checkout unavailable'], 409, $headers);
        }
    }
}
