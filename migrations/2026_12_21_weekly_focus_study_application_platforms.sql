CREATE TABLE IF NOT EXISTS weekly_focus_study_platforms (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sort_order INT NOT NULL DEFAULT 0,
    portal_channel VARCHAR(255) NOT NULL DEFAULT '',
    institutions TEXT NULL,
    person_in_charge VARCHAR(255) NOT NULL DEFAULT '',
    focused_this_week TEXT NULL,
    week_start DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sort_order (sort_order),
    KEY idx_week_start (week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS weekly_focus_study_platform_updates (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    updated_by_admin_id INT UNSIGNED DEFAULT NULL,
    updated_by_name VARCHAR(255) NOT NULL DEFAULT '',
    week_start DATE NULL,
    change_summary TEXT NULL,
    email_sent INT NOT NULL DEFAULT 0,
    email_failed INT NOT NULL DEFAULT 0,
    whatsapp_sent INT NOT NULL DEFAULT 0,
    whatsapp_failed INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
