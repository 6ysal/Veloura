<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit;
}

const SECURITY_FOUNDATION_TEST_DATABASES = [
    "veloura_integration_test",
    "veloura_fresh_install_test",
    "veloura_partial_migration_test",
];
const SECURITY_FOUNDATION_VERSION = "20261218_security_foundation";

function requestedTestDatabase(): string
{
    $database = SECURITY_FOUNDATION_TEST_DATABASES[0];
    foreach (array_slice($_SERVER["argv"] ?? [], 1) as $argument) {
        if (!str_starts_with($argument, "--database=")) {
            throw new InvalidArgumentException("Only the --database option is supported.");
        }

        $database = substr($argument, strlen("--database="));
    }

    if (!in_array($database, SECURITY_FOUNDATION_TEST_DATABASES, true)) {
        throw new InvalidArgumentException("The requested database is not an approved test database.");
    }

    return $database;
}

function tableEngine(PDO $pdo, string $table): ?string
{
    $stmt = $pdo->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table");
    $stmt->execute(["table" => $table]);
    $engine = $stmt->fetchColumn();

    return $engine === false ? null : (string) $engine;
}

function columnMatches(PDO $pdo, string $table, string $column, string $type, string $nullable, ?string $default): bool
{
    $stmt = $pdo->prepare("
        SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
    ");
    $stmt->execute(["table" => $table, "column" => $column]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false
        && strtolower((string) $row["COLUMN_TYPE"]) === strtolower($type)
        && (string) $row["IS_NULLABLE"] === $nullable
        && ($row["COLUMN_DEFAULT"] === null ? null : (string) $row["COLUMN_DEFAULT"]) === $default;
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
    ");
    $stmt->execute(["table" => $table, "column" => $column]);

    return (int) $stmt->fetchColumn() === 1;
}

function indexMatches(PDO $pdo, string $table, string $index, array $columns): bool
{
    $stmt = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index_name
        ORDER BY SEQ_IN_INDEX
    ");
    $stmt->execute(["table" => $table, "index_name" => $index]);

    return $stmt->fetchAll(PDO::FETCH_COLUMN) === $columns;
}

function columnIsAutoIncrement(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT EXTRA
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
    ");
    $stmt->execute(["table" => $table, "column" => $column]);
    $extra = $stmt->fetchColumn();

    return $extra !== false && stripos((string) $extra, "auto_increment") !== false;
}

function securityEventForeignKeyMatches(PDO $pdo): bool
{
    $stmt = $pdo->prepare("
        SELECT k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r
          ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
         AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         AND r.TABLE_NAME = k.TABLE_NAME
        WHERE k.TABLE_SCHEMA = DATABASE()
          AND k.TABLE_NAME = 'security_events'
          AND k.CONSTRAINT_NAME = 'security_events_user_fk'
          AND k.COLUMN_NAME = 'user_id'
    ");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row !== false
        && $row["REFERENCED_TABLE_NAME"] === "users"
        && $row["REFERENCED_COLUMN_NAME"] === "id"
        && $row["DELETE_RULE"] === "SET NULL";
}

function auditUserForeignKeyExists(PDO $pdo): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'admin_audit_logs'
          AND COLUMN_NAME = 'admin_user_id'
          AND REFERENCED_TABLE_NAME = 'users'
          AND REFERENCED_COLUMN_NAME = 'id'
    ");
    $stmt->execute();

    return (int) $stmt->fetchColumn() === 1;
}

function adminAuditSchemaRecognized(PDO $pdo): bool
{
    if (
        tableEngine($pdo, "admin_audit_logs") !== "InnoDB"
        || !indexMatches($pdo, "admin_audit_logs", "PRIMARY", ["id"])
        || !indexMatches($pdo, "admin_audit_logs", "admin_audit_logs_created_index", ["created_at"])
        || !indexMatches($pdo, "admin_audit_logs", "admin_audit_logs_entity_index", ["entity_type", "entity_id"])
    ) {
        return false;
    }

    $currentSchemaDefinition = columnMatches($pdo, "admin_audit_logs", "id", "bigint unsigned", "NO", null)
        && columnIsAutoIncrement($pdo, "admin_audit_logs", "id")
        && columnMatches($pdo, "admin_audit_logs", "admin_user_id", "bigint unsigned", "NO", null)
        && columnMatches($pdo, "admin_audit_logs", "entity_id", "bigint unsigned", "YES", null)
        && auditUserForeignKeyExists($pdo);

    $historicalMigrationDefinition = columnMatches($pdo, "admin_audit_logs", "id", "int", "NO", null)
        && columnIsAutoIncrement($pdo, "admin_audit_logs", "id")
        && columnMatches($pdo, "admin_audit_logs", "admin_user_id", "int", "NO", null)
        && columnMatches($pdo, "admin_audit_logs", "entity_id", "int", "YES", null)
        && !auditUserForeignKeyExists($pdo);

    return $currentSchemaDefinition || $historicalMigrationDefinition;
}

function report(string $message): void
{
    fwrite(STDOUT, $message . PHP_EOL);
}

try {
    $testDatabase = requestedTestDatabase();
    require __DIR__ . "/../config/database.php";

    if (!isset($pdo, $host, $dbname, $username, $password) || !$pdo instanceof PDO) {
        throw new RuntimeException("Database bootstrap variables are unavailable.");
    }

    $applicationDatabase = (string) $pdo->query("SELECT DATABASE()")->fetchColumn();
    if (in_array($applicationDatabase, SECURITY_FOUNDATION_TEST_DATABASES, true)) {
        throw new RuntimeException("The configured application database is the test database.");
    }

    $testPdo = new PDO(
        "mysql:host=" . $host . ";dbname=" . $testDatabase . ";charset=utf8mb4",
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );

    if ((string) $testPdo->query("SELECT DATABASE()")->fetchColumn() !== $testDatabase) {
        throw new RuntimeException("The test connection selected an unexpected database.");
    }

    $serverVersion = (string) $testPdo->query("SELECT VERSION()")->fetchColumn();
    if (stripos($serverVersion, "mariadb") !== false || !str_starts_with($serverVersion, "8.0.")) {
        throw new RuntimeException("The test database is not on the verified MySQL 8.0 server.");
    }

    $ledgerEngine = tableEngine($testPdo, "schema_migrations");
    $versionExists = false;
    if ($ledgerEngine !== null && columnExists($testPdo, "schema_migrations", "version")) {
        $stmt = $testPdo->prepare("SELECT COUNT(*) FROM schema_migrations WHERE version = :version");
        $stmt->execute(["version" => SECURITY_FOUNDATION_VERSION]);
        $versionExists = (int) $stmt->fetchColumn() === 1;
    }

    $baselineReady = tableEngine($testPdo, "users") === "InnoDB"
        && tableEngine($testPdo, "coupons") === "InnoDB"
        && tableEngine($testPdo, "admin_audit_logs") === "InnoDB";
    if (!$baselineReady) {
        report("baseline_state=INCOMPLETE_OR_INCOMPATIBLE");
        report("migration_state=NOT_SAFE_TO_APPLY");
        exit(1);
    }

    $markers = $ledgerEngine !== null
        || tableEngine($testPdo, "rate_limits") !== null
        || tableEngine($testPdo, "security_events") !== null
        || columnExists($testPdo, "users", "session_version");

    if (!$markers) {
        report("database=" . $testDatabase);
        report("server=" . $serverVersion);
        report("migration_state=NOT_APPLIED");
        exit(0);
    }

    $checks = [
        "schema_migrations InnoDB" => $ledgerEngine === "InnoDB",
        "schema_migrations.version definition" => columnMatches($testPdo, "schema_migrations", "version", "varchar(100)", "NO", null),
        "schema_migrations.applied_at definition" => columnMatches($testPdo, "schema_migrations", "applied_at", "timestamp", "NO", "CURRENT_TIMESTAMP"),
        "schema_migrations primary key" => indexMatches($testPdo, "schema_migrations", "PRIMARY", ["version"]),
        "migration version recorded" => $versionExists,
        "users.session_version definition" => columnMatches($testPdo, "users", "session_version", "int unsigned", "NO", "1"),
        "rate_limits InnoDB" => tableEngine($testPdo, "rate_limits") === "InnoDB",
        "rate_limits.bucket definition" => columnMatches($testPdo, "rate_limits", "bucket", "char(64)", "NO", null),
        "rate_limits.hits definition" => columnMatches($testPdo, "rate_limits", "hits", "int unsigned", "NO", "0"),
        "rate_limits.window_start definition" => columnMatches($testPdo, "rate_limits", "window_start", "datetime", "NO", null),
        "rate_limits primary key" => indexMatches($testPdo, "rate_limits", "PRIMARY", ["bucket"]),
        "rate_limits window index" => indexMatches($testPdo, "rate_limits", "rate_limits_window_idx", ["window_start"]),
        "security_events InnoDB" => tableEngine($testPdo, "security_events") === "InnoDB",
        "security_events.id definition" => columnMatches($testPdo, "security_events", "id", "bigint unsigned", "NO", null),
        "security_events.id auto increment" => columnIsAutoIncrement($testPdo, "security_events", "id"),
        "security_events.event_type definition" => columnMatches($testPdo, "security_events", "event_type", "varchar(60)", "NO", null),
        "security_events.severity definition" => columnMatches($testPdo, "security_events", "severity", "varchar(10)", "NO", "info"),
        "security_events.user_id definition" => columnMatches($testPdo, "security_events", "user_id", "bigint unsigned", "YES", null),
        "security_events.ip_address definition" => columnMatches($testPdo, "security_events", "ip_address", "varchar(45)", "YES", null),
        "security_events.user_agent definition" => columnMatches($testPdo, "security_events", "user_agent", "varchar(255)", "YES", null),
        "security_events.details definition" => columnMatches($testPdo, "security_events", "details", "text", "YES", null),
        "security_events.created_at definition" => columnMatches($testPdo, "security_events", "created_at", "timestamp", "NO", "CURRENT_TIMESTAMP"),
        "security_events primary key" => indexMatches($testPdo, "security_events", "PRIMARY", ["id"]),
        "security_events type index" => indexMatches($testPdo, "security_events", "security_events_type_created_idx", ["event_type", "created_at"]),
        "security_events user index" => indexMatches($testPdo, "security_events", "security_events_user_idx", ["user_id", "created_at"]),
        "security_events user foreign key" => securityEventForeignKeyMatches($testPdo),
        "coupons table preserved" => tableEngine($testPdo, "coupons") === "InnoDB"
            && columnMatches($testPdo, "coupons", "status", "varchar(20)", "NO", "active")
            && columnMatches($testPdo, "coupons", "used_count", "int unsigned", "NO", "0"),
        "admin_audit_logs matches a known baseline definition" => adminAuditSchemaRecognized($testPdo),
    ];

    $failed = [];
    foreach ($checks as $name => $passed) {
        report(($passed ? "PASS " : "FAIL ") . $name);
        if (!$passed) {
            $failed[] = $name;
        }
    }

    report("database=" . $testDatabase);
    report("server=" . $serverVersion);
    report($failed === [] ? "migration_state=APPLIED" : "migration_state=PARTIAL_OR_INCOMPATIBLE");
    exit($failed === [] ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, "Validation failed; connection details and exception text were withheld." . PHP_EOL);
    exit(2);
}
