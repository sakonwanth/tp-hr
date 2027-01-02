<?php
declare(strict_types=1);

/*
 * Test-only HTTP adapter over the actual TP-HR Auth class. No bootstrap, auto-discovery
 * of CRM, notifier, API keys, or production sessions. Not a replacement HR application.
 */
require __DIR__ . '/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex,nofollow,noarchive');

function respond(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
        || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:18080') respond(404, ['error' => 'Not found']);
    pilotGuard();
    getDB();
    // Secure cookie attributes are asserted in the test; the loopback-only test client
    // deliberately replays the cookie over HTTP. Real deployment must use HTTPS.
    session_name('__Host-TPHRSTAGE');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_domain', '');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','domain'=>'','secure'=>true,
        'httponly'=>true,'samesite'=>'Strict']);
    session_start();
    define('TP_COMMON_AVAILABLE', false);
    require dirname(__DIR__, 2) . '/core/Auth.php';
    if (class_exists('LoginAlertNotifier') || class_exists(\TpCommon\Session\DeviceSessions::class))
        throw new RuntimeException('Unexpected side-effecting integration');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (($_SERVER['QUERY_STRING'] ?? '') !== '') respond(400, ['error'=>'Query parameters not supported']);

    if ($path === '/csrf' && $method === 'GET') {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        respond(200, ['csrf'=>$_SESSION['csrf']]);
    }
    if (in_array($path, ['/login','/logout'], true)) {
        if ($method !== 'POST') respond(405, ['error'=>'Method not allowed']);
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!isset($_SESSION['csrf']) || !is_string($token) || !hash_equals($_SESSION['csrf'], $token))
            respond(403, ['error'=>'Invalid CSRF token']);
        if ($path === '/logout') {
            if (!Auth::check()) respond(401, ['error'=>'Unauthorized']);
            Auth::logout();
            respond(200, ['success'=>true]);
        }
        if (Auth::check()) respond(409, ['error'=>'Already signed in']);
        $body = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($username) || !is_string($password) || strlen($username) > 100 || strlen($password) > 1024)
            respond(400, ['error'=>'Invalid credentials format']);
        $result = Auth::login($username, $password);
        if (!$result['success']) respond(401, ['error'=>'Invalid credentials']);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        // Auth::login includes the full database user; never send that row to the client.
        respond(200, ['success'=>true, 'csrf'=>$_SESSION['csrf']]);
    }
    if (!in_array($path, ['/me','/attendance','/leave'], true))
        respond(404, ['error'=>'Not found']);
    if ($method !== 'GET') respond(405, ['error'=>'Method not allowed']);
    $user = Auth::user();
    if (!$user) respond(401, ['error'=>'Unauthorized']);
    $id = (int) $user['id'];
    if ($path === '/me') {
        respond(200, ['id'=>$id, 'username'=>$user['username'], 'employee_code'=>$user['employee_code'],
            'name'=>$user['first_name_th'].' '.$user['last_name_th'], 'role'=>$user['role_name']]);
    }
    // Scope is derived solely from authenticated identity, not a client-supplied user ID.
    $sql = match ($path) {
        '/attendance' => 'SELECT attendance_date,status,work_minutes FROM hr_attendances WHERE user_id=? ORDER BY attendance_date DESC LIMIT 30',
        '/leave' => 'SELECT request_number,start_date,end_date,total_days,status FROM hr_leave_requests WHERE user_id=? ORDER BY start_date DESC LIMIT 30',
    };
    $stmt = getDB()->prepare($sql);
    $stmt->execute([$id]);
    respond(200, ['items'=>$stmt->fetchAll()]);
} catch (Throwable $e) {
    // Exception details are not exposed to HTTP clients.
    error_log('Auth pilot failed: ' . get_class($e));
    respond(500, ['error'=>'Pilot unavailable']);
}
