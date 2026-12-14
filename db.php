<?php
$host = getenv('HOSPITAL_DB_HOST') ?: '127.0.0.1';
$port = getenv('HOSPITAL_DB_PORT') ?: '3306';
$dbname = getenv('HOSPITAL_DB_NAME') ?: 'hospital_management';
$username = getenv('HOSPITAL_DB_USER') ?: 'root';
$password = getenv('HOSPITAL_DB_PASSWORD') ?: '';

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false
];

try {
    $serverPdo = new PDO(
        "mysql:host=$host;port=$port;charset=utf8mb4",
        $username,
        $password,
        $options
    );
    $quotedDatabase = '`' . str_replace('`', '``', $dbname) . '`';
    $serverPdo->exec(
        "CREATE DATABASE IF NOT EXISTS $quotedDatabase CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );

    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        $options
    );
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(150) NOT NULL,
            role ENUM('admin', 'staff', 'doctor', 'patient', 'nurse') NOT NULL,
            email VARCHAR(254) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            sender_id BIGINT UNSIGNED NOT NULL,
            recipient_id BIGINT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            read_at TIMESTAMP NULL DEFAULT NULL,
            KEY idx_messages_sender_recipient_created (sender_id, recipient_id, created_at),
            KEY idx_messages_recipient_sender_created (recipient_id, sender_id, created_at),
            KEY idx_messages_recipient_unread (recipient_id, read_at, created_at),
            CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_messages_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS departments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL UNIQUE,
            head_id BIGINT UNSIGNED NULL,
            description TEXT NULL,
            phone VARCHAR(30) NULL,
            location VARCHAR(150) NULL,
            status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_department_head FOREIGN KEY (head_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $departmentColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM departments')->fetchAll() as $column) {
        $departmentColumns[$column['Field']] = true;
    }
    if (!isset($departmentColumns['head_id'])) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN head_id BIGINT UNSIGNED NULL AFTER name');
    }
    if (!isset($departmentColumns['status'])) {
        $pdo->exec("ALTER TABLE departments ADD COLUMN status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active'");
    }
    if (!isset($departmentColumns['updated_at'])) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }
    $headConstraintStmt = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'departments'
            AND CONSTRAINT_NAME = 'fk_department_head'
            AND REFERENCED_TABLE_NAME = 'users'
    ");
    if ((int)$headConstraintStmt->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE departments ADD CONSTRAINT fk_department_head FOREIGN KEY (head_id) REFERENCES users(id) ON DELETE SET NULL');
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS staff (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL UNIQUE,
            department_id INT UNSIGNED NULL,
            employee_number VARCHAR(40) NOT NULL UNIQUE,
            staff_type ENUM('doctor', 'nurse', 'staff') NOT NULL,
            job_title VARCHAR(120) NULL,
            specialty VARCHAR(120) NULL,
            phone VARCHAR(30) NULL,
            shift VARCHAR(30) NULL,
            status ENUM('Active', 'On Leave') NOT NULL DEFAULT 'Active',
            hired_on DATE NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_staff_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
            CONSTRAINT fk_staff_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $staffColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM staff')->fetchAll() as $column) {
        $staffColumns[$column['Field']] = true;
    }
    if (!isset($staffColumns['shift'])) {
        $pdo->exec('ALTER TABLE staff ADD COLUMN shift VARCHAR(30) NULL');
    }
    if (!isset($staffColumns['status'])) {
        $pdo->exec("ALTER TABLE staff ADD COLUMN status ENUM('Active', 'On Leave') NOT NULL DEFAULT 'Active'");
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS staff_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            appointment_reminders TINYINT(1) NOT NULL DEFAULT 1,
            messages TINYINT(1) NOT NULL DEFAULT 1,
            email_notifications TINYINT(1) NOT NULL DEFAULT 1,
            sms_alerts TINYINT(1) NOT NULL DEFAULT 0,
            dark_mode TINYINT(1) NOT NULL DEFAULT 0,
            language VARCHAR(30) NOT NULL DEFAULT 'English',
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_staff_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS staff_time_off_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            starts_at DATETIME NOT NULL,
            ends_at DATETIME NOT NULL,
            reason VARCHAR(255) NULL,
            status ENUM('Pending', 'Approved', 'Declined') NOT NULL DEFAULT 'Pending',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_staff_time_off_user (user_id, starts_at, status),
            CONSTRAINT fk_staff_time_off_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS patients (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NULL UNIQUE,
            full_name VARCHAR(150) NOT NULL,
            date_of_birth DATE NOT NULL,
            gender ENUM('Female', 'Male', 'Other') NOT NULL,
            email VARCHAR(254) NULL,
            phone VARCHAR(30) NOT NULL,
            address VARCHAR(255) NULL,
            medical_condition VARCHAR(150) NULL,
            status ENUM('Follow Up', 'New Patient', 'In Treatment') NOT NULL DEFAULT 'New Patient',
            last_visit DATE NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_patient_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_patient_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $patientColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
        $patientColumns[$column['Field']] = true;
    }
    if (!isset($patientColumns['user_id'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN user_id BIGINT UNSIGNED NULL UNIQUE AFTER id');
        $patientColumns['user_id'] = true;
    }
    if (!isset($patientColumns['user_id'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN user_id BIGINT UNSIGNED NULL UNIQUE AFTER id');
        $patientColumns['user_id'] = true;
    }
    if (!isset($patientColumns['full_name'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN full_name VARCHAR(150) NULL AFTER id');
    }
    if (!isset($patientColumns['email'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN email VARCHAR(254) NULL AFTER full_name');
    }
    if (!isset($patientColumns['medical_condition'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN medical_condition VARCHAR(150) NULL');
    }
    if (!isset($patientColumns['status'])) {
        $pdo->exec("ALTER TABLE patients ADD COLUMN status ENUM('Follow Up', 'New Patient', 'In Treatment') NOT NULL DEFAULT 'New Patient'");
    }
    if (!isset($patientColumns['last_visit'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN last_visit DATE NULL');
    }
    if (!isset($patientColumns['care_status'])) {
        $pdo->exec("ALTER TABLE patients ADD COLUMN care_status ENUM('Admitted', 'Critical', 'Discharged', 'Outpatient', 'Stable', 'Recovering') NOT NULL DEFAULT 'Outpatient'");
    }
    if (!isset($patientColumns['ward'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN ward VARCHAR(80) NULL');
    }
    if (!isset($patientColumns['admitted_at'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN admitted_at DATETIME NULL');
    }
    if (!isset($patientColumns['discharged_at'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN discharged_at DATETIME NULL');
    }
    if (!isset($patientColumns['created_by'])) {
        $pdo->exec('ALTER TABLE patients ADD COLUMN created_by BIGINT UNSIGNED NULL AFTER discharged_at');
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS patient_vitals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            recorded_by BIGINT UNSIGNED NULL,
            temperature_c DECIMAL(4,1) NULL,
            systolic_bp SMALLINT UNSIGNED NULL,
            diastolic_bp SMALLINT UNSIGNED NULL,
            heart_rate SMALLINT UNSIGNED NULL,
            respiratory_rate SMALLINT UNSIGNED NULL,
            oxygen_saturation DECIMAL(4,1) NULL,
            weight_kg DECIMAL(5,2) NULL,
            notes TEXT NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_patient_vitals_patient_recorded (patient_id, recorded_at, id),
            CONSTRAINT fk_patient_vitals_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
            CONSTRAINT fk_patient_vitals_recorder FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $patientUserConstraintStmt = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'patients'
            AND CONSTRAINT_NAME = 'fk_patient_user'
            AND REFERENCED_TABLE_NAME = 'users'
    ");
    if ((int)$patientUserConstraintStmt->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE patients ADD CONSTRAINT fk_patient_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
    }
    $pdo->exec("
        UPDATE patients p
        JOIN (
            SELECT email FROM patients WHERE email IS NOT NULL AND email <> '' GROUP BY email HAVING COUNT(*) = 1
        ) unique_patient_emails ON unique_patient_emails.email = p.email
        JOIN users u ON u.email = p.email AND u.role = 'patient'
        SET p.user_id = u.id
        WHERE p.user_id IS NULL
    ");
    $patientUserConstraintStmt = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE CONSTRAINT_SCHEMA = DATABASE()
            AND TABLE_NAME = 'patients'
            AND CONSTRAINT_NAME = 'fk_patient_user'
            AND REFERENCED_TABLE_NAME = 'users'
    ");
    if ((int)$patientUserConstraintStmt->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE patients ADD CONSTRAINT fk_patient_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
    }
    $pdo->exec("
        UPDATE patients p
        JOIN (
            SELECT email FROM patients WHERE email IS NOT NULL AND email <> '' GROUP BY email HAVING COUNT(*) = 1
        ) unique_patient_emails ON unique_patient_emails.email = p.email
        JOIN users u ON u.email = p.email AND u.role = 'patient'
        SET p.user_id = u.id
        WHERE p.user_id IS NULL
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rooms (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            room_number VARCHAR(30) NOT NULL UNIQUE,
            ward VARCHAR(100) NULL,
            room_type VARCHAR(80) NULL,
            capacity SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            status ENUM('available', 'occupied', 'maintenance') NOT NULL DEFAULT 'available'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admissions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            attending_staff_id BIGINT UNSIGNED NULL,
            room_id INT UNSIGNED NULL,
            admitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            discharged_at DATETIME NULL,
            admission_reason TEXT NULL,
            status ENUM('admitted', 'discharged', 'cancelled') NOT NULL DEFAULT 'admitted',
            KEY idx_admissions_patient (patient_id, status),
            KEY idx_admissions_staff (attending_staff_id, status),
            CONSTRAINT fk_admissions_patient FOREIGN KEY (patient_id) REFERENCES patients(id),
            CONSTRAINT fk_admissions_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE SET NULL,
            CONSTRAINT fk_admissions_staff FOREIGN KEY (attending_staff_id) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(180) NOT NULL,
            message TEXT NOT NULL,
            notification_type VARCHAR(60) NULL,
            read_at DATETIME NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_notifications_user (user_id, read_at, created_at),
            CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS nurse_tasks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            assigned_to BIGINT UNSIGNED NOT NULL,
            patient_id BIGINT UNSIGNED NULL,
            title VARCHAR(180) NOT NULL,
            description TEXT NULL,
            priority ENUM('High', 'Medium', 'Low') NOT NULL DEFAULT 'Medium',
            status ENUM('todo', 'in_progress', 'done') NOT NULL DEFAULT 'todo',
            due_at DATETIME NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_nurse_tasks_assigned_status (assigned_to, status, due_at),
            CONSTRAINT fk_nurse_tasks_assigned FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_nurse_tasks_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE SET NULL,
            CONSTRAINT fk_nurse_tasks_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS nurse_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            photo_path VARCHAR(255) NULL,
            appointment_reminders TINYINT(1) NOT NULL DEFAULT 1,
            messages TINYINT(1) NOT NULL DEFAULT 1,
            email_notifications TINYINT(1) NOT NULL DEFAULT 1,
            sms_alerts TINYINT(1) NOT NULL DEFAULT 0,
            dark_mode TINYINT(1) NOT NULL DEFAULT 0,
            language VARCHAR(30) NOT NULL DEFAULT 'English',
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_nurse_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS appointments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            doctor_id BIGINT UNSIGNED NULL,
            nurse_id BIGINT UNSIGNED NULL,
            department_id INT UNSIGNED NULL,
            scheduled_at DATETIME NOT NULL,
            duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            reason VARCHAR(255) NULL,
            patient_name VARCHAR(150) NULL,
            doctor_name VARCHAR(150) NULL,
            appointment_date DATE NULL,
            appointment_time TIME NULL,
            department VARCHAR(100) NULL,
            notes TEXT NULL,
            status ENUM('scheduled', 'confirmed', 'checked_in', 'completed', 'cancelled', 'no_show') NOT NULL DEFAULT 'scheduled',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_appointments_nurse_schedule (nurse_id, scheduled_at),
            KEY idx_appointments_schedule (scheduled_at, status),
            CONSTRAINT fk_appointments_patient FOREIGN KEY (patient_id) REFERENCES patients(id),
            CONSTRAINT fk_appointments_doctor FOREIGN KEY (doctor_id) REFERENCES staff(id) ON DELETE SET NULL,
            CONSTRAINT fk_appointments_nurse FOREIGN KEY (nurse_id) REFERENCES staff(id) ON DELETE SET NULL,
            CONSTRAINT fk_appointments_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
            CONSTRAINT fk_appointment_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $appointmentColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
        $appointmentColumns[$column['Field']] = true;
    }
    foreach ([
        'patient_id' => 'BIGINT UNSIGNED NULL',
        'doctor_id' => 'BIGINT UNSIGNED NULL',
        'nurse_id' => 'BIGINT UNSIGNED NULL',
        'department_id' => 'INT UNSIGNED NULL',
        'scheduled_at' => 'DATETIME NULL',
        'duration_minutes' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 30',
        'reason' => 'VARCHAR(255) NULL',
        'created_by' => 'BIGINT UNSIGNED NULL'
    ] as $columnName => $definition) {
        if (!isset($appointmentColumns[$columnName])) {
            $pdo->exec('ALTER TABLE appointments ADD COLUMN `' . $columnName . '` ' . $definition);
            $appointmentColumns[$columnName] = true;
        }
    }
    if (isset($appointmentColumns['appointment_date'], $appointmentColumns['appointment_time'])) {
        $pdo->exec("
            UPDATE appointments
            SET scheduled_at = TIMESTAMP(appointment_date, appointment_time)
            WHERE scheduled_at IS NULL
        ");
    }
    if (isset($appointmentColumns['patient_name'])) {
        $pdo->exec("
            UPDATE appointments a
            JOIN patients p ON p.full_name = a.patient_name
            SET a.patient_id = p.id
            WHERE a.patient_id IS NULL
        ");
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS medical_records (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            provider_id BIGINT UNSIGNED NULL,
            appointment_id BIGINT UNSIGNED NULL,
            record_type VARCHAR(80) NOT NULL,
            diagnosis VARCHAR(255) NULL,
            notes TEXT NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_medical_records_patient (patient_id, recorded_at),
            CONSTRAINT fk_medical_records_patient FOREIGN KEY (patient_id) REFERENCES patients(id),
            CONSTRAINT fk_medical_records_provider FOREIGN KEY (provider_id) REFERENCES staff(id) ON DELETE SET NULL,
            CONSTRAINT fk_medical_records_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS invoices (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            appointment_id BIGINT UNSIGNED NULL,
            invoice_number VARCHAR(40) NOT NULL UNIQUE,
            issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            due_at DATETIME NULL,
            status ENUM('draft', 'unpaid', 'partially_paid', 'paid', 'void') NOT NULL DEFAULT 'unpaid',
            notes TEXT NULL,
            CONSTRAINT fk_invoice_patient FOREIGN KEY (patient_id) REFERENCES patients(id),
            CONSTRAINT fk_invoice_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS invoice_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            invoice_id BIGINT UNSIGNED NOT NULL,
            description VARCHAR(255) NOT NULL,
            quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
            unit_price DECIMAL(10,2) NOT NULL,
            CONSTRAINT fk_invoice_item_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            invoice_id BIGINT UNSIGNED NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            payment_method ENUM('cash', 'card', 'bank_transfer', 'insurance', 'other') NOT NULL,
            status ENUM('pending', 'completed', 'failed', 'refunded') NOT NULL DEFAULT 'completed',
            reference VARCHAR(120) NULL,
            paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_payment_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(150) NOT NULL,
            report_type VARCHAR(100) NOT NULL,
            date_from DATE NULL,
            date_to DATE NULL,
            notes VARCHAR(255) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_report_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $reportColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM reports')->fetchAll() as $column) {
        $reportColumns[$column['Field']] = true;
    }
    if (!isset($reportColumns['review_status'])) {
        $pdo->exec("ALTER TABLE reports ADD COLUMN review_status ENUM('Pending Review', 'Under Review', 'Completed') NOT NULL DEFAULT 'Completed'");
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS prescriptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            prescriber_id BIGINT UNSIGNED NULL,
            appointment_id BIGINT UNSIGNED NULL,
            medication VARCHAR(150) NULL,
            dosage VARCHAR(120) NULL,
            instructions TEXT NULL,
            notes TEXT NULL,
            prescribed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            status ENUM('active', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
            CONSTRAINT fk_prescription_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
            CONSTRAINT fk_prescription_prescriber FOREIGN KEY (prescriber_id) REFERENCES staff(id) ON DELETE SET NULL,
            CONSTRAINT fk_prescription_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $prescriptionColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM prescriptions')->fetchAll() as $column) {
        $prescriptionColumns[$column['Field']] = true;
    }
    if (!isset($prescriptionColumns['medication'])) {
        $pdo->exec('ALTER TABLE prescriptions ADD COLUMN medication VARCHAR(150) NULL');
    }
    if (!isset($prescriptionColumns['dosage'])) {
        $pdo->exec('ALTER TABLE prescriptions ADD COLUMN dosage VARCHAR(120) NULL');
    }
    if (!isset($prescriptionColumns['instructions'])) {
        $pdo->exec('ALTER TABLE prescriptions ADD COLUMN instructions TEXT NULL');
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS prescription_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            prescription_id BIGINT UNSIGNED NOT NULL,
            medication_name VARCHAR(180) NOT NULL,
            dosage VARCHAR(100) NULL,
            route VARCHAR(60) NULL,
            frequency VARCHAR(120) NULL,
            duration_days SMALLINT UNSIGNED NULL,
            quantity DECIMAL(10,2) NULL,
            instructions TEXT NULL,
            KEY idx_prescription_items_medication (medication_name),
            CONSTRAINT fk_prescription_items_prescription FOREIGN KEY (prescription_id) REFERENCES prescriptions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS medication_administrations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            prescription_item_id BIGINT UNSIGNED NOT NULL,
            administered_by BIGINT UNSIGNED NULL,
            scheduled_at DATETIME NOT NULL,
            administered_at DATETIME NULL,
            status ENUM('pending', 'administered', 'refused', 'missed') NOT NULL DEFAULT 'pending',
            notes TEXT NULL,
            KEY idx_medication_admin_schedule (scheduled_at, status),
            KEY idx_medication_admin_staff (administered_by, scheduled_at),
            CONSTRAINT fk_medication_admin_item FOREIGN KEY (prescription_item_id) REFERENCES prescription_items(id) ON DELETE CASCADE,
            CONSTRAINT fk_medication_admin_staff FOREIGN KEY (administered_by) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS laboratory_tests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NULL,
            patient_name VARCHAR(150) NOT NULL,
            doctor_name VARCHAR(150) NULL,
            test_type VARCHAR(100) NOT NULL,
            test_date DATE NOT NULL,
            priority ENUM('Normal', 'Urgent') NOT NULL DEFAULT 'Normal',
            status ENUM('Pending', 'In Progress', 'Completed', 'Cancelled') NOT NULL DEFAULT 'Pending',
            assigned_technician VARCHAR(150) NULL,
            result TEXT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_lab_test_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE SET NULL,
            CONSTRAINT fk_lab_test_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS lab_orders (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            patient_id BIGINT UNSIGNED NOT NULL,
            ordered_by BIGINT UNSIGNED NULL,
            appointment_id BIGINT UNSIGNED NULL,
            ordered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            status ENUM('ordered', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'ordered',
            notes TEXT NULL,
            KEY idx_lab_orders_patient (patient_id, ordered_at),
            CONSTRAINT fk_lab_orders_patient FOREIGN KEY (patient_id) REFERENCES patients(id),
            CONSTRAINT fk_lab_orders_staff FOREIGN KEY (ordered_by) REFERENCES staff(id) ON DELETE SET NULL,
            CONSTRAINT fk_lab_orders_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS lab_results (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            lab_order_id BIGINT UNSIGNED NOT NULL,
            test_name VARCHAR(160) NOT NULL,
            result_value TEXT NULL,
            units VARCHAR(40) NULL,
            reference_range VARCHAR(100) NULL,
            performed_by BIGINT UNSIGNED NULL,
            resulted_at DATETIME NULL,
            notes TEXT NULL,
            KEY idx_lab_results_test (test_name),
            CONSTRAINT fk_lab_results_order FOREIGN KEY (lab_order_id) REFERENCES lab_orders(id) ON DELETE CASCADE,
            CONSTRAINT fk_lab_results_staff FOREIGN KEY (performed_by) REFERENCES staff(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS inventory (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            item_name VARCHAR(150) NOT NULL,
            category VARCHAR(100) NULL,
            quantity INT UNSIGNED NOT NULL DEFAULT 0,
            unit VARCHAR(30) NULL,
            reorder_level INT UNSIGNED NOT NULL DEFAULT 0,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_inventory_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $inventoryColumns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM inventory')->fetchAll() as $column) {
        $inventoryColumns[$column['Field']] = true;
    }
    if (!isset($inventoryColumns['expiry_date'])) {
        $pdo->exec('ALTER TABLE inventory ADD COLUMN expiry_date DATE NULL');
    }
    if (!isset($inventoryColumns['supplier'])) {
        $pdo->exec('ALTER TABLE inventory ADD COLUMN supplier VARCHAR(150) NULL');
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            updated_by BIGINT UNSIGNED NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_settings_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doctor_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            phone VARCHAR(30) NULL,
            specialty VARCHAR(120) NULL,
            photo_path VARCHAR(255) NULL,
            appointment_reminders TINYINT(1) NOT NULL DEFAULT 1,
            lab_results TINYINT(1) NOT NULL DEFAULT 1,
            messages TINYINT(1) NOT NULL DEFAULT 1,
            language VARCHAR(30) NOT NULL DEFAULT 'English',
            timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_doctor_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (PDOException $e) {
    error_log('Hospital database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed. Start MySQL in XAMPP and check the HOSPITAL_DB_* settings in db.php.');
}
?>