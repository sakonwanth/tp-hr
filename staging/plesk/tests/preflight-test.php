<?php
declare(strict_types=1);
require dirname(__DIR__) . '/preflight.php';

function expect(bool $condition, string $name): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $name . PHP_EOL);
        exit(1);
    }
    echo "PASS: $name\n";
}
$config = parse_ini_file(dirname(__DIR__) . '/private-config.example.ini', false, INI_SCANNER_RAW);
expect(in_array('db_password', stageConfigErrors($config), true), 'placeholder rejected');
$config['db_password'] = str_repeat('X', 25);
expect(stageConfigErrors($config) === [], 'isolated settings accepted');
foreach (['app_env'=>'production', 'app_url'=>'https://hr.tp-asset.com', 'crm_url'=>'https://crm.tp-asset.com', 'db_name'=>'tp_crm', 'db_user'=>'root', 'db_host'=>'crm.tp-asset.com', 'db_port'=>'3307'] as $key=>$value) {
    $bad = $config; $bad[$key]=$value;
    expect(in_array($key, stageConfigErrors($bad), true), "rejects $key misconfiguration");
}
$bad = $config; $bad['LINE_CHANNEL_ACCESS_TOKEN'] = 'not-a-real-token';
expect(stageConfigErrors($bad) !== [], 'rejects unrelated integration key');
expect(stageGrantAllowed("GRANT USAGE ON *.* TO 'test'@'localhost'"), 'accepts USAGE only');
expect(stageGrantAllowed("GRANT ALL PRIVILEGES ON `tphrstaging`.* TO 'test'@'localhost'"), 'accepts explicit staging scope');
expect(!stageGrantAllowed("GRANT SELECT ON `tp_crm`.* TO 'test'@'localhost'"), 'rejects production scope');
expect(!stageGrantAllowed("GRANT SELECT ON *.* TO 'test'@'localhost'"), 'rejects server-wide SELECT');
expect(!stageGrantAllowed("GRANT ALL PRIVILEGES ON `tphrstaging`.* TO 'test'@'localhost' WITH GRANT OPTION"), 'rejects grant option');
expect(!stageGrantAllowed("GRANT `admin` TO 'test'@'localhost'"), 'rejects role');
expect(!stageGrantAllowed("GRANT ALL PRIVILEGES ON `tp%staging`.* TO 'test'@'localhost'"), 'rejects wildcard scope');
