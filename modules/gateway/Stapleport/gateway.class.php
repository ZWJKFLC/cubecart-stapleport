<?php
declare(strict_types=1);

use Stapleport\CubeCart\Store;

defined('CC_ROOT_DIR') or exit;
require_once __DIR__.'/src/Collect.php';
require_once __DIR__.'/src/Quote.php';
require_once __DIR__.'/src/Store.php';

class Gateway
{
    private bool $test;

    public function __construct(private $module = [], private $basket = [])
    {
        $this->test = ($module['mode'] ?? '') !== 'live';
    }

    private function reject(int $code = 403): never
    {
        if (PHP_SAPI === 'cli') {
            throw new RuntimeException('Unavailable');
        }
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Stapleport checkout unavailable. Contact the shop before retrying a payment.');
    }

    private function store(bool $creating = false): Store
    {
        $path = realpath((string)getenv('SP_DB'));
        $wallet = (string)getenv('SP_TREASURY');
        $enabled = !empty($this->module['status']) && in_array($this->module['mode'] ?? '', ['test', 'live'], true)
            && \Stapleport\CubeCart\Collect::valid_treasury($wallet);
        if (($creating && !$enabled) || !$path || str_starts_with($path, realpath(CC_ROOT_DIR).'/')
            || str_starts_with($path, realpath($_SERVER['DOCUMENT_ROOT']).'/')) {
            $this->reject();
        }
        return new Store($path, $wallet, $this->test, $enabled);
    }

    private function summary(string $id): array
    {
        $rows = $GLOBALS['db']->select('CubeCart_order_summary', false, ['cart_order_id'=>$id], false, 1, false, false);
        if (!$id || !$rows) {
            $this->reject();
        }
        return $rows[0];
    }

    private function terms(array $row): array
    {
        if ($row['currency'] !== 'USD' || $GLOBALS['config']->get('config','default_currency') !== 'USD'
            || (float)$row['credit_used'] !== 0.0 || $row['gateway'] !== 'Stapleport') {
            throw new RuntimeException('Invalid checkout');
        }
        return ['transactionId'=>$row['cart_order_id'],'currency'=>$row['currency'],'total'=>(string)$row['total'],
            'id'=>(int)$row['id'],'customer'=>(int)$row['customer_id'],'created'=>(int)$row['order_date']];
    }

    public function transfer(): never
    {
        try {
            $store = $this->store(true);
            $row = $this->summary((string)($this->basket['cart_order_id'] ?? ''));
            $customer = $this->basket['customer'] ?? [];
            $owner = (int)($GLOBALS['user']->getId() ?: ($customer['customer_id'] ?? 0));
            if (!$owner || $owner !== (int)$row['customer_id'] || (int)$row['status'] !== Order::ORDER_PENDING
                || !in_array($row['gateway'], ['', 'Stapleport'], true)) {
                $this->reject();
            }
            if ($row['gateway'] === '') {
                $GLOBALS['db']->update('CubeCart_order_summary', ['gateway'=>'Stapleport'],
                    ['id'=>$row['id'],'gateway'=>'','status'=>Order::ORDER_PENDING]);
                $row = $this->summary($row['cart_order_id']);
            }
            $session = $GLOBALS['session']->getId();
            if (!$session) {
                $this->reject();
            }
            $order = $store->order($this->terms($row) + ['session'=>hash('sha256',$session)]);
            header('Cache-Control: private, no-store');
            header('Location: index.php?_g=rm&type=gateway&module=Stapleport&cmd=process&sp_checkout='.$order['key'], true, 303);
            exit;
        } catch (Throwable $error) {
            $this->reject(503);
        }
    }

    public function process(): never
    {
        header('Cache-Control: private, no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        try {
            $store = $this->store();
            $key = $_GET['sp_status'] ?? $_GET['sp_checkout'] ?? '';
            if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !is_string($key) || !preg_match('/^[0-9a-f]{48}$/D',$key)
                || !($order = $store->find($key))) {
                $this->reject();
            }
            $session = $GLOBALS['session']->getId();
            if (!$session || !hash_equals($order['terms']['session'], hash('sha256',$session))) {
                $this->reject();
            }
            $this->validateOrder($order);
            if (!isset($_GET['sp_status'])) {
                header('Content-Type: text/html; charset=utf-8');
                readfile(__DIR__.'/public/checkout.html');
                exit;
            }
            $data = $this->verify($store, $order);
            header('Content-Type: application/json');
            exit(json_encode($data, JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            $this->reject(503);
        }
    }

    private function validateOrder(array $order): void
    {
        $row = $this->summary($order['terms']['transactionId']);
        if (array_diff_key($order['terms'], ['session'=>true]) !== $this->terms($row)
            || ((int)$row['status'] !== Order::ORDER_PENDING && $order['state'] !== 'paid')) {
            $this->reject();
        }
    }

    private function verify(Store $store, array $order): array
    {
        $data = $store->view($order['key']);
        if ($data['state'] === 'paid') {
            $this->settle($order);
        } else {
            $this->validateOrder($order);
        }
        return $data;
    }

    private function operator(string $action): string
    {
        if (PHP_SAPI !== 'cli') {
            $this->reject();
        }
        return $action.':'.(function_exists('posix_geteuid') ? posix_geteuid() : 'cli');
    }

    private function checkSaved(Store $store, string $id, string $ref, string $actor): string
    {
        $store->record($ref, 'checking', $actor);
        try {
            $order = $store->byTransaction($id);
            if (!$order || $order['invoice']['id'] !== $ref) {
                throw new RuntimeException('Reference changed');
            }
            try {
                $this->validateOrder($order);
            } catch (Throwable $error) {
                $store->status($order, true);
                $store->record($ref, 'host_changed', $actor);
                throw $error;
            }
            $state = $this->verify($store,$order)['state'];
            $store->record($ref, $state === 'paid' ? 'settled' : $state, $actor);
            return $state;
        } catch (Throwable $error) {
            $store->failed($ref);
            throw $error;
        }
    }

    public function reconcile(string $id): string
    {
        $actor = $this->operator('manual');
        $store = $this->store();
        $order = $store->byTransaction($id);
        if (!$order) {
            $this->reject();
        }
        return $this->checkSaved($store, $id, $order['invoice']['id'], $actor);
    }

    public function scan(int $limit): iterable
    {
        $actor = $this->operator('scan');
        $store = $this->store();
        $guard = fopen(realpath((string)getenv('SP_DB')).'.scan.lock', 'c');
        if (!$guard || !flock($guard, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Scan already running or lock unavailable');
        }
        try {
            foreach ($store->scheduled($limit) as $id=>$ref) {
                try {
                    $state = $this->checkSaved($store, (string)$id, $ref, $actor);
                } catch (Throwable $error) {
                    $state = 'check_failed';
                }
                yield ['txn'=>(string)$id, 'state'=>$state];
            }
        } finally {
            fclose($guard);
        }
    }

    public function issues(): iterable
    {
        $this->operator('issues');
        yield from $this->store()->issues();
    }

    public function renew(string $id): void
    {
        $actor = $this->operator('renew');
        $store = $this->store(true);
        $order = $store->byTransaction($id);
        if (!$order) {
            $this->reject();
        }
        $ref = $order['invoice']['id'];
        try {
            $store->retire($order, $actor, fn()=>$this->validateOrder($order));
        } catch (Throwable $error) {
            $store->record($ref, 'renewal_refused', $actor);
            throw $error;
        }
    }

    private function settle(array $order): void
    {
        $db = $GLOBALS['db'];
        $terms = $order['terms'];
        unset($terms['session']);
        $table = $GLOBALS['config']->get('config','dbprefix').'CubeCart_order_summary';
        $log = ['order_id'=>$terms['transactionId'],'gateway'=>'Stapleport','trans_id'=>$order['invoice']['id'],
            'amount'=>$terms['total'],'customer_id'=>$terms['customer'],'status'=>'Success'];
        if ($order['invoice']['chain'] !== 56 || !$db->misc('START TRANSACTION',false)) {
            throw new RuntimeException('Cannot start settlement');
        }
        try {
            $locked = $db->query("SELECT * FROM `$table` WHERE id=".(int)$terms['id']." FOR UPDATE",false,0,false);
            if (!$locked || $this->terms($locked[0]) !== $terms) {
                throw new RuntimeException('Order changed');
            }
            $recorded = static fn()=> $db->select('CubeCart_transactions',false,$log,false,1,false,false);
            if ((int)$locked[0]['status'] === Order::ORDER_PENDING && !$recorded()) {
                $manager = Order::getInstance();
                $manager->logTransaction($log);
                if (!$recorded()) {
                    throw new RuntimeException('Missing transaction');
                }
                $manager->orderStatus(Order::ORDER_PROCESS,$terms['transactionId']);
            }
            $current = $this->summary($terms['transactionId']);
            if (!$recorded() || !in_array((int)$current['status'], [Order::ORDER_PROCESS,Order::ORDER_COMPLETE],true)
                || !$db->misc('COMMIT',false)) {
                throw new RuntimeException('Incomplete settlement');
            }
        } catch (Throwable $error) {
            $db->misc('ROLLBACK',false);
            throw $error;
        }
    }
}
