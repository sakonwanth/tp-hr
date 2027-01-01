-- Synthetic test identities only. All logins disabled, no actual employee data.
INSERT INTO roles (id,name,display_name) VALUES (1,'Staff','Staff fixture'),(2,'Manager','Manager fixture'),(3,'HR','HR fixture');
INSERT INTO users (id,username,employee_code,email,password,role_id,first_name_th,last_name_th,department,is_active,account_type,is_employee,is_test_account) VALUES
(901,'fixture_tp_staff','TEST-TP-001','fixture-tp@example.invalid','!DISABLED',1,'พนักงานจำลอง TP','สำหรับทดสอบ','อื่นๆ',0,'TEST',0,1),
(902,'fixture_kp_staff','TEST-KP-001','fixture-kp@example.invalid','!DISABLED',1,'พนักงานจำลอง KP','สำหรับทดสอบ','อื่นๆ',0,'TEST',0,1),
(903,'fixture_manager','TEST-MGR-001','fixture-mgr@example.invalid','!DISABLED',2,'หัวหน้าจำลอง','สำหรับทดสอบ','อื่นๆ',0,'TEST',0,1),
(904,'fixture_hr','TEST-HR-001','fixture-hr@example.invalid','!DISABLED',3,'HR จำลอง','สำหรับทดสอบ','อื่นๆ',0,'TEST',0,1);
