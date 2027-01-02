#!/usr/bin/env python3
"""Run only in isolated GitHub Actions service container + loopback PHP server."""
import http.client
import json
import os
import pathlib
import secrets
import subprocess
import tempfile
import time
from http.cookies import SimpleCookie

HERE = pathlib.Path(__file__).resolve().parent
PORT = 18080
NAMES = ['fixture_tp_staff', 'fixture_kp_staff', 'fixture_manager', 'fixture_hr']
PASSWORDS = {name: secrets.token_urlsafe(32) for name in NAMES}
CHECKS = 0


def require(condition, label):
    global CHECKS
    if not condition:
        raise AssertionError(label)
    CHECKS += 1
    print('PASS:', label, flush=True)


class Client:
    def __init__(self):
        self.cookie = None
        self.csrf = None

    def request(self, path, method='GET', data=None, csrf=True, host=None):
        headers = {}
        if self.cookie:
            headers['Cookie'] = '__Host-TPHRSTAGE=' + self.cookie
        if csrf and self.csrf:
            headers['X-CSRF-Token'] = self.csrf
        if host:
            headers['Host'] = host
        if data is not None:
            headers['Content-Type'] = 'application/json'
        conn = http.client.HTTPConnection('127.0.0.1', PORT, timeout=5)
        try:
            conn.request(method, path, body=json.dumps(data) if data is not None else None, headers=headers)
            resp = conn.getresponse()
            raw = resp.read()
            cookies = resp.headers.get_all('Set-Cookie', [])
            for header in cookies:
                c = SimpleCookie()
                c.load(header)
                if '__Host-TPHRSTAGE' in c:
                    self.cookie = c['__Host-TPHRSTAGE'].value or None
            out = json.loads(raw.decode())
            if 'csrf' in out:
                self.csrf = out['csrf']
            return resp.status, out, cookies, resp.headers
        finally:
            conn.close()

    def login(self, name, password=None, **kwargs):
        return self.request('/login', 'POST', {'username': name, 'password': password or PASSWORDS[name]}, **kwargs)


def fixture(mode):
    subprocess.run(['php', str(HERE / 'fixtures.php')],
                   input=json.dumps({'mode': mode, 'passwords': PASSWORDS}), text=True, check=True)


def audit():
    sql = """SELECT COUNT(*) FROM hr_audit_logs WHERE action='LOGIN';
SELECT COUNT(*) FROM hr_audit_logs WHERE action='LOGOUT';
SELECT COUNT(*) FROM users WHERE last_login IS NOT NULL AND id IN (901,902,903);
SELECT COUNT(*) FROM users WHERE last_login IS NOT NULL AND id=904;"""
    env = {**os.environ, 'MYSQL_PWD': os.environ['TPHR_CI_DB_PASSWORD']}
    return subprocess.check_output(
        ['mysql', '--protocol=TCP', '-h', '127.0.0.1', '-P', '13306', '-u', 'tphrstaging',
         'tphrstaging', '-N', '-B', '-e', sql], env=env, text=True).split()


def main():
    if os.environ.get('GITHUB_ACTIONS') != 'true' or os.environ.get('TPHR_CI_AUTH_PILOT') != '1':
        raise RuntimeError('Disposable GitHub CI only')
    fixture('activate')
    with tempfile.TemporaryDirectory(prefix='tphr-ci-sessions-') as directory:
        with tempfile.TemporaryFile() as logs:
            proc = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'session.save_path=' + directory,
                                     '-S', f'127.0.0.1:{PORT}', str(HERE / 'router.php')],
                                    cwd=HERE, stdout=logs, stderr=logs)
            try:
                for _ in range(60):
                    try:
                        if Client().request('/me')[0] == 401:
                            break
                    except (OSError, ValueError):
                        pass
                    if proc.poll() is not None:
                        raise RuntimeError('Server exited')
                    time.sleep(.2)
                else:
                    raise RuntimeError('Server did not become ready')
                a, b, manager, disabled = (Client() for _ in range(4))
                require(a.request('/me')[0] == 401, 'Unauthenticated profile denied')
                require(a.request('/attendance')[0] == 401, 'Unauthenticated attendance denied')
                require(a.request('/leave')[0] == 401, 'Unauthenticated leave denied')
                require(a.request('/csrf', host='tp-asset.com')[0] == 404, 'Non-pilot host denied')
                require(a.request('/router.php')[0] == 404, 'Source route denied')
                # Start a fresh session so PHP emits the initial Set-Cookie header.
                a = Client()
                status, _, cookies, headers = a.request('/csrf')
                require(status == 200 and len(a.csrf) == 64, 'CSRF provisioned')
                cookie = next(c for c in cookies if '__Host-TPHRSTAGE=' in c).lower()
                require(all(attr in cookie for attr in ['secure', 'httponly', 'samesite=strict', 'path=/'])
                        and 'domain=' not in cookie, 'Host-only secure session cookie; no production shared cookie')
                require('no-store' in headers.get('Cache-Control', ''), 'Responses not cached')
                old_session, old_csrf = a.cookie, a.csrf
                require(a.login(NAMES[0], csrf=False)[0] == 403, 'Missing login CSRF denied')
                require(a.login(NAMES[0], 'incorrect-password')[0] == 401, 'Wrong password denied')
                require(a.login('nonexistent', 'incorrect-password')[0] == 401, 'Unknown account denied')
                require(a.login(NAMES[0])[0] == 200, 'Actual TP-HR Auth accepts valid TP fixture')
                require(a.cookie != old_session and a.csrf != old_csrf, 'Session ID and CSRF rotated on login')
                replay = Client()
                replay.cookie = old_session
                require(replay.request('/me')[0] == 401, 'Pre-login session ID invalidated')
                status, me, _, _ = a.request('/me')
                require(status == 200 and me['id'] == 901 and me['role'] == 'Staff', 'TP profile identity and role')
                require(set(me) == {'id', 'username', 'employee_code', 'name', 'role'}, 'Profile excludes password hash and private identity fields')
                require(a.request('/attendance')[1]['items'][0]['status'] == 'PRESENT', 'TP attendance from real baseline schema')
                require(a.request('/leave')[1]['items'][0]['request_number'] == 'DEMO-LEAVE-001', 'TP leave from real baseline schema')
                require(a.request('/attendance?user_id=902')[0] == 400, 'Cross-user query rejected')
                require(a.request('/leave', 'POST')[0] == 405, 'Unsupported write denied')
                b.request('/csrf')
                require(b.login(NAMES[1])[0] == 200, 'Actual TP-HR Auth accepts valid KP fixture')
                require(b.request('/me')[1]['id'] == 902, 'Separate KP identity')
                require(b.request('/attendance')[1]['items'][0]['status'] == 'LATE', 'KP attendance not TP attendance')
                require(b.request('/leave')[1]['items'] == [], 'KP cannot read TP leave records')
                manager.request('/csrf')
                require(manager.login(NAMES[2])[0] == 200 and manager.request('/me')[1]['role'] == 'Manager', 'Manager role resolved')
                require(manager.request('/attendance')[1]['items'] == [], 'Manager pilot still own-record only')
                disabled.request('/csrf')
                require(disabled.login(NAMES[3])[0] == 401, 'Disabled HR account denied even with correct password')
                require(a.request('/logout', 'POST', csrf=False)[0] == 403, 'Missing logout CSRF denied')
                signed_in_cookie = a.cookie
                require(a.request('/logout', 'POST')[0] == 200, 'Actual TP-HR Auth logout')
                replay.cookie = signed_in_cookie
                require(replay.request('/me')[0] == 401, 'Logged-out session invalidated')
                require(b.request('/logout', 'POST')[0] == 200, 'KP logout')
                require(manager.request('/logout', 'POST')[0] == 200, 'Manager logout')
                require(audit() == ['3', '3', '3', '0'], 'Login/logout audit and last-login fields recorded only for test identities')
                print(f'PASS: {CHECKS} HTTP and database checks', flush=True)
            finally:
                proc.terminate()
                proc.wait(timeout=10)
                fixture('reset')


if __name__ == '__main__':
    main()
