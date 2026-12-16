<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Env;

/**
 * Split a raw SQL file into individual executable statements while respecting quotes and comments.
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $len = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
            }
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if (($ch === '-' && $next === '-') || $ch === '#') {
                if ($ch === '#') {
                    $inLineComment = true;
                    continue;
                }
                // Standard SQL '-- ' or '--\n' comment
                $after = ($i + 2 < $len) ? $sql[$i + 2] : '';
                if ($after === ' ' || $after === "\t" || $after === "\r" || $after === "\n" || $after === '') {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
            $buffer .= $ch . $sql[$i + 1];
            $i++;
            continue;
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

/**
 * Discover dated migration files in database/migrations/ sorted chronologically.
 *
 * @return array<string, string> Map of filename => absolute path
 */
function discoverMigrations(string $migrationsDir): array
{
    if (!is_dir($migrationsDir)) {
        return [];
    }
    $files = glob($migrationsDir . '/*.sql') ?: [];
    sort($files, SORT_STRING);

    $result = [];
    foreach ($files as $path) {
        $result[basename($path)] = $path;
    }
    return $result;
}

echo "========================================================\n";
echo "   DOODHBEE SAAS - DATABASE MIGRATION UTILITY          \n";
echo "========================================================\n\n";

try {
    $db = Database::getInstance();
    $pdo = $db->getPdo();
    $dbName = Env::get('DB_DATABASE', 'doodhbee');
    echo "• Connected to database: [{$dbName}]\n";

    $isFresh = in_array('--fresh', $argv, true);
    $isStatus = in_array('--status', $argv, true);
    $isBaseline = in_array('--baseline', $argv, true);

    $migrationsDir = dirname(__DIR__) . '/database/migrations';
    $migrationFiles = discoverMigrations($migrationsDir);

    if ($isStatus) {
        $hasTracker = count($db->fetchAll("SHOW TABLES LIKE 'schema_migrations'")) > 0;
        $applied = [];
        if ($hasTracker) {
            $rows = $db->fetchAll("SELECT migration, executed_at FROM schema_migrations ORDER BY migration ASC");
            foreach ($rows as $r) {
                $applied[$r['migration']] = $r['executed_at'];
            }
        }

        echo "\nMigration Status (" . count($migrationFiles) . " file(s)):\n";
        foreach ($migrationFiles as $name => $path) {
            if (isset($applied[$name])) {
                echo "  [APPLIED] {$name} ({$applied[$name]})\n";
            } else {
                echo "  [PENDING] {$name}\n";
            }
        }
        exit(0);
    }

    $existingTables = $db->fetchAll("SHOW TABLES");
    $hasTables = count($existingTables) > 0;
    $appliedFreshSchema = false;

    if ($hasTables && !$isFresh) {
        echo "• Database already has " . count($existingTables) . " tables.\n";
        echo "• Running incremental migration check...\n";
    } else {
        if ($isFresh) {
            echo "• [--fresh] specified: Recreating all database tables...\n";
        } else {
            echo "• Fresh installation detected: Creating database tables...\n";
        }

        $schemaFile = dirname(__DIR__) . '/database/schema.sql';
        if (!file_exists($schemaFile)) {
            throw new \RuntimeException("Schema file not found at: {$schemaFile}");
        }

        $sql = file_get_contents($schemaFile);
        $pdo->exec($sql);
        $appliedFreshSchema = true;
        echo "• Schema applied successfully!\n";
    }

    // Ensure schema_migrations ledger table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        migration VARCHAR(255) UNIQUE NOT NULL,
        executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $recordStmt = $pdo->prepare("INSERT INTO schema_migrations (migration) VALUES (?) ON DUPLICATE KEY UPDATE migration = migration");

    // If --fresh / fresh install or --baseline, mark existing migrations as applied without re-running ALTERs
    if ($appliedFreshSchema || $isBaseline) {
        foreach (array_keys($migrationFiles) as $name) {
            $recordStmt->execute([$name]);
        }
        if ($isBaseline) {
            echo "• [--baseline] Marked " . count($migrationFiles) . " migration(s) as applied.\n";
            echo "\n[\033[32mSUCCESS\033[0m] Baseline recorded successfully!\n";
            exit(0);
        }
    }

    // 1. Ensure baseline legacy tables exist for older installations
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        invoice_id INT NOT NULL,
        customer_id INT NOT NULL,
        recipient_phone VARCHAR(20) NOT NULL,
        recipient_name VARCHAR(150) NOT NULL,
        message_body TEXT NOT NULL,
        status ENUM('pending', 'processing', 'sent', 'failed', 'cancelled') DEFAULT 'pending',
        attempts TINYINT DEFAULT 0,
        max_attempts TINYINT DEFAULT 3,
        error_message TEXT NULL,
        provider VARCHAR(50) DEFAULT 'browser',
        provider_message_id VARCHAR(100) NULL,
        sent_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
        INDEX idx_tenant_status (tenant_id, status),
        INDEX idx_pending_queue (status, attempts, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $columns = $db->fetchAll("SHOW COLUMNS FROM tenant_settings LIKE 'whatsapp_%'");
    $colNames = array_map(fn($c) => $c['Field'], $columns);
    if (!in_array('whatsapp_provider', $colNames, true)) {
        $pdo->exec("ALTER TABLE tenant_settings ADD COLUMN whatsapp_provider VARCHAR(50) DEFAULT 'browser'");
    }
    if (!in_array('whatsapp_api_token', $colNames, true)) {
        $pdo->exec("ALTER TABLE tenant_settings ADD COLUMN whatsapp_api_token TEXT NULL");
    }
    if (!in_array('whatsapp_phone_number_id', $colNames, true)) {
        $pdo->exec("ALTER TABLE tenant_settings ADD COLUMN whatsapp_phone_number_id VARCHAR(100) NULL");
    }

    // Transition safety: if 2026_12_15_001 was already applied inline before schema_migrations existed, record it
    if (in_array('whatsapp_waba_id', $colNames, true) && isset($migrationFiles['2026_12_15_001_whatsapp_embedded_signup.sql'])) {
        $alreadyRecorded = (int)$db->fetchValue(
            "SELECT COUNT(*) FROM schema_migrations WHERE migration = ?",
            ['2026_12_15_001_whatsapp_embedded_signup.sql']
        );
        if ($alreadyRecorded === 0) {
            $recordStmt->execute(['2026_12_15_001_whatsapp_embedded_signup.sql']);
            echo "• Recorded pre-applied migration: 2026_12_15_001_whatsapp_embedded_signup.sql\n";
        }
    }

    // 2. Run pending dated migrations in database/migrations/*.sql
    $appliedRows = $db->fetchAll("SELECT migration FROM schema_migrations");
    $appliedSet = array_flip(array_map(fn($r) => $r['migration'], $appliedRows));

    $executedCount = 0;
    foreach ($migrationFiles as $name => $path) {
        if (isset($appliedSet[$name])) {
            continue;
        }

        echo "• Applying migration: {$name}...\n";
        $sqlContent = (string)file_get_contents($path);
        $statements = splitSqlStatements($sqlContent);
        foreach ($statements as $stmtSql) {
            $pdo->exec($stmtSql);
        }
        $recordStmt->execute([$name]);
        $executedCount++;
        echo "  ✓ Applied {$name} (" . count($statements) . " statement(s))\n";
    }
    echo "• Dated SQL migrations checked ({$executedCount} newly applied).\n";

    // 3. Ensure subscription_plans table exists & default plans are seeded
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_plans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(50) UNIQUE NOT NULL,
        name VARCHAR(100) NOT NULL,
        description VARCHAR(255) NULL,
        customer_limit INT NOT NULL DEFAULT 5,
        monthly_price DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        yearly_price DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        is_free TINYINT(1) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_plans_active (is_active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $defaultPlans = [
        ['free', 'Free', 'Up to 5 active customers free forever', 5, 0.00, 0.00, 1, 1, 1],
        ['starter', 'Starter', 'Ideal for growing milk routes up to 100 customers', 100, 200.00, 2000.00, 0, 1, 2],
        ['growth', 'Growth', 'For established dairies up to 300 active customers', 300, 500.00, 5000.00, 0, 1, 3],
        ['pro', 'Pro', 'High-volume dairy operations up to 1,000 customers', 1000, 1200.00, 12000.00, 0, 1, 4],
    ];
    $planStmt = $pdo->prepare(
        "INSERT INTO subscription_plans (code, name, description, customer_limit, monthly_price, yearly_price, is_free, is_active, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE code = code"
    );
    foreach ($defaultPlans as $p) {
        $planStmt->execute($p);
    }
    echo "• Table subscription_plans verified.\n";

    // 3b. Ensure monthly/yearly & plan columns exist on tenant_subscriptions
    $subCols = array_map(fn($c) => $c['Field'], $db->fetchAll("SHOW COLUMNS FROM tenant_subscriptions"));
    if (!in_array('plan_id', $subCols, true)) {
        $pdo->exec("ALTER TABLE tenant_subscriptions ADD COLUMN plan_id INT NULL AFTER tenant_id");
    }
    if (!in_array('billing_cycle', $subCols, true)) {
        $pdo->exec("ALTER TABLE tenant_subscriptions ADD COLUMN billing_cycle ENUM('monthly', 'yearly') NULL DEFAULT NULL AFTER amount_paid");
    }
    if (!in_array('started_at', $subCols, true)) {
        $pdo->exec("ALTER TABLE tenant_subscriptions ADD COLUMN started_at DATE NULL AFTER billing_cycle");
    }

    // 3d. Ensure subscription_invoices table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_invoices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_number VARCHAR(50) UNIQUE NOT NULL,
        tenant_id INT NOT NULL,
        upgrade_request_id INT NULL,
        plan_id INT NULL,
        plan_name VARCHAR(100) NOT NULL,
        billing_cycle ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly',
        customer_limit INT NOT NULL DEFAULT 100,
        action_type VARCHAR(30) NOT NULL DEFAULT 'subscribe',
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        base_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        gst_percentage DECIMAL(5, 2) NOT NULL DEFAULT 18.00,
        cgst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        sgst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        gst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        total_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        payment_method VARCHAR(50) NOT NULL DEFAULT 'upi',
        utr_number VARCHAR(100) NULL,
        seller_name VARCHAR(150) NOT NULL DEFAULT 'Shri Ram Open Source Technologies',
        seller_gstin VARCHAR(30) NOT NULL DEFAULT '27AARPE1865G1ZJ',
        sac_code VARCHAR(20) NOT NULL DEFAULT '998314',
        buyer_business_name VARCHAR(150) NOT NULL,
        buyer_owner_name VARCHAR(100) NOT NULL,
        buyer_phone VARCHAR(20) NOT NULL,
        buyer_email VARCHAR(100) NULL,
        email_status ENUM('pending', 'sent', 'skipped', 'failed') NOT NULL DEFAULT 'pending',
        email_error TEXT NULL,
        emailed_at DATETIME NULL,
        whatsapp_status ENUM('pending', 'sent', 'queued_link', 'failed') NOT NULL DEFAULT 'pending',
        whatsapp_url TEXT NULL,
        whatsapp_sent_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        INDEX idx_sub_inv_tenant (tenant_id, created_at),
        INDEX idx_sub_inv_req (upgrade_request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "• Table subscription_invoices verified.\n";

    // 3e. Ensure razorpay_orders table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS razorpay_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        plan_id INT NOT NULL,
        billing_cycle ENUM('monthly', 'yearly') NOT NULL DEFAULT 'monthly',
        action_type VARCHAR(30) NOT NULL DEFAULT 'subscribe',
        razorpay_order_id VARCHAR(100) UNIQUE NOT NULL,
        razorpay_payment_id VARCHAR(100) NULL,
        razorpay_signature VARCHAR(255) NULL,
        base_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        gst_percentage DECIMAL(5, 2) NOT NULL DEFAULT 18.00,
        gst_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        total_amount DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
        amount_paise INT NOT NULL DEFAULT 0,
        currency VARCHAR(10) NOT NULL DEFAULT 'INR',
        status ENUM('created', 'paid', 'failed') NOT NULL DEFAULT 'created',
        subscription_invoice_id INT NULL,
        failure_reason TEXT NULL,
        paid_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
        INDEX idx_rzp_tenant_status (tenant_id, status),
        INDEX idx_rzp_payment_id (razorpay_payment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "• Table razorpay_orders verified.\n";

    // Backfill plan_id for existing tenant_subscriptions if NULL
    $starterPlanId = (int)$db->fetchValue("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1");
    $freePlanId = (int)$db->fetchValue("SELECT id FROM subscription_plans WHERE code = 'free' LIMIT 1");
    if ($freePlanId > 0) {
        $pdo->prepare("UPDATE tenant_subscriptions SET plan_id = ? WHERE plan_id IS NULL AND purchased_blocks = 0")->execute([$freePlanId]);
    }
    if ($starterPlanId > 0) {
        $pdo->prepare("UPDATE tenant_subscriptions SET plan_id = ? WHERE plan_id IS NULL AND purchased_blocks > 0")->execute([$starterPlanId]);
    }
    echo "• Tenant subscriptions plan columns verified.\n";

    // Ensure default system settings exist
    $defaultSettings = [
        'free_customer_limit' => '5',
        'paid_tier_unit_size' => '100',
        'paid_tier_unit_price' => '200.00',
        'paid_tier_monthly_price' => '200.00',
        'paid_tier_yearly_price' => '2000.00',
        'subscription_grace_days' => '7',
        'subscription_gst_enabled' => '1',
        'subscription_gst_percentage' => '18.00',
        'company_legal_name' => 'Shri Ram Open Source Technologies',
        'company_gstin' => '27AARPE1865G1ZJ',
        'company_sac_code' => '998314',
        'company_address' => 'Maharashtra, India',
        'razorpay_enabled' => '0',
        'razorpay_key_id' => '',
        'razorpay_key_secret' => '',
        'razorpay_webhook_secret' => '',
        'currency_symbol' => '₹',
        'platform_name' => 'DoodhBee SaaS',
        'support_email' => 'hello@doodhbee.com',
        'support_phone' => '+91 9096279526'
    ];

    $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = setting_value");
    foreach ($defaultSettings as $key => $val) {
        $stmt->execute([$key, $val]);
    }
    echo "• System settings verified.\n";

    $tables = $db->fetchAll("SHOW TABLES");
    echo "\nTotal tables in database: " . count($tables) . "\n";
    foreach ($tables as $t) {
        $name = array_values($t)[0];
        echo "  - {$name}\n";
    }

    echo "\n[\033[32mSUCCESS\033[0m] Database migration completed successfully!\n";
} catch (\Throwable $e) {
    echo "\n[\033[31mERROR\033[0m] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
