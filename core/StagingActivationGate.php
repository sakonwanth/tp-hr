<?php
declare(strict_types=1);

/**
 * Temporary fail-closed gate while isolation is being developed.
 * Staging must not enter the normal bootstrap (database, sessions, CRM, LINE).
 * The staging deployment must carry a .tp-hr-staging marker, regardless of host.
 * A later reviewed activation change is required; there is no runtime bypass.
 */
function tpHrStagingActivationBlocked(array $server, array $env, bool $marker, string|false $processEnv = false): bool
{
    if ($marker) { return true; }
    foreach (['HTTP_HOST', 'SERVER_NAME'] as $key) {
        $host = strtolower(trim((string)($server[$key] ?? '')));
        $host = rtrim(preg_replace('/:\\d+$/', '', $host) ?? '', '.');
        if ($host === 'hr-staging.tp-asset.com') { return true; }
    }
    foreach ([$env['APP_ENV'] ?? '', $processEnv ?: ''] as $value) {
        if (strtolower(trim((string)$value)) === 'staging') { return true; }
    }
    return false;
}

function tpHrEnforceStagingActivationGate(string $basePath): void
{
    if (!tpHrStagingActivationBlocked($_SERVER, $_ENV, is_file($basePath . '/.tp-hr-staging'), getenv('APP_ENV'))) {
        return;
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "TP-HR Staging is not activated; no database connection was attempted.\n");
        exit(78);
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo "TP-HR Staging: ระบบทดสอบยังไม่เปิดใช้งาน";
    exit;
}
