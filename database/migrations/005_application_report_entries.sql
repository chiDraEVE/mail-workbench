-- Editable application report data, independent of jobs and Trello mappings.
CREATE TABLE application_report_entries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trello_card_id VARCHAR(64) NULL,
    title VARCHAR(500) NOT NULL,
    company_name VARCHAR(255) NULL,
    location VARCHAR(255) NULL,
    applied_at DATE NOT NULL,
    rejection_at DATE NULL,
    trello_url VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_application_report_trello_card (trello_card_id),
    INDEX idx_application_report_applied_at (applied_at),
    INDEX idx_application_report_rejection_at (rejection_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
