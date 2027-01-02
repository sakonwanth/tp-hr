<?php
declare(strict_types=1);

// This is an isolated, deliberately limited staging runtime. Never include bootstrap.php,
// tp-common, production .env, CRM, device sessions, notifications or webhooks.
const STAGE_HOST = 'hr-staging.tp-asset.com';
const STAGE_COOKIE = '__Host-TPHRSTAGEPILOT';
const STAGE_USERS = [901 => 'fixture_tp_staff', 902 => 'fixture_kp_staff', 903 => 'fixture_manager', 904 => 'fixture_hr'];

function stageCheck(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function stageOwned(string $path, bool $directory): string {
    $real = realpath($path);
    stageCheck($real !== false && !is_link($path) && ($directory ? is_dir($real) : is_file($real)), 'Private path missing');
    $mode = fileperms($real);
    stageCheck($mode !== false && ($mode & 0077) === 0 && fileowner($real) === fileowner(__FILE__), 'Private path ownership/mode invalid');
    return $real;
}
function stageConfig(): array {
    static $config = null;
    if ($config !== null) return $config;
    $private = stageOwned(__DIR__, true);
    stageCheck(basename($private) === 'tphr-pilot-private', 'Unexpected private root');
    $public = realpath(dirname($private) . '/httpdocs');
    $crm = realpath(dirname($private) . '/crm-staging.tp-asset.com');
    stageCheck($public !== false && $crm !== false && $public !== $private && $crm !== $private
        && !str_starts_with($private . '/', $public . '/') && !str_starts_with($private . '/', $crm . '/'), 'Private root must be separate from both web roots');
    $path = stageOwned($private . '/private-config.ini', false);
    $c = parse_ini_file($path, false, INI_SCANNER_RAW);
    stageCheck(is_array($c), 'Invalid private configuration');
    $required = ['environment'=>'staging', 'host'=>STAGE_HOST, 'db_name'=>'tphrstaging', 'db_user'=>'tphrstaging'];
    foreach ($required as $key => $value) stageCheck(($c[$key] ?? null) === $value, 'Invalid staging config');
    stageCheck(count($c) === 6 && in_array($c['pilot_enabled'] ?? null, ['0','1'], true), 'Unexpected config fields');
    stageCheck(is_string($c['db_password'] ?? null) && strlen($c['db_password']) >= 20
        && !str_contains($c['db_password'], 'REPLACE_WITH'), 'Private DB password not configured');
    return $config = $c;
}
function getDB(): PDO {
    static $db = null;
    if ($db instanceof PDO) return $db;
    $c = stageConfig();
    $pdo = new PDO('mysql:host=localhost;port=3306;dbname=tphrstaging;charset=utf8mb4', 'tphrstaging', $c['db_password'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_TIMEOUT=>4,
    ]);
    stageVerifyDatabase($pdo);
    return $db = $pdo;
}
function stageScalar(PDO $db, string $sql): string {
    return (string)$db->query($sql)->fetchColumn();
}
function stageVerifyDatabase(PDO $db): void {
    stageCheck(stageScalar($db,'SELECT DATABASE()') === 'tphrstaging', 'Database mismatch');
    stageCheck(stageScalar($db,'SELECT CURRENT_USER()') === 'tphrstaging@localhost', 'Account mismatch');
    stageCheck(str_starts_with(stageScalar($db,'SELECT VERSION()'), '10.11.'), 'Unexpected MariaDB version');
    $scope = false;
    foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        // The grant string may contain authentication metadata. Never output it.
        stageCheck(!preg_match('/\bWITH GRANT OPTION\b/i', $grant), 'Grant option denied');
        if (preg_match('/^GRANT USAGE ON \*\.\* TO /i', $grant)) continue;
        if (preg_match('/^GRANT (?:ALL PRIVILEGES|[A-Z ,]+) ON `tphrstaging`\.\* TO /i', $grant)) { $scope = true; continue; }
        throw new RuntimeException('Unexpected privilege or role');
    }
    stageCheck($scope, 'Missing staging-only grant');
    foreach ([
        ["SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'",'44'],
        ['SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()','2'],
        ["SELECT COUNT(*) FROM tphr_stage_install_guard WHERE version='core-v1'",'1'],
        ['SELECT COUNT(*) FROM users','4'],
        ["SELECT COUNT(*) FROM users WHERE is_test_account=1 AND account_type='TEST' AND is_employee=0 AND email LIKE '%@example.invalid' AND line_user_id IS NULL AND google_access_token IS NULL AND google_refresh_token IS NULL",'4'],
        ["SELECT COUNT(*) FROM users WHERE (id IN (903,904) AND (is_active<>0 OR password<>'!DISABLED')) OR (is_active=0 AND password<>'!DISABLED')",'0'],
        ['SELECT COUNT(*) FROM system_settings','0'],
        ['SELECT COUNT(*) FROM hr_api_keys','0'],
        ["SELECT COUNT(*) FROM hr_settings WHERE `key` IN ('notification_email_enabled','notification_line_enabled') AND `value`='false'",'2'],
        ['SELECT COUNT(*) FROM hr_attendances WHERE user_id NOT IN (901,902)','0'],
        ['SELECT COUNT(*) FROM hr_leave_requests WHERE user_id NOT IN (901,902)','0'],
        ['SELECT COUNT(*) FROM hr_document_requests WHERE user_id NOT IN (901,902)','0'],
    ] as [$query,$expected]) {
        stageCheck(stageScalar($db,$query) === $expected,'Core schema, scope or synthetic-data check failed');
    }
    $names = $db->query('SELECT id,username,role_id,is_test_account,account_type,is_employee,is_active,password FROM users ORDER BY id')->fetchAll();
    foreach ($names as $row) {
        $id = (int)$row['id'];
        stageCheck((STAGE_USERS[$id] ?? null) === $row['username'], 'Unexpected fixture identity');
        stageCheck((int)$row['role_id'] === ([901=>1,902=>1,903=>2,904=>3][$id] ?? -1), 'Unexpected fixture role');
        stageCheck(in_array((string)$row['is_active'],['0','1'],true), 'Invalid active status');
        if ((int)$row['is_active'] === 1) {
            stageCheck(in_array($id,[901,902],true) && password_get_info($row['password'])['algoName'] !== 'unknown', 'Unexpected active account');
        }
    }
    stageCheck(stageScalar($db,"SELECT COUNT(*) FROM roles WHERE id=1 AND name='Staff' AND is_active=1") === '1','Staff role invalid');
}
function stageRequestAllowed(array $server): bool {
    return ($server['HTTP_HOST'] ?? '') === STAGE_HOST
        && in_array($server['HTTPS'] ?? '', ['on','1'], true)
        && ($server['REMOTE_USER'] ?? '') === 'tphr-pilot-tester'
        && ($server['REQUEST_URI'] ?? '') === '/login.php'
        && ($server['QUERY_STRING'] ?? '') === ''
        && ($server['REQUEST_METHOD'] ?? '') !== ''
        && in_array($server['REQUEST_METHOD'], ['GET','POST'], true);
}
function stageSessionStart(): void {
    $path = stageOwned(__DIR__ . '/sessions', true);
    ini_set('session.save_handler', 'files');
    ini_set('session.save_path', $path);
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0');
    ini_set('session.cookie_domain','');
    ini_set('session.gc_maxlifetime','3600');
    session_name(STAGE_COOKIE);
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','domain'=>'','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    stageCheck(session_start(), 'Session unavailable');
}
function stageThrottled(): bool {
    // Bounded global + per-IP counters in a private directory; no raw IP or credential stored.
    $path=stageOwned(__DIR__ . '/limits', true) . '/login.json';
    if (is_link($path)) throw new RuntimeException('Invalid limit path');
    $handle=fopen($path,'c+');
    stageCheck($handle !== false, 'Rate limit unavailable');
    try {
        stageCheck(flock($handle,LOCK_EX),'Rate limit lock unavailable');
        stageCheck(chmod($path,0600),'Rate limit permissions');
        $raw=stream_get_contents($handle,65537);
        stageCheck(is_string($raw) && strlen($raw) <= 65536,'Rate limit storage invalid');
        $existing=$raw === '' ? [] : json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        stageCheck(is_array($existing),'Rate limit storage invalid');
        $minute=intdiv(time(),60); $key=hash('sha256',(string)($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $data=($existing['minute'] ?? null) === $minute ? $existing : ['minute'=>$minute,'total'=>0,'ip'=>[]];
        stageCheck(is_int($data['total']) && is_array($data['ip']),'Rate limit storage invalid');
        if ($data['total'] >= 20 || ($data['ip'][$key] ?? 0) >= 5) return true;
        $data['total']++; $data['ip'][$key]=($data['ip'][$key] ?? 0)+1;
        $json=json_encode($data,JSON_THROW_ON_ERROR);
        rewind($handle); stageCheck(ftruncate($handle,0) && fwrite($handle,$json)===strlen($json) && fflush($handle),'Rate limit persistence failed');
        return false;
    } finally { flock($handle,LOCK_UN); fclose($handle); }
}
function stageCsrf(): string { return $_SESSION['pilot_csrf'] ??= bin2hex(random_bytes(32)); }
function stageCsrfValid(mixed $token): bool {
    return is_string($token) && isset($_SESSION['pilot_csrf']) && hash_equals($_SESSION['pilot_csrf'],$token);
}
function stageStaff(): ?array {
    if (!Auth::check()) return null;
    $now=time();
    if (($now-(int)($_SESSION['pilot_last']??0)) >= 900 || ($now-(int)($_SESSION['pilot_start']??0)) >= 3600) {
        Auth::logout(); return null;
    }
    // Existing Auth::user assigns PDO fetch(false) to a typed nullable array if
    // an account becomes inactive mid-session. Revalidate before calling it;
    // on a race, fail closed and destroy the session rather than expose data.
    $id=(int)Auth::id();
    if (!in_array($id,[901,902],true)) { Auth::logout(); return null; }
    $stmt=getDB()->prepare("SELECT COUNT(*) FROM users WHERE id=? AND is_active=1 AND is_test_account=1 AND account_type='TEST' AND is_employee=0 AND role_id=1");
    $stmt->execute([$id]);
    if ((int)$stmt->fetchColumn()!==1) { Auth::logout(); return null; }
    try { $user=Auth::user(); } catch (TypeError $e) { Auth::logout(); return null; }
    if (!$user || !in_array((int)$user['id'],[901,902],true) || (int)$user['is_test_account']!==1
        || $user['account_type']!=='TEST' || (int)$user['is_employee']!==0 || $user['role_name']!=='Staff') {
        if (Auth::check()) Auth::logout();
        return null;
    }
    $_SESSION['pilot_last']=$now;
    return $user;
}
function stageRows(PDO $db, int $userId): array {
    stageCheck(in_array($userId,[901,902],true),'Fixture scope violation');
    $out=[];
    foreach ([
        'attendance'=>'SELECT attendance_date,status,work_minutes FROM hr_attendances WHERE user_id=? ORDER BY attendance_date DESC LIMIT 30',
        'leave'=>'SELECT request_number,start_date,end_date,total_days,status FROM hr_leave_requests WHERE user_id=? ORDER BY start_date DESC LIMIT 30',
        'documents'=>'SELECT request_number,status FROM hr_document_requests WHERE user_id=? ORDER BY id DESC LIMIT 30',
    ] as $key=>$query) {
        $stmt=$db->prepare($query); $stmt->execute([$userId]); $out[$key]=$stmt->fetchAll();
    }
    return $out;
}
