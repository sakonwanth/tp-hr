"""Disposable GitHub CI only. Exercise actual MariaDB socket and package operations."""
import json, os, pathlib, shutil, subprocess, sys, tempfile, zipfile
HERE=pathlib.Path(__file__).resolve().parent
from install import (LocalDB, Refused, package_verify, validate_grants, validate_secret,
                     validate_target, write_private, preflight, verify_core, prepare_private, publish_disabled)
from build_bundle import build
SOCKET='/tmp/tphr-ci-socket/mysqld.sock'
PASS='ci-only-stage-db-password-not-a-secret'
CHECKS=0
def check(cond,label):
    global CHECKS
    if not cond: raise AssertionError(label)
    CHECKS+=1
    print('PASS:',label,flush=True)
def refused(fn,label):
    try: fn()
    except Refused: check(True,label)
    else: raise AssertionError(label)
def main():
    if os.environ.get('GITHUB_ACTIONS') != 'true': raise SystemExit('Disposable GitHub CI only')
    os.umask(0o077)
    with tempfile.TemporaryDirectory(prefix='tphr-installer-ci-') as temp:
        root=pathlib.Path(temp)
        archive=root/'bundle.zip'; archive2=root/'bundle2.zip'
        build(archive); build(archive2)
        check(archive.read_bytes()==archive2.read_bytes(),'Deterministic package')
        package=root/'package'; package.mkdir()
        with zipfile.ZipFile(archive) as z: z.extractall(package)
        package_verify(package); check(True,'All package SHA-256 checks and pinned SQL/Auth')
        path=package/'schema.sql'; data=path.read_bytes(); path.write_bytes(data+b'\n')
        refused(lambda:package_verify(package),'Modified SQL refused')
        path.write_bytes(data)
        validate_grants("GRANT USAGE ON *.* TO 'tphrstaging'@'localhost'\nGRANT ALL PRIVILEGES ON `tphrstaging`.* TO 'tphrstaging'@'localhost'")
        check(True,'Dedicated schema grants accepted')
        for row in ("GRANT SELECT ON *.* TO 'tphrstaging'@'localhost'",
                    "GRANT SELECT ON `tp_crm`.* TO 'tphrstaging'@'localhost'",
                    "GRANT ALL PRIVILEGES ON `tphrstaging`.* TO 'tphrstaging'@'localhost' WITH GRANT OPTION",
                    "GRANT role_prod TO 'tphrstaging'@'localhost'"):
            refused(lambda row=row:validate_grants(row),'Global/production/role/grant option denied')
        refused(lambda:validate_secret('test'),'Short password refused')
        refused(lambda:validate_secret('a'*25+'"'),'Ambiguous password escaping refused')
        home=root/'hr-staging.tp-asset.com'; home.mkdir()
        (home/'httpdocs').mkdir(); (home/'crm-staging.tp-asset.com').mkdir()
        (home/'httpdocs/index.html').write_text('existing maintenance')
        (home/'crm-staging.tp-asset.com/index.html').write_text('CRM maintenance')
        validate_target(home,os.geteuid()); check(True,'Staging-only destination verified')
        (home/'httpdocs/login.php').write_text('do not overwrite')
        refused(lambda:validate_target(home,os.geteuid()),'Existing pilot file not overwritten')
        (home/'httpdocs/login.php').unlink()
        result=subprocess.run([sys.executable,str(package/'install.py'),'check'],capture_output=True,text=True)
        check(result.returncode!=0 and 'Run as separate Plesk staging OS user' in result.stderr,'Installer refuses non-staging OS user before database access')
        option=root/'client.cnf'
        write_private(option,f'[client]\nuser="tphrstaging"\npassword="{PASS}"\n')
        db=LocalDB('/usr/bin/mysql',option,socket=SOCKET)
        check(preflight(db)==0,'Empty database, local-only account and real MariaDB 10.11')
        db.import_core(path)
        verify_core(db); check(True,'Single reviewed import: complete 44 tables and 2 views')
        check(preflight(db)==46,'Existing core-v1 recognised without repeated import')
        private=prepare_private(package,home,PASS)
        check(private.stat().st_mode&0o777==0o700 and (private/'private-config.ini').stat().st_mode&0o777==0o600,'Owner-only config and private directory')
        check('pilot_enabled="0"' in (private/'private-config.ini').read_text(),'Pilot remains disabled')
        r=subprocess.run(['php','-d','pdo_mysql.default_socket='+SOCKET,str(private/'fixture.php'),'verify'],capture_output=True,text=True)
        check(r.returncode==0,'Reviewed PHP runtime independently verifies actual imported database')
        check(PASS not in r.stdout+r.stderr,'No DB password in verifier output')
        publish_disabled(package,home)
        check((home/'httpdocs/login.php').is_file() and (home/'httpdocs/pilot.css').stat().st_mode&0o777==0o644,'Exact disabled pilot files published')
        check((home/'httpdocs/index.html').read_text()=='existing maintenance' and (home/'crm-staging.tp-asset.com/index.html').read_text()=='CRM maintenance','Both maintenance pages unchanged')
        refused(lambda:validate_target(home,os.geteuid()),'Repeated deployment refused')
        check(not any(x.name=='private-config.ini' for d in (home/'httpdocs',home/'crm-staging.tp-asset.com') for x in d.rglob('*')),'Private configuration outside both roots')
        verify_core(db)
        result=subprocess.run([*db.args,'--execute=USE tp_crm'],capture_output=True)
        check(result.returncode != 0,'Staging account cannot access production-named decoy')
        print(f'PASS: {CHECKS} bundle installation checks (CI only)',flush=True)
if __name__=='__main__': main()
