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
        $this->db->exec('CREATE TABLE IF NOT EXISTS sp_checks (
            ref TEXT PRIMARY KEY NOT NULL, attempted INTEGER NOT NULL, outcome TEXT NOT NULL, actor TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS sp_history (
            ref TEXT PRIMARY KEY NOT NULL, txn TEXT NOT NULL, payload TEXT NOT NULL, retired INTEGER NOT NULL, actor TEXT NOT NULL)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS sp_retired_orders ON sp_history(txn)');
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
        $history = $this->db->prepare('SELECT payload FROM sp_history WHERE txn=? ORDER BY rowid DESC LIMIT 1');
        $history->execute([$txn]);
        if (($saved = $history->fetchColumn()) !== false) {
            $previous = json_decode($saved, true, 32, JSON_THROW_ON_ERROR);
            $sameOrder = static fn(array $data) => array_diff_key($data, ['session'=>true]);
            if ($sameOrder($previous['terms']) !== $sameOrder($terms)
                || $previous['invoice']['chain'] !== $this->collect->chain
                || strtolower($previous['invoice']['treasury']) !== strtolower($this->treasury)) {
                throw new RuntimeException('Renewal terms changed');
            }
        }
        $quote = Quote::fetch($terms['currency'], $terms['total']);
        $invoice = $this->collect->create($this->treasury, bin2hex(random_bytes(16)), $quote['amount']);
        $key = bin2hex(random_bytes(24));
        $payload = json_encode(compact('terms','quote','invoice'), JSON_THROW_ON_ERROR);
        $insert = $this->db->prepare("INSERT INTO sp_orders(txn,secret,ref,payload,state) VALUES (?,?,?,?,?)");
        $insert->execute([$txn,$key,$invoice['id'],$payload,empty($invoice['observed'])?'pending':'confirming']);
        return $this->lookup('txn', $txn);
    }

    public function status(array $order, bool $changed = false): string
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
        if ($changed && in_array($state, ['paid','simulated','confirming'], true)) {
            $state = 'review';
        }
        $update = $this->db->prepare("UPDATE sp_orders SET state=CASE
            WHEN state='confirming' AND ?='pending' THEN 'confirming'
            WHEN state='confirming' AND ?='expired' THEN 'review' ELSE ? END,
            checked=? WHERE secret=? AND state IN ('pending','confirming')");
        $update->execute([$state,$state,$state,time(),$order['key']]);
        return $this->lookup('secret', $order['key'])['state'];
    }

    public function scheduled(int $limit): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new RuntimeException('Use a batch size from 1 to 100');
        }
        $now = time();
        $select = "SELECT o.txn, o.ref FROM sp_orders o LEFT JOIN sp_checks c ON c.ref=o.ref
            WHERE (o.state IN ('pending','confirming') OR (o.state='paid' AND COALESCE(c.outcome,'') <> 'settled'))
            AND COALESCE(c.attempted,0) <= ".($now-20);
        $order = ' ORDER BY COALESCE(c.attempted,0),o.rowid LIMIT ';
        $urgent = " AND (o.state='paid' OR (CASE WHEN json_valid(o.payload)
            THEN json_extract(o.payload,'$.invoice.expires') END BETWEEN ".($now-60).' AND '.($now+120).'))';
        $rows = $this->db->query($select.$urgent.$order.intdiv($limit,2))->fetchAll(PDO::FETCH_KEY_PAIR);
        $rows += $this->db->query($select.$order.$limit)->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_slice($rows, 0, $limit, true);
    }

    public function record(string $ref, string $outcome, string $actor): void
    {
        $statement = $this->db->prepare("INSERT INTO sp_checks VALUES(?,?,?,?)
            ON CONFLICT(ref) DO UPDATE SET attempted=excluded.attempted, outcome=excluded.outcome, actor=excluded.actor
            WHERE sp_checks.outcome <> 'settled'");
        $statement->execute([$ref,time(),$outcome,$actor]);
    }

    public function failed(string $ref): void
    {
        $statement = $this->db->prepare("UPDATE sp_checks SET outcome='check_failed' WHERE ref=? AND outcome='checking'");
        $statement->execute([$ref]);
    }

    public function issues(): iterable
    {
        $statement = $this->db->query("SELECT o.txn, o.state, o.checked, c.attempted, c.outcome, c.actor
            FROM sp_orders o LEFT JOIN sp_checks c ON c.ref=o.ref
            WHERE o.state IN ('pending','confirming','review','expired')
            OR (o.state='paid' AND COALESCE(c.outcome,'') <> 'settled')
            UNION ALL SELECT txn, 'retired', retired, retired, 'renewal', actor FROM sp_history
            ORDER BY attempted, txn");
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            yield $row;
        }
    }

    public function retire(array $order, string $actor, callable $validate): void
    {
        if (!$this->enabled || $order['state'] !== 'expired' || $this->collect->chain !== $order['invoice']['chain']
            || strtolower($this->treasury) !== strtolower($order['invoice']['treasury'])) {
            throw new RuntimeException('Cannot renew');
        }
        $invoice = $order['invoice'];
        $validate();
        $observe = function () use ($order) {
            $statement = $this->db->prepare("UPDATE sp_orders SET state='review' WHERE secret=? AND state='expired'");
            $statement->execute([$order['key']]);
        };
        $state = (new Collect($invoice['chain']===78756))->check($invoice, $observe, true);
        if ($state !== 'expired') {
            $observe();
            throw new RuntimeException('Check transfers manually');
        }
        $validate();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare("INSERT INTO sp_history
                SELECT ref,txn,payload,?,? FROM sp_orders WHERE secret=? AND state='expired'");
            $statement->execute([time(),$actor,$order['key']]);
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('Order changed');
            }
            $this->db->prepare('DELETE FROM sp_orders WHERE secret=?')->execute([$order['key']]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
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
