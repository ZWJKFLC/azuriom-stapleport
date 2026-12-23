<?php
declare(strict_types=1);

namespace Azuriom\Plugin\Stapleport;

use Azuriom\Plugin\Shop\Models\Gateway;
use Azuriom\Plugin\Shop\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class Scan extends Command
{
    protected $signature = 'stapleport:scan {--limit=20}';
    protected $description = 'Reconcile issued Collect invoices against Shop payments';

    public function handle(): int
    {
        $limit = (int)$this->option('limit');
        if (PHP_SAPI !== 'cli' || $limit < 2 || $limit > 100) {
            return 2;
        }
        try {
            $report = Cache::lock('sp-checkout-scan', 180)->block(1, static fn() => self::batch($limit));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));
            return $report['retry'] || $report['review'] || $report['remaining'] ? 1 : 0;
        } catch (Throwable) {
            $this->error('Check the private payment database, cache and running jobs.');
            return 2;
        }
    }

    public static function batch(int $limit): array
    {
        $until = hrtime(true) + 45000000000;
        $report = ['checked'=>0, 'retry'=>[], 'review'=>[], 'remaining'=>false];
        $queues = [[], []];
        foreach (['live','test'] as $mode) {
            $path = storage_path('app/stapleport-'.$mode.'.sqlite');
            if (!is_file($path)) {
                continue;
            }
            try {
                $store = new Store($path, '', $mode === 'test', false);
                foreach ([0,1] as $index) {
                    foreach ($store->due($index===0, $limit+1) as $row) {
                        $queues[$index][] = [$store, $mode, $row['txn'], $row['checked']];
                    }
                }
            } catch (Throwable) {
                $report['retry'][] = $mode;
            }
        }
        foreach ([0,1] as $index) {
            usort($queues[$index], static fn($a, $b) => $a[3] <=> $b[3]);
        }
        for ($i=0; $queues[0] || $queues[1]; $i++) {
            if ($i >= $limit || hrtime(true) >= $until) {
                $report['remaining'] = true;
                break;
            }
            [$store,$mode,$txn] = array_shift($queues[$i%2]) ?? array_shift($queues[1-$i%2]);
            $id = null;
            try {
                $order = $store->take($txn);
                if (!$order) {
                    continue;
                }
                $terms = $order['terms'];
                $id = (int)$terms['payment'];
                if ($order['state'] === 'delivering' || ($order['invoice']['chain']===78756) !== ($mode==='test')) {
                    $report['review'][] = $id;
                    continue;
                }
                $payment = Payment::query()->findOrFail($id);
                $gateway = Gateway::query()->findOrFail($terms['gateway']);
                $state = (new Method($gateway))->reconcile($payment, $order['key'], $store);
                $report['checked']++;
                if ($state === 'review') {
                    $report['review'][] = $id;
                }
            } catch (Throwable) {
                $report['retry'][] = $id ?? $mode;
            }
        }
        return $report;
    }
}
