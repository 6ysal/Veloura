<?php

// Session limits are measured in seconds and enforced on every application request.
const APP_SESSION_TIMEOUTS = [
    "customer" => ["idle" => 900, "absolute" => 14400],
    "admin" => ["idle" => 120, "absolute" => 7200]
];

const APP_SESSION_EXPIRED_MESSAGE = "Your session has expired due to inactivity. Please sign in again.";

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

    if (array_key_exists("user_id", $_SESSION) && updateAppSessionActivity($_SESSION, time())) {
        destroyAppSession();
        header("Location: " . appSessionExpiredLoginPath());
        exit;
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

function requireActiveAccount(PDO $pdo, string $loginPath): int
{
    $userId = filter_var($_SESSION["user_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$userId || $userId < 1) {
        header("Location: " . $loginPath);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT status, email_verified_at
        FROM users
        WHERE id = :user_id
        LIMIT 1
    ");
    $stmt->execute(["user_id" => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user["status"] !== "active" || $user["email_verified_at"] === null) {
        destroyAppSession();
        header("Location: " . $loginPath);
        exit;
    }

    return (int) $userId;
}
