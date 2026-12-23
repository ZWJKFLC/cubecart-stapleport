<?php
declare(strict_types=1);

PHP_SAPI === 'cli' or exit;
$spAction = $argv[1] ?? '';
$id = static fn(string $value): bool => preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]{0,17}$/D',$value) === 1;
if (!match ($spAction) {
    '--scan' => $argc === 2 || ($argc === 3 && preg_match('/^(?:[1-9][0-9]?|100)$/D',$argv[2])),
    '--issues' => $argc === 2,
    '--renew' => $argc === 3 && $id($argv[2]),
    default => $argc === 2 && $id($spAction),
}) {
    fwrite(STDERR,"Usage: reconcile.php ORDER | --scan [1-100] | --issues | --renew ORDER\n");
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
    if ($spAction === '--scan' || $spAction === '--issues') {
        $errors = false;
        $rows = $spAction === '--scan' ? $gateway->scan((int)($argv[2] ?? 20)) : $gateway->issues();
        foreach ($rows as $row) {
            echo json_encode($row, JSON_THROW_ON_ERROR), PHP_EOL;
            if ($spAction === '--scan' && in_array($row['state'], ['check_failed','review','unavailable'], true)) {
                $errors = true;
            }
        }
        exit($errors ? 1 : 0);
    }
    if ($spAction === '--renew') {
        $gateway->renew($argv[2]);
        echo "Retired the expired attempt. Reopen the existing order in the shop.\n";
    } else {
        echo $gateway->reconcile($spAction), PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR,"Reconciliation failed. Check the scan lock, settings, network and --issues report.\n");
    exit(1);
}
