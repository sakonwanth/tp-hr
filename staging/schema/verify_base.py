#!/usr/bin/env python3
"""CI-only MySQL smoke test; no credentials accepted from host or user input."""
import os
import subprocess

# Only run on an ephemeral GitHub runner. The isolated service is bound to
# loopback with this fixed throwaway password; never put real secrets here.
if os.environ.get("GITHUB_ACTIONS") != "true":
    raise SystemExit("CI-only verification. Refusing to run on a real host.")
env = dict(os.environ, MYSQL_PWD="ci-only-stage-db-password-not-a-secret")
base = ["mysql", "--protocol=TCP", "-h", "127.0.0.1", "-P", "13306", "-u", "tphrstaging", "-D", "tphrstaging", "--batch", "--skip-column-names"]


def query(sql: str) -> str:
    return subprocess.check_output(base + ["-e", sql], env=env, text=True).strip()


def expect(sql: str, expected: str, description: str):
    result = query(sql)
    if result != expected:
        raise AssertionError(f"{description}: expected {expected}, got {result}")
    print("PASS:", description)


expect("SELECT DATABASE()", "tphrstaging", "selected isolated database")
expect("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'", "23", "21 HR + 2 synthetic CRM tables")
expect("SELECT COUNT(*) FROM information_schema.views WHERE table_schema=DATABASE()", "2", "2 reporting views")
expect("SELECT COUNT(*) FROM users WHERE is_active=FALSE AND email LIKE '%@example.invalid' AND password='!DISABLED'", "4", "4 synthetic disabled identities")
expect("SELECT COUNT(*) FROM hr_attendances", "2", "attendance fixtures")
expect("SELECT CAST(SUM(work_minutes) AS SIGNED) FROM hr_attendances", "930", "attendance minutes")
expect("SELECT COUNT(*) FROM v_monthly_attendance_summary", "2", "attendance summary view")
expect("SELECT CAST(remaining_days AS SIGNED) FROM v_leave_balance WHERE user_id=901", "4", "remaining leave calculation")
expect("SELECT COUNT(*) FROM hr_leave_requests WHERE status='PENDING'", "1", "pending leave")
expect("SELECT COUNT(*) FROM hr_document_requests WHERE status='PENDING'", "1", "pending document")
expect("SELECT COUNT(*) FROM hr_settings WHERE `key` IN ('notification_email_enabled','notification_line_enabled') AND `value`='false'", "2", "notifications disabled")
blocked = subprocess.run(base + ["-e", "USE tp_crm;"], env=env, capture_output=True)
if blocked.returncode == 0:
    raise AssertionError("unexpected access to production-named database")
print("PASS: production-named database is not accessible from staging account")
