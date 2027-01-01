<?php
declare(strict_types=1);

// Accept randomized, disposable test passwords over stdin only. Never activate live employees.
require __DIR__ . '/db.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
pilotGuard();
$db = getDB();
$expected = [
    901 => 'fixture_tp_staff', 902 => 'fixture_kp_staff',
    903 => 'fixture_manager', 904 => 'fixture_hr',
];
$users = $db->query('SELECT id,username,email FROM users ORDER BY id')->fetchAll();
if (count($users) !== count($expected)) throw new RuntimeException('Unexpected identity fixture count');
foreach ($users as $u) {
    if (($expected[$u['id']] ?? null) !== $u['username']
        || !str_ends_with($u['email'], '@example.invalid')) {
        throw new RuntimeException('Non-fixture user; refusing changes');
    }
}
$input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$mode = $input['mode'] ?? '';
$db->beginTransaction();
try {
    $set = $db->prepare('UPDATE users SET password=?, is_active=?, last_login=NULL, last_login_ip=NULL WHERE id=? AND username=?');
    foreach ($expected as $id => $name) {
        if ($mode === 'reset') {
            $set->execute(['!DISABLED', 0, $id, $name]);
        } elseif ($mode === 'activate') {
            $password = $input['passwords'][$name] ?? '';
            if (!is_string($password) || strlen($password) < 24) throw new RuntimeException('Invalid disposable password');
            $set->execute([password_hash($password, PASSWORD_DEFAULT), $id !== 904 ? 1 : 0, $id, $name]);
        } else {
            throw new RuntimeException('Invalid fixture operation');
        }
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
