<?php
defined('CC_IN_ADMIN') && CC_IN_ADMIN or exit;

if (isset($_POST['module']['status'])) {
    $_POST['module']['mode'] = ($_POST['module']['mode'] ?? '') === 'live' ? 'live' : 'test';
    $_POST['module']['desc'] = $_POST['module']['mode'] === 'live' ? 'Stapleport USDT (BSC)' : 'Stapleport Testnet';
}
$module = new Module(__FILE__, 'Stapleport', 'index.tpl');
$page_content = $module->display();
