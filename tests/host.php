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
    echo "CubeCart host tests passed\n";
} finally {
    unlink($file);
}
