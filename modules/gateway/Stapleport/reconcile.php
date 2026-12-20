<?php
declare(strict_types=1);

PHP_SAPI === 'cli' or exit;
if ($argc !== 2 || !preg_match('/^[a-zA-Z0-9-]{1,18}$/D',$argv[1])) {
    fwrite(STDERR,"Supply one CubeCart cart_order_id.\n");
    exit(2);
}
define('CC_CLI',true);
define('CC_IN_ADMIN',false);
define('ADMIN_CP',false);
$root = dirname(__DIR__,3);
chdir($root);
$_SERVER = array_replace($_SERVER, [
    'HTTP_HOST'=>'cli.local','SERVER_NAME'=>'cli.local','REQUEST_URI'=>'/cli-collect',
    'PHP_SELF'=>'/cli-collect','SCRIPT_NAME'=>'/cli-collect','REQUEST_METHOD'=>'GET',
    'REMOTE_ADDR'=>'127.0.0.1','HTTPS'=>'on','SERVER_PORT'=>443,'DOCUMENT_ROOT'=>$root,
    'HTTP_USER_AGENT'=>'CubeCart-CLI/1.0',
]);
require $root.'/ini.inc.php';
require CC_INCLUDES_DIR.'functions.inc.php';
require CC_INCLUDES_DIR.'bootstrap.data.inc.php';
unset($glob);
$GLOBALS['config']->merge('config','',$config_default);
require CC_INCLUDES_DIR.'bootstrap.view.inc.php';
$GLOBALS["user"] = User::getInstance();
$GLOBALS["catalogue"] = Catalogue::getInstance();
require __DIR__.'/gateway.class.php';

try {
    $gateway = new Gateway($GLOBALS['config']->get('Stapleport'));
    echo $gateway->reconcile($argv[1]), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,"Cannot reconcile this order. Check settings, network and order details.\n");
    exit(1);
}
