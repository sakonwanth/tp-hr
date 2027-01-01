-- DDL only from CRM 2026_04_23_planned_start_time.sql, no settings insert.
ALTER TABLE hr_attendances
    ADD COLUMN IF NOT EXISTS planned_start_time   TIME         NULL DEFAULT NULL
        COMMENT 'เวลาเข้างานที่แจ้งล่วงหน้า (override shift start สำหรับวันนั้น)' AFTER shift_id,
    ADD COLUMN IF NOT EXISTS planned_reason       VARCHAR(255) NULL DEFAULT NULL
        COMMENT 'เหตุผลการแจ้งเข้างานสาย' AFTER planned_start_time,
    ADD COLUMN IF NOT EXISTS planned_requested_at DATETIME     NULL DEFAULT NULL
        COMMENT 'เวลาที่ยื่นคำขอ' AFTER planned_reason,
    ADD COLUMN IF NOT EXISTS planned_requested_by INT          NULL DEFAULT NULL
        COMMENT 'user_id ผู้ยื่นคำขอ' AFTER planned_requested_at;
ALTER TABLE hr_attendances
    ADD INDEX IF NOT EXISTS idx_hr_att_planned (user_id, attendance_date, planned_start_time);
