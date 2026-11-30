<?php
declare(strict_types=1);

/**
 * LoginAlertNotifier — contract ของ payload ที่ส่งไป endpoint กลางของ tp-crm
 * และกติกา "ไม่มี key = ไม่ยิงอะไรเลย"
 *
 * ไม่ต้องมี bootstrap, DB หรือเน็ต: ส่ง $_SERVER/$_ENV เข้าไปตรง ๆ และใช้
 * transport spy แทน curl
 *
 * รัน: php tests/login_alert_notifier_test.php
 */

require_once dirname(__DIR__) . '/core/Services/LoginAlertNotifier.php';

// เครื่องที่รันเทสต์อาจมี env จริงตั้งอยู่ — ล้างก่อน ไม่งั้นผลไม่นิ่ง
putenv('TP_LOGIN_ALERT_API_KEY');
putenv('TP_LOGIN_ALERT_URL');
putenv('TP_CRM_URL');

function lan_assert(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $what);
    }
}

$server = [
    'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.1',
    'REMOTE_ADDR' => '127.0.0.1',
    'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) Safari/605.1.15',
];

// ---------------------------------------------------------------- payload
$payload = LoginAlertNotifier::buildPayload(42, 'password', $server);
lan_assert($payload !== null, 'payload ของผู้ใช้จริงต้องไม่เป็น null');
lan_assert($payload['user_id'] === 42, 'user_id ต้องเป็น int ตรงตามที่ส่งเข้ามา');
lan_assert($payload['app_code'] === 'tp-hr', 'app_code ต้องเป็น tp-hr');
lan_assert($payload['auth_method'] === 'password', 'auth_method ของหน้า login ต้องเป็น password');
lan_assert($payload['ip'] === '203.0.113.9', 'ต้องใช้ IP ตัวแรกของ X-Forwarded-For ไม่ใช่ IP ของ proxy');
lan_assert($payload['user_agent'] === $server['HTTP_USER_AGENT'], 'user_agent ต้องส่งต่อครบ');
lan_assert(
    array_keys($payload) === ['user_id', 'app_code', 'auth_method', 'user_agent', 'ip'],
    'payload ต้องมีเฉพาะฟิลด์ตาม contract — tp-hr ไม่มี device_id ของตัวเองจึงไม่ส่ง'
);
echo "PASS payload ของการล็อกอินด้วยรหัสผ่านตรงตาม contract ของ endpoint กลาง\n";

// auth_method ของทุกทางที่ tp-hr ยืนยันตัวตนจริง
foreach (['line' => 'line', 'reauth' => 'reauth', 'sso' => 'sso', 'REAUTH' => 'reauth'] as $input => $expected) {
    $row = LoginAlertNotifier::buildPayload(7, (string)$input, $server);
    lan_assert($row['auth_method'] === $expected, "auth_method {$input} ต้องกลายเป็น {$expected}");
}
lan_assert(
    LoginAlertNotifier::buildPayload(7, 'magic-link', $server)['auth_method'] === 'password',
    'auth_method นอก whitelist ต้องถอยไปเป็น password ไม่ใช่ส่งค่าที่ endpoint ไม่รู้จัก'
);
echo "PASS auth_method ถูก normalize ตาม whitelist ของ endpoint\n";

// ---------------------------------------------------------------- IP
lan_assert(
    LoginAlertNotifier::buildPayload(7, 'password', ['HTTP_X_FORWARDED_FOR' => 'not-an-ip', 'REMOTE_ADDR' => '198.51.100.7'])['ip'] === '198.51.100.7',
    'ค่า X-Forwarded-For ที่ไม่ใช่ IP ต้องถูกข้ามไปใช้ REMOTE_ADDR'
);
lan_assert(
    LoginAlertNotifier::buildPayload(7, 'password', ['HTTP_X_REAL_IP' => '2001:db8::1'])['ip'] === '2001:db8::1',
    'IPv6 จาก X-Real-IP ต้องใช้ได้'
);
$noIp = LoginAlertNotifier::buildPayload(7, 'password', ['HTTP_USER_AGENT' => 'curl/8']);
lan_assert(
    !array_key_exists('ip', $noIp),
    'หา IP ไม่ได้ต้องไม่ส่งคีย์ ip เลย ไม่งั้น tp-crm จะบันทึก IP ของเครื่อง tp-hr เป็นของผู้ใช้'
);
echo "PASS IP ของผู้ใช้ปลายทางถูกเลือกจาก proxy header ที่ใช้ได้จริงเท่านั้น\n";

// ---------------------------------------------------------------- ขอบ
lan_assert(LoginAlertNotifier::buildPayload(0, 'password', $server) === null, 'user_id 0 ต้องไม่สร้าง payload');
lan_assert(LoginAlertNotifier::buildPayload(-5, 'password', $server) === null, 'user_id ติดลบต้องไม่สร้าง payload');
$long = LoginAlertNotifier::buildPayload(7, 'password', ['HTTP_USER_AGENT' => str_repeat('ก', 900)]);
lan_assert(mb_strlen($long['user_agent']) === 500, 'user_agent ยาวเกินต้องถูกตัดที่ 500 ตัวอักษร');
echo "PASS payload กัน user_id ที่ใช้ไม่ได้ และตัด user_agent ที่ยาวเกิน\n";

// ---------------------------------------------------------------- endpoint / key
lan_assert(
    LoginAlertNotifier::endpointUrl(['CRM_BASE_URL' => 'https://crm.tp-asset.com/']) === 'https://crm.tp-asset.com/api/security_login_alert.php',
    'endpoint ต้องประกอบจาก CRM_BASE_URL + /api/security_login_alert.php'
);
lan_assert(
    LoginAlertNotifier::endpointUrl(['TP_LOGIN_ALERT_URL' => 'https://staging.example.test/hook']) === 'https://staging.example.test/hook',
    'TP_LOGIN_ALERT_URL ต้องทับ CRM_BASE_URL ได้'
);
lan_assert(LoginAlertNotifier::endpointUrl([]) === '', 'ไม่รู้ base URL ต้องคืนค่าว่าง ไม่เดา host');
lan_assert(LoginAlertNotifier::apiKey(['TP_LOGIN_ALERT_API_KEY' => '  secret  ']) === 'secret', 'key ต้องถูก trim');
lan_assert(LoginAlertNotifier::apiKey(['TP_LOGIN_ALERT_API_KEY' => '']) === '', 'key ว่างต้องเป็นค่าว่าง');
lan_assert(LoginAlertNotifier::apiKey([]) === '', 'ไม่มี key ใน env ต้องเป็นค่าว่าง');
echo "PASS endpoint URL และ key ถูกอ่านจาก env ของ tp-hr\n";

// ---------------------------------------------------------------- ส่งจริง (spy)
$calls = [];
$spy = static function (string $url, array $headers, string $body) use (&$calls): int {
    $calls[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
    return 200;
};

$sent = LoginAlertNotifier::send('https://crm.tp-asset.com/api/security_login_alert.php', 'k-123', $payload, $spy);
lan_assert($sent === true, 'HTTP 200 ต้องถือว่าส่งสำเร็จ');
lan_assert(count($calls) === 1, 'ต้องยิงออกไปครั้งเดียว');
lan_assert($calls[0]['url'] === 'https://crm.tp-asset.com/api/security_login_alert.php', 'ต้อง POST ไป endpoint กลาง');
lan_assert(in_array('X-Api-Key: k-123', $calls[0]['headers'], true), 'ต้องยืนยันตัวตนด้วย header X-Api-Key');
lan_assert(in_array('Content-Type: application/json; charset=utf-8', $calls[0]['headers'], true), 'body ต้องเป็น JSON');
lan_assert(json_decode($calls[0]['body'], true) === $payload, 'body ที่ส่งต้องตรงกับ payload ที่ประกอบไว้');
echo "PASS ส่ง POST JSON พร้อม X-Api-Key ไป endpoint กลางครั้งเดียวต่อการล็อกอิน\n";

// ---------------------------------------------------------------- ไม่มี key = ไม่ยิง
$calls = [];
lan_assert(
    LoginAlertNotifier::send('https://crm.tp-asset.com/api/security_login_alert.php', '', $payload, $spy) === false,
    'ไม่มี key ต้องคืน false'
);
lan_assert($calls === [], 'ไม่มี key ต้องไม่มี HTTP ออกไปเลย');

lan_assert(LoginAlertNotifier::send('', 'k-123', $payload, $spy) === false, 'ไม่รู้ endpoint ต้องคืน false');
lan_assert($calls === [], 'ไม่รู้ endpoint ต้องไม่มี HTTP ออกไปเลย');

// notify() ทั้งเส้นโดยไม่มี key — ต้องเงียบ ไม่ throw ไม่ fatal
LoginAlertNotifier::notify(42, 'password', $server, []);
LoginAlertNotifier::notify(42, 'password', $server, ['CRM_BASE_URL' => 'https://crm.tp-asset.com']);
echo "PASS ไม่มี TP_LOGIN_ALERT_API_KEY = ข้ามเงียบ ๆ ไม่มี request และไม่มี error\n";

// ---------------------------------------------------------------- endpoint ล่ม
lan_assert(
    LoginAlertNotifier::send('https://crm.tp-asset.com/api/security_login_alert.php', 'k-123', $payload, static fn(): int => 401) === false,
    '401 (key ไม่ตรงกันระหว่าง tp-hr กับ tp-crm) ต้องคืน false เฉย ๆ'
);
lan_assert(
    LoginAlertNotifier::send('https://crm.tp-asset.com/api/security_login_alert.php', 'k-123', $payload, static fn(): int => 500) === false,
    'endpoint 500 ต้องคืน false เฉย ๆ'
);
lan_assert(
    LoginAlertNotifier::send('https://crm.tp-asset.com/api/security_login_alert.php', 'k-123', $payload, static function (): int {
        throw new RuntimeException('connection timed out');
    }) === false,
    'transport ที่ throw ต้องถูกกลืน คืน false ไม่หลุดขึ้นไปถึงหน้าล็อกอิน'
);
echo "PASS endpoint ล่ม / 401 / timeout ไม่มี exception หลุดออกจาก notifier\n";

// ---------------------------------------------------------------- timeout สั้น
lan_assert(LoginAlertNotifier::CONNECT_TIMEOUT_SECONDS <= 2, 'connect timeout ต้องไม่เกิน 2 วินาที');
lan_assert(LoginAlertNotifier::TOTAL_TIMEOUT_SECONDS <= 3, 'timeout รวมต้องไม่เกิน 3 วินาที');
echo "PASS timeout สั้นพอที่การแจ้งเตือนจะไม่หน่วงการล็อกอิน\n";

// ------------------------------------------------- ownership: ห้ามเขียน DB เอง
/** โค้ดจริงโดยไม่นับคอมเมนต์ — คอมเมนต์อธิบายกติกาได้ แต่โค้ดต้องไม่ทำ */
function lan_code_only(string $php): string
{
    $out = '';
    foreach (token_get_all($php) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }

    return $out;
}

$source = lan_code_only((string)file_get_contents(dirname(__DIR__) . '/core/Services/LoginAlertNotifier.php'));
lan_assert(stripos($source, 'user_login_events') === false, 'โค้ดห้ามอ้างถึงตาราง user_login_events');
lan_assert(stripos($source, 'PDO') === false && stripos($source, 'getDB') === false, 'notifier ห้ามเปิด DB connection');
lan_assert(
    preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|->prepare\()/i', $source) !== 1,
    'notifier ห้ามรัน SQL — tp-crm เป็นเจ้าของตาราง login event'
);
echo "PASS notifier ไม่แตะ DB — เคารพ ownership ของ user_login_events ฝั่ง tp-crm\n";

// --------------------------------- ทุกทางที่ยืนยันตัวตนจริงต้องแจ้ง
$root = dirname(__DIR__);
foreach ([
    'core/Auth.php' => 'password',
    'unlock.php' => 'reauth',
    'api/line_login.php' => 'line',
] as $file => $method) {
    $code = (string)file_get_contents($root . '/' . $file);
    lan_assert(
        strpos($code, "LoginAlertNotifier::notify(") !== false && strpos($code, "'" . $method . "'") !== false,
        "{$file} ต้องแจ้ง tp-crm ด้วย auth_method {$method}"
    );
}
// requireLogin / Auth::check เป็นการ "เดินเข้าหน้าใหม่" ด้วย session เดิม ห้ามยิง
$auth = (string)file_get_contents($root . '/core/Auth.php');
$afterLogin = substr($auth, strpos($auth, 'public static function logout'));
lan_assert(
    strpos($afterLogin, 'LoginAlertNotifier') === false,
    'ห้ามยิงจาก requireLogin/logout — ผู้ใช้ที่มี session อยู่แล้วไม่ได้ยืนยันตัวตนใหม่'
);
echo "PASS ยิงเฉพาะจุดที่ยืนยันตัวตนจริง 3 ทาง ไม่ยิงตอนเดินเข้าหน้าด้วย session เดิม\n";

echo "\nALL PASS login alert notifier\n";
