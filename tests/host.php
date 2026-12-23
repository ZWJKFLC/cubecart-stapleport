<?php
declare(strict_types=1);

use Stapleport\CubeCart\Store;
use function Stapleport\CubeCart\{prepareOrder, rejected, verify};
use const Stapleport\CubeCart\{DUE, TREASURY};

require __DIR__.'/fixture.php';
define('CC_ROOT_DIR', __DIR__.'/../modules');
$_SERVER['DOCUMENT_ROOT'] = CC_ROOT_DIR;
require CC_ROOT_DIR.'/gateway/Stapleport/gateway.class.php';

class Order
{
    public const ORDER_PENDING = 1, ORDER_PROCESS = 2, ORDER_COMPLETE = 3;
    public static function getInstance(): self { return new self; }
    public function logTransaction($entry): void { $GLOBALS['db']->entries[] = $entry; }
    public function orderStatus($status): void { $GLOBALS['db']->row['status'] = $status; }
}

$config = new class {
    public function get($section, $key): string { return $key === 'default_currency' ? 'USD' : ''; }
};
$db = new class {
    public array $row = ['cart_order_id'=>'order-01','total'=>'1.00','currency'=>'USD','credit_used'=>0,
        'id'=>101,'customer_id'=>42,'order_date'=>100,'gateway'=>'Stapleport','status'=>1];
    public array $entries = [];
    public function misc(): bool { return true; }
    public function query(): array { return [$this->row]; }
    public function select($table, $cols, $filter): array {
        return $table === 'CubeCart_transactions' ? array_filter($this->entries, fn($v)=>$v === $filter) : [$this->row];
    }
};

$file = tempnam(__DIR__, 'host-');
putenv('SP_DB='.$file);
putenv('SP_TREASURY='.TREASURY);
try {
    $gateway = new Gateway(['mode'=>'test','status'=>1]);
    $store = new Store($file, TREASURY, false);
    prepareOrder(false, 1);
    $store->order(['transactionId'=>'order-01','currency'=>'USD','total'=>'1.00','id'=>101,
        'customer'=>42,'created'=>100,'session'=>hash('sha256', 'fixture')]);
    $check = static fn() => $gateway->reconcile('order-01');
    verify($check() === 'unavailable', 'network rotation offered a new transfer');
    $row = $db->row;
    foreach (['customer_id'=>43,'total'=>'2.00','status'=>2,'gateway'=>'Other'] as $field=>$value) {
        $db->row[$field] = $value;
        rejected($check);
        $db->row = $row;
    }
    $hook = static function () use ($db) { $db->row['status'] = 2; };
    rejected($check);
    $db->row = $row;
    $order['live_received'] = (string) DUE;
    $rpc = DUE;
    $height = '0x2';
    $hook = static function () use ($db) { $db->row['gateway'] = 'Other'; };
    rejected($check);
    verify(!$db->entries && $db->row['status'] === 1, 'another gateway modified');
    $db->row = $row;
    $hook = null;
    verify($check() === 'paid' && $check() === 'paid', 'historical payment lost');
    verify(count($db->entries) === 1 && $db->row['status'] === 2, 'duplicate processing');
    verify(!iterator_to_array($gateway->issues()), 'posted order still needs attention');
    $db->entries = [];
    $db->row = $row;
    $db->row['cart_order_id'] = 'retry-1';
    $terms = ['transactionId'=>'retry-1','currency'=>'USD','total'=>'1.00','id'=>101,
        'customer'=>42,'created'=>100,'session'=>hash('sha256', 'fixture')];
    $gateway = new Gateway(['mode'=>'live','status'=>1]);
    $disabled = new Gateway(['status'=>0]);
    prepareOrder(false, 2);
    $old = $store->order($terms);
    $scan = static fn($g,$limit=20) => iterator_to_array($g->scan($limit));
    rejected(static fn()=>$scan($gateway,0));
    rejected(static fn()=>$scan($gateway,101));
    $db->row['status'] = 6;
    $rolling = $gateway->scan(2);
    verify($rolling->current()['state'] === 'check_failed', 'cancelled order was accepted');
    rejected(static fn()=>$scan($disabled));
    unset($rolling);
    verify(!$scan($gateway), 'recently checked order repeated');
    $issues = iterator_to_array($gateway->issues());
    verify(count($issues) === 1 && $issues[0]['outcome'] === 'host_changed'
        && $issues[0]['txn'] === 'retry-1' && !str_contains(json_encode($issues), $old['key']), 'issue report');
    $GLOBALS['clockOffset'] = 150;
    $order['status'] = 'expired';
    $scan($disabled);
    verify($store->find($old['key'])['state'] === 'expired', 'cancelled order stuck in queue');
    verify(!$db->entries && !$scan($gateway), 'cancelled order processed');
    rejected(static fn()=>$gateway->renew('retry-1'));
    $db->row['status'] = 1;
    rejected(static fn()=>$gateway->renew('retry-1'));
    $GLOBALS['clockOffset'] = 260;
    rejected(static fn()=>$disabled->renew('retry-1'));
    rejected(static fn()=>(new Gateway(['mode'=>'test','status'=>1]))->renew('retry-1'));
    putenv('SP_TREASURY='.Stapleport\CubeCart\ROTATED);
    rejected(static fn()=>$gateway->renew('retry-1'));
    putenv('SP_TREASURY='.TREASURY);
    $failure = 'rpc';
    rejected(static fn()=>$gateway->renew('retry-1'));
    verify($store->find($old['key'])['state'] === 'expired', 'failed query released invoice');
    $failure = '';
    $hook = static function () use ($db) { $db->row['gateway']='Other'; };
    rejected(static fn()=>$gateway->renew('retry-1'));
    $db->row['gateway'] = 'Stapleport';
    $hook = null;
    unset($order['live_received']);
    $gateway->renew('retry-1');
    rejected(static fn()=>$gateway->renew('retry-1'));
    verify(!$store->find($old['key']) && !$store->byTransaction('retry-1'), 'retired checkout still active');
    $issues = iterator_to_array($gateway->issues());
    verify($issues[0]['state'] === 'retired' && $issues[0]['txn'] === 'retry-1', 'retirement history lost');
    prepareOrder(false, 3);
    rejected(static fn()=>(new Store($file,TREASURY,true))->order($terms));
    rejected(static fn()=>$store->order(array_replace($terms,['total'=>'2.00'])));
    $next = $store->order($terms);
    verify($next['key'] !== $old['key'] && $next['invoice']['channel'] !== $old['invoice']['channel']
        && $next === $store->order($terms), 'wrong next attempt');
    $GLOBALS['clockOffset'] = 260;
    $order['status'] = 'expired';
    verify($gateway->reconcile('retry-1') === 'expired', 'expected expiry');
    $rpc = 1;
    rejected(static fn()=>$gateway->renew('retry-1'));
    $rpc = 0;
    rejected(static fn()=>$gateway->renew('retry-1'));
    verify($store->find($next['key'])['state'] === 'review' && !$db->entries, 'late deposit not protected');

    prepareOrder(false, 4);
    $terms['transactionId'] = $db->row['cart_order_id'] = 'bulk-1';
    $store->order($terms);
    $rpc = DUE;
    $order['live_received'] = (string) DUE;
    $height = '0x2';
    $failure = 'rpc';
    verify($scan($disabled)[0]['state'] === 'check_failed' && !$db->entries, 'failed scan paid');
    $failure = '';
    $GLOBALS['clockOffset'] = 25;
    verify($scan($disabled)[0]['state'] === 'paid', 'closed checkout not paid');
    $GLOBALS['clockOffset'] = 55;
    verify(!$scan($disabled) && count($db->entries) === 1, 'replayed batch duplicated payment');

    prepareOrder(true, 5);
    $terms['transactionId'] = $db->row['cart_order_id'] = 'bulk-2';
    $db->row['status'] = 1;
    (new Store($file, TREASURY, true))->order($terms);
    $rpc = DUE;
    $order['live_received'] = (string) DUE;
    $height = '0x2';
    verify($scan($gateway)[0]['state'] === 'test_paid' && count($db->entries) === 1
        && $db->row['status'] === 1, 'test sale fulfilled');

    prepareOrder(false,50);
    $terms['transactionId'] = $db->row['cart_order_id'] = 'cancelled';
    $cancelled = $store->order($terms);
    $db->row['status'] = 6;
    $rpc = DUE;
    $order['live_received'] = (string) DUE;
    $height = '0x2';
    verify($scan($gateway)[0]['state'] === 'check_failed', 'cancellation ignored');
    $db->row['status'] = 1;
    verify($gateway->reconcile('cancelled') === 'review' && count($db->entries) === 1
        && $db->row['status'] === 1, 'restored order auto-settled cancelled funds');
    $saved = [];
    for ($n=6; $n<=12; $n++) {
        prepareOrder(false,$n);
        $terms['transactionId'] = 'bulk-'.$n;
        if ($n < 9) {
            $order['expires_at']['ms'] += 600000;
        }
        $store->order($terms);
        $saved[$n] = $order;
    }
    $hook = static function (string $url) use ($db,$saved) {
        global $order,$failure;
        preg_match('~/orders/test([0-9]+)\?fresh=1$~D',$url,$match);
        $order = $saved[$match[1]];
        $failure = $match[1] == 9 ? 'rpc' : '';
    };
    $checks = $store->scheduled(4);
    verify(array_keys($checks) === ['bulk-9','bulk-10','bulk-6','bulk-7'], 'deadline and ordinary slots');
    $db->row['cart_order_id'] = 'bulk-10';
    $result = $scan($gateway,4);
    verify(count($result) === 4 && $result[0]['state'] === 'check_failed' && $result[1]['state'] === 'pending',
        'one failure stopped queue');
    verify(count($store->scheduled(4)) === 3, 'backlog starvation');
    echo "CubeCart host tests passed\n";
} finally {
    unlink($file);
    if (is_file($file.'.scan.lock')) {
        unlink($file.'.scan.lock');
    }
}
