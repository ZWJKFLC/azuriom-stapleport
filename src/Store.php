<?php
declare(strict_types=1);

namespace Azuriom\Plugin\Stapleport;

use PDO;
use RuntimeException;

final class Store
{
    private PDO $db;
    private Collect $collect;

    public function __construct(string $database, private string $treasury, private bool $test, private bool $enabled = true)
    {
        if (($enabled && !Collect::valid_treasury($treasury)) || !str_starts_with($database, '/') || !is_file($database)) {
            throw new RuntimeException('Pre-create a private SQLite file and set a valid treasury');
        }
        $this->db = new PDO('sqlite:'.$database, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=3000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sp_orders (
            txn TEXT PRIMARY KEY NOT NULL, secret TEXT UNIQUE NOT NULL, ref TEXT UNIQUE NOT NULL,
            payload TEXT NOT NULL, state TEXT NOT NULL, checked INTEGER NOT NULL DEFAULT 0)');
        $this->collect = new Collect($test);
    }

    private function lookup(string $field, string $value): ?array
    {
        $query = $this->db->prepare("SELECT * FROM sp_orders WHERE $field=?");
        $query->execute([$value]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $data = json_decode($row['payload'], true, 32, JSON_THROW_ON_ERROR);
        $i = $data['invoice'];
        if (!in_array($i['chain'], [56, 78756], true) || !Collect::valid_treasury($i['treasury'])
            || $i['amount'] !== $data['quote']['amount']
            || !in_array($row['state'], ['pending','confirming','expired','review', ...($i['chain']===78756?['simulated']:['verified','delivering','paid'])], true)
            || $i['id'] !== $row['ref'] || $data['terms']['transactionId'] !== $row['txn']) {
            throw new RuntimeException('Order configuration changed');
        }
        return $data + ['state'=>$row['state'], 'key'=>$row['secret'], 'checked'=>(int)$row['checked']];
    }

    public function order(array $terms, ?string $ref): array
    {
        if (!$this->enabled) {
            throw new RuntimeException('Gateway disabled');
        }
        $txn = $terms['transactionId'];
        $order = $this->lookup('txn', $txn);
        if ($order !== null) {
            if ($order['terms'] !== $terms || ($ref !== null && $order['invoice']['id'] !== $ref)) {
                throw new RuntimeException('Order mismatch');
            }
            return $order;
        }
        if ($ref !== null) {
            throw new RuntimeException('Unknown order');
        }
        $quote = Quote::fetch($terms['currency'], $terms['total']);
        $invoice = $this->collect->create($this->treasury, bin2hex(random_bytes(16)), $quote['amount']);
        $key = bin2hex(random_bytes(24));
        $payload = json_encode(compact('terms','quote','invoice'), JSON_THROW_ON_ERROR);
        $insert = $this->db->prepare("INSERT INTO sp_orders(txn,secret,ref,payload,state) VALUES (?,?,?,?,?)");
        $insert->execute([$txn,$key,$invoice['id'],$payload,empty($invoice['observed'])?'pending':'confirming']);
        return $this->lookup('txn', $txn);
    }

    public function status(array $order): string
    {
        if (!in_array($order['state'], ['pending','confirming'], true)) {
            return self::display($order['state']);
        }
        $test = $order['invoice']['chain'] === 78756;
        $state = (new Collect($test))->check($order['invoice'], function () use ($order) {
            $record = $this->db->prepare("UPDATE sp_orders SET state='confirming' WHERE secret=? AND state='pending'");
            $record->execute([$order['key']]);
        });
        if (!in_array($state, ['pending','confirming','expired','review',$test?'simulated':'paid'], true)) {
            throw new RuntimeException('Inconsistent state');
        }
        if ($state === 'paid') {
            $state = 'verified';
        }
        $update = $this->db->prepare("UPDATE sp_orders SET state=CASE
            WHEN state='confirming' AND ?='pending' THEN 'confirming'
            WHEN state='confirming' AND ?='expired' THEN 'review' ELSE ? END,
            checked=? WHERE secret=? AND state IN ('pending','confirming')");
        $update->execute([$state,$state,$state,time(),$order['key']]);
        return self::display($this->lookup('secret', $order['key'])['state']);
    }

    private static function display(string $state): string
    {
        return match ($state) {
            'verified' => 'paid',
            'delivering' => 'review',
            default => $state,
        };
    }

    public function claim(string $key): bool
    {
        $query = $this->db->prepare("UPDATE sp_orders SET state='delivering', checked=? WHERE secret=? AND state='verified'");
        $query->execute([time(), $key]);
        return $query->rowCount() === 1;
    }

    public function delivered(string $key): void
    {
        $query = $this->db->prepare("UPDATE sp_orders SET state='paid', checked=? WHERE secret=? AND state IN ('delivering','verified')");
        $query->execute([time(), $key]);
    }

    public function due(bool $urgent, int $limit): array
    {
        $where = $urgent ? 'BETWEEN' : 'NOT BETWEEN';
        $query = $this->db->prepare("SELECT txn, checked FROM sp_orders
            WHERE state IN ('pending','confirming','verified','delivering') AND checked <= :due
            AND CASE WHEN state='verified' THEN :now WHEN json_valid(payload)
                THEN coalesce(json_extract(payload,'$.invoice.expires'),0) ELSE 0 END $where :now AND :soon
            ORDER BY checked, txn LIMIT :size");
        $now = time();
        $query->bindValue(':due', $now-30, PDO::PARAM_INT);
        $query->bindValue(':now', $now, PDO::PARAM_INT);
        $query->bindValue(':soon', $now+180, PDO::PARAM_INT);
        $query->bindValue(':size', $limit, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function take(string $txn): ?array
    {
        $query = $this->db->prepare("UPDATE sp_orders SET checked=? WHERE txn=? AND checked<=?
            AND state IN ('pending','confirming','verified','delivering')");
        $query->execute([time(), $txn, time()-30]);
        return $query->rowCount() ? $this->lookup('txn', $txn) : null;
    }

    public function contains(string $key): bool
    {
        return $this->lookup('secret', $key) !== null;
    }

    public function view(string $key, array $terms): array
    {
        $order = $this->lookup('secret', $key);
        if (!$order || $order['terms'] !== $terms) {
            throw new RuntimeException('Unknown order');
        }
        $state = $this->status($order);
        $i = $order['invoice'];
        $test = $i['chain'] === 78756;
        if ($state === 'pending' && (!$this->enabled || $test !== $this->test
            || strtolower($this->treasury) !== strtolower($i['treasury']))) {
            $state = 'unavailable';
        }
        return [
            'invoice'=>['id'=>$i['id'],'amount'=>$i['amount'],'address'=>$state==='pending'?$i['wallet']:null,'chainId'=>$i['chain'],
                'expiresAt'=>$i['expires']*1000,'symbol'=>$test?'USDSP':'USDT',
                'token'=>$test?'0x0000000000000000000000000000000000000000':'0x55d398326f99059fF775485246999027B3197955'],
            'state'=>$state === 'simulated'?'test_paid':$state, 'rate'=>$order['quote']['label'],
        ];
    }
}
