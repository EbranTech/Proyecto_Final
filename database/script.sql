CREATE DATABASE IF NOT EXISTS coquechas_agua
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE coquechas_agua;

CREATE TABLE roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(40) NOT NULL UNIQUE,
  description VARCHAR(180),
  CONSTRAINT chk_role_name
    CHECK (name IN ('admin', 'coordinator', 'neighbor'))
) ENGINE=InnoDB;

CREATE TABLE people (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  document_number VARCHAR(40) NOT NULL UNIQUE,
  phone VARCHAR(30),
  email VARCHAR(150),
  status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL
) ENGINE=InnoDB;

CREATE TABLE user_accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  person_id BIGINT UNSIGNED NOT NULL UNIQUE,
  role_id BIGINT UNSIGNED NOT NULL,
  username VARCHAR(80) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_user_accounts_person
    FOREIGN KEY (person_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_user_accounts_role
    FOREIGN KEY (role_id) REFERENCES roles(id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE sectors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  description TEXT,
  location_description VARCHAR(255),
  status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,

  INDEX idx_sectors_status_name (status, name)
) ENGINE=InnoDB;

CREATE TABLE sector_responsibles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sector_id BIGINT UNSIGNED NOT NULL,
  person_id BIGINT UNSIGNED NOT NULL,
  responsibility VARCHAR(120),
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  is_primary BOOLEAN NOT NULL DEFAULT FALSE,

  CONSTRAINT fk_sector_responsibles_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_sector_responsibles_person
    FOREIGN KEY (person_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT uq_sector_responsible_start
    UNIQUE (sector_id, person_id, starts_on),

  CONSTRAINT chk_responsible_dates
    CHECK (ends_on IS NULL OR ends_on >= starts_on)
) ENGINE=InnoDB;

CREATE TABLE resources (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  resource_type VARCHAR(80) NOT NULL,
  description TEXT,
  capacity DECIMAL(12,2),
  capacity_unit VARCHAR(30),
  status ENUM('available', 'maintenance', 'inactive')
    NOT NULL DEFAULT 'available',
  location_description VARCHAR(255),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,

  INDEX idx_resources_status_type (status, resource_type),
  INDEX idx_resources_name (name)
) ENGINE=InnoDB;

CREATE TABLE resource_sector (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  resource_id BIGINT UNSIGNED NOT NULL,
  sector_id BIGINT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_resource_sector_resource
    FOREIGN KEY (resource_id) REFERENCES resources(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_resource_sector_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT uq_resource_sector UNIQUE (resource_id, sector_id)
) ENGINE=InnoDB;

CREATE TABLE shifts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sector_id BIGINT UNSIGNED NOT NULL,
  responsible_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(150),
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  status ENUM('planned', 'in_progress', 'completed', 'cancelled')
    NOT NULL DEFAULT 'planned',
  notes TEXT,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,

  CONSTRAINT fk_shifts_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_shifts_responsible
    FOREIGN KEY (responsible_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_shifts_created_by
    FOREIGN KEY (created_by) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT chk_shift_times
    CHECK (ends_at > starts_at),

  INDEX idx_shifts_sector_dates (sector_id, starts_at, ends_at),
  INDEX idx_shifts_status_start (status, starts_at)
) ENGINE=InnoDB;

CREATE TABLE shift_resources (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shift_id BIGINT UNSIGNED NOT NULL,
  resource_id BIGINT UNSIGNED NOT NULL,

  CONSTRAINT fk_shift_resources_shift
    FOREIGN KEY (shift_id) REFERENCES shifts(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_shift_resources_resource
    FOREIGN KEY (resource_id) REFERENCES resources(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT uq_shift_resource UNIQUE (shift_id, resource_id),
  INDEX idx_shift_resources_resource (resource_id, shift_id)
) ENGINE=InnoDB;

CREATE TABLE shift_results (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  shift_id BIGINT UNSIGNED NOT NULL UNIQUE,
  actual_started_at DATETIME NULL,
  actual_ended_at DATETIME NULL,
  delivered_volume DECIMAL(12,2),
  volume_unit VARCHAR(30) DEFAULT 'm3',
  households_served INT,
  recorded_by BIGINT UNSIGNED NOT NULL,
  notes TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_shift_results_shift
    FOREIGN KEY (shift_id) REFERENCES shifts(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_shift_results_recorder
    FOREIGN KEY (recorded_by) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT chk_actual_shift_times
    CHECK (
      actual_ended_at IS NULL
      OR actual_started_at IS NULL
      OR actual_ended_at > actual_started_at
    )
) ENGINE=InnoDB;

CREATE TABLE reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_number VARCHAR(30) NOT NULL UNIQUE,
  sector_id BIGINT UNSIGNED NOT NULL,
  reporter_id BIGINT UNSIGNED NOT NULL,
  related_shift_id BIGINT UNSIGNED NULL,
  category ENUM(
    'interruption',
    'low_supply',
    'no_supply',
    'schedule_problem',
    'infrastructure',
    'other'
  ) NOT NULL,
  priority ENUM('low', 'medium', 'high', 'critical')
    NOT NULL DEFAULT 'medium',
  status ENUM('pending', 'in_progress', 'resolved', 'closed', 'rejected')
    NOT NULL DEFAULT 'pending',
  title VARCHAR(180),
  description TEXT NOT NULL,
  location_description VARCHAR(255),
  reported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  assigned_to BIGINT UNSIGNED NULL,
  resolved_at DATETIME NULL,
  closed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,

  CONSTRAINT fk_reports_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_reports_reporter
    FOREIGN KEY (reporter_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_reports_shift
    FOREIGN KEY (related_shift_id) REFERENCES shifts(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT fk_reports_assigned_to
    FOREIGN KEY (assigned_to) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  INDEX idx_reports_status_sector_date (status, sector_id, reported_at),
  INDEX idx_reports_category_date (category, reported_at),
  INDEX idx_reports_priority_date (priority, reported_at)
) ENGINE=InnoDB;

CREATE TABLE report_followups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  previous_status ENUM(
    'pending', 'in_progress', 'resolved', 'closed', 'rejected'
  ) NULL,
  new_status ENUM(
    'pending', 'in_progress', 'resolved', 'closed', 'rejected'
  ) NOT NULL,
  comment TEXT,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_followups_report
    FOREIGN KEY (report_id) REFERENCES reports(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_followups_actor
    FOREIGN KEY (actor_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  INDEX idx_followups_report_date (report_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE report_evidences (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT UNSIGNED NOT NULL,
  followup_id BIGINT UNSIGNED NULL,
  uploaded_by BIGINT UNSIGNED NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  storage_key VARCHAR(500) NOT NULL,
  mime_type VARCHAR(120),
  file_size_bytes BIGINT UNSIGNED,
  uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_evidences_report
    FOREIGN KEY (report_id) REFERENCES reports(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_evidences_followup
    FOREIGN KEY (followup_id) REFERENCES report_followups(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT fk_evidences_uploader
    FOREIGN KEY (uploaded_by) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE service_interruptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sector_id BIGINT UNSIGNED NOT NULL,
  report_id BIGINT UNSIGNED NULL,
  status ENUM('reported', 'confirmed', 'in_progress', 'restored', 'closed')
    NOT NULL DEFAULT 'reported',
  started_at DATETIME NOT NULL,
  estimated_restoration_at DATETIME NULL,
  restored_at DATETIME NULL,
  affected_households INT UNSIGNED,
  cause VARCHAR(180),
  description TEXT,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_interruptions_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_interruptions_report
    FOREIGN KEY (report_id) REFERENCES reports(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT fk_interruptions_creator
    FOREIGN KEY (created_by) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  INDEX idx_interruptions_sector_start (sector_id, started_at),
  INDEX idx_interruptions_status_start (status, started_at)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  person_id BIGINT UNSIGNED NOT NULL,
  report_id BIGINT UNSIGNED NULL,
  shift_id BIGINT UNSIGNED NULL,
  channel ENUM('in_app', 'email') NOT NULL,
  message TEXT NOT NULL,
  status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
  sent_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_notifications_person
    FOREIGN KEY (person_id) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_notifications_report
    FOREIGN KEY (report_id) REFERENCES reports(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT fk_notifications_shift
    FOREIGN KEY (shift_id) REFERENCES shifts(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  INDEX idx_notifications_person_status_date (person_id, status, created_at)
) ENGINE=InnoDB;

CREATE TABLE resource_conflict_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  attempted_by BIGINT UNSIGNED NOT NULL,
  resource_id BIGINT UNSIGNED NULL,
  sector_id BIGINT UNSIGNED NULL,
  requested_starts_at DATETIME NOT NULL,
  requested_ends_at DATETIME NOT NULL,
  conflict_description TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  CONSTRAINT fk_conflict_logs_person
    FOREIGN KEY (attempted_by) REFERENCES people(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT fk_conflict_logs_resource
    FOREIGN KEY (resource_id) REFERENCES resources(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT fk_conflict_logs_sector
    FOREIGN KEY (sector_id) REFERENCES sectors(id)
    ON UPDATE CASCADE ON DELETE SET NULL,

  INDEX idx_conflict_logs_resource_date (resource_id, created_at)
) ENGINE=InnoDB;