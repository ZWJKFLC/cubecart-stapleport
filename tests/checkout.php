<?php
declare(strict_types=1);

namespace Stapleport\CubeCart;

require __DIR__.'/fixture.php';
require __DIR__.'/../modules/gateway/Stapleport/src/Collect.php';
require __DIR__.'/../modules/gateway/Stapleport/src/Quote.php';
require __DIR__.'/../modules/gateway/Stapleport/src/Store.php';

$file = tempnam(__DIR__, 'orders-');
try {
    $id = 0;
    foreach ([true, false] as $test) {
        foreach (['rpc','api','block','partial','funded','excess','expired'] as $case) {
            prepareOrder($test, ++$id);
            $terms = ['transactionId'=>'cart'.$id,'currency'=>'USD','total'=>'1.00'];
            $store = new Store($file, TREASURY, $test);
            $initial = $store->order($terms);
            $key = $initial['key'];
            $read = static fn() => (new Store($file, TREASURY, $test))->view($key);
            rejected(static fn() => $store->order(array_replace($terms, ['total'=>'2.00'])));
            exercise($read, $case, $test);
            if (!in_array($case, ['excess','expired'], true)) {
                verify($store->status($initial) === ($test ? 'simulated' : 'paid'), 'stale poll overwrote payment');
            }
        }
        prepareOrder($test, ++$id);
        $terms['transactionId'] = 'cart'.$id;
        $key = $store->order($terms)['key'];
        $rotated = new Store($file, ROTATED, $test);
        $disabled = new Store($file, '', $test, false);
        $changed = new Store($file, TREASURY, !$test);
        rejected(static fn() => $disabled->order($terms));
        foreach ([$rotated,$disabled,$changed] as $other) {
            expectState($other->view($key), 'unavailable');
        }
        $order['live_received'] = (string) DUE;
        $rpc = DUE;
        $height = '0x2';
        foreach ([$changed,$disabled,$rotated] as $other) {
            expectState($other->view($key), $test ? 'test_paid' : 'paid');
        }
    }
    echo "SQLite checkout tests passed\n";
} finally {
    unlink($file);
}
