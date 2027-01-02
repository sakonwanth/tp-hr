"""Only against disposable CI with local socket, isolated package and synthetic users."""
import http.client, os, pathlib, re, secrets, shutil, subprocess, tempfile, time, urllib.parse
from http.cookies import SimpleCookie
HERE=pathlib.Path(__file__).resolve().parent
ROOT=HERE.parents[2]
PORT=18081
DB_PASSWORD='ci-only-stage-db-password-not-a-secret'
SOCKET='/tmp/tphr-ci-socket/mysqld.sock'
TEST_PASSWORDS={901:secrets.token_urlsafe(27),902:secrets.token_urlsafe(27)}
CHECKS=0

def check(condition,label):
    global CHECKS
    if not condition: raise AssertionError(label)
    CHECKS+=1
    print('PASS:',label,flush=True)

class Browser:
    def __init__(self):
        self.cookie=None; self.csrf=None
    def request(self,method='GET',form=None,path='/login.php',host='hr-staging.tp-asset.com',tls=True,protected=True):
        headers={'Host':host}
        if tls: headers['X-Test-TLS']='yes'
        if protected: headers['X-Test-Protected']='yes'
        if self.cookie: headers['Cookie']='__Host-TPHRSTAGEPILOT='+self.cookie
        body=None
        if form is not None:
            headers['Content-Type']='application/x-www-form-urlencoded'
            body=urllib.parse.urlencode(form)
        c=http.client.HTTPConnection('127.0.0.1',PORT,timeout=5)
        try:
            c.request(method,path,body=body,headers=headers)
            r=c.getresponse(); text=r.read().decode()
            cookies=r.headers.get_all('Set-Cookie',[])
            for item in cookies:
                jar=SimpleCookie(); jar.load(item)
                if '__Host-TPHRSTAGEPILOT' in jar: self.cookie=jar['__Host-TPHRSTAGEPILOT'].value or None
            token=re.search(r'name="csrf" value="([a-f0-9]{64})"',text)
            if token: self.csrf=token.group(1)
            return r.status,text,r.headers,cookies
        finally: c.close()
    def login(self,name,password,csrf=True):
        return self.request('POST',{'action':'login','username':name,'password':password,'csrf':self.csrf if csrf else 'invalid'})
    def logout(self):
        return self.request('POST',{'action':'logout','csrf':self.csrf})

def sql(query,user='root'):
    cmd=['mysql','--socket='+SOCKET,'-u',user,'-N','-B','-e',query]
    env={**os.environ,'MYSQL_PWD':'ci-only-root-password' if user=='root' else DB_PASSWORD}
    return subprocess.check_output(cmd,env=env,text=True).strip()

def main():
    if os.environ.get('GITHUB_ACTIONS')!='true': raise SystemExit('CI only')
    with tempfile.TemporaryDirectory(prefix='tphr-pilot-') as dir:
        home=pathlib.Path(dir); private=home/'tphr-pilot-private'; public=home/'httpdocs'
        shutil.copytree(HERE.parent/'private',private); private.chmod(0o700)
        shutil.copytree(HERE.parent/'public',public); (home/'crm-staging.tp-asset.com').mkdir()
        for name in ['sessions','limits']: (private/name).mkdir(mode=0o700)
        shutil.copy(ROOT/'core/Auth.php',private/'Auth.php'); (private/'Auth.php').chmod(0o600)
        config=private/'private-config.ini'
        def configure(enabled):
            config.write_text(f'environment="staging"\nhost="hr-staging.tp-asset.com"\ndb_name="tphrstaging"\ndb_user="tphrstaging"\ndb_password="{DB_PASSWORD}"\npilot_enabled="{int(enabled)}"\n'); config.chmod(0o600)
        configure(False)
        php=['php','-d','pdo_mysql.default_socket='+SOCKET,'-d','display_errors=0']
        def cli(*args,secret=None,success=True):
            r=subprocess.run([*php,str(private/'fixture.php'),*args],input=secret,text=True,capture_output=True)
            if (r.returncode==0)!=success: raise AssertionError('Unexpected CLI outcome: '+str(args))
            if secret and secret.strip() in (r.stdout+r.stderr): raise AssertionError('CLI leaked secret')
        cli('verify'); check(True,'Read-only post-import verifier accepts core-v1')
        cli('activate','903',secret=secrets.token_urlsafe(27)+'\n',success=False); check(True,'Privileged fixture activation denied')
        cli('activate','901',secret='short\n',success=False); check(True,'Weak fixture password denied')
        for id,pw in TEST_PASSWORDS.items(): cli('activate',str(id),secret=pw+'\n')
        check(True,'Two synthetic staff activated via private CLI')
        args=[*php,'-S',f'127.0.0.1:{PORT}','-t',str(public),str(HERE/'router.php')]
        with tempfile.TemporaryFile() as logs:
            p=subprocess.Popen(args,stdout=logs,stderr=logs)
            try:
                for _ in range(60):
                    try:
                        Browser().request(); break
                    except OSError: time.sleep(.2)
                    if p.poll() is not None: raise AssertionError('PHP server exited')
                else: raise AssertionError('PHP server unavailable')
                check(Browser().request()[0]==503,'Pilot disabled by default')
                configure(True)
                check(Browser().request(host='hr.tp-asset.com')[0]==404,'Production host denied')
                check(Browser().request(tls=False)[0]==404,'HTTP denied')
                check(Browser().request(protected=False)[0]==404,'Missing webserver-authenticated tester denied')
                check(Browser().request(path='/login.php?user_id=902')[0]==404,'Query-based identity override denied')
                check(Browser().request(path='/private-config.ini')[0]==404,'Private configuration not served')
                a=Browser(); status,body,headers,cookies=a.request()
                check(status==200 and 'เข้าสู่ระบบทดสอบ' in body and a.csrf,'Pilot login rendered')
                cookie=';'.join(cookies).lower()
                check(all(x in cookie for x in ('secure','httponly','samesite=strict','path=/')) and 'domain=' not in cookie,'Host-only secure cookie')
                check('no-store' in headers['Cache-Control'] and "default-src 'none'" in headers['Content-Security-Policy'],'Cache and CSP safeguards')
                old=a.cookie; old_csrf=a.csrf
                check(a.login('fixture_tp_staff',TEST_PASSWORDS[901],csrf=False)[0]==403,'Missing CSRF denied')
                check(a.login('fixture_tp_staff','incorrect')[0]==401,'Wrong password denied')
                check(a.login('fixture_manager',TEST_PASSWORDS[901])[0]==401,'Manager login denied')
                check(a.login('fixture_tp_staff',TEST_PASSWORDS[901])[0]==303 and a.cookie!=old,'Real Auth login rotates session')
                status,body,_,_=a.request()
                check(status==200 and 'TEST-TP-001' in body and 'PRESENT' in body and 'DEMO-LEAVE-001' in body and 'TEST-KP-001' not in body and 'DEMO-DOC-001' not in body,'TP staff sees only own records')
                check(a.csrf!=old_csrf,'CSRF rotated after login')
                replay=Browser(); replay.cookie=old; check('เข้าสู่ระบบทดสอบ' in replay.request()[1],'Old session invalid')
                b=Browser(); b.request()
                check(b.login('fixture_kp_staff',TEST_PASSWORDS[902])[0]==303,'KP real Auth login')
                status,body,_,_=b.request()
                check(status==200 and 'TEST-KP-001' in body and 'LATE' in body and 'DEMO-DOC-001' in body and 'DEMO-LEAVE-001' not in body,'KP staff cannot see TP leave')
                check(TEST_PASSWORDS[902] not in body and 'password_hash' not in body,'No credentials in response')
                old_b=b.cookie
                # Force idle expiry on the disposable server-side session (not production code).
                session_file=private/'sessions'/('sess_'+old_b)
                original=session_file.read_text()
                session_file.write_text(re.sub(r'pilot_last\|i:[0-9]+;',f'pilot_last|i:{int(time.time())-901};',original))
                check(b.request()[0]==303 and 'เข้าสู่ระบบทดสอบ' in b.request()[1],'Idle expiry destroys session')
                # Clear CI-only rate state for a new sign-in and verify absolute expiry.
                (private/'limits/login.json').unlink()
                check(b.login('fixture_kp_staff',TEST_PASSWORDS[902])[0]==303,'KP reauth after idle expiry')
                session_file=private/'sessions'/('sess_'+b.cookie)
                original=session_file.read_text()
                session_file.write_text(re.sub(r'pilot_start\|i:[0-9]+;',f'pilot_start|i:{int(time.time())-3601};',original))
                check(b.request()[0]==303 and 'เข้าสู่ระบบทดสอบ' in b.request()[1],'Absolute expiry destroys session')
                check(b.login('fixture_kp_staff',TEST_PASSWORDS[902])[0]==303,'KP reauth after absolute expiry')
                bad=Browser(); bad.request(); bad.login('fixture_tp_staff','incorrect')
                # No need to rely on fixed wall-clock minute; pin current rate bucket with test-only file.
                import json
                (private/'limits/login.json').write_text(json.dumps({'minute':int(time.time())//60,'total':20,'ip':{}}))
                check(bad.login('fixture_tp_staff','incorrect')[0]==429,'Global rate limiter denies excess attempts')
                check(a.logout()[0]==303,'Actual TP logout')
                check('เข้าสู่ระบบทดสอบ' in a.request()[1],'Logout invalidates session')
                cli('activate','901',secret=secrets.token_urlsafe(27)+'\n',success=False)
                check(True,'Credential activation refused while web pilot enabled')
                cli('disable','902')
                check(b.request()[0]==303 and 'เข้าสู่ระบบทดสอบ' in b.request()[1],'Revoked staff cannot reuse existing cookie')
                cli('disable','901'); configure(False)
                check(Browser().request()[0]==503,'Rollback disables pilot')
                check(sql("SELECT COUNT(*) FROM tphrstaging.users WHERE is_active=0 AND password='!DISABLED'")=='4','All four fixtures disabled after test')
                check(sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='tp_crm'")=='0','Production decoy untouched')
            finally:
                p.terminate(); p.wait(timeout=10)
        # Validate placement/permission, fail closed if private INI is world-readable.
        config.chmod(0o644); cli('verify',success=False); check(True,'World-readable private config refused')
    print(f'PASS: {CHECKS} limited pilot checks (CI only)')

if __name__=='__main__': main()
