<?php
declare(strict_types=1);

namespace FleetHub;

use PDO;
use RuntimeException;

class Database {
    private static ?PDO $instance = null;

    public static function getConnection(): PDO {
        if (self::$instance !== null) {
            return self::$instance;
        }

        self::loadEnv();

        $connection = strtolower((string)(getenv('DB_CONNECTION') ?: 'sqlite'));

        if ($connection === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                // Attempt dynamic extension load if possible
                if (function_exists('dl')) {
                    @dl('php_pdo_sqlite.dll');
                }
                if (!extension_loaded('pdo_sqlite')) {
                    throw new RuntimeException("The 'pdo_sqlite' extension is missing or disabled in php.ini. Please enable it.");
                }
            }

            $rawDb = (string)(getenv('DB_DATABASE') ?: '');
            if ($rawDb !== '' && (str_contains($rawDb, '/') || str_contains($rawDb, '\\') || str_ends_with($rawDb, '.sqlite') || str_ends_with($rawDb, '.db'))) {
                $dbPath = $rawDb;
            } else {
                $dbPath = dirname(__DIR__) . '/database/fleet.sqlite';
            }
            $isNew = !file_exists($dbPath);
            
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $dsn = "sqlite:" . $dbPath;
            $pdo = new PDO($dsn, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            $pdo->exec("PRAGMA foreign_keys = ON;");
            $pdo->exec("PRAGMA journal_mode = WAL;");
            $pdo->exec("PRAGMA busy_timeout = 5000;");
            $pdo->exec("PRAGMA synchronous = NORMAL;");

            if ($isNew) {
                $schemaFile = dirname(__DIR__) . '/database/schema_sqlite.sql';
                if (file_exists($schemaFile)) {
                    $pdo->exec(file_get_contents($schemaFile));
                }
            }

            self::ensureCoreTables($pdo);
            self::$instance = $pdo;
            return self::$instance;
        }

        // MySQL / MariaDB connection
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $database = getenv('DB_DATABASE') ?: 'central_fleet_db';
        $username = getenv('DB_USERNAME') ?: 'fleet_user';
        $password = getenv('DB_PASSWORD') ?: '';
        $charset = getenv('DB_CHARSET') ?: 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset={$charset}";

        try {
            self::$instance = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE utf8mb4_unicode_ci",
            ]);
            self::ensureCoreTables(self::$instance);
        } catch (\PDOException $e) {
            throw new RuntimeException("Fleet Database connection error: " . $e->getMessage(), (int)$e->getCode(), $e);
        }

        return self::$instance;
    }

    private static function ensureCoreTables(PDO $pdo): void {
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_users (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        name TEXT NOT NULL,
                        email TEXT UNIQUE NOT NULL,
                        password_hash TEXT NOT NULL,
                        role TEXT NOT NULL DEFAULT 'admin',
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    );
                ");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_support_tickets (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        deployment_id INTEGER NOT NULL,
                        ticket_reference TEXT NOT NULL,
                        requester_name TEXT NOT NULL,
                        requester_email TEXT NOT NULL,
                        requester_role TEXT DEFAULT 'Staff',
                        subject TEXT NOT NULL,
                        category TEXT DEFAULT 'bug',
                        priority TEXT DEFAULT 'medium',
                        message TEXT NOT NULL,
                        system_snapshot TEXT,
                        status TEXT DEFAULT 'open',
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE
                    );
                ");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_releases (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        product_id INTEGER NOT NULL,
                        version TEXT NOT NULL,
                        changelog TEXT DEFAULT NULL,
                        package_filename TEXT NOT NULL,
                        package_checksum TEXT NOT NULL,
                        is_active INTEGER DEFAULT 1,
                        released_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (product_id) REFERENCES central_products(id) ON DELETE CASCADE,
                        UNIQUE(product_id, version)
                    );
                ");
                $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_product_version ON central_releases(product_id, version);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_releases_prod_ver ON central_releases(product_id, version);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_error_logs_deploy_level ON central_error_logs(deployment_id, error_level);");

                // Check and migrate columns on central_error_logs
                try {
                    $errorCols = array_column($pdo->query("PRAGMA table_info(central_error_logs)")->fetchAll(), 'name');
                    if (!empty($errorCols)) {
                        if (!in_array('status', $errorCols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN status TEXT DEFAULT 'open';");
                        }
                        if (!in_array('resolved_by_version', $errorCols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN resolved_by_version TEXT DEFAULT NULL;");
                        }
                        if (!in_array('resolved_at', $errorCols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN resolved_at DATETIME DEFAULT NULL;");
                        }
                        if (!in_array('occurred_at', $errorCols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN occurred_at DATETIME DEFAULT NULL;");
                            $pdo->exec("UPDATE central_error_logs SET occurred_at = COALESCE(last_seen_at, created_at) WHERE occurred_at IS NULL;");
                        }
                    }
                } catch (\Throwable) {}

                // Check and migrate columns on central_releases
                try {
                    $relCols = array_column($pdo->query("PRAGMA table_info(central_releases)")->fetchAll(), 'name');
                    if (!empty($relCols)) {
                        if (!in_array('resolves_error_id', $relCols)) {
                            $pdo->exec("ALTER TABLE central_releases ADD COLUMN resolves_error_id INTEGER DEFAULT NULL;");
                        }
                        if (!in_array('release_type', $relCols)) {
                            $pdo->exec("ALTER TABLE central_releases ADD COLUMN release_type TEXT DEFAULT 'patch';");
                        }
                        if (!in_array('is_silent_patch', $relCols)) {
                            $pdo->exec("ALTER TABLE central_releases ADD COLUMN is_silent_patch INTEGER DEFAULT 1;");
                        }
                    }
                } catch (\Throwable) {}

                // Check and migrate columns on central_error_logs
                try {
                    $errCols = array_column($pdo->query("PRAGMA table_info(central_error_logs)")->fetchAll(), 'name');
                    if (!empty($errCols) && !in_array('manual_intervention_required', $errCols, true)) {
                        $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN manual_intervention_required INTEGER DEFAULT 0;");
                    }
                } catch (\Throwable) {}

                // Check and migrate columns on central_licenses
                try {
                    $licCols = array_column($pdo->query("PRAGMA table_info(central_licenses)")->fetchAll(), 'name');
                    if (!empty($licCols)) {
                        if (!in_array('issued_at', $licCols)) {
                            $pdo->exec("ALTER TABLE central_licenses ADD COLUMN issued_at DATETIME DEFAULT NULL;");
                            $pdo->exec("UPDATE central_licenses SET issued_at = created_at WHERE issued_at IS NULL;");
                        }
                    }
                } catch (\Throwable) {}

                try {
                    $depCols = array_column($pdo->query("PRAGMA table_info(central_deployments)")->fetchAll(), 'name');
                    if (!empty($depCols) && !in_array('bundle_token_enc', $depCols, true)) {
                        $pdo->exec("ALTER TABLE central_deployments ADD COLUMN bundle_token_enc TEXT DEFAULT NULL;");
                    }
                } catch (\Throwable) {}

                // Ensure central_vendpulse_licenses on SQLite
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_vendpulse_licenses (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        license_id TEXT UNIQUE NOT NULL,
                        client_name TEXT NOT NULL,
                        machine_hwid TEXT DEFAULT NULL,
                        tier TEXT NOT NULL,
                        usage_mode TEXT NOT NULL DEFAULT 'RETAIL_SHOP',
                        allowed_modules TEXT NOT NULL,
                        max_counters INTEGER NOT NULL DEFAULT 1,
                        issued_at INTEGER NOT NULL,
                        expires_at INTEGER DEFAULT NULL,
                        signature TEXT NOT NULL,
                        license_bundle TEXT NOT NULL,
                        status TEXT NOT NULL DEFAULT 'active',
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    );
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vp_license_id ON central_vendpulse_licenses(license_id);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vp_status ON central_vendpulse_licenses(status);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vp_tier ON central_vendpulse_licenses(tier);");

                try {
                    $vpCols = array_column($pdo->query("PRAGMA table_info(central_vendpulse_licenses)")->fetchAll(), 'name');
                    if (!empty($vpCols) && !in_array('usage_mode', $vpCols, true)) {
                        $pdo->exec("ALTER TABLE central_vendpulse_licenses ADD COLUMN usage_mode TEXT NOT NULL DEFAULT 'RETAIL_SHOP';");
                    }
                    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vp_usage_mode ON central_vendpulse_licenses(usage_mode);");
                } catch (\Throwable) {}

                // Ensure central_clients on SQLite
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_clients (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        client_code TEXT UNIQUE NOT NULL,
                        business_name TEXT NOT NULL,
                        contact_name TEXT NOT NULL,
                        email TEXT UNIQUE NOT NULL,
                        phone TEXT DEFAULT NULL,
                        status TEXT NOT NULL DEFAULT 'active',
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                    );
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clients_email ON central_clients(email);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_clients_code ON central_clients(client_code);");

                // Ensure central_orders on SQLite
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_orders (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        order_id TEXT UNIQUE NOT NULL,
                        client_id INTEGER DEFAULT NULL,
                        customer_name TEXT NOT NULL,
                        customer_email TEXT NOT NULL,
                        business_name TEXT NOT NULL,
                        purchased_product TEXT NOT NULL DEFAULT 'VENDPULSE',
                        usage_mode TEXT NOT NULL DEFAULT 'RETAIL_SHOP',
                        term_duration_months INTEGER DEFAULT NULL,
                        max_counters INTEGER NOT NULL DEFAULT 1,
                        include_installer_bundle INTEGER NOT NULL DEFAULT 1,
                        license_id TEXT DEFAULT NULL,
                        download_token TEXT UNIQUE NOT NULL,
                        token_expires_at DATETIME DEFAULT NULL,
                        download_count INTEGER NOT NULL DEFAULT 0,
                        last_download_at DATETIME DEFAULT NULL,
                        status TEXT NOT NULL DEFAULT 'completed',
                        raw_payload TEXT DEFAULT NULL,
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (client_id) REFERENCES central_clients(id) ON DELETE SET NULL
                    );
                ");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_order_id ON central_orders(order_id);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_download_token ON central_orders(download_token);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_customer_email ON central_orders(customer_email);");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_license_id ON central_orders(license_id);");
            } else {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_users (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(128) NOT NULL,
                        email VARCHAR(191) UNIQUE NOT NULL,
                        password_hash VARCHAR(255) NOT NULL,
                        role ENUM('admin', 'operator', 'viewer') NOT NULL DEFAULT 'admin',
                        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_user_email (email)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_support_tickets (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        deployment_id INT NOT NULL,
                        ticket_reference VARCHAR(32) NOT NULL,
                        requester_name VARCHAR(191) NOT NULL,
                        requester_email VARCHAR(191) NOT NULL,
                        requester_role VARCHAR(64) DEFAULT 'Staff',
                        subject VARCHAR(255) NOT NULL,
                        category VARCHAR(64) DEFAULT 'bug',
                        priority ENUM('low', 'medium', 'high', 'urgent') DEFAULT 'medium',
                        message TEXT NOT NULL,
                        system_snapshot LONGTEXT,
                        status ENUM('open', 'in_progress', 'resolved', 'closed') DEFAULT 'open',
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        FOREIGN KEY (deployment_id) REFERENCES central_deployments(id) ON DELETE CASCADE,
                        INDEX idx_ticket_status (status),
                        INDEX idx_ticket_deploy (deployment_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS central_releases (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        product_id INT NOT NULL,
                        version VARCHAR(32) NOT NULL,
                        changelog TEXT DEFAULT NULL,
                        resolves_error_id BIGINT DEFAULT NULL,
                        package_filename VARCHAR(255) NOT NULL,
                        package_checksum VARCHAR(64) NOT NULL,
                        is_active TINYINT(1) DEFAULT 1,
                        released_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (product_id) REFERENCES central_products(id) ON DELETE CASCADE,
                        FOREIGN KEY (resolves_error_id) REFERENCES central_error_logs(id) ON DELETE SET NULL,
                        UNIQUE KEY uq_product_version (product_id, version)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                ");
                try {
                    $pdo->exec("ALTER TABLE central_error_logs ADD INDEX idx_error_logs_deploy_level (deployment_id, error_level);");
                } catch (\Throwable) {}

                try {
                    $cols = array_column($pdo->query("SHOW COLUMNS FROM central_error_logs")->fetchAll(), 'Field');
                    if (!empty($cols)) {
                        if (!in_array('status', $cols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN status ENUM('open', 'patch_pending', 'resolved', 'archived') DEFAULT 'open' AFTER error_level;");
                        } else {
                            try {
                                $pdo->exec("ALTER TABLE central_error_logs MODIFY COLUMN status ENUM('open', 'patch_pending', 'resolved', 'archived') DEFAULT 'open';");
                            } catch (\Throwable) {}
                        }
                        if (!in_array('resolved_by_version', $cols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN resolved_by_version VARCHAR(32) DEFAULT NULL AFTER status;");
                        }
                        if (!in_array('resolved_at', $cols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN resolved_at DATETIME DEFAULT NULL AFTER resolved_by_version;");
                        }
                        if (!in_array('occurred_at', $cols)) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN occurred_at DATETIME DEFAULT NULL AFTER last_seen_at;");
                            $pdo->exec("UPDATE central_error_logs SET occurred_at = COALESCE(last_seen_at, created_at) WHERE occurred_at IS NULL;");
                        }
                    }

                    $relCols = array_column($pdo->query("SHOW COLUMNS FROM central_releases")->fetchAll(), 'Field');
                    if (!empty($relCols)) {
                        if (!in_array('resolves_error_id', $relCols)) {
                            $pdo->exec("ALTER TABLE central_releases ADD COLUMN resolves_error_id BIGINT DEFAULT NULL AFTER changelog;");
                            try {
                                $pdo->exec("ALTER TABLE central_releases ADD CONSTRAINT fk_release_error FOREIGN KEY (resolves_error_id) REFERENCES central_error_logs(id) ON DELETE SET NULL;");
                            } catch (\Throwable) {}
                        }
                    }

                    $licCols = array_column($pdo->query("SHOW COLUMNS FROM central_licenses")->fetchAll(), 'Field');
                    if (!empty($licCols)) {
                        if (!in_array('issued_at', $licCols)) {
                            $pdo->exec("ALTER TABLE central_licenses ADD COLUMN issued_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER status;");
                            $pdo->exec("UPDATE central_licenses SET issued_at = created_at WHERE issued_at IS NULL;");
                        }
                    }

                    $depCols = array_column($pdo->query("SHOW COLUMNS FROM central_deployments")->fetchAll(), 'Field');
                    if (!empty($depCols)) {
                        if (!in_array('bundle_token_enc', $depCols, true)) {
                            $pdo->exec("ALTER TABLE central_deployments ADD COLUMN bundle_token_enc VARCHAR(512) DEFAULT NULL AFTER token_preview;");
                        }
                        try {
                            $pdo->exec("ALTER TABLE central_deployments MODIFY COLUMN status ENUM('healthy', 'online', 'warning', 'critical', 'unreachable', 'pending_handshake') DEFAULT 'healthy';");
                            $pdo->exec("ALTER TABLE central_deployments MODIFY COLUMN environment ENUM('production', 'staging', 'development', 'demo') DEFAULT 'production';");
                        } catch (\Throwable) {}
                    }

                    // Ensure central_vendpulse_licenses on MySQL
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS central_vendpulse_licenses (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            license_id VARCHAR(64) UNIQUE NOT NULL,
                            client_name VARCHAR(191) NOT NULL,
                            machine_hwid VARCHAR(128) DEFAULT NULL,
                            tier VARCHAR(32) NOT NULL,
                            usage_mode ENUM('RETAIL_SHOP', 'SUPERMARKET', 'RESTAURANT') NOT NULL DEFAULT 'RETAIL_SHOP',
                            allowed_modules TEXT NOT NULL,
                            max_counters INT NOT NULL DEFAULT 1,
                            issued_at BIGINT NOT NULL,
                            expires_at BIGINT DEFAULT NULL,
                            signature TEXT NOT NULL,
                            license_bundle LONGTEXT NOT NULL,
                            status ENUM('active', 'suspended', 'revoked') NOT NULL DEFAULT 'active',
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            INDEX idx_vp_license_id (license_id),
                            INDEX idx_vp_status (status),
                            INDEX idx_vp_tier (tier),
                            INDEX idx_vp_usage_mode (usage_mode)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");

                    try {
                        $vpCols = array_column($pdo->query("SHOW COLUMNS FROM central_vendpulse_licenses")->fetchAll(), 'Field');
                        if (!empty($vpCols) && !in_array('usage_mode', $vpCols, true)) {
                            $pdo->exec("ALTER TABLE central_vendpulse_licenses ADD COLUMN usage_mode ENUM('RETAIL_SHOP', 'SUPERMARKET', 'RESTAURANT') NOT NULL DEFAULT 'RETAIL_SHOP' AFTER tier;");
                            $pdo->exec("ALTER TABLE central_vendpulse_licenses ADD INDEX idx_vp_usage_mode (usage_mode);");
                        }
                    } catch (\Throwable) {}

                    // Ensure central_clients on MySQL
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS central_clients (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            client_code VARCHAR(64) UNIQUE NOT NULL,
                            business_name VARCHAR(191) NOT NULL,
                            contact_name VARCHAR(191) NOT NULL,
                            email VARCHAR(191) UNIQUE NOT NULL,
                            phone VARCHAR(64) DEFAULT NULL,
                            status ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            INDEX idx_clients_email (email),
                            INDEX idx_clients_code (client_code)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");

                    // Ensure central_orders on MySQL
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS central_orders (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            order_id VARCHAR(128) UNIQUE NOT NULL,
                            client_id INT DEFAULT NULL,
                            customer_name VARCHAR(191) NOT NULL,
                            customer_email VARCHAR(191) NOT NULL,
                            business_name VARCHAR(191) NOT NULL,
                            purchased_product VARCHAR(64) NOT NULL DEFAULT 'VENDPULSE',
                            usage_mode VARCHAR(64) NOT NULL DEFAULT 'RETAIL_SHOP',
                            term_duration_months INT DEFAULT NULL,
                            max_counters INT NOT NULL DEFAULT 1,
                            include_installer_bundle TINYINT(1) NOT NULL DEFAULT 1,
                            license_id VARCHAR(64) DEFAULT NULL,
                            download_token VARCHAR(128) UNIQUE NOT NULL,
                            token_expires_at DATETIME DEFAULT NULL,
                            download_count INT NOT NULL DEFAULT 0,
                            last_download_at DATETIME DEFAULT NULL,
                            status ENUM('completed', 'pending', 'refunded', 'cancelled') NOT NULL DEFAULT 'completed',
                            raw_payload LONGTEXT DEFAULT NULL,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            FOREIGN KEY (client_id) REFERENCES central_clients(id) ON DELETE SET NULL,
                            INDEX idx_orders_order_id (order_id),
                            INDEX idx_orders_download_token (download_token),
                            INDEX idx_orders_customer_email (customer_email),
                            INDEX idx_orders_license_id (license_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                    ");

                    try {
                        $colCheck = $pdo->query("SHOW COLUMNS FROM central_error_logs LIKE 'manual_intervention_required'")->fetch();
                        if (!$colCheck) {
                            $pdo->exec("ALTER TABLE central_error_logs ADD COLUMN manual_intervention_required TINYINT(1) DEFAULT 0;");
                        }
                    } catch (\Throwable) {}
                } catch (\Throwable) {}
            }

            // Ensure AI Hotfix tables exist (SQLite & MySQL)
            try {
                $hotfixMigration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_11_25_ai_hotfix_sqlite.sql' : '2026_11_25_ai_hotfix.sql');
                if (is_file($hotfixMigration)) {
                    $pdo->exec((string)file_get_contents($hotfixMigration));
                }
            } catch (\Throwable) {}

            // Ensure AI Workforce tables exist (SQLite & MySQL)
            try {
                $aiWorkforceMigration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_11_phase1_ai_workforce_sqlite.sql' : '2026_11_phase1_ai_workforce.sql');
                if (is_file($aiWorkforceMigration)) {
                    $pdo->exec((string)file_get_contents($aiWorkforceMigration));
                }
                // Idempotently migrate deprecated gemini-* agents to Groq models and re-queue failed tasks
                $pdo->exec("UPDATE ai_agents SET model = 'qwen/qwen3.8-27b' WHERE slug = 'proposal-writer' AND model LIKE 'gemini-%'");
                $pdo->exec("UPDATE ai_agents SET model = 'openai/gpt-oss-20b' WHERE slug = 'morning-reporter' AND model LIKE 'gemini-%'");
                $pdo->exec("UPDATE ai_agents SET model = 'openai/gpt-oss-120b' WHERE model LIKE 'gemini-%'");
                $pdo->exec("UPDATE ai_tasks SET status = 'queued', error_message = NULL, started_at = NULL WHERE status = 'failed' AND (error_message LIKE '%gemini%' OR error_message LIKE '%RESOURCE_EXHAUSTED%')");
                $pdo->exec("UPDATE ai_tasks SET status = 'queued', error_message = NULL, started_at = NULL, completed_at = NULL WHERE status = 'failed' AND error_message LIKE '%HTTP 429%'");

                // Phase 2: AI CFO, Collections & Operations Pod migration
                $phase2Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_phase2_ai_cfo_coo_sqlite.sql' : '2026_12_phase2_ai_cfo_coo.sql');
                if (is_file($phase2Migration)) {
                    $pdo->exec((string)file_get_contents($phase2Migration));
                }
                if ($driver === 'sqlite') {
                    $tasksSql = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='ai_tasks'")->fetchColumn();
                    if ($tasksSql !== '' && !str_contains($tasksSql, 'social_dm')) {
                        $pdo->exec("PRAGMA foreign_keys=OFF");
                        $pdo->exec("CREATE TABLE ai_tasks_p34 (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            agent_id INTEGER NOT NULL,
                            parent_task_id INTEGER NULL,
                            trigger_source TEXT NOT NULL CHECK(trigger_source IN ('website_lead','cron_briefing','manual','agent_handoff','payment_receipt','support_ticket','quote_conversion','cron_collections','social_dm','cron_marketing','cron_delivery','qa_audit','sop_generation')),
                            input_payload TEXT NOT NULL,
                            output_payload TEXT NULL,
                            status TEXT NOT NULL DEFAULT 'queued' CHECK(status IN ('queued','processing','awaiting_approval','completed','failed')),
                            error_message TEXT NULL,
                            started_at DATETIME NULL,
                            completed_at DATETIME NULL,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE,
                            FOREIGN KEY (parent_task_id) REFERENCES ai_tasks(id) ON DELETE SET NULL
                        )");
                        $pdo->exec("INSERT INTO ai_tasks_p34 SELECT * FROM ai_tasks");
                        $pdo->exec("DROP TABLE ai_tasks");
                        $pdo->exec("ALTER TABLE ai_tasks_p34 RENAME TO ai_tasks");
                        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_tasks_status_created ON ai_tasks(status, created_at)");
                        $pdo->exec("CREATE TABLE ai_approvals_p34 (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            task_id INTEGER NOT NULL,
                            agent_id INTEGER NOT NULL,
                            action_type TEXT NOT NULL CHECK(action_type IN ('send_email','send_quote','refund','budget_override','publish_briefing','send_invoice','verify_payment','send_reminder','send_ticket_reply','send_followup','publish_content','launch_ad','send_project_update','approve_qa_release','publish_sop','send_onboarding')),
                            risk_level TEXT NOT NULL DEFAULT 'medium' CHECK(risk_level IN ('low','medium','high')),
                            recipient_info TEXT NULL,
                            subject_summary TEXT NOT NULL,
                            draft_content TEXT NOT NULL,
                            edited_content TEXT NULL,
                            decision TEXT NOT NULL DEFAULT 'pending' CHECK(decision IN ('pending','approved','rejected')),
                            decided_by INTEGER NULL,
                            decided_at DATETIME NULL,
                            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                            FOREIGN KEY (task_id) REFERENCES ai_tasks(id) ON DELETE CASCADE,
                            FOREIGN KEY (agent_id) REFERENCES ai_agents(id) ON DELETE CASCADE
                        )");
                        $pdo->exec("INSERT INTO ai_approvals_p34 SELECT * FROM ai_approvals");
                        $pdo->exec("DROP TABLE ai_approvals");
                        $pdo->exec("ALTER TABLE ai_approvals_p34 RENAME TO ai_approvals");
                        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_approvals_decision ON ai_approvals(decision, created_at)");
                        $pdo->exec("PRAGMA foreign_keys=ON");
                    }
                }

                // Phases 3 & 4: AI CMO (Growth & Content) + AI COO (Delivery & SOPs)
                $phase34Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_phase3_4_ai_cmo_coo_sqlite.sql' : '2026_12_phase3_4_ai_cmo_coo.sql');
                if (is_file($phase34Migration)) {
                    $pdo->exec((string)file_get_contents($phase34Migration));
                }

                // Expand Bilingual Knowledge Base & replace legacy algaletech@yahoo.com
                $kbExpandMigration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_expand_knowledge_base_sqlite.sql' : '2026_12_expand_knowledge_base.sql');
                if (is_file($kbExpandMigration)) {
                    $pdo->exec((string)file_get_contents($kbExpandMigration));
                }

                // Phase 5: Executive Commander
                $phase5Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_phase5_executive_commander_sqlite.sql' : '2026_12_phase5_executive_commander.sql');
                if (is_file($phase5Migration)) {
                    $pdo->exec((string)file_get_contents($phase5Migration));
                }

                // Step 1: 24/7 Cloud PHP Worker, Workflows, Routines & Connectors
                $step1Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step1_cloud_worker_247_sqlite.sql' : '2026_12_step1_cloud_worker_247.sql');
                if (is_file($step1Migration)) {
                    $pdo->exec((string)file_get_contents($step1Migration));
                }

                // Step 2: Mobile Commander Devices & Push Alerts
                $step2Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step2_mobile_commander_sqlite.sql' : '2026_12_step2_mobile_commander.sql');
                if (is_file($step2Migration)) {
                    $pdo->exec((string)file_get_contents($step2Migration));
                }

                // Step 3: Social Media Publishing & Scheduling Engine
                $step3Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step3_social_media_engine_sqlite.sql' : '2026_12_step3_social_media_engine.sql');
                if (is_file($step3Migration)) {
                    $pdo->exec((string)file_get_contents($step3Migration));
                }

                // Step 5: Bidirectional Cloud Voice & File Rearrangement
                $step5Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step5_voice_and_files_sqlite.sql' : '2026_12_step5_voice_and_files.sql');
                if (is_file($step5Migration)) {
                    $pdo->exec((string)file_get_contents($step5Migration));
                }

                // Step 6: Friday Rebrand & Active Memory Bank Business Training
                self::ensureFridayMemoryColumns($pdo, $driver);

                // Step 7: Expand Social Channels (X, WhatsApp, Telegram, YouTube)
                self::ensureStep7Channels($pdo, $driver);

                // Step 8: Dynamic Commander Model Registry & Auto Smart Router
                $hasModelsTbl = false;
                try {
                    $pdo->query("SELECT 1 FROM ai_commander_models LIMIT 1");
                    $hasModelsTbl = true;
                } catch (\Throwable) {}
                if (!$hasModelsTbl) {
                    $step8Migration = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_step8_commander_models_sqlite.sql' : '2026_12_step8_commander_models.sql');
                    if (is_file($step8Migration)) {
                        $pdo->exec((string)file_get_contents($step8Migration));
                    }
                }

                // Ensure central_hotfixes has live monitoring & ticket linkage columns
                try {
                    if ($driver === 'sqlite') {
                        $hfCols = array_column($pdo->query("PRAGMA table_info(central_hotfixes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
                        if (!in_array('current_step', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN current_step TEXT DEFAULT NULL");
                        }
                        if (!in_array('activity_log_json', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN activity_log_json TEXT DEFAULT NULL");
                        }
                        if (!in_array('ticket_id', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN ticket_id INTEGER DEFAULT NULL");
                        }
                    } else {
                        $hfCols = $pdo->query("SHOW COLUMNS FROM central_hotfixes")->fetchAll(PDO::FETCH_COLUMN);
                        if (!in_array('current_step', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN current_step VARCHAR(80) DEFAULT NULL");
                        }
                        if (!in_array('activity_log_json', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN activity_log_json MEDIUMTEXT DEFAULT NULL");
                        }
                        if (!in_array('ticket_id', $hfCols, true)) {
                            $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN ticket_id INT DEFAULT NULL");
                        }
                    }
                } catch (\Throwable) {}

                // Unified Resilience: Vault, Circuit Breaker, Router Logs, Dual Notifications & Watchdog columns
                try {
                    $resMig = dirname(__DIR__) . '/database/migrations/' . ($driver === 'sqlite' ? '2026_12_unified_resilience_sqlite.sql' : '2026_12_unified_resilience.sql');
                    if (is_file($resMig)) {
                        $pdo->exec((string)file_get_contents($resMig));
                    }
                    if ($driver === 'sqlite') {
                        $hfCols = array_column($pdo->query("PRAGMA table_info(central_hotfixes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
                        if (!in_array('started_at', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN started_at DATETIME DEFAULT NULL");
                        if (!in_array('heartbeat_at', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
                        if (!in_array('attempts', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0");

                        $tCols = array_column($pdo->query("PRAGMA table_info(ai_tasks)")->fetchAll(PDO::FETCH_ASSOC), 'name');
                        if (!in_array('heartbeat_at', $tCols, true)) $pdo->exec("ALTER TABLE ai_tasks ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
                        if (!in_array('attempts', $tCols, true)) $pdo->exec("ALTER TABLE ai_tasks ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0");
                    } else {
                        $hfCols = $pdo->query("SHOW COLUMNS FROM central_hotfixes")->fetchAll(PDO::FETCH_COLUMN);
                        if (!in_array('started_at', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN started_at DATETIME DEFAULT NULL");
                        if (!in_array('heartbeat_at', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
                        if (!in_array('attempts', $hfCols, true)) $pdo->exec("ALTER TABLE central_hotfixes ADD COLUMN attempts INT NOT NULL DEFAULT 0");

                        $tCols = $pdo->query("SHOW COLUMNS FROM ai_tasks")->fetchAll(PDO::FETCH_COLUMN);
                        if (!in_array('heartbeat_at', $tCols, true)) $pdo->exec("ALTER TABLE ai_tasks ADD COLUMN heartbeat_at DATETIME DEFAULT NULL");
                        if (!in_array('attempts', $tCols, true)) $pdo->exec("ALTER TABLE ai_tasks ADD COLUMN attempts INT NOT NULL DEFAULT 0");
                    }
                } catch (\Throwable) {}

                // One-time migration: unify all AI Workforce agents onto Friday's Auto (Smart Router)
                try {
                    $migrated = (int)$pdo->query("SELECT COUNT(*) FROM ai_cron_state WHERE job_key = 'agents_smart_router_v1'")->fetchColumn();
                    if ($migrated === 0) {
                        $pdo->exec("UPDATE ai_agents SET model = 'auto' WHERE model IS NULL OR model = '' OR model != 'auto'");
                        $nowExpr = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
                        $pdo->prepare("INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at) VALUES ('agents_smart_router_v1', {$nowExpr}, 'done', {$nowExpr})")->execute();
                    }

                    // One-time migration v2: purge retired 404 model IDs from ai_commander_models & ai_agents and seed active Gemini/Cerebras models
                    $migModels404 = (int)$pdo->query("SELECT COUNT(*) FROM ai_cron_state WHERE job_key = 'models_fix_404_v1'")->fetchColumn();
                    if ($migModels404 === 0) {
                        $nowExpr = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
                        $pdo->exec("DELETE FROM ai_commander_models WHERE model_key IN ('gemini-3.8-pro','gemini-3.8-ultra','gemini-2.5-flash','gemini-2.5-pro','llama3.1-8b','llama-3.3-70b','llama-3.3-70b-versatile') OR LOWER(model_key) LIKE '%openrouter%'");
                        $pdo->exec("UPDATE ai_commander_models SET model_key = 'gemini-3.1-flash-lite', display_name = 'Gemini · 3.1 Flash Lite' WHERE model_key = 'gemini-3.8-flash'");
                        $pdo->exec("UPDATE ai_agents SET model = 'auto' WHERE model IN ('gemini-3.8-pro','gemini-3.8-ultra','gemini-3.8-flash','gemini-2.5-flash','gemini-2.5-pro','llama3.1-8b','llama-3.3-70b','llama-3.3-70b-versatile') OR LOWER(model) LIKE '%openrouter%'");
                        $activeModels = [
                            ['gemini-3.1-flash-lite', 'Gemini · 3.1 Flash Lite', 'gemini', 'fast', 98, 'Fast low-latency Gemini flash lite'],
                            ['gemini-3.5-flash-lite', 'Gemini · 3.5 Flash Lite', 'gemini', 'balanced', 99, 'Balanced Gemini 3.5 reasoning & tool orchestration'],
                            ['qwen-3.8-27b', 'Cerebras · Qwen 3.8 27B', 'cerebras', 'fast', 94, 'Ultra-fast Cerebras bilingual inference'],
                            ['gpt-oss-120b', 'Cerebras · GPT-OSS 120B', 'cerebras', 'reasoning', 97, 'High-speed Cerebras 120B reasoning'],
                        ];
                        foreach ($activeModels as $am) {
                            $chk = $pdo->prepare("SELECT COUNT(*) FROM ai_commander_models WHERE model_key = ?");
                            $chk->execute([$am[0]]);
                            if ((int)$chk->fetchColumn() === 0) {
                                $ins = $pdo->prepare("INSERT INTO ai_commander_models (model_key, display_name, provider, tier, is_enabled, is_builtin, priority, notes, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?, ?, {$nowExpr}, {$nowExpr})");
                                $ins->execute($am);
                            }
                        }
                        $pdo->prepare("INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at) VALUES ('models_fix_404_v1', {$nowExpr}, 'done', {$nowExpr})")->execute();
                    }

                    // Purge any legacy "OpenRouter" wording in seeded ai_commander_policies descriptions
                    $migPolNoOr = (int)$pdo->query("SELECT COUNT(*) FROM ai_cron_state WHERE job_key = 'policies_no_openrouter_v1'")->fetchColumn();
                    if ($migPolNoOr === 0) {
                        $nowExpr = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
                        $pdo->exec("UPDATE ai_commander_policies SET description = REPLACE(description, 'OpenRouter', 'Gemini, Cerebras & OpenAI') WHERE description LIKE '%OpenRouter%' OR description LIKE '%openrouter%'");
                        $pdo->prepare("INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at) VALUES ('policies_no_openrouter_v1', {$nowExpr}, 'done', {$nowExpr})")->execute();
                    }

                    // One-time seed: import any configured .env provider keys into ai_api_keys Vault if that provider has 0 vault rows
                    $migVaultEnv = (int)$pdo->query("SELECT COUNT(*) FROM ai_cron_state WHERE job_key = 'vault_seed_env_keys_v1'")->fetchColumn();
                    if ($migVaultEnv === 0) {
                        require_once __DIR__ . '/Services/ApiKeyVaultService.php';
                        $vaultSvc = new \FleetHub\Services\ApiKeyVaultService($pdo);
                        $nowExpr = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
                        $envSeed = [
                            'gemini'   => ['GEMINI_API_KEY', 'Primary Gemini Key', 10],
                            'groq'     => ['GROQ_API_KEY', 'Primary Groq Key', 20],
                            'cerebras' => ['CEREBRAS_API_KEY', 'Primary Cerebras Key', 10],
                            'openai'   => ['OPENAI_API_KEY', 'Primary OpenAI Key', 40],
                        ];
                        foreach ($envSeed as $prov => [$envName, $lbl, $prio]) {
                            $rawKey = trim((string)(getenv($envName) ?: ($_ENV[$envName] ?? '')));
                            if ($rawKey === '' || str_starts_with(strtolower($rawKey), 'your-') || $rawKey === 'YOUR_API_KEY') continue;
                            if ($prov === 'openai' && (str_starts_with($rawKey, 'AQ.') || str_starts_with($rawKey, 'AIza') || str_starts_with($rawKey, 'gsk_') || str_starts_with($rawKey, 'csk-'))) continue;
                            $cntSt = $pdo->prepare("SELECT COUNT(*) FROM ai_api_keys WHERE provider = ?");
                            $cntSt->execute([$prov]);
                            if ((int)$cntSt->fetchColumn() === 0) {
                                $vaultSvc->addKey($prov, $rawKey, $lbl, null, $prio, 0);
                            }
                        }
                        $pdo->prepare("INSERT INTO ai_cron_state (job_key, last_run_at, last_status, updated_at) VALUES ('vault_seed_env_keys_v1', {$nowExpr}, 'done', {$nowExpr})")->execute();
                    }
                } catch (\Throwable) {}
            } catch (\Throwable) {}

            // Ensure VendPulse product exists in central_products
            try {
                $stmt = $pdo->prepare("SELECT id FROM central_products WHERE product_slug = 'vendpulse' OR product_code = 'VP'");
                $stmt->execute();
                if (!$stmt->fetch()) {
                    $ins = $pdo->prepare("
                        INSERT INTO central_products (product_slug, product_code, product_name, description, latest_version)
                        VALUES ('vendpulse', 'VP', 'VendPulse POS Engine', 'Standalone retail & supermarket POS with offline cryptographic licensing', '1.0.0')
                    ");
                    $ins->execute();
                }
            } catch (\Throwable) {}

            // Run Schema Migrations (v2 Fleet Hub specifications)
            try {
                require_once dirname(__DIR__) . '/database/migrations/SchemaMigrator.php';
                \FleetHub\Database\SchemaMigrator::migrate($pdo);
            } catch (\Throwable) {}
        } catch (\Throwable) {
            // Ignore if schema creation or query fails
        }
    }

    private static function ensureFridayMemoryColumns(PDO $pdo, string $driver): void
    {
        $cols = [];
        if ($driver === 'sqlite') {
            foreach ($pdo->query("PRAGMA table_info(ai_persistent_memory)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[] = strtolower((string)($c['name'] ?? ''));
            }
        } else {
            foreach ($pdo->query("SHOW COLUMNS FROM ai_persistent_memory")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[] = strtolower((string)($c['Field'] ?? ''));
            }
        }
        if (!in_array('category', $cols, true)) {
            $pdo->exec("ALTER TABLE ai_persistent_memory ADD COLUMN category VARCHAR(64) NOT NULL DEFAULT 'business_profile'");
        }
        if (!in_array('is_core', $cols, true)) {
            $pdo->exec("ALTER TABLE ai_persistent_memory ADD COLUMN is_core TINYINT(1) NOT NULL DEFAULT 0");
        }
        if (!in_array('is_active', $cols, true)) {
            $pdo->exec("ALTER TABLE ai_persistent_memory ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1");
        }

        // Seed baseline Algale Tech Trading facts idempotently
        $seeds = [
            ['executive_directive', 'friday_identity_style', 'communication_style', 'Assistant name is Friday. Communicate with concise, executive clarity and British English voice output.', 5, 1],
            ['business_fact', 'company_profile', 'business_profile', 'Algale Tech Trading (Port Sudan, Red Sea, Sudan), led by General Manager Ali Motasim Algale.', 5, 1],
            ['business_fact', 'official_email', 'contacts_channels', 'Official company email is info@algaletech.com for all business communications and integrations.', 5, 1],
            ['business_fact', 'software_portfolio', 'products_pricing', 'Core software portfolio: SpectraOps (central control hub), Prism EDU (school management), VendPulse (bilingual POS with Bankak, Fawry, OCash, and cash), BeamStock (warehouse/bin QR & barcode inventory), ArcNav (maritime & port agency operations), and Spectra ERP.', 5, 1],
        ];
        $chk = $pdo->prepare("SELECT id FROM ai_persistent_memory WHERE entity_key = ? LIMIT 1");
        $ins = $pdo->prepare("INSERT INTO ai_persistent_memory (scope, entity_key, category, summary, importance, is_core, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
        foreach ($seeds as [$scope, $key, $cat, $sum, $imp, $core]) {
            $chk->execute([$key]);
            if (!$chk->fetchColumn()) {
                $ins->execute([$scope, $key, $cat, $sum, $imp, $core]);
            }
        }

        $polIns = $driver === 'sqlite'
            ? "INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description) VALUES (?, 'auto_execute', ?)"
            : "INSERT IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description) VALUES (?, 'auto_execute', ?)";
        $pStmt = $pdo->prepare($polIns);
        $pStmt->execute(['update_persistent_memory', 'Update or toggle an existing persistent memory rule']);
        $pStmt->execute(['delete_persistent_memory', 'Remove an outdated persistent memory rule']);
    }

    private static function ensureStep7Channels(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $sql = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='ai_social_accounts'")->fetchColumn();
            if ($sql !== '' && !str_contains($sql, "'youtube'")) {
                $pdo->exec("PRAGMA foreign_keys=OFF");
                $pdo->exec("CREATE TABLE ai_social_accounts_s7 (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    platform TEXT NOT NULL CHECK(platform IN ('facebook','instagram','linkedin','x','whatsapp','telegram','youtube')),
                    account_name TEXT NOT NULL,
                    account_external_id TEXT NOT NULL,
                    access_token_enc TEXT NOT NULL,
                    token_expires_at DATETIME NULL,
                    status TEXT NOT NULL DEFAULT 'connected' CHECK(status IN ('connected','expired','disconnected','ready_optional')),
                    last_synced_at DATETIME NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $pdo->exec("INSERT INTO ai_social_accounts_s7 SELECT * FROM ai_social_accounts");
                $pdo->exec("DROP TABLE ai_social_accounts");
                $pdo->exec("ALTER TABLE ai_social_accounts_s7 RENAME TO ai_social_accounts");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_social_acc_plat ON ai_social_accounts(platform, status)");

                $pdo->exec("CREATE TABLE ai_social_posts_s7 (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    calendar_id INTEGER NULL,
                    account_id INTEGER NOT NULL,
                    platform TEXT NOT NULL CHECK(platform IN ('facebook','instagram','linkedin','x','whatsapp','telegram','youtube')),
                    language TEXT NOT NULL DEFAULT 'bilingual' CHECK(language IN ('en','ar','bilingual')),
                    caption TEXT NOT NULL,
                    media_url TEXT NULL,
                    scheduled_for DATETIME NULL,
                    status TEXT NOT NULL DEFAULT 'awaiting_approval' CHECK(status IN ('draft','awaiting_approval','scheduled','published','failed')),
                    external_post_id TEXT NULL,
                    external_post_url TEXT NULL,
                    likes_count INTEGER NOT NULL DEFAULT 0,
                    comments_count INTEGER NOT NULL DEFAULT 0,
                    error_message TEXT NULL,
                    published_at DATETIME NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (account_id) REFERENCES ai_social_accounts(id) ON DELETE CASCADE
                )");
                $pdo->exec("INSERT INTO ai_social_posts_s7 SELECT * FROM ai_social_posts");
                $pdo->exec("DROP TABLE ai_social_posts");
                $pdo->exec("ALTER TABLE ai_social_posts_s7 RENAME TO ai_social_posts");
                $pdo->exec("CREATE INDEX IF NOT EXISTS idx_social_posts_sched ON ai_social_posts(status, scheduled_for)");
                $pdo->exec("PRAGMA foreign_keys=ON");
            }
            $s7Mig = dirname(__DIR__) . '/database/migrations/2026_12_step7_email_and_all_social_sqlite.sql';
            if (is_file($s7Mig)) $pdo->exec((string)file_get_contents($s7Mig));
        } else {
            $colType = (string)$pdo->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_social_accounts' AND COLUMN_NAME = 'platform'")->fetchColumn();
            if ($colType !== '' && !str_contains($colType, "'youtube'")) {
                $s7Mig = dirname(__DIR__) . '/database/migrations/2026_12_step7_email_and_all_social.sql';
                if (is_file($s7Mig)) $pdo->exec((string)file_get_contents($s7Mig));
            }
        }
    }

    public static function setConnection(PDO $pdo): void {
        self::$instance = $pdo;
    }

    public static function reset(): void {
        self::$instance = null;
    }

    private static function loadEnv(): void {
        $envFile = dirname(__DIR__) . '/.env';
        if (!file_exists($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = explode('=', $line, 2);
            if (count($parts) === 2) {
                $name = trim($parts[0]);
                $value = trim($parts[1]);
                // Strip outer quotes if present
                if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
                    $value = substr($value, 1, -1);
                }

                if (getenv($name) === false) {
                    putenv("{$name}={$value}");
                    $_ENV[$name] = $value;
                }
            }
        }
    }
}
