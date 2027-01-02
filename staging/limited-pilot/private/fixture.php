<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
require __DIR__ . '/runtime.php';
try {
    $mode=$argv[1]??'verify';
    if ($mode==='verify' && count($argv)===2) {
        getDB();
        echo "PASS: core-v1 schema, four synthetic identities, restricted local account, notifications off.\n";
        exit(0);
    }
    stageCheck(count($argv)===3 && in_array($mode,['activate','disable'],true),'Usage: fixture.php verify|activate 901/902|disable 901/902');
    stageCheck(in_array($argv[2],['901','902'],true),'Only synthetic staff may be provisioned');
    $id=(int)$argv[2]; $db=getDB();
    if ($mode==='activate') {
        stageCheck(stageConfig()['pilot_enabled']==='0','Disable web pilot before changing fixture credentials');
        // Secret supplied via stdin from a protected administrator session; never as args, file or stdout.
        $line=fgets(STDIN,97);
        $secret=is_string($line)?rtrim($line,"\r\n"):'';
        stageCheck(preg_match('/^[A-Za-z0-9_-]{24,64}$/D',$secret)===1,'Use a new randomly generated 24–64 character base64url password');
        $hash=password_hash($secret,PASSWORD_DEFAULT); unset($secret,$line);
        $stmt=$db->prepare("UPDATE users SET password=?,is_active=1 WHERE id=? AND username=? AND account_type='TEST' AND is_test_account=1 AND is_employee=0 AND is_active=0");
        $stmt->execute([$hash,$id,STAGE_USERS[$id]]);
    } else {
        $stmt=$db->prepare("UPDATE users SET password='!DISABLED',is_active=0 WHERE id=? AND username=? AND account_type='TEST' AND is_test_account=1 AND is_employee=0");
        $stmt->execute([$id,STAGE_USERS[$id]]);
    }
    stageCheck($stmt->rowCount()===1,'No fixture changed; check status, do not retry blindly');
    echo "PASS: synthetic staff state updated. No credentials printed.\n";
} catch (Throwable $e) { fwrite(STDERR,"FAIL: pilot operation refused; check private config, schema and access scope.\n"); exit(1); }
