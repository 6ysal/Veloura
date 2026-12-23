<?php
declare(strict_types=1);

$bootstrapPath = getenv("VELOURA_PHASE4_TEST_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    exit(2);
}
require $bootstrapPath;
require __DIR__ . "/../app/security/rate_limit.php";
if ((string) $pdo->query("SELECT DATABASE()")->fetchColumn() !== "veloura_integration_test") {
    exit(2);
}

$action = $argv[1] ?? "";
$pairs = array_slice($argv, 2);
$groupSize = in_array($action, ["check", "seed"], true) ? 3 : 2;
if (!in_array($action, ["check", "expire", "seed", "cleanup"], true) || count($pairs) < $groupSize || count($pairs) % $groupSize !== 0) {
    exit(2);
}

for ($index = 0; $index < count($pairs); $index += $groupSize) {
    $scope = $pairs[$index];
    $key = $pairs[$index + 1];
    if (!isset(APP_RATE_LIMIT_POLICIES[$scope]) || $key === "") {
        exit(2);
    }
    $bucket = appRateLimitBucket($scope, $key);
    if ($action === "cleanup") {
        appRateLimitReset($pdo, $scope, $key);
    } elseif ($action === "expire") {
        $stmt = $pdo->prepare("UPDATE rate_limits SET window_start = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 901 SECOND) WHERE bucket = :bucket");
        $stmt->execute(["bucket" => $bucket]);
    } elseif ($action === "seed") {
        $count = filter_var($pairs[$index + 2] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 4]]);
        if (!is_int($count)) {
            exit(2);
        }
        for ($attempt = 0; $attempt < $count; $attempt++) {
            appRateLimitHitByPolicy($pdo, $scope, $key);
        }
    } else {
        $expected = filter_var($pairs[$index + 2] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 1000]]);
        if (!is_int($expected)) {
            exit(2);
        }
        $stmt = $pdo->prepare("SELECT hits FROM rate_limits WHERE bucket = :bucket");
        $stmt->execute(["bucket" => $bucket]);
        $actual = $stmt->fetchColumn();
        if (($actual === false && $expected !== 0) || ($actual !== false && (int) $actual !== $expected)) {
            exit(1);
        }
    }
}

echo "PASS isolated rate bucket helper" . PHP_EOL;
