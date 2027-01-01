-- Minimal SYNTHETIC CRM identity tables for BASE HR schema tests only.
-- Not the complete CRM schema. Passwords are deliberately invalid and all accounts disabled.
CREATE TABLE roles (
    id INT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE,
    display_name VARCHAR(100) NOT NULL,
    permissions JSON
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE users (
    id INT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    employee_code VARCHAR(20) NOT NULL UNIQUE,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role_id INT NOT NULL,
    first_name_th VARCHAR(100) NOT NULL,
    last_name_th VARCHAR(100) NOT NULL,
    department VARCHAR(100),
    is_active BOOLEAN NOT NULL DEFAULT FALSE,
    -- Auth::login updates these columns; CRM base schema defines both.
    last_login TIMESTAMP NULL,
    last_login_ip VARCHAR(45),
    FOREIGN KEY(role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO roles (id,name,display_name) VALUES (1,'Staff','Staff fixture'),(2,'Manager','Manager fixture'),(3,'HR','HR fixture');
INSERT INTO users (id,username,employee_code,email,password,role_id,first_name_th,last_name_th,department,is_active) VALUES
(901,'fixture_tp_staff','TEST-TP-001','fixture-tp@example.invalid','!DISABLED',1,'พนักงานจำลอง TP','สำหรับทดสอบ','TP Demo',FALSE),
(902,'fixture_kp_staff','TEST-KP-001','fixture-kp@example.invalid','!DISABLED',1,'พนักงานจำลอง KP','สำหรับทดสอบ','KP Demo',FALSE),
(903,'fixture_manager','TEST-MGR-001','fixture-mgr@example.invalid','!DISABLED',2,'หัวหน้าจำลอง','สำหรับทดสอบ','TP Demo',FALSE),
(904,'fixture_hr','TEST-HR-001','fixture-hr@example.invalid','!DISABLED',3,'HR จำลอง','สำหรับทดสอบ','TP Demo',FALSE);
