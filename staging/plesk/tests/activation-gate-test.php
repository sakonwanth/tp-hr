<?php
declare(strict_types=1);
require dirname(__DIR__, 3) . '/core/StagingActivationGate.php';
function check(bool $pass, string $name): void {
    if (!$pass) { fwrite(STDERR, "FAIL: $name\n"); exit(1); }
    echo "PASS: $name\n";
}
check(tpHrStagingActivationBlocked(['HTTP_HOST'=>'hr-staging.tp-asset.com'], [], false), 'staging host blocked');
check(tpHrStagingActivationBlocked(['HTTP_HOST'=>'HR-STAGING.TP-ASSET.COM.:443'], [], false), 'host case and port variations blocked');
check(tpHrStagingActivationBlocked(['SERVER_NAME'=>'hr-staging.tp-asset.com'], [], false), 'staging virtual host blocked');
check(tpHrStagingActivationBlocked(['HTTP_HOST'=>'hr.tp-asset.com'], [], true), 'staging marker blocks accidental wrong host');
check(tpHrStagingActivationBlocked([], ['APP_ENV'=>' STAGING '], false), 'staging .env value blocked');
check(tpHrStagingActivationBlocked([], [], false, 'staging'), 'CLI process staging env blocked');
check(!tpHrStagingActivationBlocked(['HTTP_HOST'=>'hr.tp-asset.com'], ['APP_ENV'=>'production'], false), 'production host unchanged');
check(!tpHrStagingActivationBlocked([], ['APP_ENV'=>'development'], false), 'development unchanged');
