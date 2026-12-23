<?php

// Session limits are measured in seconds and enforced on every application request.
const APP_SESSION_TIMEOUTS = [
    "customer" => ["idle" => 900, "absolute" => 14400],
    "admin" => ["idle" => 120, "absolute" => 7200]
];

const APP_SESSION_EXPIRED_MESSAGE = "Your session has expired due to inactivity. Please sign in again.";
const APP_SESSION_PERMISSIONS_CHANGED_MESSAGE = "Your account permissions have changed. Please sign in again.";
const APP_SESSION_REVOKED_MESSAGE = "Your session has been revoked. Please sign in again.";
const APP_SESSION_INVALID_MESSAGE = "Your session is no longer valid. Please sign in again.";
const APP_SESSION_ALL_DEVICES_SUCCESS_MESSAGE = "You have been signed out of all devices successfully.";

final class AppSessionStateChangedException extends RuntimeException
{
}

function startAppSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set("session.use_strict_mode", "1");
        ini_set("session.use_only_cookies", "1");
        ini_set("session.use_trans_sid", "0");

        $httpsValue = strtolower((string) ($_SERVER["HTTPS"] ?? ""));
        $isHttps = in_array($httpsValue, ["on", "1", "https"], true);

        session_set_cookie_params([
            "lifetime" => 0,
            "path" => "/",
            "secure" => $isHttps,
            "httponly" => true,
            "samesite" => "Lax"
        ]);

        session_start();
    }

    require_once __DIR__ . '/../app/security/headers.php';
    sendAppSecurityHeaders();

    if (array_key_exists("user_id", $_SESSION)) {
        $sessionRole = $_SESSION["user_role"] ?? null;
        if (!isValidAppSessionRole($sessionRole)) {
            invalidateAppSessionForUnknownReason();
        }

        if (updateAppSessionActivity($_SESSION, time())) {
            destroyAppSession();
            header("Location: " . appSessionExpiredLoginPath());
            exit;
        }
    }

    if (empty($_SESSION["csrf_token"])) {
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
    }
}

/** Return true when an authenticated session is invalid or has reached a timeout. */
function isAppSessionExpired(array $session, int $now): bool
{
    if (!array_key_exists("user_id", $session)) {
        return false;
    }

    $userId = filter_var($session["user_id"], FILTER_VALIDATE_INT);
    $role = $session["user_role"] ?? null;
    $authenticatedAt = $session["authenticated_at"] ?? null;
    $lastActivity = $session["last_activity"] ?? null;

    if (
        $userId === false ||
        $userId < 1 ||
        !is_string($role) ||
        !isset(APP_SESSION_TIMEOUTS[$role]) ||
        !is_int($authenticatedAt) ||
        !is_int($lastActivity) ||
        $authenticatedAt < 1 ||
        $lastActivity < $authenticatedAt ||
        $authenticatedAt > $now ||
        $lastActivity > $now
    ) {
        return true;
    }

    $limits = APP_SESSION_TIMEOUTS[$role];
    return ($now - $lastActivity) >= $limits["idle"]
        || ($now - $authenticatedAt) >= $limits["absolute"];
}

/** Enforce expiration before recording activity; guest sessions are left alone. */
function updateAppSessionActivity(array &$session, int $now): bool
{
    if (!array_key_exists("user_id", $session)) {
        return false;
    }

    if (isAppSessionExpired($session, $now)) {
        return true;
    }

    $session["last_activity"] = $now;
    return false;
}

function isValidAppSessionRole(mixed $role): bool
{
    return is_string($role) && isset(APP_SESSION_TIMEOUTS[$role]);
}

function appSessionRolesMatch(string $databaseRole, mixed $sessionRole): bool
{
    return isValidAppSessionRole($databaseRole)
        && isValidAppSessionRole($sessionRole)
        && hash_equals($databaseRole, $sessionRole);
}

function isAppAccountEligible(mixed $account): bool
{
    return is_array($account)
        && ($account["status"] ?? null) === "active"
        && ($account["email_verified_at"] ?? null) !== null;
}

function requireAppSessionRoleMatch(mixed $databaseRole): void
{
    $sessionRole = $_SESSION["user_role"] ?? null;
    if (!isValidAppSessionRole($databaseRole) || !isValidAppSessionRole($sessionRole)) {
        invalidateAppSessionForUnknownReason();
    }

    if (!hash_equals($databaseRole, $sessionRole)) {
        invalidateAppSessionForPermissionsChange();
    }
}

/** Convert a database session version to a positive integer without coercing invalid values. */
function appSessionVersionValue(mixed $version): ?int
{
    if (is_int($version)) {
        return $version > 0 ? $version : null;
    }

    if (!is_string($version) || !preg_match('/\A[1-9][0-9]*\z/', $version)) {
        return null;
    }

    $validatedVersion = filter_var(
        $version,
        FILTER_VALIDATE_INT,
        ["options" => ["min_range" => 1]]
    );

    return is_int($validatedVersion) ? $validatedVersion : null;
}

function appSessionVersionsMatch(mixed $databaseVersion, mixed $sessionVersion): bool
{
    $currentVersion = appSessionVersionValue($databaseVersion);
    return $currentVersion !== null
        && is_int($sessionVersion)
        && $sessionVersion === $currentVersion;
}

function appCsrfTokenMatches(mixed $submittedToken): bool
{
    $sessionToken = $_SESSION["csrf_token"] ?? null;
    return is_string($submittedToken)
        && is_string($sessionToken)
        && hash_equals($sessionToken, $submittedToken);
}

function requireAppSessionVersionMatch(mixed $databaseVersion): void
{
    if (!appSessionVersionsMatch($databaseVersion, $_SESSION["session_version"] ?? null)) {
        invalidateAppSessionForRevocation();
    }
}

function establishAppAuthenticatedSession(array $user): bool
{
    $userId = filter_var($user["id"] ?? null, FILTER_VALIDATE_INT);
    $role = $user["role"] ?? null;
    $sessionVersion = appSessionVersionValue($user["session_version"] ?? null);
    if (
        $userId === false ||
        $userId < 1 ||
        !isValidAppSessionRole($role) ||
        ($user["status"] ?? null) !== "active" ||
        ($user["email_verified_at"] ?? null) === null ||
        $sessionVersion === null ||
        !is_string($user["full_name"] ?? null) ||
        !is_string($user["email"] ?? null)
    ) {
        return false;
    }

    if (session_status() !== PHP_SESSION_ACTIVE || !session_regenerate_id(true)) {
        return false;
    }

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
    $_SESSION["user_id"] = (int) $userId;
    $_SESSION["user_name"] = $user["full_name"];
    $_SESSION["user_email"] = $user["email"];
    $_SESSION["user_role"] = $role;
    $_SESSION["session_version"] = $sessionVersion;
    $_SESSION["authenticated_at"] = time();
    $_SESSION["last_activity"] = $_SESSION["authenticated_at"];

    return true;
}

/** Increment session_version inside the caller's transaction. */
function revokeAppUserSessions(
    PDO $pdo,
    int $userId,
    ?string $expectedRole = null,
    ?int $expectedVersion = null
): void
{
    if (($expectedRole === null) !== ($expectedVersion === null)) {
        throw new InvalidArgumentException("Both expected account values must be provided together.");
    }

    if ($expectedRole === null) {
        $stmt = $pdo->prepare("UPDATE users SET session_version = session_version + 1 WHERE id = :user_id");
        if ($stmt === false || !$stmt->execute(["user_id" => $userId])) {
            throw new RuntimeException("The account sessions could not be revoked.");
        }
    } else {
        if (!isValidAppSessionRole($expectedRole) || $expectedVersion < 1) {
            throw new InvalidArgumentException("The expected account state is invalid.");
        }

        $stmt = $pdo->prepare("
            UPDATE users
            SET session_version = session_version + 1
            WHERE id = :user_id
              AND role = :expected_role
              AND status = 'active'
              AND email_verified_at IS NOT NULL
              AND session_version = :expected_version
        ");
        if ($stmt === false || !$stmt->execute([
            "user_id" => $userId,
            "expected_role" => $expectedRole,
            "expected_version" => $expectedVersion
        ])) {
            throw new RuntimeException("The account sessions could not be revoked.");
        }
    }

    if ($stmt->rowCount() !== 1) {
        if ($expectedRole !== null) {
            throw new AppSessionStateChangedException("The authenticated account state has changed.");
        }

        throw new RuntimeException("The account sessions could not be revoked.");
    }
}

function recordAppSecurityEvent(PDO $pdo, string $eventType, int $userId): void
{
    if ($userId < 1 || preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $eventType) !== 1) {
        throw new InvalidArgumentException("The security event is invalid.");
    }

    $stmt = $pdo->prepare("
        INSERT INTO security_events (event_type, severity, user_id)
        VALUES (:event_type, 'info', :user_id)
    ");
    if ($stmt === false || !$stmt->execute(["event_type" => $eventType, "user_id" => $userId])) {
        throw new RuntimeException("The security event could not be recorded.");
    }
}

/** Revoke the current account's sessions and record the event atomically. */
function revokeCurrentAppUserSessions(PDO $pdo, int $userId, string $expectedRole, int $expectedVersion): void
{
    if ($pdo->inTransaction()) {
        throw new LogicException("All-device session revocation must own its transaction.");
    }

    if (!$pdo->beginTransaction()) {
        throw new RuntimeException("The session revocation transaction could not be started.");
    }
    try {
        revokeAppUserSessions($pdo, $userId, $expectedRole, $expectedVersion);
        recordAppSecurityEvent($pdo, "logout_all_devices", $userId);
        if (!$pdo->commit()) {
            throw new RuntimeException("The session revocation could not be committed.");
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function invalidateAppSessionForPermissionsChange(): never
{
    redirectAppSessionToLoginWithNotice(APP_SESSION_PERMISSIONS_CHANGED_MESSAGE);
}

function invalidateAppSessionForRevocation(): never
{
    redirectAppSessionToLoginWithNotice(APP_SESSION_REVOKED_MESSAGE);
}

function invalidateAppSessionForUnknownReason(): never
{
    redirectAppSessionToLoginWithNotice(APP_SESSION_INVALID_MESSAGE);
}

function redirectAppSessionToLoginWithNotice(string $message): never
{
    destroyAppSession();
    if (session_status() !== PHP_SESSION_ACTIVE) {
        startAppSession();
    }

    if (!session_regenerate_id(true)) {
        header("Location: " . appSessionLoginPath());
        exit;
    }

    $_SESSION = [
        "csrf_token" => bin2hex(random_bytes(32)),
        "login_notice" => $message
    ];
    header("Location: " . appSessionLoginPath());
    exit;
}

function destroyAppSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), "", [
            "expires" => time() - 42000,
            "path" => $params["path"],
            "domain" => $params["domain"],
            "secure" => $params["secure"],
            "httponly" => $params["httponly"],
            "samesite" => $params["samesite"] ?? "Lax"
        ]);
    }

    session_destroy();
}

function appSessionExpiredLoginPath(): string
{
    $scriptName = str_replace("\\", "/", (string) ($_SERVER["SCRIPT_NAME"] ?? ""));
    return str_contains($scriptName, "/app/auth/")
        ? "login.php?expired=1"
        : "../app/auth/login.php?expired=1";
}

function appSessionLoginPath(): string
{
    $scriptName = str_replace("\\", "/", (string) ($_SERVER["SCRIPT_NAME"] ?? ""));
    return str_contains($scriptName, "/app/auth/")
        ? "login.php"
        : "../app/auth/login.php";
}

function requireActiveAccount(PDO $pdo, string $loginPath): int
{
    $userId = filter_var($_SESSION["user_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$userId || $userId < 1) {
        header("Location: " . $loginPath);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT role, status, email_verified_at, session_version
            FROM users
            WHERE id = :user_id
            LIMIT 1
        ");
        $stmt->execute(["user_id" => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        invalidateAppSessionForUnknownReason();
    }

    if (!isAppAccountEligible($user)) {
        destroyAppSession();
        header("Location: " . $loginPath);
        exit;
    }

    requireAppSessionRoleMatch($user["role"] ?? null);
    requireAppSessionVersionMatch($user["session_version"] ?? null);

    return (int) $userId;
}
