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

$requiredTables = ["session_version", "security_events"];
$foundationCheck = $pdo->prepare("
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND ((TABLE_NAME = 'users' AND COLUMN_NAME = 'session_version')
        OR (TABLE_NAME = 'security_events' AND COLUMN_NAME = 'event_type'))
");
$foundationCheck->execute();
if ((int) $foundationCheck->fetchColumn() !== count($requiredTables)) {
    fwrite(STDERR, "The isolated database is missing required security foundation objects.\n");
    exit(2);
}

$results = [];
$assert = static function (bool $condition, string $name) use (&$results): void {
    $results[] = [$condition, $name];
};

$_SESSION = ["csrf_token" => "phase32-test-csrf"];
$assert(appCsrfTokenMatches("phase32-test-csrf"), "Valid CSRF token is accepted");
$assert(!appCsrfTokenMatches("incorrect-token"), "Invalid CSRF token is rejected");
$assert(!appCsrfTokenMatches(["not", "a", "token"]), "Non-string CSRF token is rejected");
unset($_SESSION["csrf_token"]);
$assert(!appCsrfTokenMatches("phase32-test-csrf"), "Missing server-side CSRF token is rejected");

$profileSource = file_get_contents(__DIR__ . "/../public/profile.php");
$assert(
    is_string($profileSource)
        && strpos($profileSource, 'if ($_SERVER["REQUEST_METHOD"] === "POST")') !== false
        && strpos($profileSource, '$action === "sign_out_all_devices"') !== false,
    "Profile action is gated by POST and the fixed action name"
);
$assert(
    is_string($profileSource)
        && strpos($profileSource, '$userId = requireActiveAccount($pdo,') < strpos($profileSource, '$action === "sign_out_all_devices"'),
    "Account eligibility is checked before the profile action"
);
$assert(
    is_string($profileSource)
        && strpos($profileSource, 'catch (AppSessionStateChangedException)') !== false
        && strpos($profileSource, 'invalidateAppSessionForUnknownReason();') !== false,
    "A concurrent state change uses the neutral invalid-session notice"
);
$assert(
    is_string($profileSource) && strpos($profileSource, '$_POST["user_id"]') === false,
    "The target account is not selected by client input"
);
$assert(
    is_string($profileSource)
        && strpos($profileSource, '<dialog') !== false
        && strpos($profileSource, 'aria-labelledby="sign-out-all-devices-title"') !== false
        && strpos($profileSource, 'aria-describedby="sign-out-all-devices-description"') !== false,
    "Confirmation dialog has accessible title and description"
);
$assert(
    is_string($profileSource)
        && strpos($profileSource, 'Cancel</button>') !== false
        && strpos($profileSource, '>Sign Out</button>') !== false
        && !preg_match('/\son(?:click|submit|keydown)\s*=/i', $profileSource),
    "Confirmation actions use buttons without inline event handlers"
);

$sessionSource = file_get_contents(__DIR__ . "/../config/session.php");
$loginSource = file_get_contents(__DIR__ . "/../app/auth/login.php");
$stylesSource = file_get_contents(__DIR__ . "/../public/assets/css/style.css");
$scriptSource = file_get_contents(__DIR__ . "/../public/assets/js/session-security.js");
$roleGuardStart = is_string($sessionSource) ? strpos($sessionSource, "function requireAppSessionRoleMatch") : false;
$versionGuardStart = is_string($sessionSource) ? strpos($sessionSource, "function requireAppSessionVersionMatch") : false;
$roleGuard = $roleGuardStart !== false && $versionGuardStart !== false
    ? substr($sessionSource, $roleGuardStart, $versionGuardStart - $roleGuardStart)
    : "";
$versionGuardEnd = is_string($sessionSource) && $versionGuardStart !== false
    ? strpos($sessionSource, "function establishAppAuthenticatedSession", $versionGuardStart)
    : false;
$versionGuard = $versionGuardStart !== false && $versionGuardEnd !== false
    ? substr($sessionSource, $versionGuardStart, $versionGuardEnd - $versionGuardStart)
    : "";
$assert(
    strpos($roleGuard, 'invalidateAppSessionForPermissionsChange();') !== false
        && strpos($versionGuard, 'invalidateAppSessionForRevocation();') !== false,
    "A confirmed role mismatch and a session-version revocation use distinct outcomes"
);
$assert(
    is_string($loginSource)
        && strpos($loginSource, '$_SESSION["login_notice"]') !== false
        && strpos($loginSource, 'APP_SESSION_REVOKED_MESSAGE') !== false
        && strpos($loginSource, 'APP_SESSION_INVALID_MESSAGE') !== false
        && strpos($loginSource, '$_GET["permissions_changed"]') === false,
    "Login consumes trusted server-side invalidation notices"
);
$assert(
    is_string($sessionSource)
        && strpos($sessionSource, 'APP_SESSION_INVALID_MESSAGE') !== false
        && strpos($sessionSource, 'function invalidateAppSessionForUnknownReason') !== false,
    "Unclassified invalid sessions receive a neutral message"
);
$assert(
    is_string($profileSource)
        && strpos($profileSource, 'redirectAppSessionToLoginWithNotice(APP_SESSION_ALL_DEVICES_SUCCESS_MESSAGE)') !== false,
    "Successful logout-all uses the shared fresh-session notice flow"
);
$assert(
    is_string($stylesSource)
        && strpos($stylesSource, 'position: fixed;') !== false
        && strpos($stylesSource, 'inset: 0;') !== false
        && strpos($stylesSource, 'margin: auto;') !== false
        && strpos($stylesSource, 'calc(100vw - 32px)') !== false
        && strpos($stylesSource, 'max-height: calc(100vh - 32px);') !== false,
    "Confirmation dialog is explicitly centered and viewport-bounded"
);
$assert(
    is_string($scriptSource)
        && strpos($scriptSource, 'signOutDialog.showModal()') !== false
        && strpos($scriptSource, 'signOutDialog.close()') !== false
        && strpos($scriptSource, 'signOutCancel.focus()') !== false
        && strpos($scriptSource, 'signOutForm.querySelector("button[type=\'submit\']")?.focus()') !== false,
    "Native modal behavior, safe initial focus and focus restoration are preserved"
);

$suffix = bin2hex(random_bytes(8));
$emails = [
    "phase32-admin-" . $suffix . "@example.test",
    "phase32-user-" . $suffix . "@example.test",
    "phase32-independent-" . $suffix . "@example.test"
];
$ids = ["admin" => null, "user" => null, "independent" => null];
$emailByKey = array_combine(array_keys($ids), $emails);
$couponId = null;

try {
    $insertUser = $pdo->prepare("
        INSERT INTO users (full_name, email, email_verified_at, password_hash, role, status)
        VALUES (:full_name, :email, UTC_TIMESTAMP(), 'synthetic-test-value', :role, 'active')
    ");
    foreach (["admin" => "admin", "user" => "customer", "independent" => "customer"] as $key => $role) {
        $insertUser->execute([
            "full_name" => "Synthetic Phase 3.2 " . ucfirst($key),
            "email" => $emailByKey[$key],
            "role" => $role
        ]);
        $ids[$key] = (int) $pdo->lastInsertId();
    }

    $versionFor = static function (int $userId) use ($pdo): int {
        $stmt = $pdo->prepare("SELECT session_version FROM users WHERE id = :id");
        $stmt->execute(["id" => $userId]);
        $version = appSessionVersionValue($stmt->fetchColumn());
        if ($version === null) {
            throw new RuntimeException("A synthetic account has an invalid session version.");
        }
        return $version;
    };

    $initialVersion = $versionFor($ids["user"]);
    $otherAccountVersion = $versionFor($ids["independent"]);
    $assert($initialVersion === 1, "Synthetic account begins at version one");
    $assert($otherAccountVersion === 1, "Independent synthetic account begins at version one");

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $loginQuery = $pdo->prepare("SELECT id, full_name, email, role, status, email_verified_at, session_version FROM users WHERE id = :id");
    $loginQuery->execute(["id" => $ids["user"]]);
    $authenticatedUser = $loginQuery->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(establishAppAuthenticatedSession($authenticatedUser), "Synthetic current-device session is established");
    $currentSession = $_SESSION["session_version"];
    $otherSession = $currentSession;

    revokeCurrentAppUserSessions($pdo, $ids["user"], "customer", $currentSession);
    $versionAfterLogoutAll = $versionFor($ids["user"]);
    $assert($versionAfterLogoutAll === $initialVersion + 1, "Logout All increments the current account version once");
    $assert(!appSessionVersionsMatch($versionAfterLogoutAll, $currentSession), "Current session version becomes invalid");
    $assert(!appSessionVersionsMatch($versionAfterLogoutAll, $otherSession), "Other previously issued session becomes invalid");
    $assert($versionFor($ids["independent"]) === $otherAccountVersion, "Independent account version remains unchanged");

    $eventQuery = $pdo->prepare("
        SELECT COUNT(*)
        FROM security_events
        WHERE user_id = :user_id AND event_type = 'logout_all_devices'
    ");
    $eventQuery->execute(["user_id" => $ids["user"]]);
    $assert((int) $eventQuery->fetchColumn() === 1, "Successful logout records one security event");
    $eventPrivacyQuery = $pdo->prepare("
        SELECT COUNT(*)
        FROM security_events
        WHERE user_id = :user_id AND event_type = 'logout_all_devices'
          AND details IS NULL AND ip_address IS NULL AND user_agent IS NULL
    ");
    $eventPrivacyQuery->execute(["user_id" => $ids["user"]]);
    $assert((int) $eventPrivacyQuery->fetchColumn() === 1, "Security event stores no unnecessary request details");

    destroyAppSession();
    $assert($_SESSION === [], "Current server-side session is destroyed after revocation");

    $loginQuery->execute(["id" => $ids["user"]]);
    $freshLoginUser = $loginQuery->fetch(PDO::FETCH_ASSOC) ?: [];
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $assert(establishAppAuthenticatedSession($freshLoginUser), "Fresh login after revocation succeeds");
    $assert($_SESSION["session_version"] === $versionAfterLogoutAll, "Fresh login receives the latest version");

    $duplicateRejected = false;
    try {
        revokeCurrentAppUserSessions($pdo, $ids["user"], "customer", $currentSession);
    } catch (AppSessionStateChangedException) {
        $duplicateRejected = true;
    }
    $eventQuery->execute(["user_id" => $ids["user"]]);
    $assert($duplicateRejected, "Duplicate submission with a stale version is rejected");
    $assert($versionFor($ids["user"]) === $versionAfterLogoutAll, "Duplicate submission does not increment again");
    $assert((int) $eventQuery->fetchColumn() === 1, "Duplicate submission does not duplicate the event");

    $eventFailureRolledBack = false;
    $pdo->beginTransaction();
    try {
        revokeAppUserSessions($pdo, $ids["user"], "customer", $versionAfterLogoutAll);
        recordAppSecurityEvent($pdo, "logout_all_devices", PHP_INT_MAX);
        $pdo->commit();
    } catch (PDOException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $eventFailureRolledBack = true;
    }
    $eventQuery->execute(["user_id" => $ids["user"]]);
    $assert($eventFailureRolledBack, "Security event failure is detected");
    $assert($versionFor($ids["user"]) === $versionAfterLogoutAll, "Security event failure rolls back version increment");
    $assert((int) $eventQuery->fetchColumn() === 1, "Security event failure creates no partial event");

    $staleRoleRejected = false;
    try {
        revokeCurrentAppUserSessions($pdo, $ids["user"], "admin", $versionAfterLogoutAll);
    } catch (AppSessionStateChangedException) {
        $staleRoleRejected = true;
    }
    $assert($staleRoleRejected, "Concurrent role change is detected atomically");
    $assert($versionFor($ids["user"]) === $versionAfterLogoutAll, "Role mismatch does not change the version");

    $adminVersion = $versionFor($ids["admin"]);
    revokeCurrentAppUserSessions($pdo, $ids["admin"], "admin", $adminVersion);
    $assert($versionFor($ids["admin"]) === $adminVersion + 1, "Administrator can revoke their own sessions");

    $adminEventCount = $pdo->prepare("
        SELECT COUNT(*) FROM security_events
        WHERE user_id = :user_id AND event_type = 'logout_all_devices'
    ");
    $adminEventCount->execute(["user_id" => $ids["admin"]]);
    $assert((int) $adminEventCount->fetchColumn() === 1, "Administrator revocation records one event");

    $couponCode = "PHASE32" . strtoupper($suffix);
    $couponInsert = $pdo->prepare("
        INSERT INTO coupons (code, discount_type, discount_value, min_order_amount, max_uses, used_count, status)
        VALUES (:code, 'percent', 10.00, 0.00, 1, 0, 'active')
    ");
    $couponInsert->execute(["code" => $couponCode]);
    $couponId = (int) $pdo->lastInsertId();
    $_POST = ["coupon_id" => (string) $couponId];
    adminDeleteCoupon($pdo, $ids["admin"]);
    $couponState = $pdo->prepare("SELECT status, used_count, max_uses FROM coupons WHERE id = :id");
    $couponState->execute(["id" => $couponId]);
    $archivedCoupon = $couponState->fetch(PDO::FETCH_ASSOC) ?: [];
    $archiveAudit = $pdo->prepare("
        SELECT COUNT(*) FROM admin_audit_logs
        WHERE admin_user_id = :admin_id AND entity_type = 'coupon' AND entity_id = :coupon_id AND action = 'archive_coupon'
    ");
    $archiveAudit->execute(["admin_id" => $ids["admin"], "coupon_id" => $couponId]);
    $assert(
        ($archivedCoupon["status"] ?? null) === "inactive"
            && (int) ($archivedCoupon["used_count"] ?? -1) === 0
            && (int) ($archivedCoupon["max_uses"] ?? 0) === 1,
        "Existing coupon archive behavior remains intact"
    );
    $assert((int) $archiveAudit->fetchColumn() === 1, "Coupon archive audit remains atomic and singular");
} catch (Throwable $exception) {
    $results[] = [false, "Unexpected test exception: " . get_class($exception)];
} finally {
    $_POST = [];
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        destroyAppSession();
    }

    if ($ids["admin"] !== null) {
        $deleteEvents = $pdo->prepare("DELETE FROM security_events WHERE user_id IN (:admin_id, :user_id, :independent_id)");
        $deleteEvents->execute([
            "admin_id" => $ids["admin"],
            "user_id" => $ids["user"] ?? 0,
            "independent_id" => $ids["independent"] ?? 0
        ]);

        if ($ids["user"] !== null) {
            $deleteAudit = $pdo->prepare("
                DELETE FROM admin_audit_logs
                WHERE admin_user_id = :admin_id
                  AND ((entity_type = 'user' AND entity_id = :user_id)
                    OR (entity_type = 'coupon' AND entity_id = :coupon_id))
            ");
            $deleteAudit->execute([
                "admin_id" => $ids["admin"],
                "user_id" => $ids["user"],
                "coupon_id" => $couponId ?? 0
            ]);
        }

        if ($couponId !== null) {
            $deleteCoupon = $pdo->prepare("DELETE FROM coupons WHERE id = :id");
            $deleteCoupon->execute(["id" => $couponId]);
        }

        foreach (["user", "independent", "admin"] as $key) {
            if ($ids[$key] !== null) {
                $deleteUser = $pdo->prepare("DELETE FROM users WHERE id = :id");
                $deleteUser->execute(["id" => $ids[$key]]);
            }
        }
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
