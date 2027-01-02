-- Demonstrative data only, never a copy of database/seed.sql or live records.
INSERT INTO hr_departments (id,code,name,manager_id) VALUES
(901,'DEMO-TP','TP ทดสอบ',903),(902,'DEMO-KP','KP ทดสอบ',NULL);
INSERT INTO hr_work_shifts (id,code,name,start_time,end_time,is_default) VALUES
(901,'DEMO-SHIFT','กะทดสอบ','09:00:00','18:00:00',TRUE);
INSERT INTO hr_attendances (user_id,attendance_date,shift_id,check_in_type,status,work_minutes,remarks) VALUES
(901,CURDATE(),901,'MANUAL','PRESENT',480,'Synthetic fixture'),
(902,CURDATE(),901,'MANUAL','LATE',450,'Synthetic fixture');
INSERT INTO hr_leave_types (id,code,name,default_days_per_year) VALUES
(901,'DEMO-ANNUAL','ลาพักร้อนทดสอบ',6);
INSERT INTO hr_leave_entitlements (user_id,leave_type_id,year,entitled_days,used_days,pending_days) VALUES
(901,901,YEAR(CURDATE()),6,1,1),(902,901,YEAR(CURDATE()),6,0,0);
INSERT INTO hr_leave_requests (request_number,user_id,leave_type_id,start_date,end_date,total_days,reason,status,approver_1_id,approver_1_status) VALUES
('DEMO-LEAVE-001',901,901,DATE_ADD(CURDATE(),INTERVAL 1 DAY),DATE_ADD(CURDATE(),INTERVAL 1 DAY),1,'Synthetic fixture','PENDING',903,'PENDING');
INSERT INTO hr_document_templates (id,code,name,category,requires_approval,auto_generate) VALUES
(901,'DEMO-CERT','หนังสือรับรองทดสอบ','CERTIFICATE',TRUE,FALSE);
INSERT INTO hr_document_requests (request_number,user_id,template_id,status,assigned_to,delivery_method) VALUES
('DEMO-DOC-001',902,901,'PENDING',904,'PICKUP');
INSERT INTO hr_settings (`key`,`value`,type,description,category) VALUES
('company_name','TP-HR STAGING FIXTURES','STRING','Synthetic demo','general'),
('company_email','hr@example.invalid','STRING','Non-routable test address','general'),
('notification_email_enabled','false','BOOLEAN','Disabled for synthetic environment','notification'),
('notification_line_enabled','false','BOOLEAN','Disabled for synthetic environment','notification');
