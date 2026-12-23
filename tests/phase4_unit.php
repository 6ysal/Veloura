<?php
declare(strict_types=1);

require __DIR__ . '/../app/security/rate_limit.php';
require __DIR__ . '/../config/mailer.php';

$checks = 0;
function assertPhase4Unit(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
    echo "PASS " . $message . PHP_EOL;
}

$first = appRateLimitBucket("login_account", "synthetic@example.test");
assertPhase4Unit(strlen($first) === 64 && ctype_xdigit($first), "bucket uses a SHA-256 identifier");
assertPhase4Unit($first === appRateLimitBucket("login_account", "synthetic@example.test"), "same scope and key map to the same bucket");
assertPhase4Unit($first !== appRateLimitBucket("resend_email", "synthetic@example.test"), "separate features use independent buckets");
assertPhase4Unit($first !== appRateLimitBucket("login_account", "another@example.test"), "different accounts map to different buckets");

foreach ([["bad-scope", "key"], ["login_account", ""]] as [$scope, $identifier]) {
    try {
        appRateLimitBucket($scope, $identifier);
        assertPhase4Unit(false, "invalid bucket input is rejected");
    } catch (InvalidArgumentException) {
        assertPhase4Unit(true, "invalid bucket input is rejected");
    }
}

try {
    appValidateRateLimit(0, 900);
    assertPhase4Unit(false, "invalid threshold is rejected");
} catch (InvalidArgumentException) {
    assertPhase4Unit(true, "invalid threshold is rejected");
}

$previousMailFlag = getenv("VELOURA_DISABLE_EMAIL_DELIVERY");
putenv("VELOURA_DISABLE_EMAIL_DELIVERY=1");
try {
    sendAppEmail("synthetic@example.test", "Test", "", "");
    assertPhase4Unit(false, "disabled test mail cannot be sent");
} catch (RuntimeException $exception) {
    assertPhase4Unit($exception->getMessage() === "Email delivery is disabled in this environment.", "disabled test mail cannot be sent");
} finally {
    if ($previousMailFlag === false) {
        putenv("VELOURA_DISABLE_EMAIL_DELIVERY");
    } else {
        putenv("VELOURA_DISABLE_EMAIL_DELIVERY=" . $previousMailFlag);
    }
}

echo "RESULT " . $checks . "/" . $checks . PHP_EOL;
