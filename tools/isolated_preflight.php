<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    fwrite(STDERR, "Run this preflight from PHP CLI.\n");
    exit(2);
}

echo "PHP CLI: PASS (" . PHP_VERSION . ")\n";
echo "PDO: " . (extension_loaded("PDO") ? "PASS\n" : "BLOCKED\n");
if (!extension_loaded("PDO")) {
    echo "pdo_mysql: NOT CHECKED\nDatabase: NOT CHECKED\n";
    exit(2);
}
echo "pdo_mysql: " . (extension_loaded("pdo_mysql") ? "PASS\n" : "BLOCKED\n");
if (!extension_loaded("pdo_mysql")) {
    echo "Database: NOT CHECKED\n";
    exit(2);
}

$privateRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "private-runtime");
$settingsPathValue = getenv("VELOURA_LOCAL_DB_SETTINGS");
$settingsPath = is_string($settingsPathValue) && $settingsPathValue !== ""
    ? realpath($settingsPathValue)
    : false;
if (!is_string($privateRoot) || !is_string($settingsPath) || !is_file($settingsPath)) {
    echo "Isolated settings: BLOCKED (missing path or file)\nDatabase: NOT CHECKED\n";
    exit(2);
}
$privatePrefix = rtrim($privateRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (!str_starts_with(strtolower($settingsPath), strtolower($privatePrefix))) {
    echo "Isolated settings: BLOCKED (file is outside private-runtime)\nDatabase: NOT CHECKED\n";
    exit(2);
}
$bootstrapPath = realpath($privateRoot . DIRECTORY_SEPARATOR . "database-bootstrap.php");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    echo "Isolated bootstrap: BLOCKED\nDatabase: NOT CHECKED\n";
    exit(2);
}

echo "Isolated settings path: PASS (private file; values hidden)\n";
set_error_handler(static function (int $severity): never {
    throw new ErrorException("Preflight stopped safely.", 0, $severity);
});
try {
    require $bootstrapPath;
    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException("Isolated database connection is unavailable.");
    }
    $databaseName = (string) $pdo->query("SELECT DATABASE()")->fetchColumn();
    if ($databaseName !== "veloura_integration_test") {
        throw new RuntimeException("Unexpected database selected.");
    }
    echo "Database: PASS (veloura_integration_test; read-only check)\n";
} catch (Throwable) {
    echo "Database: BLOCKED (connection or isolation check failed; details hidden)\n";
    exit(2);
} finally {
    restore_error_handler();
}
