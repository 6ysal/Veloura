<?php
declare(strict_types=1);

$bootstrapPath = getenv("VELOURA_PHASE4_TEST_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    exit(2);
}

try {
    require $bootstrapPath;
    require __DIR__ . "/../app/security/rate_limit.php";
    $key = $argv[1] ?? "";
    if (!is_string($key) || $key === "") {
        exit(2);
    }
    appRateLimitHit($pdo, "concurrency", $key, 100, 900);
} catch (Throwable) {
    exit(1);
}
