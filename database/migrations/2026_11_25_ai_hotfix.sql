-- Migration: AI Hotfix tables (MySQL 8.0+ / MariaDB 10.5+)

CREATE TABLE IF NOT EXISTS central_hotfixes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    error_id BIGINT NOT NULL,
    deployment_id INT NOT NULL,
    product_id INT NOT NULL,
    status ENUM('drafting', 'needs_review', 'approved', 'rolling_out', 'verifying', 'shipped', 'rejected', 'failed', 'rolled_back', 'no_fix') NOT NULL DEFAULT 'drafting',
    diagnosis TEXT DEFAULT NULL,
    confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
    patch_diff MEDIUMTEXT DEFAULT NULL,
    files_json LONGTEXT DEFAULT NULL,
    lines_added INT UNSIGNED NOT NULL DEFAULT 0,
    lines_removed INT UNSIGNED NOT NULL DEFAULT 0,
    checks_json LONGTEXT DEFAULT NULL,
    package_path VARCHAR(512) DEFAULT NULL,
    package_sha256 VARCHAR(64) DEFAULT NULL,
    signature TEXT DEFAULT NULL,
    base_version VARCHAR(32) NOT NULL DEFAULT '1.0.0',
    model VARCHAR(64) DEFAULT NULL,
    triggered_by_user_id INT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (error_id) REFERENCES central_error_logs(id) ON DELETE CASCADE,
    FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES central_products(id) ON DELETE CASCADE,
    INDEX idx_hotfix_status (status),
    INDEX idx_hotfix_error (error_id),
    INDEX idx_hotfix_product_ver (product_id, base_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS central_hotfix_rollout (
    id INT AUTO_INCREMENT PRIMARY KEY,
    hotfix_id INT NOT NULL,
    wave ENUM('canary', 'wave1', 'wave2') NOT NULL,
    deployment_id INT NOT NULL,
    state ENUM('pending', 'delivered', 'applied', 'verified', 'failed', 'reverted') NOT NULL DEFAULT 'pending',
    delivered_at DATETIME DEFAULT NULL,
    applied_at DATETIME DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    FOREIGN KEY (hotfix_id) REFERENCES central_hotfixes(id) ON DELETE CASCADE,
    FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE,
    UNIQUE KEY uq_hotfix_deployment (hotfix_id, deployment_id),
    INDEX idx_rollout_wave_state (hotfix_id, wave, state),
    INDEX idx_rollout_dep_state (deployment_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only audit trail (never UPDATE or DELETE)
CREATE TABLE IF NOT EXISTS central_hotfix_audit (
    id INT AUTO_INCREMENT PRIMARY KEY,
    hotfix_id INT NOT NULL,
    user_id INT DEFAULT NULL,
    action ENUM('drafted', 'approved', 'rejected', 'rollout_started', 'wave_advanced', 'auto_stopped', 'rolled_back') NOT NULL,
    note TEXT DEFAULT NULL,
    ip VARCHAR(45) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (hotfix_id) REFERENCES central_hotfixes(id) ON DELETE CASCADE,
    INDEX idx_audit_hotfix (hotfix_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
