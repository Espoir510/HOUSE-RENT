CREATE DATABASE IF NOT EXISTS haven_key CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE haven_key;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NULL,
    role ENUM('super_admin','staff','landlord','tenant','applicant') NOT NULL,
    status ENUM('active','pending','suspended','archived') NOT NULL DEFAULT 'pending',
    joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    archived_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY users_email_unique (email),
    super_admin_guard TINYINT GENERATED ALWAYS AS (CASE WHEN role = 'super_admin' THEN 1 ELSE NULL END) STORED,
    UNIQUE KEY users_single_super_admin (super_admin_guard),
    KEY users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip_hash CHAR(64) NOT NULL,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY login_attempts_ip_time (ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    recipient_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NULL,
    sender_name VARCHAR(160) NOT NULL,
    sender_role VARCHAR(40) NOT NULL,
    notification_type ENUM('system','announcement') NOT NULL DEFAULT 'system',
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at TIMESTAMP NULL DEFAULT NULL,
    KEY user_notifications_recipient_read (recipient_id, read_at, created_at),
    CONSTRAINT user_notifications_recipient_fk FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT user_notifications_sender_fk FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS properties (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    slug VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    address VARCHAR(255) NOT NULL,
    neighborhood VARCHAR(120) NOT NULL,
    city VARCHAR(120) NOT NULL,
    property_type VARCHAR(80) NOT NULL,
    monthly_rent DECIMAL(12,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'USD',
    display_currency CHAR(3) NOT NULL DEFAULT 'KES',
    bedrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bathrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    area_sqft INT UNSIGNED NOT NULL DEFAULT 0,
    availability_date DATE NULL,
    status ENUM('draft','available','rented','hidden') NOT NULL DEFAULT 'draft',
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY properties_slug_unique (slug),
    KEY properties_search (status, property_type, monthly_rent),
    KEY properties_owner (owner_id),
    CONSTRAINT properties_owner_fk FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE properties MODIFY property_type VARCHAR(80) NOT NULL;
ALTER TABLE properties MODIFY status ENUM('draft','available','reserved','rented','hidden') NOT NULL DEFAULT 'draft';

CREATE TABLE IF NOT EXISTS property_services (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    price DECIMAL(12,2) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY property_services_name_unique (property_id, name),
    CONSTRAINT property_services_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exchange_rate_cache (
    base_currency CHAR(3) NOT NULL PRIMARY KEY,
    rates_json LONGTEXT NULL,
    fetched_at DATETIME NULL,
    last_attempt_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    alt_text VARCHAR(180) NOT NULL DEFAULT '',
    is_cover TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY property_photos_cover (property_id, is_cover),
    CONSTRAINT property_photos_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS property_contracts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    storage_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL DEFAULT 'application/pdf',
    file_size INT UNSIGNED NOT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY property_contracts_property_unique (property_id),
    CONSTRAINT property_contracts_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE CASCADE,
    CONSTRAINT property_contracts_uploader_fk FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(50) NOT NULL,
    employment_status VARCHAR(60) NOT NULL DEFAULT '',
    income_source VARCHAR(80) NOT NULL DEFAULT '',
    employer VARCHAR(180) NOT NULL DEFAULT '',
    monthly_income DECIMAL(12,2) NULL,
    current_address VARCHAR(255) NOT NULL DEFAULT '',
    rental_duration VARCHAR(100) NOT NULL DEFAULT '',
    previous_landlord VARCHAR(160) NOT NULL DEFAULT '',
    previous_landlord_contact VARCHAR(180) NOT NULL DEFAULT '',
    status ENUM('pending','in_review','approved','declined') NOT NULL DEFAULT 'pending',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    KEY applications_status_date (status, submitted_at),
    CONSTRAINT applications_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE RESTRICT,
    CONSTRAINT applications_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    tenant_user_id BIGINT UNSIGNED NULL,
    landlord_user_id BIGINT UNSIGNED NULL,
    application_id BIGINT UNSIGNED NULL,
    monthly_rent DECIMAL(12,2) NOT NULL,
    rent_currency CHAR(3) NOT NULL DEFAULT 'USD',
    start_date DATE NULL,
    end_date DATE NULL,
    status ENUM('pending','active','ended','terminated') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY leases_tenant_status (tenant_user_id, status),
    KEY leases_landlord_status (landlord_user_id, status),
    CONSTRAINT leases_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE RESTRICT,
    CONSTRAINT leases_tenant_fk FOREIGN KEY (tenant_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT leases_landlord_fk FOREIGN KEY (landlord_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT leases_application_fk FOREIGN KEY (application_id) REFERENCES rental_applications(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lease_contracts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lease_id BIGINT UNSIGNED NOT NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    storage_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL DEFAULT 'application/pdf',
    file_size INT UNSIGNED NOT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY lease_contracts_lease_unique (lease_id),
    CONSTRAINT lease_contracts_lease_fk FOREIGN KEY (lease_id) REFERENCES leases(id) ON DELETE CASCADE,
    CONSTRAINT lease_contracts_uploader_fk FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tenant_rent_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lease_id BIGINT UNSIGNED NOT NULL,
    tenant_user_id BIGINT UNSIGNED NOT NULL,
    payment_period DATE NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'USD',
    payment_method ENUM('mpesa','bank_transfer') NOT NULL,
    payment_reference VARCHAR(100) NOT NULL,
    status ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    review_note VARCHAR(255) NOT NULL DEFAULT '',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY tenant_rent_payments_reference_unique (payment_reference),
    KEY tenant_rent_payments_lease_period (lease_id, payment_period, status),
    KEY tenant_rent_payments_tenant_period (tenant_user_id, payment_period, status),
    CONSTRAINT tenant_rent_payments_lease_fk FOREIGN KEY (lease_id) REFERENCES leases(id) ON DELETE RESTRICT,
    CONSTRAINT tenant_rent_payments_user_fk FOREIGN KEY (tenant_user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT tenant_rent_payments_reviewer_fk FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    document_type ENUM('identification','income') NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT application_documents_application_fk FOREIGN KEY (application_id) REFERENCES rental_applications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maintenance_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NULL,
    tenant_user_id BIGINT UNSIGNED NULL,
    assigned_landlord_id BIGINT UNSIGNED NULL,
    submitted_name VARCHAR(160) NOT NULL,
    submitted_email VARCHAR(190) NULL,
    property_address VARCHAR(255) NOT NULL,
    category VARCHAR(80) NOT NULL,
    urgency ENUM('routine','urgent','emergency') NOT NULL DEFAULT 'routine',
    description TEXT NOT NULL,
    photo_path VARCHAR(255) NULL,
    status ENUM('open','in_progress','resolved') NOT NULL DEFAULT 'open',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY maintenance_status_date (status, urgency, created_at),
    KEY maintenance_landlord_status (assigned_landlord_id, status, created_at),
    CONSTRAINT maintenance_property_fk FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE SET NULL,
    CONSTRAINT maintenance_user_fk FOREIGN KEY (tenant_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT maintenance_landlord_fk FOREIGN KEY (assigned_landlord_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inquiries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inquiry_type ENUM('landlord','general','property') NOT NULL,
    name VARCHAR(160) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(50) NOT NULL DEFAULT '',
    property_address VARCHAR(255) NOT NULL DEFAULT '',
    property_type VARCHAR(80) NOT NULL DEFAULT '',
    bedrooms TINYINT UNSIGNED NULL,
    message TEXT NOT NULL,
    status ENUM('new','contacted','closed') NOT NULL DEFAULT 'new',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY inquiries_type_status (inquiry_type, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS landlord_invoices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    landlord_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(40) NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    plan_name VARCHAR(100) NOT NULL DEFAULT 'Management',
    due_date DATE NOT NULL,
    status ENUM('due','paid','void') NOT NULL DEFAULT 'due',
    paid_at TIMESTAMP NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY invoices_reference_unique (reference),
    KEY invoices_status_due (status, due_date),
    CONSTRAINT invoices_landlord_fk FOREIGN KEY (landlord_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT invoices_creator_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS landlord_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_id BIGINT UNSIGNED NOT NULL,
    recorded_by BIGINT UNSIGNED NULL,
    amount DECIMAL(12,2) NOT NULL,
    method ENUM('manual','bank_transfer','cash','gateway') NOT NULL DEFAULT 'manual',
    note VARCHAR(255) NOT NULL DEFAULT '',
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY payments_invoice (invoice_id, received_at),
    CONSTRAINT payments_invoice_fk FOREIGN KEY (invoice_id) REFERENCES landlord_invoices(id) ON DELETE RESTRICT,
    CONSTRAINT payments_recorder_fk FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_reminders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    invoice_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    channel ENUM('email','sms') NOT NULL,
    status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY reminders_status_created (status, created_at),
    CONSTRAINT reminders_invoice_fk FOREIGN KEY (invoice_id) REFERENCES landlord_invoices(id) ON DELETE RESTRICT,
    CONSTRAINT reminders_creator_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_custom_options (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category ENUM('property_type','employment_status','income_source') NOT NULL,
    option_value VARCHAR(80) NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY rental_custom_options_category_value (category, option_value),
    CONSTRAINT rental_custom_options_creator_fk FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE rental_custom_options MODIFY category ENUM('property_type','employment_status','income_source') NOT NULL;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
    ('auto_hide_unpaid_listings', '1'),
    ('payment_grace_days', '5');

INSERT IGNORE INTO rental_custom_options (category, option_value)
SELECT DISTINCT 'property_type', TRIM(property_type)
FROM properties
WHERE TRIM(property_type) <> ''
  AND LOWER(TRIM(property_type)) NOT IN ('house', 'apartment', 'townhouse', 'studio', 'other');

INSERT IGNORE INTO rental_custom_options (category, option_value)
SELECT DISTINCT 'employment_status', TRIM(employment_status)
FROM rental_applications
WHERE TRIM(employment_status) <> ''
  AND LOWER(TRIM(employment_status)) NOT IN ('employed', 'self-employed', 'other income', 'other');

UPDATE properties p
JOIN rental_applications a ON a.property_id = p.id AND a.status = 'approved'
LEFT JOIN leases l ON l.property_id = p.id AND l.status = 'active'
SET p.status = 'reserved'
WHERE p.status = 'available' AND l.id IS NULL;

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'properties' AND COLUMN_NAME = 'currency_code') = 0, 'ALTER TABLE properties ADD COLUMN currency_code CHAR(3) NOT NULL DEFAULT ''USD''', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'properties' AND COLUMN_NAME = 'display_currency') = 0, 'ALTER TABLE properties ADD COLUMN display_currency CHAR(3) NOT NULL DEFAULT ''KES''', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leases' AND COLUMN_NAME = 'rent_currency') = 0, 'ALTER TABLE leases ADD COLUMN rent_currency CHAR(3) NOT NULL DEFAULT ''USD''', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_rent_payments' AND COLUMN_NAME = 'currency_code') = 0, 'ALTER TABLE tenant_rent_payments ADD COLUMN currency_code CHAR(3) NOT NULL DEFAULT ''USD''', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rental_applications' AND COLUMN_NAME = 'income_source') = 0, 'ALTER TABLE rental_applications ADD COLUMN income_source VARCHAR(80) NOT NULL DEFAULT '''' AFTER employment_status', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

INSERT IGNORE INTO rental_custom_options (category, option_value)
SELECT DISTINCT 'income_source', TRIM(income_source)
FROM rental_applications
WHERE TRIM(income_source) <> ''
  AND LOWER(TRIM(income_source)) NOT IN ('salary / wages', 'self-employment', 'business income', 'rental income', 'pension / retirement', 'investments', 'family support', 'government assistance', 'other');

SET @schema_change = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maintenance_requests' AND COLUMN_NAME = 'assigned_landlord_id') = 0, 'ALTER TABLE maintenance_requests ADD COLUMN assigned_landlord_id BIGINT UNSIGNED NULL, ADD KEY maintenance_landlord_status (assigned_landlord_id, status, created_at), ADD CONSTRAINT maintenance_landlord_fk FOREIGN KEY (assigned_landlord_id) REFERENCES users(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE migration_stmt FROM @schema_change;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;
