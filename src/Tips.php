<?php
declare(strict_types=1);

namespace Azuriom\Plugin\Stapleport;

require_once __DIR__.'/Collect.php';
require_once __DIR__.'/Quote.php';
require_once __DIR__.'/Store.php';

final class Tips
{
    private static function settings(): ?array
    {
        $mode = getenv('SP_MODE') ?: 'test';
        $currency = getenv('SP_CURRENCY') ?: 'USD';
        $total = getenv('SP_AMOUNT');
        $path = realpath((string)getenv('SP_DB'));
        $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $wallet = (string)getenv('SP_TREASURY');
        $origin = (string)getenv('SP_ORIGIN');
        if (!in_array($mode, ['live','test'], true) || !in_array($currency, ['USD','EUR'], true)
            || !preg_match('/^(0|[1-9][0-9]{0,3})\.[0-9]{2}$/D', (string)$total) || $total === '0.00'
            || !$root || !$path || str_starts_with($path, $root.'/') || !is_file($path) || !is_writable($path)
            || !Collect::valid_treasury($wallet)
            || !preg_match('~^(https://[a-z0-9.-]+|http://127\.0\.0\.1)(:[0-9]+)?$~D', $origin)
            || explode('//', $origin)[1] !== ($_SERVER['HTTP_HOST'] ?? '')) {
            return null;
        }
        return compact('mode','currency','total','path','wallet','origin');
    }

    public static function button(): string
    {
        $s = self::settings();
        if (!$s) {
            return '';
        }
        $label = $s['mode'] === 'test' ? 'Try a test tip' : 'Send a tip';
        return '<form method="post" action="?sp_tip=1"><button type="submit">'.$label.' · '.$s['total'].' '.$s['currency'].'</button></form>';
    }

    public static function route(): void
    {
        if (!isset($_GET['sp_tip']) && !isset($_GET['sp_checkout']) && !isset($_GET['sp_status'])) {
            return;
        }
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        $s = self::settings();
        if (!$s || count($_GET) !== 1) {
            http_response_code(404);
            exit;
        }
        try {
            $store = new Store($s['path'], $s['wallet'], $s['mode'] === 'test');
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['sp_tip'] ?? '') === '1'
                && ($_SERVER['HTTP_ORIGIN'] ?? '') === $s['origin']) {
                $lock = fopen($s['path'].'.last', 'c+');
                if (!$lock || !flock($lock, LOCK_EX | LOCK_NB) || (int)stream_get_contents($lock) > time()-3) {
                    http_response_code(429);
                    exit('Please wait a few seconds and retry.');
                }
                rewind($lock);
                fwrite($lock, (string)time());
                $order = $store->order(['transactionId'=>bin2hex(random_bytes(16)),
                    'currency'=>$s['currency'],'total'=>$s['total']], null);
                header('Location: ?sp_checkout='.$order['key'], true, 303);
                exit;
            }
            $key = $_GET['sp_checkout'] ?? $_GET['sp_status'] ?? '';
            if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !is_string($key) || !preg_match('/^[a-f0-9]{48}$/D', $key)) {
                http_response_code(400);
                exit;
            }
            if (isset($_GET['sp_checkout'])) {
                header('Content-Type: text/html; charset=utf-8');
                readfile(dirname(__DIR__).'/public/checkout.html');
                exit;
            }
            header('Content-Type: application/json');
            echo json_encode($store->view($key), JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            http_response_code(503);
            exit('Checkout unavailable. Please retry later.');
        }
        exit;
    }
}
