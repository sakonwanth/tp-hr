<?php
// CI ONLY: emulate web-server HTTPS and already authenticated REMOTE_USER.
// This file is not packaged and must not be published.
if (PHP_SAPI !== 'cli-server' || getenv('GITHUB_ACTIONS') !== 'true'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') { http_response_code(404); exit; }
if (($_SERVER['HTTP_X_TEST_TLS'] ?? '') === 'yes') $_SERVER['HTTPS']='on';
if (($_SERVER['HTTP_X_TEST_PROTECTED'] ?? '') === 'yes') $_SERVER['REMOTE_USER']='tphr-pilot-tester';
if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) !== '/login.php') { http_response_code(404); exit; }
require $_SERVER['DOCUMENT_ROOT'] . '/login.php';
