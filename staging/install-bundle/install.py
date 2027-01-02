#!/usr/bin/env python3
"""TP-HR limited staging installer. Run locally on the Plesk host, as tphrstaging only."""
import argparse
import getpass
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile

DB = "tphrstaging"
ACCOUNT = "tphrstaging@localhost"
CORE_SHA = "5b5300c7882e03437770edea8e8f98577fdc58363ae1ac8a3848be53ee1db3e8"
AUTH_SHA = "df2ebc388c103be307e7e964b0c7e09478565fc71e8d3257c04f53e87bc485ea"
FILES = (
    "schema.sql", "private/runtime.php", "private/fixture.php", "private/Auth.php",
    "private/private-config.example.ini", "public/login.php", "public/pilot.css",
    "README-TH.md", "install.py",
)

class Refused(RuntimeError):
    pass

def require(condition, message):
    if not condition:
        raise Refused(message)

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def package_verify(package):
    manifest = json.loads((package / "SHA256SUMS.json").read_text())
    require(set(manifest) == set(FILES), "Unexpected package entries")
    for rel in FILES:
        path = package / rel
        require(path.is_file() and not path.is_symlink() and sha(path) == manifest[rel],
                f"Package file missing or changed: {rel}")
    require(manifest["schema.sql"] == CORE_SHA, "SQL does not match CI-verified core-v1")
    require(manifest["private/Auth.php"] == AUTH_SHA, "Auth does not match CI-verified code")

def ensure_dir(path, uid):
    require(path.is_dir() and not path.is_symlink() and path.resolve() == path,
            f"Unexpected or symlinked staging directory: {path.name}")
    require(path.stat().st_uid == uid, f"Staging directory not owned by expected OS user: {path.name}")

def validate_target(home, uid):
    for directory in (home, home/"httpdocs", home/"crm-staging.tp-asset.com"):
        ensure_dir(directory, uid)
    require("hr-staging.tp-asset.com" in str(home).split("/"), "Unexpected Plesk staging home path; review manually")
    # Explicit no-overwrite checks before import; reject any partial website deployment.
    for path in (home/"tphr-pilot-private", home/"httpdocs/login.php", home/"httpdocs/pilot.css"):
        require(not path.exists() and not path.is_symlink(), f"Target already exists: {path.name}; do not overwrite")

def validate_secret(secret):
    # The same secret goes in option-file and PHP INI syntax. Refuse ambiguous escaping.
    require(20 <= len(secret) <= 128 and all(33 <= ord(c) <= 126 for c in secret)
            and not any(c in secret for c in ('"', "\\")), "DB password format cannot be safely stored; ask hosting admin to review")

def write_private(path, text_or_bytes):
    data = text_or_bytes if isinstance(text_or_bytes, bytes) else text_or_bytes.encode("utf-8")
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "wb") as f:
        f.write(data)
    require(stat.S_IMODE(path.stat().st_mode) == 0o600, "Private file mode is not 600")

class LocalDB:
    def __init__(self, client, option_file, socket=None):
        self.args = [str(client), "--defaults-file="+str(option_file), "--protocol=SOCKET",
                     "--user="+DB, "--database="+DB, "--batch", "--raw", "--skip-column-names",
                     "--local-infile=0", "--connect-timeout=5"]
        if socket is not None:  # Used only by disposable CI test; CLI provides no socket override.
            self.args.append("--socket="+str(socket))

    def query(self, sql):
        result = subprocess.run([*self.args, "--execute="+sql], capture_output=True, text=True, timeout=15)
        require(result.returncode == 0, "Database read-only check refused; no details or credentials logged")
        return result.stdout.strip()

    def import_core(self, sql_path):
        with sql_path.open("rb") as f:
            result = subprocess.run(self.args, stdin=f, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=120)
        require(result.returncode == 0, "Import stopped on error. DDL may be partial; do not retry or drop tables.")

def validate_grants(grants):
    scope = False
    for row in grants.splitlines():
        require(re.search(r"\bWITH GRANT OPTION\b", row, re.I) is None, "Grant option refused")
        if re.match(r"^GRANT USAGE ON \*\.\* TO ", row, re.I):
            continue
        if re.match(r"^GRANT (?:ALL PRIVILEGES|[A-Z ,]+) ON `tphrstaging`\.\* TO ", row, re.I):
            scope = True
            continue
        raise Refused("Unexpected database privilege or role")
    require(scope, "No explicit dedicated staging DB grant")

def preflight(db):
    require(db.query("SELECT DATABASE()") == DB, "Database mismatch")
    require(db.query("SELECT CURRENT_USER()") == ACCOUNT, "Not the local-only staging DB account")
    require(db.query("SELECT VERSION()").startswith("10.11."), "Expected MariaDB 10.11")
    validate_grants(db.query("SHOW GRANTS"))  # Authentication metadata stays internal.
    return int(db.query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()"))

def verify_core(db):
    checks = [
        ("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'", "44"),
        ("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()", "2"),
        ("SELECT COUNT(*) FROM tphr_stage_install_guard WHERE version='core-v1'", "1"),
        ("SELECT COUNT(*) FROM users", "4"),
        ("SELECT COUNT(*) FROM users WHERE id IN (901,902,903,904) AND is_active=0 AND is_test_account=1 AND account_type='TEST' AND is_employee=0 AND password='!DISABLED' AND email LIKE '%@example.invalid' AND line_user_id IS NULL AND google_access_token IS NULL AND google_refresh_token IS NULL", "4"),
        ("SELECT COUNT(*) FROM hr_api_keys", "0"),
        ("SELECT COUNT(*) FROM system_settings", "0"),
        ("SELECT COUNT(*) FROM hr_settings WHERE `key` IN ('notification_email_enabled','notification_line_enabled') AND `value`='false'", "2"),
        ("SELECT COUNT(*) FROM hr_attendances", "2"),
        ("SELECT COUNT(*) FROM hr_leave_requests", "1"),
        ("SELECT COUNT(*) FROM hr_document_requests", "1"),
    ]
    require(preflight(db) == 46, "Expected 44 tables + 2 views")
    for query, expected in checks:
        require(db.query(query) == expected, "Core-v1 data or schema verification failed; keep Staging disabled")

def copy_exclusive(source, target, mode):
    fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode)
    with os.fdopen(fd, "wb") as f:
        os.fchmod(f.fileno(), mode)
        f.write(source.read_bytes())

def prepare_private(package, home, password):
    private = home/"tphr-pilot-private"
    private.mkdir(mode=0o700)
    for name in ("sessions","limits"):
        (private/name).mkdir(mode=0o700)
    for name in ("runtime.php","fixture.php","Auth.php"):
        copy_exclusive(package/"private"/name, private/name, 0o600)
    cfg = '\n'.join(('environment="staging"', 'host="hr-staging.tp-asset.com"',
                    'db_name="tphrstaging"', 'db_user="tphrstaging"', f'db_password="{password}"',
                    'pilot_enabled="0"')) + '\n'
    write_private(private/"private-config.ini", cfg)
    return private

def publish_disabled(package, home):
    # Public login is published last, with private config already verified and disabled.
    copy_exclusive(package/"public/pilot.css", home/"httpdocs/pilot.css", 0o644)
    copy_exclusive(package/"public/login.php", home/"httpdocs/login.php", 0o644)

def choose_binary(options, name):
    for candidate in options:
        if Path(candidate).is_file() and os.access(candidate, os.X_OK):
            return candidate
    raise Refused(f"Required server tool unavailable: {name}")

def main():
    parser = argparse.ArgumentParser(description="Guarded local-only TP-HR Staging installer")
    parser.add_argument("action", choices=["check","install"])
    args = parser.parse_args()
    package = Path(__file__).resolve().parent
    os.umask(0o077)
    package_verify(package)
    user = pwd.getpwuid(os.geteuid())
    require(user.pw_name == DB and os.geteuid() != 0, "Run as separate Plesk staging OS user tphrstaging, never root")
    home = Path(user.pw_dir).resolve()
    validate_target(home, user.pw_uid)
    require(not any(package == public or public in package.parents for public in (home/'httpdocs', home/'crm-staging.tp-asset.com')), 'Extract the package outside both public roots')
    client = choose_binary(["/usr/bin/mariadb","/usr/bin/mysql"], "MariaDB CLI")
    php = choose_binary(["/opt/plesk/php/8.4/bin/php","/usr/bin/php"], "PHP 8.4 CLI")
    # No password argument, environment variable, or noninteractive fallback.
    require(sys.stdin.isatty() and sys.stderr.isatty(), "Use an interactive secure administrator terminal; never pipe a secret")
    password = getpass.getpass("Dedicated tphrstaging DB password (hidden): ")
    validate_secret(password)
    phpcheck = subprocess.run([php,"-r","exit(PHP_MAJOR_VERSION===8 && PHP_MINOR_VERSION===4 && extension_loaded('pdo_mysql') ? 0 : 1);"],
                              capture_output=True, timeout=10)
    require(phpcheck.returncode == 0, "PHP 8.4 and pdo_mysql required")
    with tempfile.TemporaryDirectory(prefix=".tphr-install-",dir=home) as temp:
        option = Path(temp)/"client.cnf"
        write_private(option, f'[client]\nuser="{DB}"\npassword="{password}"\n')
        db = LocalDB(client, option)
        count = preflight(db)
        if count == 0:
            print("PASS: empty restricted staging database and package verified.")
            if args.action == "check":
                return
            require(input("Type INSTALL tphrstaging to import only the staging DB: ") == "INSTALL tphrstaging",
                    "Installation cancelled")
            db.import_core(package/"schema.sql")
        else:
            # Complete pre-imported core-v1 is acceptable; any other state fails closed.
            verify_core(db)
            print("PASS: existing complete core-v1 schema; no repeat import.")
            if args.action == "check":
                return
            require(input("Type INSTALL tphrstaging to install disabled pilot files: ") == "INSTALL tphrstaging",
                    "Installation cancelled")
        verify_core(db)
        print("PASS: 44 tables, 2 views, four disabled test accounts, no production keys or notifications.")
        private = prepare_private(package, home, password)
        result = subprocess.run([php, str(private/"fixture.php"),"verify"], capture_output=True, timeout=20)
        require(result.returncode == 0, "Private PHP verification refused; public files were not published. Inspect manually.")
        publish_disabled(package, home)
        print("PASS: pilot files installed, pilot_enabled=0. Maintenance index remains. No live login or real data enabled.")
        print("NEXT: review server-authenticated tester gate, then provision test identities privately.")
    del password

if __name__ == "__main__":
    try:
        main()
    except (Refused, OSError, ValueError, subprocess.TimeoutExpired) as e:
        # Never include exception values from parsing, subprocess, IO or secret fields.
        print("STOP: " + (str(e) if isinstance(e, Refused) else "Local operation failed; inspect state, do not retry blindly."), file=sys.stderr)
        sys.exit(1)
