<?php
declare(strict_types=1);

$bootstrapPath = getenv("VELOURA_PHASE5_TEST_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    exit(2);
}
require $bootstrapPath;
if ((string) $pdo->query("SELECT DATABASE()")->fetchColumn() !== "veloura_integration_test") {
    exit(3);
}
require_once __DIR__ . "/../app/coupons.php";
require_once __DIR__ . "/../app/orders.php";

$action = $argv[1] ?? "";
try {
    if ($action === "coupon") {
        $couponCode = $argv[2] ?? "";
        $userId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
        $orderId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($couponCode) || !$userId || !$orderId) {
            exit(4);
        }

        $userStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id");
        $userStmt->execute(["id" => $userId]);
        $email = $userStmt->fetchColumn();
        if (!is_string($email)) {
            exit(5);
        }

        $pdo->beginTransaction();
        findEligibleCoupon($pdo, $couponCode, $userId, $email, 1000, true);
        $couponStmt = $pdo->prepare("
            UPDATE coupons
            SET used_count = used_count + 1
            WHERE code = :code AND status = 'active'
              AND (max_uses IS NULL OR used_count < max_uses)
        ");
        $couponStmt->execute(["code" => $couponCode]);
        if ($couponStmt->rowCount() !== 1) {
            throw new DomainException("Coupon limit reached.");
        }
        $redemption = $pdo->prepare("
            INSERT INTO coupon_redemptions (coupon_id, user_id, order_id)
            SELECT id, :user_id, :order_id FROM coupons WHERE code = :code
        ");
        $redemption->execute([
            "user_id" => $userId,
            "order_id" => $orderId,
            "code" => $couponCode
        ]);
        $pdo->commit();
        echo "REDEEMED";
    } elseif ($action === "cancel") {
        $orderId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
        $userId = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
        if (!$orderId || !$userId) {
            exit(6);
        }
        $pdo->beginTransaction();
        cancelAppOrderWithinTransaction($pdo, $orderId, $userId, "customer");
        $pdo->commit();
        echo "CANCELLED";
    } else {
        exit(7);
    }
} catch (DomainException) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "DENIED";
} catch (Throwable) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    exit(8);
}
