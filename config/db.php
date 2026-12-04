<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Kolkata');

// Default connection: Local MySQL
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$dbname = getenv('DB_NAME') ?: 'hospital_queue';
$user = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'admin';

// Support direct DATABASE_URL / MYSQL_URL if provided
$database_url = getenv('DATABASE_URL') ?: getenv('MYSQL_URL');
$url_password = null;
if ($database_url) {
    $db_parts = parse_url($database_url);
    $host = $db_parts['host'] ?? $host;
    $port = $db_parts['port'] ?? $port;
    $user = isset($db_parts['user']) ? urldecode($db_parts['user']) : $user;
    $url_password = isset($db_parts['pass']) ? urldecode($db_parts['pass']) : null;
    if (isset($db_parts['path'])) {
        $path_db = ltrim($db_parts['path'], '/');
        if (!empty($path_db)) {
            $dbname = $path_db;
        }
    }
}

// Never use MySQL system schemas for application data
$system_schemas = ['sys', 'information_schema', 'performance_schema', 'mysql'];
if (empty($dbname) || in_array(strtolower($dbname), $system_schemas)) {
    $dbname = 'hospital_queue';
}

// Auto-default TiDB Cloud port to 4000 if not specified
if (stripos($host, 'tidbcloud.com') !== false && empty($db_parts['port']) && getenv('DB_PORT') === false) {
    $port = '4000';
}

$passwords_to_try = [];
if (getenv('DB_PASS') !== false) {
    $passwords_to_try[] = getenv('DB_PASS');
} elseif ($url_password !== null) {
    $passwords_to_try[] = $url_password;
} else {
    $passwords_to_try = ['admin', ''];
}

$pdo_options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 10,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+05:30'",
];

// Determine if SSL is required (TiDB Cloud, Aiven, remote cloud DB, or DB_SSL=true)
$is_remote = ($host !== '127.0.0.1' && $host !== 'localhost' && $host !== '::1');
$query_has_ssl = isset($db_parts['query']) && (stripos($db_parts['query'], 'ssl') !== false);
$env_ssl = getenv('DB_SSL');
$enable_ssl = ($env_ssl === 'true') || ($env_ssl !== 'false' && ($is_remote || $query_has_ssl));

if ($enable_ssl) {
    $ca_cert_paths = [
        '/etc/ssl/certs/ca-certificates.crt',       // Debian/Ubuntu/Render Docker
        '/etc/pki/tls/certs/ca-bundle.crt',         // RHEL/CentOS
        '/etc/ssl/ca-bundle.pem',                   // SUSE
        '/etc/ssl/cert.pem',                        // Alpine/macOS
        'C:\xampp\apache\bin\curl-ca-bundle.crt',   // Windows
    ];
    $found_ca = null;
    foreach ($ca_cert_paths as $ca_file) {
        if (file_exists($ca_file)) {
            $found_ca = $ca_file;
            break;
        }
    }

    $pdo_options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    if ($found_ca) {
        $pdo_options[PDO::MYSQL_ATTR_SSL_CA] = $found_ca;
    } elseif (is_dir('/etc/ssl/certs')) {
        $pdo_options[PDO::MYSQL_ATTR_SSL_CAPATH] = '/etc/ssl/certs';
    }
}

$pdo = null;
$last_error = null;

// Connect helper attempting direct dbname, or server root then database creation
foreach ($passwords_to_try as $pwd) {
    // 1. Try connecting directly to target database
    $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $user, $pwd, $pdo_options);
        break;
    } catch (PDOException $e) {
        $last_error = $e;
        // If unknown database (1049) or access restricted, try connecting without dbname to create it
        if ($e->getCode() == 1049 || strpos($e->getMessage(), 'Unknown database') !== false) {
            $root_dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
            try {
                $pdo = new PDO($root_dsn, $user, $pwd, $pdo_options);
                // Attempt to create database
                try {
                    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    $pdo->exec("USE `$dbname`");
                } catch (Exception $e_create) {
                    // Shared cloud fallback: use default user database 'test'
                    try {
                        $pdo->exec("USE test");
                        $dbname = 'test';
                    } catch (Exception $e_use) {}
                }
                break;
            } catch (PDOException $e_root) {
                $last_error = $e_root;
            }
        }
        if ($e->getCode() != 1045 && strpos($e->getMessage(), 'Access denied') === false) {
            break;
        }
    }
}

// Fallback: If SSL attempt failed on non-SSL host, retry plain
if (!$pdo && $enable_ssl && $env_ssl !== 'true') {
    $plain_options = $pdo_options;
    unset($plain_options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT], $plain_options[PDO::MYSQL_ATTR_SSL_CA], $plain_options[PDO::MYSQL_ATTR_SSL_CAPATH]);
    foreach ($passwords_to_try as $pwd) {
        $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4";
        try {
            $pdo = new PDO($dsn, $user, $pwd, $plain_options);
            break;
        } catch (PDOException $e) {
            $last_error = $e;
        }
    }
}

if (!$pdo) {
    error_log("Database Connection failed: " . ($last_error ? $last_error->getMessage() : 'Unknown error'));
    die("Service temporarily unavailable. Please check database configuration.");
}

$GLOBALS['DB_ENGINE'] = 'mysql';

// Run one-time schema initialization / self-heal per server container lifecycle
$init_flag = sys_get_temp_dir() . '/careflow_db_init_v2_' . md5($host . ':' . $port . '/' . $dbname) . '.flag';
if (!file_exists($init_flag)) {
    // Auto-create and populate schema if tables are missing
    $check_tbl = false;
    try {
        $check_tbl = $pdo->query("SHOW TABLES LIKE 'users'")->fetch();
    } catch (Exception $e) {}

    if (!$check_tbl && file_exists(__DIR__ . '/../database/schema.sql')) {
    $schema_sql = file_get_contents(__DIR__ . '/../database/schema.sql');
    @$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $statements = array_filter(array_map('trim', explode(';', $schema_sql)));
    foreach ($statements as $stmt_sql) {
        if (!empty($stmt_sql)) {
            try {
                $pdo->exec($stmt_sql);
            } catch (Exception $e) {
                error_log("Schema auto-init error: " . $e->getMessage());
            }
        }
    }
    @$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    // Auto-seed initial demo dataset
    if (file_exists(__DIR__ . '/../includes/seeder.php')) {
        try {
            require_once __DIR__ . '/../includes/seeder.php';
            if (function_exists('seedPatientDataset')) {
                seedPatientDataset($pdo, null, '11:00');
            }
        } catch (Exception $e) {
            error_log("Auto-seeder error: " . $e->getMessage());
        }
    }
} else {
        // Self-heal: ensure appointment booking columns exist in existing databases
        try {
            $has_col = $pdo->query("SHOW COLUMNS FROM queue_tokens LIKE 'booking_type'")->fetch();
            if (!$has_col) {
                @$pdo->exec("ALTER TABLE doctors ADD COLUMN working_start_time TIME NOT NULL DEFAULT '09:00:00'");
                @$pdo->exec("ALTER TABLE doctors ADD COLUMN working_end_time TIME NOT NULL DEFAULT '13:00:00'");
                @$pdo->exec("ALTER TABLE doctors ADD COLUMN evening_start_time TIME NULL DEFAULT '17:00:00'");
                @$pdo->exec("ALTER TABLE doctors ADD COLUMN evening_end_time TIME NULL DEFAULT '20:00:00'");
                @$pdo->exec("ALTER TABLE doctors ADD COLUMN booking_slot_percentage INT NOT NULL DEFAULT 70");
                @$pdo->exec("ALTER TABLE queue_tokens ADD COLUMN booking_ref VARCHAR(20) NULL");
                @$pdo->exec("ALTER TABLE queue_tokens ADD COLUMN booking_type VARCHAR(20) NOT NULL DEFAULT 'Walk-in'");
                @$pdo->exec("ALTER TABLE queue_tokens ADD COLUMN scheduled_time DATETIME NULL");
                @$pdo->exec("ALTER TABLE queue_tokens MODIFY COLUMN token_number VARCHAR(20) NULL");
            }
            $has_slot_idx = $pdo->query("SHOW INDEX FROM queue_tokens WHERE Key_name = 'unique_doctor_slot'")->fetch();
            if (!$has_slot_idx) {
                try {
                    $pdo->exec("ALTER TABLE queue_tokens ADD CONSTRAINT unique_doctor_slot UNIQUE (doctor_id, scheduled_time)");
                } catch (Exception $e_idx) {
                    // Stagger any duplicate scheduled_time rows left from older seeder runs, then retry
                    $dups = $pdo->query("
                        SELECT token_id, scheduled_time FROM queue_tokens
                        WHERE scheduled_time IS NOT NULL
                        ORDER BY doctor_id, scheduled_time, token_id
                    ")->fetchAll();
                    $seen = [];
                    $upd_dup = $pdo->prepare("UPDATE queue_tokens SET scheduled_time = ? WHERE token_id = ?");
                    foreach ($dups as $drow) {
                        $ts = strtotime($drow['scheduled_time']);
                        while (isset($seen[$ts])) {
                            $ts += 15 * 60;
                        }
                        $seen[$ts] = true;
                        $new_dt = date('Y-m-d H:i:s', $ts);
                        if ($new_dt !== $drow['scheduled_time']) {
                            $upd_dup->execute([$new_dt, $drow['token_id']]);
                        }
                    }
                    @$pdo->exec("ALTER TABLE queue_tokens ADD CONSTRAINT unique_doctor_slot UNIQUE (doctor_id, scheduled_time)");
                }
            }

            // One-time repair for known broken hashes from earlier schema.sql versions
            $broken_hashes = [
                'dr.rajesh' => ['$2y$10$0vGh7K5ZMMd6QLbRRbTNjuWzWVtyC8Rpa254L4KiV51gg2kB0AOZ.', '$2y$10$NQTNJxl0gwBMsD.HSEm7COodbtXRvcN7yUp2EiX5zQ3QatqMdWrGy'],
                'dr.ananya' => ['$2y$10$ZiPeUz0W6WlpFa4gNbt1EuxkSZEIFAgjfT2tBkxsP6MwjtwomGxIS', '$2y$10$S5bbYk6QhNmUuHcGT7oXx.NL.mTwistL5WGv.47idBftGOPFlb1Ky'],
                'dr.vikram' => ['$2y$10$58.e66F/pC2zD9W4s/zH5uP1s1uU904XW8y9Q8i2g1h3j4k5l6m7n', '$2y$10$823AFi0gVjx.Iygxuwlm9eG8Vi6bLNY4g7Vj/3oiKHr61PZF/mLji'],
                'dark'      => ['$2y$10$iMZZ6jVlq01nJjIvdnF4o.V4uR8wZ6j30gA9p0x.hM5qU8n7yZ7U6', '$2y$10$Robl1baUw.kgZyzXJNkRL.TvKV/ObycqKL/oYTZcFKfZUaviUXh3S'],
            ];
            $fix_user = $pdo->prepare("UPDATE users SET password_hash = ? WHERE username = ? AND password_hash = ?");
            foreach ($broken_hashes as $uname => [$old_h, $new_h]) {
                $fix_user->execute([$new_h, $uname, $old_h]);
            }
        } catch (Exception $e) {}
    }
    @file_put_contents($init_flag, '1');
}
?>
