<?php
declare(strict_types=1);

/**
 * Read-only CLI preflight for the empty Staging DB. It cannot activate TP-HR.
 * No production .env, app bootstrap, CRM bridge, SQL migrations, or secrets in logs.
 * Run as staging-only OS user: php preflight.php /absolute/private/config.ini /absolute/public
 */
function stageFail(string $message): never {
    fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
    exit(1);
}

function stageConfigErrors(array $config): array {
    $expected = [
        'app_env' => 'staging',
        'app_url' => 'https://hr-staging.tp-asset.com',
        'crm_url' => 'https://crm-staging.tp-asset.com',
        'db_host' => 'localhost',
        'db_port' => '3306',
        'db_name' => 'tphrstaging',
        'db_user' => 'tphrstaging',
    ];
    $errors = [];
    foreach ($expected as $key => $value) {
        if (($config[$key] ?? null) !== $value) $errors[] = $key;
    }
    $password = $config['db_password'] ?? '';
    if (!is_string($password) || strlen($password) < 20 || str_contains($password, 'REPLACE_WITH')) {
        $errors[] = 'db_password';
    }
    foreach (array_keys($config) as $key) {
        if (!array_key_exists($key, $expected) && $key !== 'db_password') $errors[] = 'unexpected key';
    }
    return array_unique($errors);
}

function stageGrantAllowed(string $grant): bool {
    if (preg_match('/\\bWITH GRANT OPTION\\b/i', $grant)) return false;
    if (preg_match('/^GRANT USAGE ON \\*\\.\\* TO /i', $grant)) return true;
    // Accept only explicitly quoted, exact database names. More complex grants
    // or roles must be reviewed by an administrator, not silently accepted.
    return preg_match('/^GRANT (?:ALL PRIVILEGES|[A-Z ,]+) ON `tphrstaging`\.\* TO /i', $grant) === 1;
}

function stageRun(array $args): never {
    if (count($args) !== 3) stageFail('Usage: php preflight.php PRIVATE_CONFIG PUBLIC_ROOT');
    $configPath = realpath($args[1]);
    $publicRoot = realpath($args[2]);
    if ($configPath === false || $publicRoot === false || !is_file($configPath) || !is_dir($publicRoot)) {
        stageFail('Config file or document root missing');
    }
    if (str_starts_with($configPath, rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        stageFail('Config must be outside the public root');
    }
    $mode = fileperms($configPath);
    if ($mode === false || ($mode & 0077) !== 0) stageFail('Config must be owner-only (chmod 600)');
    $config = @parse_ini_file($configPath, false, INI_SCANNER_RAW);
    if (!is_array($config)) stageFail('Invalid private config');
    $errors = stageConfigErrors($config);
    if ($errors) stageFail('Invalid staging fields: ' . implode(', ', $errors));
    if (!extension_loaded('pdo_mysql')) stageFail('pdo_mysql unavailable');
    try {
        $pdo = new PDO(
            'mysql:host=localhost;port=3306;dbname=tphrstaging;charset=utf8mb4',
            $config['db_user'], $config['db_password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4]
        );
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'tphrstaging') {
            stageFail('Unexpected database');
        }
        if ($pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== 'tphrstaging@localhost') {
            stageFail('Expected dedicated local-only account');
        }
        $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
        if (!$grants) stageFail('No database grants returned');
        $hasStagingScope = false;
        foreach ($grants as $grant) {
            if (!is_string($grant) || !stageGrantAllowed($grant)) {
                stageFail('Unexpected privileges; administrator review required');
            }
            if (str_contains($grant, 'ON `tphrstaging`.* TO ')) $hasStagingScope = true;
        }
        if (!$hasStagingScope) stageFail('Missing explicit staging database grant');
        $tables = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
        if ((int) $tables !== 0) stageFail('Expected fresh empty database; no data has been changed');
    } catch (Throwable $e) {
        stageFail('Database connection or read-only inspection failed');
    }
    fwrite(STDOUT, "PASS: expected empty staging database reachable; grant strings checked.\n");
    fwrite(STDOUT, "NOT READY: HR/CRM schema, filesystem, sessions, network, access control and HTTPS still require verification.\n");
    exit(0);
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    stageRun($argv);
}
