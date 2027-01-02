#!/usr/bin/env python3
"""Disposable CI verifier for the actual projected MariaDB staging schema."""
import os
import subprocess

if os.environ.get('GITHUB_ACTIONS') != 'true':
    raise SystemExit('CI-only verification')
env = {**os.environ, 'MYSQL_PWD': 'ci-only-stage-db-password-not-a-secret'}
client = ['mysql','--protocol=TCP','-h','127.0.0.1','-P','13306','-u','tphrstaging','tphrstaging','-N','-B']
checks = 0

def query(sql):
    return subprocess.check_output([*client, '-e', sql],env=env,text=True).strip()

def expect(sql, expected, label):
    global checks
    actual = query(sql)
    if actual != str(expected):
        raise AssertionError(f'{label}: expected {expected}, got {actual}')
    checks += 1
    print('PASS:',label)

expect('SELECT DATABASE()', 'tphrstaging','dedicated DB')
expect("SELECT VERSION() LIKE '10.11.%'",1,'MariaDB 10.11')
expect("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'",44,'44 core schema tables')
expect("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()",2,'two HR views')
expect("SELECT COUNT(*) FROM tphr_stage_install_guard WHERE version='core-v1'",1,'completion marker')
expect("SELECT COUNT(*) FROM users",4,'only four users')
expect("SELECT COUNT(*) FROM users WHERE is_active=0 AND is_test_account=1 AND account_type='TEST' AND is_employee=0 AND password='!DISABLED' AND email LIKE '%@example.invalid'",4,'four disabled synthetic users')
expect("SELECT COUNT(*) FROM users WHERE line_user_id IS NOT NULL OR google_access_token IS NOT NULL OR google_refresh_token IS NOT NULL",0,'no linked external identities')
expect("SELECT COUNT(*) FROM hr_api_keys",0,'no API keys')
expect("SELECT COUNT(*) FROM system_settings",0,'no CRM production settings')
expect("SELECT COUNT(*) FROM hr_settings WHERE `key` IN ('notification_email_enabled','notification_line_enabled') AND `value`='false'",2,'notifications disabled')
expect("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME LIKE 'payroll%' OR TABLE_NAME LIKE 'hr_employee_finance%' OR TABLE_NAME='hr_push_subscriptions' OR TABLE_NAME='customers')",0,'deferred sensitive/integration tables not installed')
expect("SELECT COUNT(*) FROM hr_attendances",2,'synthetic attendance fixtures')
expect("SELECT CAST(SUM(work_minutes) AS SIGNED) FROM hr_attendances",930,'synthetic minutes')
expect("SELECT CAST(remaining_days AS SIGNED) FROM v_leave_balance WHERE user_id=901",4,'leave calculation')
expect("SELECT COUNT(*) FROM hr_leave_requests WHERE status='PENDING'",1,'synthetic leave request')
expect("SELECT COUNT(*) FROM hr_document_requests WHERE status='PENDING'",1,'synthetic document request')
expect("SELECT COUNT(*) FROM hr_org_mutex WHERE id=1",1,'organization mutex')
expect("SELECT COUNT(*) FROM hr_discipline_rules",0,'no discipline rules activated')
expect("SELECT COUNT(*) FROM hr_thai_holiday_sources",0,'no external holiday source configured')

# Required core columns from the actual HR production_preflight.php (excluding
# payroll and other deferred modules). Also verify new evidence/account columns.
required = {
 'users': 'id employee_code username email password role_id first_name_th last_name_th department position hire_date employment_type work_mode probation_salary salary bank_name bank_account is_active last_login last_login_ip account_type is_employee is_test_account attendance_exempt',
 'hr_attendances': 'id user_id attendance_date shift_id planned_start_time planned_reason planned_requested_at planned_requested_by planned_status planned_reviewed_by planned_reviewed_at planned_review_note check_in_time check_out_time work_minutes break_minutes late_minutes late_excused late_excused_reason late_notified_at early_leave_minutes ot_minutes is_offsite offsite_status check_in_outside_status check_outside_status offsite_reason offsite_approved_by offsite_approved_at offsite_remarks status adjustment_reason approved_by approved_at check_in_gps_captured_at check_out_gps_captured_at check_in_gps_accuracy check_out_gps_accuracy check_in_server_received_at check_out_server_received_at',
 'hr_attendance_adjustments': 'attendance_id user_id adjustment_type original_check_in original_check_out requested_check_in requested_check_out reason status reviewed_by reviewed_at review_remarks',
 'hr_attendance_outside_requests': 'user_id attendance_id request_type request_date request_time latitude longitude photo_path reason status reviewed_by reviewed_at review_remarks pending_request_key',
 'hr_employee_schedules': 'user_id day_off effective_date notes updated_by',
 'hr_dayoff_requests': 'user_id week_start week_end original_day_off requested_day_off reason status reviewed_by reviewed_at review_note',
 'hr_holiday_work_exceptions': 'user_id holiday_date comp_date holiday_name reason status reviewed_by reviewed_at review_note',
 'hr_holidays': 'date name type is_active',
 'hr_leave_requests': 'request_number user_id leave_type_id start_date end_date start_period end_period total_days reason document_path status final_approved_by final_approved_at cancelled_by cancelled_at',
}
for table, colstr in required.items():
    names = colstr.split()
    params = ','.join("'" + n + "'" for n in names)
    expect(f"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{table}' AND COLUMN_NAME IN ({params})",len(names),f'{table} required core columns ({len(names)})')
for table,index,cols,unique in [
 ('hr_attendances','uk_user_date','user_id,attendance_date',True),
 ('hr_attendances','idx_hr_att_planned','user_id,attendance_date,planned_start_time',False),
 ('hr_attendances','idx_hr_att_planned_approval','planned_status,attendance_date,user_id',False),
 ('hr_employee_schedules','uk_user','user_id',True),
 ('hr_dayoff_requests','uk_user_week','user_id,week_start',True),
 ('hr_api_keys','uk_key_hash','key_hash',True),
 ('hr_attendance_outside_requests','uk_outside_pending_request','pending_request_key',True),
 ('hr_holiday_work_exceptions','uk_user_holiday','user_id,holiday_date',True),
]:
    expect(f"SELECT CONCAT(GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX),':',MIN(NON_UNIQUE)) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{table}' AND INDEX_NAME='{index}'",f'{cols}:{0 if unique else 1}',f'{table}.{index}')
# Try inserting a duplicate pending request; connection rolls back when client
# exits on the duplicate error. Nothing is left in the fixture DB.
insert = """INSERT INTO hr_attendance_outside_requests
(user_id,request_type,request_date,request_time,status) VALUES (901,'CHECK_IN',CURDATE(),NOW(),'PENDING')"""
r=subprocess.run([*client,'-e','START TRANSACTION; '+insert+'; '+insert+'; ROLLBACK;'],env=env,capture_output=True,text=True)
assert r.returncode!=0 and 'Duplicate entry' in r.stderr, 'Expected unique pending request constraint'
expect("SELECT COUNT(*) FROM hr_attendance_outside_requests",0,'duplicate pending request rejected and rolled back')
if subprocess.run([*client,'-e','USE tp_crm;'],env=env,capture_output=True).returncode==0:
    raise AssertionError('Production-named decoy accessible')
print(f'PASS: {checks} core checks plus decoy access denial')
