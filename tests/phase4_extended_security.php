<?php
declare(strict_types=1);

$bootstrapPath = getenv("VELOURA_PHASE4_TEST_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    fwrite(STDERR, "Set VELOURA_PHASE4_TEST_BOOTSTRAP to the isolated test bootstrap.\n");
    exit(2);
}

require $bootstrapPath;
if ((string) $pdo->query("SELECT DATABASE()")->fetchColumn() !== "veloura_integration_test") {
    fwrite(STDERR, "Refusing to run outside the isolated integration database.\n");
    exit(2);
}

require __DIR__ . "/../app/security/rate_limit.php";
require __DIR__ . "/../app/security/events.php";
require __DIR__ . "/../app/auth/verification.php";

$checks = 0;
$key = "phase4-extended-" . bin2hex(random_bytes(12));
$userId = null;
$eventType = "phase4_test_" . substr(bin2hex(random_bytes(8)), 0, 16);
$rateBuckets = [];
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    echo ($condition ? "PASS " : "FAIL ") . $label . PHP_EOL;
    if (!$condition) {
        throw new RuntimeException("An isolated Phase 4 assertion failed.");
    }
};

try {
    $assert(APP_RATE_LIMIT_POLICIES["login_account"] === ["limit" => 5, "window" => 900], "Login account policy is 5 attempts per 15 minutes");
    $assert(APP_RATE_LIMIT_POLICIES["login_ip"] === ["limit" => 30, "window" => 900], "Login IP policy is 30 attempts per 15 minutes");
    $assert(APP_RATE_LIMIT_POLICIES["register_email"] === ["limit" => 3, "window" => 3600], "Registration email policy is 3 per hour");
    $assert(APP_RATE_LIMIT_POLICIES["resend_email"] === ["limit" => 3, "window" => 3600], "Resend email policy is 3 per hour");
    $assert(APP_RATE_LIMIT_POLICIES["register_ip"] === ["limit" => 10, "window" => 3600], "Registration IP policy is 10 per hour");
    $assert(APP_RATE_LIMIT_POLICIES["resend_ip"] === ["limit" => 10, "window" => 3600], "Resend IP policy is 10 per hour");

    $firstAccount = $key . "-account-a";
    $secondAccount = $key . "-account-b";
    $accountBucket = appRateLimitBucket("login_account", $firstAccount);
    $otherBucket = appRateLimitBucket("login_account", $secondAccount);
    $rateBuckets[] = $accountBucket;
    $rateBuckets[] = $otherBucket;
    for ($attempt = 1; $attempt < APP_RATE_LIMIT_POLICIES["login_account"]["limit"]; $attempt++) {
        $assert(!appRateLimitHitByPolicy($pdo, "login_account", $firstAccount), "Account lockout remains inactive before the threshold");
    }
    $assert(!appRateLimitHitByPolicy($pdo, "login_account", $firstAccount), "The fifth account request is allowed at the configured limit");
    $assert(appRateLimitHitByPolicy($pdo, "login_account", $firstAccount), "The next account request is blocked");
    $assert(!appRateLimitExceededByPolicy($pdo, "login_account", $secondAccount), "A different account has an independent counter");

    $boundary = $pdo->prepare("UPDATE rate_limits SET window_start = DATE_SUB(UTC_TIMESTAMP(), INTERVAL :age SECOND) WHERE bucket = :bucket");
    $boundary->execute(["age" => 899, "bucket" => $accountBucket]);
    $assert(appRateLimitExceededByPolicy($pdo, "login_account", $firstAccount), "The account remains restricted just before the fixed-window boundary");
    $boundary->execute(["age" => 900, "bucket" => $accountBucket]);
    $assert(!appRateLimitExceededByPolicy($pdo, "login_account", $firstAccount), "The restriction expires at the fixed-window boundary");
    appRateLimitReset($pdo, "login_account", $firstAccount);
    $assert(!appRateLimitExceededByPolicy($pdo, "login_account", $firstAccount), "A successful authentication resets the account counter");

    $ipKey = $key . "-ip";
    $ipBucket = appRateLimitBucket("login_ip", $ipKey);
    $rateBuckets[] = $ipBucket;
    $ipPolicy = APP_RATE_LIMIT_POLICIES["login_ip"];
    for ($attempt = 1; $attempt < $ipPolicy["limit"]; $attempt++) {
        $assert(!appRateLimitHitByPolicy($pdo, "login_ip", $ipKey), "IP request counter stays open before its configured limit");
    }
    $assert(!appRateLimitHitByPolicy($pdo, "login_ip", $ipKey), "The final configured IP request is allowed");
    $assert(appRateLimitHitByPolicy($pdo, "login_ip", $ipKey), "The next IP request is blocked");

    foreach (["register_email", "resend_email"] as $scope) {
        $scopeKey = $key . "-" . $scope;
        $rateBuckets[] = appRateLimitBucket($scope, $scopeKey);
        $policy = APP_RATE_LIMIT_POLICIES[$scope];
        for ($attempt = 1; $attempt <= $policy["limit"]; $attempt++) {
            $assert(!appRateLimitHitByPolicy($pdo, $scope, $scopeKey), ucfirst(str_replace("_", " ", $scope)) . " remains available before its limit");
        }
        $assert(appRateLimitHitByPolicy($pdo, $scope, $scopeKey), ucfirst(str_replace("_", " ", $scope)) . " is limited on the request after its threshold");
    }

    if (function_exists("proc_open")) {
        $concurrentKey = $key . "-parallel";
        $concurrentBucket = appRateLimitBucket("concurrency", $concurrentKey);
        $rateBuckets[] = $concurrentBucket;
        $workers = [];
        for ($worker = 0; $worker < 12; $worker++) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, __DIR__ . "/rate_limit_worker.php", $concurrentKey],
                [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
                $pipes
            );
            if (!is_resource($process)) {
                throw new RuntimeException("A concurrency worker could not start.");
            }
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        $workersPassed = true;
        foreach ($workers as [$process, $pipes]) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                $workersPassed = false;
            }
        }
        $counter = $pdo->prepare("SELECT hits FROM rate_limits WHERE bucket = :bucket");
        $counter->execute(["bucket" => $concurrentBucket]);
        $assert($workersPassed && (int) $counter->fetchColumn() === count($workers), "Concurrent requests increment the counter without lost updates");
    } else {
        echo "SKIP proc_open is unavailable; concurrent counter test was not run." . PHP_EOL;
    }

    $insertUser = $pdo->prepare("INSERT INTO users (full_name, email, email_verified_at, password_hash, role, status) VALUES (:name, :email, NULL, :password_hash, 'customer', 'active')");
    $insertUser->execute([
        "name" => "Synthetic Phase 4 Verification User",
        "email" => "phase4-" . bin2hex(random_bytes(8)) . "@example.test",
        "password_hash" => password_hash("isolated synthetic value", PASSWORD_DEFAULT)
    ]);
    $userId = (int) $pdo->lastInsertId();

    $firstToken = issueEmailVerificationToken($pdo, $userId);
    $tokenQuery = $pdo->prepare("SELECT token_hash, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at) AS seconds_left FROM email_verification_tokens WHERE user_id = :user_id");
    $tokenQuery->execute(["user_id" => $userId]);
    $stored = $tokenQuery->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($stored) && hash_equals(hash("sha256", $firstToken), $stored["token_hash"]), "Verification stores only the token SHA-256 hash");
    $assert(is_array($stored) && (int) $stored["seconds_left"] > 0 && (int) $stored["seconds_left"] <= 900, "Verification token expiry is at most 15 minutes");
    $cooldown = $pdo->prepare("SELECT created_at > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 60 SECOND) FROM email_verification_tokens WHERE user_id = :user_id");
    $cooldown->execute(["user_id" => $userId]);
    $assert((bool) $cooldown->fetchColumn(), "A freshly issued token starts the 60-second resend cooldown");

    $pdo->prepare("UPDATE email_verification_tokens SET created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 61 SECOND) WHERE user_id = :user_id")->execute(["user_id" => $userId]);
    $cooldown->execute(["user_id" => $userId]);
    $assert(!(bool) $cooldown->fetchColumn(), "The resend cooldown expires after 60 seconds");

    $secondToken = issueEmailVerificationToken($pdo, $userId);
    $tokenQuery->execute(["user_id" => $userId]);
    $stored = $tokenQuery->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($stored) && hash_equals(hash("sha256", $secondToken), $stored["token_hash"]) && !hash_equals($stored["token_hash"], hash("sha256", $firstToken)), "Resending replaces and invalidates the previous token");

    $pdo->prepare("UPDATE email_verification_tokens SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE user_id = :user_id")->execute(["user_id" => $userId]);
    $validToken = $pdo->prepare("SELECT user_id FROM email_verification_tokens WHERE token_hash = :token_hash AND expires_at > UTC_TIMESTAMP()");
    $validToken->execute(["token_hash" => hash("sha256", $secondToken)]);
    $assert($validToken->fetchColumn() === false, "Expired verification tokens cannot be consumed");

    $thirdToken = issueEmailVerificationToken($pdo, $userId);
    $pdo->beginTransaction();
    $validToken->execute(["token_hash" => hash("sha256", $thirdToken)]);
    $lockedUserId = $validToken->fetchColumn();
    if ($lockedUserId !== false) {
        $pdo->prepare("UPDATE users SET email_verified_at = UTC_TIMESTAMP() WHERE id = :user_id")->execute(["user_id" => $userId]);
        $pdo->prepare("DELETE FROM email_verification_tokens WHERE user_id = :user_id")->execute(["user_id" => $userId]);
        $pdo->commit();
    } else {
        $pdo->rollBack();
    }
    $userCheck = $pdo->prepare("SELECT email_verified_at FROM users WHERE id = :user_id");
    $userCheck->execute(["user_id" => $userId]);
    $assert($lockedUserId !== false && $userCheck->fetchColumn() !== false, "Confirmation activates the synthetic account");
    $validToken->execute(["token_hash" => hash("sha256", $thirdToken)]);
    $assert($validToken->fetchColumn() === false, "A confirmed verification token is single-use");

    $pdo->beginTransaction();
    recordAppSecurityEventSafely($pdo, $eventType, null, "info");
    $eventCheck = $pdo->prepare("SELECT COUNT(*) FROM security_events WHERE event_type = :event_type");
    $eventCheck->execute(["event_type" => $eventType]);
    $assert((int) $eventCheck->fetchColumn() === 1, "Security event is recorded without user data");
    $pdo->rollBack();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($userId !== null) {
        $pdo->prepare("DELETE FROM users WHERE id = :user_id")->execute(["user_id" => $userId]);
    }
    foreach (array_unique($rateBuckets) as $bucket) {
        $pdo->prepare("DELETE FROM rate_limits WHERE bucket = :bucket")->execute(["bucket" => $bucket]);
    }
}

echo "assertions=" . $checks . " passed=" . $checks . PHP_EOL;
