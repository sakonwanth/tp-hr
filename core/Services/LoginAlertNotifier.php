<?php
declare(strict_types=1);

/**
 * แจ้ง tp-crm ว่ามีคนล็อกอินเข้า tp-hr สำเร็จ
 *
 * เจ้าของบัญชีจะได้รับ LINE Flex (วันเวลา อุปกรณ์ IP และปุ่ม "ไม่ใช่ฉัน") จาก
 * tp-crm — ที่นี่ไม่ประกอบ Flex และ "ห้าม" เขียนตาราง user_login_events เอง
 * tp-crm เป็นเจ้าของตารางนั้นตามกติกา ownership ใน ../tp-common/DATABASE_STANDARD.md
 * ทางเดียวที่อนุญาตคือ HTTP ไป POST /api/security_login_alert.php
 *
 * กติกาแจ้งซ้ำ (อุปกรณ์เดิม + IP เดิม ภายใน 30 นาที ไม่ยิงซ้ำ) อยู่ฝั่ง tp-crm
 * ทั้งหมด ที่นี่แค่รายงานทุกครั้งที่ "ยืนยันตัวตนจริง" สำเร็จ — ไม่ใช่ทุกครั้งที่
 * ผู้ใช้ที่มี session อยู่แล้วเดินเข้าหน้าใหม่ ไม่งั้นเจ้าของบัญชีจะโดนสแปม
 *
 * ข้อแข็งที่สุดของคลาสนี้: การแจ้งเตือนต้องไม่ทำให้การล็อกอินพังหรือช้า
 *   - ยิงหลัง response ถึงผู้ใช้แล้ว (shutdown function + fastcgi_finish_request
 *     บน PHP-FPM; ดูหมายเหตุ mod_php ที่ releaseResponse())
 *   - timeout สั้น (connect 2 วินาที รวมไม่เกิน 3 วินาที)
 *   - กลืน Throwable ทุกชนิด เขียน error_log() อย่างเดียว
 *   - ไม่มี TP_LOGIN_ALERT_API_KEY → ข้ามเงียบ ๆ ไม่ถือเป็น error
 * ผู้เรียกไม่ต้องดักอะไรเลย และค่าที่ผู้เรียกคืนต้องไม่เปลี่ยนเพราะคลาสนี้
 */
final class LoginAlertNotifier
{
    /** app_code ที่ tp-crm รู้จัก (ดู whitelist ใน LoginAlertService) */
    public const APP_CODE = 'tp-hr';

    /** endpoint กลางของ tp-crm — ต่อท้าย base URL */
    public const ENDPOINT_PATH = '/api/security_login_alert.php';

    /** ชื่อ env ของ shared secret ต้องตรงกับฝั่ง tp-crm */
    public const API_KEY_ENV = 'TP_LOGIN_ALERT_API_KEY';

    public const CONNECT_TIMEOUT_SECONDS = 2;
    public const TOTAL_TIMEOUT_SECONDS = 3;

    /** auth_method ที่ endpoint รับ — นอกลิสต์นี้ถือเป็น password */
    private const AUTH_METHODS = ['password', 'line', 'sso', 'reauth', 'otp', 'api'];

    /**
     * เรียกหลังยืนยันตัวตนสำเร็จ — ไม่คืนค่า ไม่ throw ไม่หน่วง response
     *
     * @param int         $userId     users.id (DB เดียวกับ tp-crm จึงส่งตรงได้)
     * @param string      $authMethod password | line | sso | reauth | otp | api
     * @param array|null  $server     override $_SERVER (ใช้ในเทสต์)
     * @param array|null  $env        override $_ENV (ใช้ในเทสต์)
     */
    public static function notify(int $userId, string $authMethod, ?array $server = null, ?array $env = null, ?string $deviceKey = null): void
    {
        try {
            $payload = self::buildPayload($userId, $authMethod, $server ?? $_SERVER);
            if ($payload === null) {
                return;
            }

            // ไม่ได้ตั้ง key = ฟีเจอร์ยังไม่เปิดบนเครื่องนี้ ข้ามเงียบ ๆ
            $apiKey = self::apiKey($env ?? $_ENV);
            if ($apiKey === '') {
                return;
            }

            $url = self::endpointUrl($env ?? $_ENV);
            if ($url === '') {
                return;
            }

            if ($deviceKey !== null) {
                $payload['device_key'] = $deviceKey;
            }
            self::dispatchAfterResponse($url, $apiKey, $payload);
        } catch (\Throwable $e) {
            error_log('LoginAlertNotifier notify: ' . $e->getMessage());
        }
    }

    /**
     * ประกอบ body ตาม contract ของ endpoint — คืน null เมื่อไม่มี user ที่ใช้ได้
     *
     * tp-hr ไม่มีตัวระบุเครื่องของตัวเอง จึงไม่ส่ง device_id (tp-crm จะ fallback
     * ไปใช้ลายนิ้วมือจาก user_agent เอง)
     *
     * @return array<string,mixed>|null
     */
    public static function buildPayload(int $userId, string $authMethod, array $server): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $payload = [
            'user_id' => $userId,
            'app_code' => self::APP_CODE,
            'auth_method' => self::normalizeAuthMethod($authMethod),
            'user_agent' => mb_substr(trim((string)($server['HTTP_USER_AGENT'] ?? '')), 0, 500),
        ];

        // ส่งเฉพาะ IP ที่ใช้ได้จริง — ถ้าส่งค่าว่าง tp-crm จะไปหยิบ IP ของ
        // เครื่อง tp-hr เองมาบันทึก ซึ่งผิดและทำให้ IP ของทุกคนดูเหมือนกันหมด
        $ip = self::clientIp($server);
        if ($ip !== null) {
            $payload['ip'] = $ip;
        }

        return $payload;
    }

    /** base URL ของ tp-crm + path ของ endpoint (ตั้ง TP_LOGIN_ALERT_URL ทับได้) */
    public static function endpointUrl(array $env): string
    {
        $override = trim((string)($env['TP_LOGIN_ALERT_URL'] ?? getenv('TP_LOGIN_ALERT_URL') ?: ''));
        if ($override !== '') {
            return $override;
        }

        $base = trim((string)($env['CRM_BASE_URL'] ?? ''));
        if ($base === '' && defined('CRM_BASE_URL')) {
            $base = trim((string)CRM_BASE_URL);
        }
        if ($base === '') {
            $base = trim((string)($env['TP_CRM_URL'] ?? getenv('TP_CRM_URL') ?: ''));
        }
        if ($base === '') {
            return '';
        }

        return rtrim($base, '/') . self::ENDPOINT_PATH;
    }

    /** shared secret จาก env ของ tp-hr — ค่าว่างหมายถึง "ยังไม่เปิดใช้" */
    public static function apiKey(array $env): string
    {
        $key = (string)($env[self::API_KEY_ENV] ?? '');
        if (trim($key) === '') {
            $key = (string)(getenv(self::API_KEY_ENV) ?: '');
        }

        return trim($key);
    }

    /**
     * IP ของผู้ใช้ปลายทาง — tp-hr อยู่หลัง proxy ของ Plesk จึงต้องดู
     * X-Forwarded-For ก่อน เหมือน TpCommon\AuditLog และ TpCommon\Http\ApiAuth
     *
     * ค่า header ปลอมได้ แต่ผลที่ได้คือ "IP ใหม่" ซึ่งทำให้ยิงแจ้งเตือน
     * มากขึ้น ไม่ใช่ปิดการแจ้งเตือน จึงไม่ได้ลดความปลอดภัยของฟีเจอร์นี้
     */
    public static function clientIp(array $server): ?string
    {
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $key) {
            $raw = (string)($server[$key] ?? '');
            if ($raw === '') {
                continue;
            }
            foreach (explode(',', $raw) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return mb_substr($candidate, 0, 45);
                }
            }
        }

        return null;
    }

    private static function normalizeAuthMethod(string $authMethod): string
    {
        $method = strtolower(trim($authMethod));

        return in_array($method, self::AUTH_METHODS, true) ? $method : 'password';
    }

    /**
     * ยิงหลัง response ถึงผู้ใช้แล้ว — endpoint กลางคุยกับ LINE API ต่อ จึงไม่
     * ควรให้หน้าล็อกอินรอ ignore_user_abort ไว้เพราะหน้า login redirect ทันที
     * เบราว์เซอร์จะตัดการเชื่อมต่อก่อนที่ shutdown function จะได้ทำงาน
     *
     * @param array<string,mixed> $payload
     */
    private static function dispatchAfterResponse(string $url, string $apiKey, array $payload): void
    {
        @ignore_user_abort(true);
        register_shutdown_function(static function () use ($url, $apiKey, $payload): void {
            self::releaseResponse();
            self::send($url, $apiKey, $payload);
        });
    }

    /**
     * ปล่อย response ให้ถึงผู้ใช้ก่อนจะไปคุยกับ tp-crm
     *
     * PHP-FPM (Plesk บน production) ปิด request ได้จริงด้วย fastcgi_finish_request
     * — ผู้ใช้ได้ 302 ทันที ส่วนการยิงไปเกิดหลังจากนั้น
     *
     * mod_php (XAMPP ตอน dev) ไม่มีเมธอดนั้น ทำได้แค่ flush buffer ออกไป
     * Apache จะยังคาสาย connection ไว้จนสคริปต์จบ กรณีแย่สุดจึงช้าได้เท่ากับ
     * TOTAL_TIMEOUT_SECONDS = 3 วินาที หลัง response ถูกประกอบเสร็จแล้ว
     * ซึ่งเป็นเพดานที่ยอมรับได้ และยังไม่ทำให้การล็อกอินล้มเหลว
     */
    private static function releaseResponse(): void
    {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
                return;
            }
            if (PHP_SAPI === 'cli') {
                return;
            }
            while (ob_get_level() > 0) {
                if (@ob_end_flush() === false) {
                    break;
                }
            }
            @flush();
        } catch (\Throwable $e) {
            // ปล่อย response ไม่ได้ก็ยังต้องยิงต่อ — ห้ามพาการล็อกอินล้มไปด้วย
            error_log('LoginAlertNotifier releaseResponse: ' . $e->getMessage());
        }
    }

    /**
     * POST JSON ไป endpoint กลาง — กลืน error ทุกชนิด คืน true เมื่อ 2xx
     *
     * $transport มีไว้ให้เทสต์ส่ง spy เข้ามาได้ โดยไม่ต้องมีเน็ตและไม่ต้อง
     * แตะ curl จริง (รับ url, headers, body — คืน HTTP status)
     *
     * @param array<string,mixed>                            $payload
     * @param null|callable(string,array<int,string>,string):int $transport
     */
    public static function send(string $url, string $apiKey, array $payload, ?callable $transport = null): bool
    {
        try {
            if ($url === '' || $apiKey === '') {
                return false;
            }

            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if (!is_string($body)) {
                return false;
            }

            $headers = [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Api-Key: ' . $apiKey,
            ];

            $status = $transport !== null
                ? (int)$transport($url, $headers, $body)
                : self::postWithCurl($url, $headers, $body);

            if ($status < 200 || $status >= 300) {
                // ไม่ log body ของ request — จะได้ไม่มี key หลุดลง log
                error_log('LoginAlertNotifier endpoint returned HTTP ' . $status);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            error_log('LoginAlertNotifier send: ' . $e->getMessage());
            return false;
        }
    }

    /** @param array<int,string> $headers */
    private static function postWithCurl(string $url, array $headers, string $body): int
    {
        if (!function_exists('curl_init')) {
            error_log('LoginAlertNotifier: curl extension unavailable');
            return 0;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return 0;
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT_SECONDS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $response = curl_exec($ch);
            if ($response === false) {
                error_log('LoginAlertNotifier curl: ' . curl_error($ch));
                return 0;
            }

            return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($ch);
        }
    }
}
