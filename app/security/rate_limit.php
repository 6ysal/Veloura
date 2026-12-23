<?php
declare(strict_types=1);

const APP_RATE_LIMIT_POLICIES = [
    "login_account" => ["limit" => 5, "window" => 900],
    "login_ip" => ["limit" => 30, "window" => 900],
    "register_ip" => ["limit" => 10, "window" => 3600],
    "register_email" => ["limit" => 3, "window" => 3600],
    "resend_ip" => ["limit" => 10, "window" => 3600],
    "resend_email" => ["limit" => 3, "window" => 3600],
    "verify_ip" => ["limit" => 30, "window" => 900]
];

/**
 * Count requests in a fixed window using opaque, server-side bucket identifiers.
 * The caller should hash sensitive identifiers before they are passed here.
 */
function appRateLimitBucket(string $scope, string $identifier): string
{
    if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $scope) !== 1 || $identifier === '') {
        throw new InvalidArgumentException("The rate limit bucket is invalid.");
    }

    return hash("sha256", $scope . "\0" . $identifier);
}

function appRateLimitExceeded(PDO $pdo, string $scope, string $identifier, int $limit, int $windowSeconds): bool
{
    appValidateRateLimit($limit, $windowSeconds);
    $stmt = $pdo->prepare("SELECT hits >= :limit AND window_start > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :window SECOND) FROM rate_limits WHERE bucket = :bucket");
    $stmt->bindValue(":limit", $limit, PDO::PARAM_INT);
    $stmt->bindValue(":window", $windowSeconds, PDO::PARAM_INT);
    $stmt->bindValue(":bucket", appRateLimitBucket($scope, $identifier));
    if (!$stmt->execute()) {
        throw new RuntimeException("Rate limit lookup failed.");
    }
    return (bool) $stmt->fetchColumn();
}

function appRateLimitHit(PDO $pdo, string $scope, string $identifier, int $limit, int $windowSeconds): bool
{
    appValidateRateLimit($limit, $windowSeconds);
    $bucket = appRateLimitBucket($scope, $identifier);
    $stmt = $pdo->prepare("INSERT INTO rate_limits (bucket, hits, window_start) VALUES (:bucket, 1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE hits = IF(window_start <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :window_reset SECOND), 1, LEAST(hits + 1, :cap)), window_start = IF(window_start <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :window_start SECOND) OR hits = :threshold, UTC_TIMESTAMP(), window_start)");
    $stmt->bindValue(":bucket", $bucket);
    $stmt->bindValue(":window_reset", $windowSeconds, PDO::PARAM_INT);
    $stmt->bindValue(":cap", $limit + 1, PDO::PARAM_INT);
    $stmt->bindValue(":window_start", $windowSeconds, PDO::PARAM_INT);
    $stmt->bindValue(":threshold", $limit, PDO::PARAM_INT);
    if (!$stmt->execute()) {
        throw new RuntimeException("Rate limit update failed.");
    }

    $check = $pdo->prepare("SELECT hits > :limit FROM rate_limits WHERE bucket = :bucket");
    $check->bindValue(":limit", $limit, PDO::PARAM_INT);
    $check->bindValue(":bucket", $bucket);
    if (!$check->execute()) {
        throw new RuntimeException("Rate limit status could not be checked.");
    }

    return (bool) $check->fetchColumn();
}

function appRateLimitReset(PDO $pdo, string $scope, string $identifier): void
{
    $stmt = $pdo->prepare("DELETE FROM rate_limits WHERE bucket = :bucket");
    if (!$stmt->execute(["bucket" => appRateLimitBucket($scope, $identifier)])) {
        throw new RuntimeException("Rate limit reset failed.");
    }
}

function appRateLimitHitByPolicy(PDO $pdo, string $scope, string $identifier): bool
{
    $policy = appRateLimitPolicy($scope);
    return appRateLimitHit($pdo, $scope, $identifier, $policy["limit"], $policy["window"]);
}

function appRateLimitExceededByPolicy(PDO $pdo, string $scope, string $identifier): bool
{
    $policy = appRateLimitPolicy($scope);
    return appRateLimitExceeded($pdo, $scope, $identifier, $policy["limit"], $policy["window"]);
}

function appRateLimitPolicy(string $scope): array
{
    if (!isset(APP_RATE_LIMIT_POLICIES[$scope])) {
        throw new InvalidArgumentException("The rate limit policy is not configured.");
    }

    return APP_RATE_LIMIT_POLICIES[$scope];
}

function appValidateRateLimit(int $limit, int $windowSeconds): void
{
    if ($limit < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException("Rate limit values must be positive.");
    }
}

function appRateLimitClientAddress(): string
{
    $address = $_SERVER["REMOTE_ADDR"] ?? "unknown";
    return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) ? $address : "unknown";
}
