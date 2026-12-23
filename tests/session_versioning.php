<?php
declare(strict_types=1);

ob_start();

$bootstrapPath = getenv("VELOURA_TEST_DB_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    fwrite(STDERR, "Set VELOURA_TEST_DB_BOOTSTRAP to the local database bootstrap file.\n");
    exit(2);
}

require $bootstrapPath;
if (!$pdo instanceof PDO || (string) $pdo->query("SELECT DATABASE()")->fetchColumn() !== "veloura_integration_test") {
    fwrite(STDERR, "Refusing to use an unexpected test database.\n");
    exit(2);
}
require __DIR__ . "/../config/session.php";
require __DIR__ . "/../app/admin/helpers.php";
require __DIR__ . "/../app/admin/actions.php";

$tableCheck = $pdo->query("
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'session_version'
");
if ((int) $tableCheck->fetchColumn() !== 1) {
    fwrite(STDERR, "The isolated database does not have the security foundation migration.\n");
    exit(2);
}

$auditForeignKeyCheck = $pdo->query("
    SELECT COUNT(*)
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'admin_audit_logs'
      AND COLUMN_NAME = 'admin_user_id'
      AND REFERENCED_TABLE_NAME = 'users'
");
if ((int) $auditForeignKeyCheck->fetchColumn() !== 1) {
    fwrite(STDERR, "The isolated audit schema cannot support the rollback test.\n");
    exit(2);
}

$results = [];
$assert = static function (bool $condition, string $name) use (&$results): void {
    $results[] = [$condition, $name];
};

$assert(appSessionVersionValue(3) === 3, "Database integer session version is accepted");
$assert(appSessionVersionValue("3") === 3, "Database numeric string session version is normalized");
$assert(appSessionVersionValue(null) === null, "Missing database session version is rejected");
$assert(appSessionVersionValue(0) === null, "Zero database session version is rejected");
$assert(appSessionVersionValue("invalid") === null, "Invalid database session version is rejected");
$assert(appSessionVersionsMatch("3", 3), "Matching session versions preserve access");
$assert(!appSessionVersionsMatch(3, null), "Missing authenticated session version is rejected");
$assert(!appSessionVersionsMatch(3, "3"), "Invalid session version type is rejected");
$assert(!appSessionVersionsMatch(3, 2), "Outdated authenticated session version is rejected");

$customerSession = [
    "user_id" => 1,
    "user_role" => "customer",
    "authenticated_at" => 1000,
    "last_activity" => 1000
];
$adminSession = [
    "user_id" => 2,
    "user_role" => "admin",
    "authenticated_at" => 1000,
    "last_activity" => 1000
];
$assert(!isAppSessionExpired($customerSession, 1899), "Customer idle timeout allows 899 seconds");
$assert(isAppSessionExpired($customerSession, 1900), "Customer idle timeout expires at 900 seconds");
$assert(!isAppSessionExpired($adminSession, 1119), "Administrator idle timeout allows 119 seconds");
$assert(isAppSessionExpired($adminSession, 1120), "Administrator idle timeout expires at 120 seconds");
$customerAbsolute = $customerSession;
$customerAbsolute["last_activity"] = 15400;
$assert(isAppSessionExpired($customerAbsolute, 15400), "Customer absolute lifetime expires at 4 hours");
$adminAbsolute = $adminSession;
$adminAbsolute["last_activity"] = 8200;
$assert(isAppSessionExpired($adminAbsolute, 8200), "Administrator absolute lifetime expires at 2 hours");
$updatedSession = $customerSession;
$assert(!updateAppSessionActivity($updatedSession, 1200), "Normal customer activity is accepted");
$assert($updatedSession["last_activity"] === 1200, "Normal activity updates last_activity");
$assert($updatedSession["authenticated_at"] === 1000, "Normal activity preserves authenticated_at");
$assert(!isAppSessionExpired([], 1200), "Guest session has no authentication timeout");
$assert(isAppSessionExpired(["user_id" => 1], 1200), "Authenticated session without timestamps is rejected");
$assert(isAppAccountEligible(["status" => "active", "email_verified_at" => "verified"]), "Active verified account remains eligible");
$assert(!isAppAccountEligible(["status" => "active", "email_verified_at" => null]), "Unverified account remains ineligible");
$assert(!isAppAccountEligible(["status" => "blocked", "email_verified_at" => "verified"]), "Blocked account remains ineligible");
$assert(appSessionRolesMatch("admin", "admin"), "Current administrator role matches");
$assert(!appSessionRolesMatch("admin", "customer"), "Changed account role does not match");
$assert(!establishAppAuthenticatedSession([
    "id" => 1,
    "full_name" => "Synthetic Unverified User",
    "email" => "unverified@example.test",
    "role" => "customer",
    "status" => "active",
    "email_verified_at" => null,
    "session_version" => 1
]), "Unverified account cannot establish an authenticated session");
$assert(!establishAppAuthenticatedSession([
    "id" => 1,
    "full_name" => "Synthetic Invalid Version User",
    "email" => "invalid-version@example.test",
    "role" => "customer",
    "status" => "active",
    "email_verified_at" => "verified",
    "session_version" => null
]), "Missing version cannot establish an authenticated session");
$assert(!establishAppAuthenticatedSession([
    "id" => 1,
    "full_name" => "Synthetic Invalid Role User",
    "email" => "invalid-role@example.test",
    "role" => "support",
    "status" => "active",
    "email_verified_at" => "verified",
    "session_version" => 1
]), "Unsupported role cannot establish an authenticated session");

$suffix = bin2hex(random_bytes(8));
$adminEmail = "phase31-admin-" . $suffix . "@example.test";
$customerEmail = "phase31-customer-" . $suffix . "@example.test";
$adminId = null;
$customerId = null;

try {
    $insertUser = $pdo->prepare("
        INSERT INTO users (full_name, email, email_verified_at, password_hash, role, status)
        VALUES (:full_name, :email, UTC_TIMESTAMP(), :password_hash, :role, 'active')
    ");
    $insertUser->execute([
        "full_name" => "Synthetic Phase 3.1 Administrator",
        "email" => $adminEmail,
        "password_hash" => "synthetic-test-value",
        "role" => "admin"
    ]);
    $adminId = (int) $pdo->lastInsertId();
    $insertUser->execute([
        "full_name" => "Synthetic Phase 3.1 Customer",
        "email" => $customerEmail,
        "password_hash" => "synthetic-test-value",
        "role" => "customer"
    ]);
    $customerId = (int) $pdo->lastInsertId();

    $versionQuery = $pdo->prepare("SELECT session_version FROM users WHERE id = :id");
    $versionQuery->execute(["id" => $customerId]);
    $initialVersion = appSessionVersionValue($versionQuery->fetchColumn());
    $assert($initialVersion === 1, "Synthetic account starts with default session version");
    $sessionOne = $initialVersion;
    $sessionTwo = $initialVersion;

    $updateCustomer = static function (string $role, string $status) use ($pdo, $adminId, $customerId): void {
        $_POST = [
            "customer_id" => (string) $customerId,
            "role" => $role,
            "status" => $status,
            "store_credit" => "0.00"
        ];
        adminUpdateCustomer($pdo, $adminId);
    };

    $getCustomer = static function () use ($pdo, $customerId): array {
        $stmt = $pdo->prepare("SELECT role, status, session_version, full_name, email, email_verified_at FROM users WHERE id = :id");
        $stmt->execute(["id" => $customerId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    $updateCustomer("admin", "active");
    $account = $getCustomer();
    $versionAfterPromotion = appSessionVersionValue($account["session_version"] ?? null);
    $assert($account["role"] === "admin" && $versionAfterPromotion === 2, "Promotion atomically increments the session version");
    $assert(!appSessionVersionsMatch($versionAfterPromotion, $sessionOne), "First independent session is revoked after promotion");
    $assert(!appSessionVersionsMatch($versionAfterPromotion, $sessionTwo), "Second independent session is revoked after promotion");

    $updateCustomer("customer", "active");
    $account = $getCustomer();
    $assert($account["role"] === "customer" && appSessionVersionValue($account["session_version"] ?? null) === 3, "Demotion increments the session version");
    $assert(!appSessionVersionsMatch($account["session_version"], $sessionOne), "Role restoration still revokes the original session");

    $updateCustomer("customer", "blocked");
    $account = $getCustomer();
    $assert($account["status"] === "blocked" && appSessionVersionValue($account["session_version"] ?? null) === 4, "Deactivation increments the session version");

    $updateCustomer("customer", "active");
    $account = $getCustomer();
    $reactivatedVersion = appSessionVersionValue($account["session_version"] ?? null);
    $assert($account["status"] === "active" && $reactivatedVersion === 5, "Reactivation increments the session version");
    $assert(!appSessionVersionsMatch($reactivatedVersion, $sessionOne), "Reactivation does not restore a revoked session");

    $updateCustomer("customer", "active");
    $account = $getCustomer();
    $assert(appSessionVersionValue($account["session_version"] ?? null) === 5, "Unchanged role and status do not increment the version");

    $oldProfileVersion = appSessionVersionValue($account["session_version"] ?? null);
    $profileUpdate = $pdo->prepare("UPDATE users SET full_name = :full_name WHERE id = :id");
    $profileUpdate->execute(["full_name" => "Synthetic Phase 3.1 Customer Updated", "id" => $customerId]);
    $account = $getCustomer();
    $assert(appSessionVersionValue($account["session_version"] ?? null) === $oldProfileVersion, "Unrelated profile change preserves session version");

    $failedUpdate = false;
    $_POST = [
        "customer_id" => (string) $customerId,
        "role" => "admin",
        "status" => "active",
        "store_credit" => "0.00"
    ];
    try {
        adminUpdateCustomer($pdo, PHP_INT_MAX);
    } catch (PDOException) {
        $failedUpdate = true;
    }
    $account = $getCustomer();
    $assert($failedUpdate, "Audit failure aborts the account update");
    $assert($account["role"] === "customer" && $account["status"] === "active", "Failed account update rolls back role and status");
    $assert(appSessionVersionValue($account["session_version"] ?? null) === 5, "Failed account update rolls back session revocation");

    $auditCount = $pdo->prepare("
        SELECT COUNT(*) FROM admin_audit_logs
        WHERE admin_user_id = :admin_id AND entity_type = 'user' AND entity_id = :customer_id AND action = 'update_customer'
    ");
    $auditCount->execute(["admin_id" => $adminId, "customer_id" => $customerId]);
    $assert((int) $auditCount->fetchColumn() === 5, "Successful role and status changes retain audit records only");

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $loginUserStmt = $pdo->prepare("SELECT id, full_name, email, role, status, email_verified_at, session_version FROM users WHERE id = :id");
    $loginUserStmt->execute(["id" => $customerId]);
    $loginUser = $loginUserStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $previousSessionId = session_id();
    $assert(establishAppAuthenticatedSession($loginUser), "Successful authentication establishes a server-side session");
    $assert(session_id() !== $previousSessionId, "Authentication regenerates the session identifier");
    $assert($_SESSION["session_version"] === 5, "New session stores the latest database version as an integer");
    $assert(appSessionVersionsMatch($loginUser["session_version"], $_SESSION["session_version"]), "New session matches the current database version");
    $assert(requireActiveAccount($pdo, "login.php") === $customerId, "Protected customer account lookup accepts a matching version");

    $adminStmt = $pdo->prepare("SELECT id, full_name, email, role, status, email_verified_at, session_version FROM users WHERE id = :id");
    $adminStmt->execute(["id" => $adminId]);
    $admin = $adminStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    destroyAppSession();
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $assert(establishAppAuthenticatedSession($admin), "Synthetic administrator session is established");
    $authorizedAdmin = adminRequireAccess($pdo);
    $assert((int) $authorizedAdmin["id"] === $adminId, "Protected administrator access accepts a matching version");
    $adminVersionBeforeLogout = appSessionVersionValue($admin["session_version"] ?? null);
    destroyAppSession();
    $versionQuery->execute(["id" => $adminId]);
    $adminVersionAfterLogout = appSessionVersionValue($versionQuery->fetchColumn());
    $assert($adminVersionBeforeLogout === $adminVersionAfterLogout, "Single-device logout does not revoke other sessions");
    $assert($_SESSION === [], "Single-device logout clears the current session data");
} catch (Throwable $exception) {
    $results[] = [false, "Unexpected test exception: " . get_class($exception)];
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($adminId !== null && $customerId !== null) {
        $deleteAudit = $pdo->prepare("
            DELETE FROM admin_audit_logs
            WHERE admin_user_id = :admin_id AND entity_type = 'user' AND entity_id = :customer_id
        ");
        $deleteAudit->execute(["admin_id" => $adminId, "customer_id" => $customerId]);

        $deleteUser = $pdo->prepare("DELETE FROM users WHERE id IN (:customer_id, :admin_id)");
        $deleteUser->execute(["customer_id" => $customerId, "admin_id" => $adminId]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        destroyAppSession();
    }
}

$passed = 0;
foreach ($results as [$condition, $name]) {
    echo ($condition ? "PASS " : "FAIL ") . $name . PHP_EOL;
    if ($condition) {
        $passed++;
    }
}
echo "assertions=" . count($results) . " passed=" . $passed . PHP_EOL;
exit($passed === count($results) ? 0 : 1);
