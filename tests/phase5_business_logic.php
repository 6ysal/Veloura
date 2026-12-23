<?php
declare(strict_types=1);

$bootstrapPath = getenv("VELOURA_PHASE5_TEST_BOOTSTRAP");
if (!is_string($bootstrapPath) || !is_file($bootstrapPath)) {
    fwrite(STDERR, "Set VELOURA_PHASE5_TEST_BOOTSTRAP to the isolated test bootstrap.\n");
    exit(2);
}
require $bootstrapPath;
if (!$pdo instanceof PDO || (string) $pdo->query("SELECT DATABASE()")->fetchColumn() !== "veloura_integration_test") {
    fwrite(STDERR, "Refusing to run outside the isolated integration database.\n");
    exit(2);
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once __DIR__ . "/../app/coupons.php";
require_once __DIR__ . "/../app/newsletter.php";
require_once __DIR__ . "/../app/orders.php";
require_once __DIR__ . "/../app/admin/helpers.php";
require_once __DIR__ . "/../app/admin/actions.php";

$checks = 0;
$suffix = strtoupper(bin2hex(random_bytes(8)));
$ids = ["users" => [], "coupons" => [], "orders" => []];
$newsletterEmail = "phase5-newsletter-" . strtolower($suffix) . "@example.test";
$categoryId = null;
$productId = null;
$customerEmail = "phase5-customer-" . strtolower($suffix) . "@example.test";
$otherEmail = "phase5-other-" . strtolower($suffix) . "@example.test";
$overflowEmail = "phase5-overflow-" . strtolower($suffix) . "@example.test";
$adminEmail = "phase5-admin-" . strtolower($suffix) . "@example.test";

$assert = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException("FAIL " . $label);
    }
    $checks++;
    echo "PASS " . $label . PHP_EOL;
};
$expectDomain = static function (callable $operation, string $label) use ($assert): void {
    try {
        $operation();
        $assert(false, $label);
    } catch (DomainException) {
        $assert(true, $label);
    }
};
$runWorkers = static function (array $commands): array {
    if (!function_exists("proc_open")) {
        throw new RuntimeException("Concurrent test workers are unavailable in this PHP runtime.");
    }
    $processes = [];
    foreach ($commands as $arguments) {
        $pipes = [];
        $process = proc_open(
            array_merge([PHP_BINARY, __DIR__ . "/phase5_worker.php"], $arguments),
            [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
            $pipes,
            null,
            null,
            ["bypass_shell" => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Concurrent test worker could not start.");
        }
        fclose($pipes[0]);
        $processes[] = [$process, $pipes[1], $pipes[2]];
    }

    $results = [];
    foreach ($processes as [$process, $stdout, $stderr]) {
        $result = trim((string) stream_get_contents($stdout));
        stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException("Concurrent test worker failed.");
        }
        $results[] = $result;
    }
    return $results;
};
$insertUser = static function (
    string $email,
    string $role = "customer",
    string $credit = "0.00",
    string $status = "active"
) use ($pdo, &$ids): int {
    $stmt = $pdo->prepare("
        INSERT INTO users (full_name, email, email_verified_at, password_hash, role, status, store_credit)
        VALUES ('Phase 5 synthetic fixture', :email, UTC_TIMESTAMP(), 'synthetic-test-value', :role, :status, :credit)
    ");
    $stmt->execute(["email" => $email, "role" => $role, "status" => $status, "credit" => $credit]);
    $id = (int) $pdo->lastInsertId();
    $ids["users"][] = $id;
    return $id;
};
$insertCoupon = static function (
    string $code,
    float $discount,
    ?int $maxUses = 10,
    ?string $assignedEmail = null,
    string $status = "active",
    ?string $expiresAt = null,
    ?string $startsAt = null
) use ($pdo, &$ids): int {
    $stmt = $pdo->prepare("
        INSERT INTO coupons (
            code, discount_type, discount_value, min_order_amount,
            max_uses, used_count, assigned_email, status, starts_at, expires_at
        ) VALUES (:code, 'percentage', :discount, 0, :max_uses, 0, :assigned_email, :status, :starts_at, :expires_at)
    ");
    $stmt->execute([
        "code" => $code,
        "discount" => $discount,
        "max_uses" => $maxUses,
        "assigned_email" => $assignedEmail,
        "status" => $status,
        "starts_at" => $startsAt,
        "expires_at" => $expiresAt
    ]);
    $id = (int) $pdo->lastInsertId();
    $ids["coupons"][] = $id;
    return $id;
};
$insertOrder = static function (
    int $userId,
    string $orderStatus,
    string $paymentMethod,
    string $paymentStatus,
    string $amount,
    ?int $couponId = null,
    int $quantity = 2
) use ($pdo, &$productId, &$ids): int {
    $stmt = $pdo->prepare("
        INSERT INTO orders (
            user_id, coupon_id, total_amount, discount_amount, shipping_amount,
            final_amount, payment_method, payment_status, order_status,
            shipping_name, shipping_phone, shipping_address
        ) VALUES (
            :user_id, :coupon_id, :total_amount, 0, 0, :final_amount,
            :payment_method, :payment_status, :order_status,
            'Synthetic fixture', '01012345678', 'Synthetic test address'
        )
    ");
    $stmt->execute([
        "user_id" => $userId,
        "coupon_id" => $couponId,
        "total_amount" => $amount,
        "final_amount" => $amount,
        "payment_method" => $paymentMethod,
        "payment_status" => $paymentStatus,
        "order_status" => $orderStatus
    ]);
    $orderId = (int) $pdo->lastInsertId();
    $ids["orders"][] = $orderId;
    $item = $pdo->prepare("
        INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, subtotal)
        VALUES (:order_id, :product_id, 'Synthetic product', 5, :quantity, :subtotal)
    ");
    $item->execute([
        "order_id" => $orderId,
        "product_id" => $productId,
        "quantity" => $quantity,
        "subtotal" => number_format(5 * $quantity, 2, ".", "")
    ]);
    return $orderId;
};

$cleanup = static function () use ($pdo, &$ids, $newsletterEmail, &$categoryId, &$productId): void {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($ids["orders"] !== []) {
        $orderMarks = implode(",", array_fill(0, count($ids["orders"]), "?"));
        $adminAudit = $pdo->prepare("DELETE FROM admin_audit_logs WHERE entity_type = 'order' AND entity_id IN ({$orderMarks})");
        $adminAudit->execute($ids["orders"]);
        $redemptions = $pdo->prepare("DELETE FROM coupon_redemptions WHERE order_id IN ({$orderMarks})");
        $redemptions->execute($ids["orders"]);
        $transactions = $pdo->prepare("DELETE FROM credit_transactions WHERE order_id IN ({$orderMarks})");
        $transactions->execute($ids["orders"]);
        $items = $pdo->prepare("DELETE FROM order_items WHERE order_id IN ({$orderMarks})");
        $items->execute($ids["orders"]);
        $orders = $pdo->prepare("DELETE FROM orders WHERE id IN ({$orderMarks})");
        $orders->execute($ids["orders"]);
    }
    $subscriber = $pdo->prepare("DELETE FROM newsletter_subscribers WHERE email = :email");
    $subscriber->execute(["email" => $newsletterEmail]);
    if ($ids["coupons"] !== []) {
        $marks = implode(",", array_fill(0, count($ids["coupons"]), "?"));
        $redemptions = $pdo->prepare("DELETE FROM coupon_redemptions WHERE coupon_id IN ({$marks})");
        $redemptions->execute($ids["coupons"]);
        $coupons = $pdo->prepare("DELETE FROM coupons WHERE id IN ({$marks})");
        $coupons->execute($ids["coupons"]);
    }
    if ($productId !== null) {
        $deleteProduct = $pdo->prepare("DELETE FROM products WHERE id = :id");
        $deleteProduct->execute(["id" => $productId]);
    }
    if ($categoryId !== null) {
        $deleteCategory = $pdo->prepare("DELETE FROM categories WHERE id = :id");
        $deleteCategory->execute(["id" => $categoryId]);
    }
    if ($ids["users"] !== []) {
        $marks = implode(",", array_fill(0, count($ids["users"]), "?"));
        $creditTransactions = $pdo->prepare("DELETE FROM credit_transactions WHERE user_id IN ({$marks})");
        $creditTransactions->execute($ids["users"]);
        $audit = $pdo->prepare("DELETE FROM admin_audit_logs WHERE admin_user_id IN ({$marks})");
        $audit->execute($ids["users"]);
        $users = $pdo->prepare("DELETE FROM users WHERE id IN ({$marks})");
        $users->execute($ids["users"]);
    }
};

try {
    $customerId = $insertUser($customerEmail, "customer", "80.00");
    $otherId = $insertUser($otherEmail);
    $overflowId = $insertUser($overflowEmail, "customer", "99999999.99");
    $adminId = $insertUser($adminEmail, "admin");
    $blockedId = $insertUser("phase5-blocked-" . strtolower($suffix) . "@example.test", "customer", "0.00", "blocked");
    $creditTestId = $insertUser("phase5-credit-" . strtolower($suffix) . "@example.test", "customer", "50.00");

    $category = $pdo->prepare("INSERT INTO categories (name) VALUES (:name)");
    $category->execute(["name" => "Phase 5 " . $suffix]);
    $categoryId = (int) $pdo->lastInsertId();
    $product = $pdo->prepare("INSERT INTO products (category_id, name, price, stock, status) VALUES (:category_id, :name, 5, :stock, 'active')");
    $product->execute(["category_id" => $categoryId, "name" => "Phase 5 " . $suffix, "stock" => 20]);
    $productId = (int) $pdo->lastInsertId();

    $tenCode = "P5TEN-" . $suffix;
    $twentyCode = "P5TWENTY-" . $suffix;
    $tenCouponId = $insertCoupon($tenCode, 10, 10, $customerEmail);
    $insertCoupon($twentyCode, 20, 10, $customerEmail);
    $oneUseCode = "P5ONCE-" . $suffix;
    $oneUseId = $insertCoupon($oneUseCode, 10, 1, $customerEmail);
    $perCustomerCode = "P5CUSTOMER-" . $suffix;
    $perCustomerId = $insertCoupon($perCustomerCode, 10, 10);
    $expiredId = $insertCoupon("P5EXPIRED-" . $suffix, 10, 10, $customerEmail, "active", "2000-01-01 00:00:00");
    $inactiveId = $insertCoupon("P5INACTIVE-" . $suffix, 10, 10, $customerEmail, "inactive");
    $futureId = $insertCoupon("P5FUTURE-" . $suffix, 10, 10, $customerEmail, "active", null, "2099-01-01 00:00:00");

    $ten = findEligibleCoupon($pdo, $tenCode, $customerId, $customerEmail, 1000);
    $twenty = findEligibleCoupon($pdo, $twentyCode, $customerId, $customerEmail, 1000);
    $again = findEligibleCoupon($pdo, $tenCode, $customerId, $customerEmail, 1000);
    $assert($ten["discount"] === 100.0 && $twenty["discount"] === 200.0, "Distinct 10% and 20% coupons use the original subtotal");
    $assert($again["discount"] === 100.0, "Repeated coupon preview does not accumulate a previous discount");
    $pdo->beginTransaction();
    $checkoutCoupon = findEligibleCoupon($pdo, $twentyCode, $customerId, $customerEmail, 1000, true);
    $pdo->commit();
    $assert($checkoutCoupon["discount"] === 200.0, "Checkout revalidates and locks the currently eligible coupon");
    $preview = $pdo->prepare("SELECT used_count FROM coupons WHERE id = :id");
    $preview->execute(["id" => $tenCouponId]);
    $assert((int) $preview->fetchColumn() === 0, "Coupon preview does not consume a redemption");

    $limitedOrderId = $insertOrder($otherId, "pending", "cash_on_delivery", "pending", "10.00");
    $pdo->prepare("UPDATE coupons SET used_count = 1 WHERE id = :id")->execute(["id" => $oneUseId]);
    $pdo->prepare("INSERT INTO coupon_redemptions (coupon_id, user_id, order_id) VALUES (:coupon_id, :user_id, :order_id)")
        ->execute(["coupon_id" => $oneUseId, "user_id" => $otherId, "order_id" => $limitedOrderId]);
    $perCustomerOrderId = $insertOrder($otherId, "pending", "cash_on_delivery", "pending", "10.00");
    $pdo->prepare("UPDATE coupons SET used_count = 1 WHERE id = :id")->execute(["id" => $perCustomerId]);
    $pdo->prepare("INSERT INTO coupon_redemptions (coupon_id, user_id, order_id) VALUES (:coupon_id, :user_id, :order_id)")
        ->execute(["coupon_id" => $perCustomerId, "user_id" => $otherId, "order_id" => $perCustomerOrderId]);
    $expectDomain(static fn() => findEligibleCoupon($pdo, $oneUseCode, $customerId, $customerEmail, 1000), "Global usage limit blocks a fully used coupon");
    $expectDomain(static fn() => findEligibleCoupon($pdo, $perCustomerCode, $otherId, $otherEmail, 1000), "Per-customer redemption restriction blocks a second use");
    $expectDomain(static fn() => findEligibleCoupon($pdo, $tenCode, $customerId, "other@example.test", 1000), "Assigned-email restriction is enforced");
    $expectDomain(static fn() => findEligibleCoupon($pdo, "P5EXPIRED-" . $suffix, $customerId, $customerEmail, 1000), "Expired coupon is rejected");
    $expectDomain(static fn() => findEligibleCoupon($pdo, "P5INACTIVE-" . $suffix, $customerId, $customerEmail, 1000), "Inactive coupon is rejected");
    $expectDomain(static fn() => findEligibleCoupon($pdo, "P5FUTURE-" . $suffix, $customerId, $customerEmail, 1000), "Not-yet-started coupon is rejected");

    if (function_exists("proc_open")) {
        $concurrentCouponCode = "P5CONCURRENT-" . $suffix;
        $concurrentCouponId = $insertCoupon($concurrentCouponCode, 10, 1);
        $couponOrderA = $insertOrder($customerId, "pending", "cash_on_delivery", "pending", "10.00");
        $couponOrderB = $insertOrder($otherId, "pending", "cash_on_delivery", "pending", "10.00");
        $couponWorkers = $runWorkers([
            ["coupon", $concurrentCouponCode, (string) $customerId, (string) $couponOrderA],
            ["coupon", $concurrentCouponCode, (string) $otherId, (string) $couponOrderB]
        ]);
        $winningWorkers = count(array_filter($couponWorkers, static fn(string $result): bool => $result === "REDEEMED"));
        $concurrentCoupon = $pdo->prepare("SELECT used_count FROM coupons WHERE id = :id");
        $concurrentCoupon->execute(["id" => $concurrentCouponId]);
        $concurrentRedemptions = $pdo->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = :id");
        $concurrentRedemptions->execute(["id" => $concurrentCouponId]);
        $assert($winningWorkers === 1, "Concurrent global coupon use allows one winner");
        $assert((int) $concurrentCoupon->fetchColumn() === 1 && (int) $concurrentRedemptions->fetchColumn() === 1, "Concurrent coupon accounting records one redemption and one use");

        $concurrentCustomerA = $insertUser("phase5-concurrent-a-" . strtolower($suffix) . "@example.test");
        $concurrentCustomerB = $insertUser("phase5-concurrent-b-" . strtolower($suffix) . "@example.test");
        $inventoryOrderA = $insertOrder($concurrentCustomerA, "pending", "cash_on_delivery", "pending", "10.00");
        $inventoryOrderB = $insertOrder($concurrentCustomerB, "pending", "cash_on_delivery", "pending", "10.00");
        $pdo->prepare("UPDATE products SET stock = 16 WHERE id = :id")->execute(["id" => $productId]);
        $cancelWorkers = $runWorkers([
            ["cancel", (string) $inventoryOrderA, (string) $concurrentCustomerA],
            ["cancel", (string) $inventoryOrderB, (string) $concurrentCustomerB]
        ]);
        $concurrentStock = $pdo->prepare("SELECT stock FROM products WHERE id = :id");
        $concurrentStock->execute(["id" => $productId]);
        $assert($cancelWorkers === ["CANCELLED", "CANCELLED"], "Concurrent customer cancellations both complete");
        $assert((int) $concurrentStock->fetchColumn() === 20, "Concurrent inventory restoration preserves both order quantities");
    } else {
        echo "SKIP concurrent Phase 5 checks: proc_open is unavailable." . PHP_EOL;
    }

    $newsletterFirst = newsletterEnsureSubscription($pdo, $newsletterEmail);
    $newsletterAgain = newsletterEnsureSubscription($pdo, $newsletterEmail);
    $assert($newsletterFirst["is_new"] && is_string($newsletterFirst["coupon_code"]), "New newsletter subscription receives one coupon");
    $assert(!$newsletterAgain["is_new"] && $newsletterAgain["coupon_code"] === $newsletterFirst["coupon_code"], "Repeated subscription reuses its unused coupon");
    $couponCount = $pdo->prepare("SELECT COUNT(*) FROM coupons WHERE assigned_email = :email");
    $couponCount->execute(["email" => $newsletterEmail]);
    $assert((int) $couponCount->fetchColumn() === 1, "Repeated subscription does not issue duplicate coupons");
    $pdo->prepare("UPDATE coupons SET used_count = 1 WHERE code = :code")->execute(["code" => $newsletterFirst["coupon_code"]]);
    $newsletterUsed = newsletterEnsureSubscription($pdo, $newsletterEmail);
    $couponCount->execute(["email" => $newsletterEmail]);
    $assert($newsletterUsed["coupon_code"] === null && (int) $couponCount->fetchColumn() === 1, "Used newsletter coupon is not reissued on resubscription");
    $newsletterCoupon = $pdo->prepare("SELECT id FROM coupons WHERE code = :code");
    $newsletterCoupon->execute(["code" => $newsletterFirst["coupon_code"]]);
    $ids["coupons"][] = (int) $newsletterCoupon->fetchColumn();

    $deductionOrderId = $insertOrder($creditTestId, "processing", "store_credit", "paid", "15.00");
    $pdo->beginTransaction();
    $deducted = deductAppStoreCreditWithinTransaction($pdo, $creditTestId, $deductionOrderId, 15.0);
    $pdo->commit();
    $creditBalance = $pdo->prepare("SELECT store_credit FROM users WHERE id = :id");
    $creditBalance->execute(["id" => $creditTestId]);
    $deductionCount = $pdo->prepare("SELECT COUNT(*) FROM credit_transactions WHERE order_id = :id AND transaction_type = 'deduct'");
    $deductionCount->execute(["id" => $deductionOrderId]);
    $assert($deducted && (float) $creditBalance->fetchColumn() === 35.0 && (int) $deductionCount->fetchColumn() === 1, "Store credit deduction and ledger record commit together");

    $zeroOrderId = $insertOrder($creditTestId, "processing", "store_credit", "paid", "0.00");
    $pdo->beginTransaction();
    $zeroDeducted = deductAppStoreCreditWithinTransaction($pdo, $creditTestId, $zeroOrderId, 0.0);
    $pdo->commit();
    $creditBalance->execute(["id" => $creditTestId]);
    $deductionCount->execute(["id" => $zeroOrderId]);
    $assert(!$zeroDeducted && (float) $creditBalance->fetchColumn() === 35.0 && (int) $deductionCount->fetchColumn() === 0, "Zero-value store-credit order does not create a false deduction");

    $insufficientOrderId = $insertOrder($creditTestId, "processing", "store_credit", "paid", "60.00");
    try {
        $pdo->beginTransaction();
        deductAppStoreCreditWithinTransaction($pdo, $creditTestId, $insufficientOrderId, 60.0);
        $pdo->commit();
        $assert(false, "Insufficient credit is rejected");
    } catch (DomainException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $assert(true, "Insufficient credit is rejected");
    }
    $creditBalance->execute(["id" => $creditTestId]);
    $deductionCount->execute(["id" => $insufficientOrderId]);
    $assert((float) $creditBalance->fetchColumn() === 35.0 && (int) $deductionCount->fetchColumn() === 0, "Failed credit deduction leaves balance and ledger unchanged");

    $cancelCouponId = $insertCoupon("P5CANCEL-" . $suffix, 10, 5, $customerEmail);
    $customerOrderId = $insertOrder($customerId, "pending", "cash_on_delivery", "pending", "10.00", $cancelCouponId);
    $pdo->prepare("INSERT INTO coupon_redemptions (coupon_id, user_id, order_id) VALUES (:coupon_id, :user_id, :order_id)")
        ->execute(["coupon_id" => $cancelCouponId, "user_id" => $customerId, "order_id" => $customerOrderId]);
    $pdo->prepare("UPDATE coupons SET used_count = 1 WHERE id = :id")->execute(["id" => $cancelCouponId]);
    $pdo->prepare("UPDATE products SET stock = 18 WHERE id = :id")->execute(["id" => $productId]);
    $pdo->beginTransaction();
    $customerCancelled = cancelAppOrderWithinTransaction($pdo, $customerOrderId, $customerId, "customer");
    $pdo->commit();
    $orderState = $pdo->prepare("SELECT order_status, payment_status FROM orders WHERE id = :id");
    $orderState->execute(["id" => $customerOrderId]);
    $customerState = $orderState->fetch(PDO::FETCH_ASSOC);
    $stockStmt = $pdo->prepare("SELECT stock FROM products WHERE id = :id");
    $stockStmt->execute(["id" => $productId]);
    $redemptionCount = $pdo->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE order_id = :id");
    $redemptionCount->execute(["id" => $customerOrderId]);
    $couponState = $pdo->prepare("SELECT used_count FROM coupons WHERE id = :id");
    $couponState->execute(["id" => $cancelCouponId]);
    $assert($customerCancelled["payment_status"] === "pending" && $customerState["order_status"] === "cancelled", "Customer-owned pending cash order is cancelled");
    $assert((int) $stockStmt->fetchColumn() === 20, "Customer cancellation restores inventory exactly once");
    $assert((int) $redemptionCount->fetchColumn() === 1 && (int) $couponState->fetchColumn() === 1, "Cancellation preserves the existing coupon redemption policy and history");

    $blockedOrderId = $insertOrder($blockedId, "pending", "cash_on_delivery", "pending", "10.00");
    $pdo->prepare("UPDATE products SET stock = 18 WHERE id = :id")->execute(["id" => $productId]);
    try {
        $pdo->beginTransaction();
        cancelAppOrderWithinTransaction($pdo, $blockedOrderId, $blockedId, "customer");
        $pdo->commit();
        $assert(false, "Blocked account cannot cancel an order");
    } catch (DomainException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $assert(true, "Blocked account cannot cancel an order");
    }
    $orderState->execute(["id" => $blockedOrderId]);
    $stockStmt->execute(["id" => $productId]);
    $blockedState = $orderState->fetch(PDO::FETCH_ASSOC);
    $assert($blockedState["order_status"] === "pending" && (int) $stockStmt->fetchColumn() === 18, "Denied cancellation makes no order or inventory changes");

    $paidOrderId = $insertOrder($customerId, "processing", "store_credit", "paid", "20.00");
    $pdo->prepare("INSERT INTO credit_transactions (user_id, order_id, transaction_type, amount, description) VALUES (:user_id, :order_id, 'deduct', 20, 'Synthetic order payment')")
        ->execute(["user_id" => $customerId, "order_id" => $paidOrderId]);
    $pdo->prepare("UPDATE products SET stock = 18 WHERE id = :id")->execute(["id" => $productId]);
    $_POST = ["order_id" => (string) $paidOrderId, "order_status" => "cancelled"];
    $adminResult = adminUpdateOrderStatus($pdo, $adminId);
    $orderState->execute(["id" => $paidOrderId]);
    $stockStmt->execute(["id" => $productId]);
    $creditStmt = $pdo->prepare("SELECT store_credit FROM users WHERE id = :id");
    $creditStmt->execute(["id" => $customerId]);
    $refundCount = $pdo->prepare("SELECT COUNT(*) FROM credit_transactions WHERE order_id = :id AND transaction_type = 'refund'");
    $refundCount->execute(["id" => $paidOrderId]);
    $auditCount = $pdo->prepare("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_user_id = :admin_id AND entity_type = 'order' AND entity_id = :order_id AND action = 'update_order_status'");
    $auditCount->execute(["admin_id" => $adminId, "order_id" => $paidOrderId]);
    $paidState = $orderState->fetch(PDO::FETCH_ASSOC);
    $assert(str_contains($adminResult, "restored") && $paidState["order_status"] === "cancelled" && $paidState["payment_status"] === "refunded", "Administrator cancellation marks paid store-credit order refunded");
    $assert((float) $creditStmt->fetchColumn() === 100.0 && (int) $stockStmt->fetchColumn() === 20, "Paid order cancellation restores the exact credit and inventory amounts");
    $assert((int) $refundCount->fetchColumn() === 1 && (int) $auditCount->fetchColumn() === 1, "Refund and administrator audit record are each written once");

    try {
        adminUpdateOrderStatus($pdo, $adminId);
        $assert(false, "Repeated cancellation is denied");
    } catch (DomainException) {
        $assert(true, "Repeated cancellation is denied");
    }
    $stockStmt->execute(["id" => $productId]);
    $creditStmt->execute(["id" => $customerId]);
    $refundCount->execute(["id" => $paidOrderId]);
    $assert((int) $stockStmt->fetchColumn() === 20 && (float) $creditStmt->fetchColumn() === 100.0 && (int) $refundCount->fetchColumn() === 1, "Repeated cancellation cannot duplicate inventory or refund");

    $rollbackOrderId = $insertOrder($customerId, "processing", "store_credit", "paid", "10.00");
    $pdo->prepare("UPDATE products SET stock = 18 WHERE id = :id")->execute(["id" => $productId]);
    $creditStmt->execute(["id" => $customerId]);
    $beforeCredit = (float) $creditStmt->fetchColumn();
    try {
        $pdo->beginTransaction();
        adminCancelOrderWithinTransaction($pdo, $adminId, $rollbackOrderId);
        throw new RuntimeException("Synthetic caller failure after cancellation work.");
    } catch (RuntimeException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    $orderState->execute(["id" => $rollbackOrderId]);
    $stockStmt->execute(["id" => $productId]);
    $creditStmt->execute(["id" => $customerId]);
    $refundCount->execute(["id" => $rollbackOrderId]);
    $rollbackAuditCount = $pdo->prepare("SELECT COUNT(*) FROM admin_audit_logs WHERE admin_user_id = :admin_id AND entity_type = 'order' AND entity_id = :order_id AND action = 'update_order_status'");
    $rollbackAuditCount->execute(["admin_id" => $adminId, "order_id" => $rollbackOrderId]);
    $rollbackState = $orderState->fetch(PDO::FETCH_ASSOC);
    $assert($rollbackState["order_status"] === "processing" && $rollbackState["payment_status"] === "paid", "Failed outer transaction rolls order state back");
    $assert((int) $stockStmt->fetchColumn() === 18 && (float) $creditStmt->fetchColumn() === $beforeCredit, "Failed outer transaction rolls inventory and credit back");
    $assert((int) $refundCount->fetchColumn() === 0, "Failed outer transaction leaves no refund record");
    $assert((int) $rollbackAuditCount->fetchColumn() === 0, "Failed outer transaction also rolls the administrator audit record back");

    echo "PASS_COUNT=" . $checks . PHP_EOL;
} finally {
    $cleanup();
}
