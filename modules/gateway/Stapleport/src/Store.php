<?php
declare(strict_types=1);

namespace Stapleport\CubeCart;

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
            || !in_array($row['state'], ['pending','confirming','expired','review',$i['chain']===78756?'simulated':'paid'], true)
            || $i['id'] !== $row['ref'] || $data['terms']['transactionId'] !== $row['txn']) {
            throw new RuntimeException('Order configuration changed');
        }
        return $data + ['state'=>$row['state'], 'key'=>$row['secret'], 'checked'=>(int)$row['checked']];
    }

    public function order(array $terms): array
    {
        if (!$this->enabled) {
            throw new RuntimeException('Gateway disabled');
        }
        $txn = $terms['transactionId'];
        $order = $this->lookup('txn', $txn);
        if ($order !== null) {
            if ($order['terms'] !== $terms) {
                throw new RuntimeException('Order mismatch');
            }
            return $order;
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
            return $order['state'];
        }
        $test = $order['invoice']['chain'] === 78756;
        $state = (new Collect($test))->check($order['invoice'], function () use ($order) {
            $record = $this->db->prepare("UPDATE sp_orders SET state='confirming' WHERE secret=? AND state='pending'");
            $record->execute([$order['key']]);
        });
        if (!in_array($state, ['pending','confirming','expired','review',$test?'simulated':'paid'], true)) {
            throw new RuntimeException('Inconsistent state');
        }
        $update = $this->db->prepare("UPDATE sp_orders SET state=CASE
            WHEN state='confirming' AND ?='pending' THEN 'confirming'
            WHEN state='confirming' AND ?='expired' THEN 'review' ELSE ? END,
            checked=? WHERE secret=? AND state IN ('pending','confirming')");
        $update->execute([$state,$state,$state,time(),$order['key']]);
        return $this->lookup('secret', $order['key'])['state'];
    }

    public function byTransaction(string $id): ?array
    {
        return $this->lookup('txn',$id);
    }

    public function find(string $key): ?array
    {
        return $this->lookup("secret", $key);
    }

    public function view(string $key): array
    {
        $order = $this->lookup('secret', $key);
        if (!$order) {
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
