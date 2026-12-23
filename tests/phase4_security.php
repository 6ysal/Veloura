<?php
declare(strict_types=1);

try {
    $testBootstrap = getenv("VELOURA_PHASE4_TEST_BOOTSTRAP");
    if (!is_string($testBootstrap) || !is_file($testBootstrap)) {
        throw new RuntimeException("The isolated test bootstrap is unavailable.");
    }
    require $testBootstrap;
} catch (Throwable) {
    fwrite(STDERR, "SKIP isolated MySQL checks: the disposable database is unavailable.\n");
    exit(2);
}
require __DIR__ . '/../app/security/rate_limit.php';
require __DIR__ . '/../app/security/events.php';

$checks = 0;
$synthetic = "phase4-test-" . bin2hex(random_bytes(12));
$bucket = appRateLimitBucket("test", $synthetic);
$passed = false;
function phase4Assert(bool $condition, string $label, int &$checks): void
{
    if (!$condition) {
        throw new RuntimeException("FAIL " . $label);
    }
    $checks++;
    echo "PASS " . $label . PHP_EOL;
}

try {
    phase4Assert(strlen($bucket) === 64 && ctype_xdigit($bucket), "Rate limit identifiers are opaque SHA-256 buckets", $checks);
    phase4Assert(appRateLimitBucket("test", $synthetic) === $bucket, "Rate limit bucket is deterministic", $checks);

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        phase4Assert(!appRateLimitHit($pdo, "test", $synthetic, 5, 900), "Account threshold remains open at attempt " . $attempt, $checks);
    }
    phase4Assert(!appRateLimitHit($pdo, "test", $synthetic, 5, 900), "The fifth request is still allowed by the configured limit", $checks);
    phase4Assert(appRateLimitExceeded($pdo, "test", $synthetic, 5, 900), "Requests are blocked while the account window is active", $checks);
    phase4Assert(appRateLimitHit($pdo, "test", $synthetic, 5, 900), "The request beyond the configured limit is blocked", $checks);

    $stmt = $pdo->prepare("UPDATE rate_limits SET window_start = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 901 SECOND) WHERE bucket = :bucket");
    $stmt->execute(["bucket" => $bucket]);
    phase4Assert(!appRateLimitExceeded($pdo, "test", $synthetic, 5, 900), "Expired fixed window no longer blocks the account", $checks);
    phase4Assert(!appRateLimitHit($pdo, "test", $synthetic, 5, 900), "First request starts a fresh window", $checks);
    appRateLimitReset($pdo, "test", $synthetic);
    phase4Assert(!appRateLimitExceeded($pdo, "test", $synthetic, 5, 900), "Successful sign-in clears the synthetic account limit", $checks);

    $pdo->beginTransaction();
    recordAppSecurityEventSafely($pdo, "phase4_test_event", null, "info");
    phase4Assert((int) $pdo->query("SELECT COUNT(*) FROM security_events WHERE event_type = 'phase4_test_event'")->fetchColumn() > 0, "Security event inserts through the shared writer", $checks);
    $pdo->rollBack();
    phase4Assert((int) $pdo->query("SELECT COUNT(*) FROM security_events WHERE event_type = 'phase4_test_event'")->fetchColumn() === 0, "Synthetic security event is removed by test rollback", $checks);

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    phase4Assert(!appRateLimitHit($pdo, "test", $synthetic, 5, 900), "Rate limit SQL supports PDO silent mode", $checks);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $passed = true;
} finally {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->prepare("DELETE FROM rate_limits WHERE bucket = :bucket")->execute(["bucket" => $bucket]);
}

if ($passed) {
    echo "RESULT " . $checks . "/" . $checks . PHP_EOL;
}
