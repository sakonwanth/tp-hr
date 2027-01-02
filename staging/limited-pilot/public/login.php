<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex,nofollow,noarchive');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
function h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function unavailable(int $code=503): never {
    http_response_code($code);
    echo '<!doctype html><html lang="th"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TP-HR Staging</title><h1>TP-HR Staging</h1><p>ระบบทดสอบยังไม่เปิดใช้งาน</p></html>';
    exit;
}
if (($_SERVER['HTTP_HOST']??'')!=='hr-staging.tp-asset.com' || !in_array($_SERVER['HTTPS']??'',['1','on'],true)) unavailable(404);
try {
    $private=dirname(__DIR__) . '/tphr-pilot-private';
    if (!is_file($private . '/runtime.php')) unavailable();
    require $private . '/runtime.php';
    if (!stageRequestAllowed($_SERVER)) unavailable(404);
    stageCheck((string)ini_get('auto_prepend_file')==='' && spl_autoload_functions()===[], 'Unexpected PHP bootstrap');
    if (stageConfig()['pilot_enabled']!=='1') unavailable();
    $db=getDB();
    stageSessionStart();
    define('TP_COMMON_AVAILABLE',false);
    $authPath=stageOwned($private . '/Auth.php', false);
    stageCheck(hash_file('sha256',$authPath)==='df2ebc388c103be307e7e964b0c7e09478565fc71e8d3257c04f53e87bc485ea', 'Auth source differs from reviewed commit');
    require $authPath;
    stageCheck(!class_exists('LoginAlertNotifier',false) && !class_exists(\TpCommon\Session\DeviceSessions::class,false),'Unexpected integration');
    $user=stageStaff();
    // Expired/revoked sessions are destroyed. A fresh request provisions a new CSRF token.
    if (session_status()!==PHP_SESSION_ACTIVE) { header('Location: /login.php',true,303); exit; }
    $message='';
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>4096
            || !stageCsrfValid($_POST['csrf']??null)) { http_response_code(403); $message='คำขอไม่ถูกต้อง กรุณาเปิดหน้าใหม่'; }
        elseif (($_POST['action']??null)==='logout' && $user) {
            Auth::logout(); header('Location: /login.php',true,303); exit;
        } elseif (($_POST['action']??null)==='login' && !$user) {
            if (stageThrottled()) { http_response_code(429); $message='ลองใหม่ในอีก 1 นาที'; }
            else {
                $name=$_POST['username']??null; $password=$_POST['password']??null;
                if (is_string($name) && is_string($password) && strlen($password)<=64
                    && in_array($name,[STAGE_USERS[901],STAGE_USERS[902]],true)
                    && Auth::login($name,$password)['success']) {
                    $_SESSION['pilot_start']=$_SESSION['pilot_last']=time();
                    $_SESSION['pilot_csrf']=bin2hex(random_bytes(32));
                    header('Location: /login.php',true,303); exit;
                }
                http_response_code(401); $message='ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
            }
        } else { http_response_code(400); $message='คำขอไม่ถูกต้อง'; }
    }
    $rows=$user ? stageRows($db,(int)$user['id']) : [];
    $csrf=stageCsrf();
} catch (Throwable $e) { unavailable(); }
?>
<!doctype html>
<html lang="th"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><title>TP-HR Staging Pilot</title><link rel="stylesheet" href="/pilot.css"></head>
<body><main>
<header><div class="brand">TP-HR</div><span>STAGING · PILOT</span></header>
<p class="notice">ระบบทดสอบ • ข้อมูลจำลองเท่านั้น ไม่ใช่ข้อมูลพนักงานจริง</p>
<?php if ($message): ?><p role="alert" class="alert"><?=h($message)?></p><?php endif; ?>
<?php if (!$user): ?>
<section class="panel"><h1>เข้าสู่ระบบทดสอบ</h1><form method="post" action="/login.php">
<input type="hidden" name="action" value="login"><input type="hidden" name="csrf" value="<?=h($csrf)?>">
<label for="username">ชื่อผู้ใช้งานทดสอบ</label><input id="username" name="username" autocomplete="username" autocapitalize="none" required maxlength="100">
<label for="password">รหัสผ่านทดสอบ</label><input id="password" name="password" type="password" autocomplete="current-password" required maxlength="64">
<button type="submit">เข้าสู่ระบบ</button></form></section>
<?php else: ?>
<section class="panel"><h1>สวัสดี <?=h($user['first_name_th'])?></h1><p><?=h($user['employee_code'])?> · พนักงานจำลอง</p>
<form method="post" action="/login.php"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><button class="secondary" type="submit">ออกจากระบบ</button></form></section>
<section class="panel"><h2>เวลาทำงานของฉัน</h2><?php if (!$rows['attendance']): ?><p>ไม่มีรายการ</p><?php endif; ?>
<?php foreach ($rows['attendance'] as $row): ?><article><strong><?=h($row['attendance_date'])?></strong><span><?=h($row['status'])?> · <?=h($row['work_minutes'])?> นาที</span></article><?php endforeach; ?></section>
<section class="panel"><h2>การลาของฉัน</h2><?php if (!$rows['leave']): ?><p>ไม่มีรายการ</p><?php endif; ?>
<?php foreach ($rows['leave'] as $row): ?><article><strong><?=h($row['request_number'])?></strong><span><?=h($row['start_date'])?> – <?=h($row['end_date'])?> · <?=h($row['status'])?></span></article><?php endforeach; ?></section>
<section class="panel"><h2>เอกสารของฉัน</h2><?php if (!$rows['documents']): ?><p>ไม่มีรายการ</p><?php endif; ?>
<?php foreach ($rows['documents'] as $row): ?><article><strong><?=h($row['request_number'])?></strong><span><?=h($row['status'])?></span></article><?php endforeach; ?></section>
<?php endif; ?></main></body></html>
