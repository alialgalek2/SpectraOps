-- Migration: AI Hotfix tables (SQLite 3)

CREATE TABLE IF NOT EXISTS central_hotfixes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    error_id INTEGER NOT NULL,
    deployment_id INTEGER NOT NULL,
    product_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'drafting' CHECK(status IN ('drafting','needs_review','approved','rolling_out','verifying','shipped','rejected','failed','rolled_back','no_fix')),
    diagnosis TEXT DEFAULT NULL,
    confidence INTEGER NOT NULL DEFAULT 0,
    patch_diff TEXT DEFAULT NULL,
    files_json TEXT DEFAULT NULL,
    lines_added INTEGER NOT NULL DEFAULT 0,
    lines_removed INTEGER NOT NULL DEFAULT 0,
    checks_json TEXT DEFAULT NULL,
    package_path TEXT DEFAULT NULL,
    package_sha256 TEXT DEFAULT NULL,
    signature TEXT DEFAULT NULL,
    base_version TEXT NOT NULL DEFAULT '1.0.0',
    model TEXT DEFAULT NULL,
    triggered_by_user_id INTEGER DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (error_id) REFERENCES central_error_logs(id) ON DELETE CASCADE,
    FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES central_products(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_hotfix_status ON central_hotfixes(status);
CREATE INDEX IF NOT EXISTS idx_hotfix_error ON central_hotfixes(error_id);
CREATE INDEX IF NOT EXISTS idx_hotfix_product_ver ON central_hotfixes(product_id, base_version);

CREATE TABLE IF NOT EXISTS central_hotfix_rollout (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    hotfix_id INTEGER NOT NULL,
    wave TEXT NOT NULL CHECK(wave IN ('canary','wave1','wave2')),
    deployment_id INTEGER NOT NULL,
    state TEXT NOT NULL DEFAULT 'pending' CHECK(state IN ('pending','delivered','applied','verified','failed','reverted')),
    delivered_at DATETIME DEFAULT NULL,
    applied_at DATETIME DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    note TEXT DEFAULT NULL,
    FOREIGN KEY (hotfix_id) REFERENCES central_hotfixes(id) ON DELETE CASCADE,
    FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE,
    UNIQUE(hotfix_id, deployment_id)
);
CREATE INDEX IF NOT EXISTS idx_rollout_wave_state ON central_hotfix_rollout(hotfix_id, wave, state);
CREATE INDEX IF NOT EXISTS idx_rollout_dep_state ON central_hotfix_rollout(deployment_id, state);

-- Append-only audit trail (never UPDATE or DELETE)
CREATE TABLE IF NOT EXISTS central_hotfix_audit (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    hotfix_id INTEGER NOT NULL,
    user_id INTEGER DEFAULT NULL,
    action TEXT NOT NULL CHECK(action IN ('drafted','approved','rejected','rollout_started','wave_advanced','auto_stopped','rolled_back')),
    note TEXT DEFAULT NULL,
    ip TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (hotfix_id) REFERENCES central_hotfixes(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_audit_hotfix ON central_hotfix_audit(hotfix_id);
