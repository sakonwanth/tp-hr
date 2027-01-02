<?php
declare(strict_types=1);

// Disposable CI integration harness ONLY. Not a deployable runtime, no app bootstrap,
// production .env, CRM SSO or LINE notifier. Never load from a real Plesk document root.
function pilotGuard(): void {
    if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
        || getenv('GITHUB_ACTIONS') !== 'true'
        || getenv('TPHR_CI_AUTH_PILOT') !== '1') {
        throw new RuntimeException('CI pilot disabled');
    }
}

function getDB(): PDO {
    pilotGuard();
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $password = getenv('TPHR_CI_DB_PASSWORD');
    if (!is_string($password) || $password === '') throw new RuntimeException('Missing CI database config');
    $conn = new PDO(
        'mysql:host=127.0.0.1;port=13306;dbname=tphrstaging;charset=utf8mb4',
        'tphrstaging', $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 4,
        ]
    );
    if ($conn->query('SELECT DATABASE()')->fetchColumn() !== 'tphrstaging'
        || !in_array($conn->query('SELECT CURRENT_USER()')->fetchColumn(),
            ['tphrstaging@%', 'tphrstaging@localhost'], true)) {
        throw new RuntimeException('Unexpected CI database identity');
    }
    $scope = false;
    foreach ($conn->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        if (preg_match('/\bWITH GRANT OPTION\b/i', $grant)) throw new RuntimeException('Unexpected grant option');
        if (preg_match('/^GRANT USAGE ON \*\.\* TO /i', $grant)) continue;
        if (preg_match('/^GRANT (?:ALL PRIVILEGES|[A-Z ,]+) ON `tphrstaging`\.\* TO /i', $grant)) {
            $scope = true;
            continue;
        }
        throw new RuntimeException('Unexpected CI database grant');
    }
    if (!$scope) throw new RuntimeException('Missing staging grant');
    $pdo = $conn;
    return $pdo;
}
