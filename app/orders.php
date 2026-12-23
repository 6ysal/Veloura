<?php
declare(strict_types=1);

require_once __DIR__ . "/security/authorization.php";

function appCalculateCheckoutFinalAmount(float $subtotal, float $discount, float $shipping): float
{
    if (!is_finite($subtotal) || !is_finite($discount) || !is_finite($shipping) || $subtotal < 0 || $discount < 0 || $shipping < 0) {
        throw new DomainException("The order total is invalid.");
    }

    $roundedSubtotal = round($subtotal, 2);
    $roundedDiscount = min($roundedSubtotal, round($discount, 2));
    return round(max(0, $roundedSubtotal - $roundedDiscount) + round($shipping, 2), 2);
}

/** Present cancelled, unpaid cash-on-delivery orders without implying a payment is due. */
function appOrderPaymentStatusLabel(array $order): string
{
    if (
        ($order["order_status"] ?? null) === "cancelled"
        && ($order["payment_method"] ?? null) === "cash_on_delivery"
        && ($order["payment_status"] ?? null) === "pending"
    ) {
        return "No Payment Due";
    }

    return ucfirst(str_replace("_", " ", (string) ($order["payment_status"] ?? "")));
}

function appOrderPaymentSummaryLabel(array $order): string
{
    $method = match ($order["payment_method"] ?? null) {
        "store_credit" => "Store credit",
        "cash_on_delivery" => "Cash on delivery",
        default => ucfirst(str_replace("_", " ", (string) ($order["payment_method"] ?? "Payment")))
    };
    $status = appOrderPaymentStatusLabel($order);
    $prefix = $status === "No Payment Due" ? "" : "Payment ";

    return $method . " · " . $prefix . $status;
}

/** Deduct store credit and record its ledger entry in the caller's order transaction. */
function deductAppStoreCreditWithinTransaction(
    PDO $pdo,
    int $userId,
    int $orderId,
    float $amount
): bool {
    if (!$pdo->inTransaction() || $userId <= 0 || $orderId <= 0) {
        throw new LogicException("Store credit deduction requires an active order transaction.");
    }
    if (!is_finite($amount) || $amount < 0) {
        throw new DomainException("The store credit amount is invalid.");
    }

    $amount = round($amount, 2);
    if ($amount === 0.0) {
        return false;
    }

    $amountValue = number_format($amount, 2, ".", "");
    $creditStmt = $pdo->prepare("
        UPDATE users
        SET store_credit = store_credit - :amount
        WHERE id = :user_id AND store_credit >= :check_amount
    ");
    $creditStmt->execute([
        "amount" => $amountValue,
        "user_id" => $userId,
        "check_amount" => $amountValue
    ]);
    if ($creditStmt->rowCount() !== 1) {
        throw new DomainException("Insufficient store credit. Please review your balance and try again.");
    }

    $transactionStmt = $pdo->prepare("
        INSERT INTO credit_transactions
            (user_id, order_id, transaction_type, amount, description)
        VALUES
            (:user_id, :order_id, 'deduct', :amount, :description)
    ");
    $transactionStmt->execute([
        "user_id" => $userId,
        "order_id" => $orderId,
        "amount" => $amountValue,
        "description" => "Payment for order #" . $orderId
    ]);

    return true;
}

/**
 * Cancel an order while the caller owns the surrounding transaction.
 * The order row lock and guarded state update make stock and credit restoration
 * happen once, even when two cancellation requests arrive together.
 */
function cancelAppOrderWithinTransaction(
    PDO $pdo,
    int $orderId,
    int $actorId,
    string $actorRole,
    ?int $now = null
): array {
    if (!$pdo->inTransaction()) {
        throw new LogicException("Order cancellation requires an active transaction.");
    }
    if ($orderId <= 0 || $actorId <= 0 || !in_array($actorRole, ["customer", "admin"], true)) {
        throw new DomainException("That order cannot be cancelled.");
    }

    $subjectStmt = $pdo->prepare("
        SELECT id, role, status, email_verified_at
        FROM users
        WHERE id = :actor_id
        LIMIT 1
        FOR UPDATE
    ");
    $subjectStmt->execute(["actor_id" => $actorId]);
    $subject = $subjectStmt->fetch(PDO::FETCH_ASSOC);
    if (
        !$subject ||
        !appAuthorizationSubjectIsEligible($subject) ||
        $subject["role"] !== $actorRole
    ) {
        throw new DomainException("Your account is not eligible to cancel this order.");
    }

    $orderStmt = $pdo->prepare("
        SELECT
            id,
            user_id,
            order_status,
            payment_method,
            payment_status,
            final_amount,
            UNIX_TIMESTAMP(created_at) AS created_epoch
        FROM orders
        WHERE id = :order_id
        LIMIT 1
        FOR UPDATE
    ");
    $orderStmt->execute(["order_id" => $orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new DomainException("That order was not found.");
    }

    $isAuthorized = $actorRole === "customer"
        ? appAuthorizationCustomerCanCancelOrder($subject, $order, $now ?? time())
        : appAuthorizationAdminCanCancelOrder($subject, $order);
    if (!$isAuthorized) {
        throw new DomainException("This order can't be cancelled in its current state.");
    }

    $refundStoreCredit = $order["payment_method"] === "store_credit"
        && $order["payment_status"] === "paid";
    $newPaymentStatus = $refundStoreCredit ? "refunded" : (string) $order["payment_status"];
    $updateOrder = $pdo->prepare("
        UPDATE orders
        SET order_status = 'cancelled', payment_status = :payment_status
        WHERE id = :order_id
          AND order_status = :current_status
          AND payment_status = :current_payment_status
    ");
    $updateOrder->execute([
        "payment_status" => $newPaymentStatus,
        "order_id" => $orderId,
        "current_status" => $order["order_status"],
        "current_payment_status" => $order["payment_status"]
    ]);
    if ($updateOrder->rowCount() !== 1) {
        throw new DomainException("The order changed before cancellation. Reload and try again.");
    }

    $itemsStmt = $pdo->prepare("
        SELECT product_id, quantity
        FROM order_items
        WHERE order_id = :order_id AND product_id IS NOT NULL
        FOR UPDATE
    ");
    $itemsStmt->execute(["order_id" => $orderId]);
    $restockStmt = $pdo->prepare("
        UPDATE products
        SET stock = stock + :quantity
        WHERE id = :product_id
    ");
    foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $quantity = (int) $item["quantity"];
        if ($quantity <= 0) {
            throw new RuntimeException("The order contains an invalid item quantity.");
        }
        $restockStmt->execute([
            "quantity" => $quantity,
            "product_id" => (int) $item["product_id"]
        ]);
        if ($restockStmt->rowCount() !== 1) {
            throw new RuntimeException("Order inventory could not be restored.");
        }
    }

    if ($refundStoreCredit) {
        $amount = number_format((float) $order["final_amount"], 2, ".", "");
        $creditStmt = $pdo->prepare("
            UPDATE users
            SET store_credit = store_credit + :amount
            WHERE id = :user_id
        ");
        $creditStmt->execute([
            "amount" => $amount,
            "user_id" => (int) $order["user_id"]
        ]);
        if ($creditStmt->rowCount() !== 1) {
            throw new RuntimeException("Store credit could not be restored.");
        }

        $transactionStmt = $pdo->prepare("
            INSERT INTO credit_transactions
                (user_id, order_id, transaction_type, amount, description)
            VALUES
                (:user_id, :order_id, 'refund', :amount, :description)
        ");
        $transactionStmt->execute([
            "user_id" => (int) $order["user_id"],
            "order_id" => $orderId,
            "amount" => $amount,
            "description" => "Store credit refund for cancelled order #" . $orderId
        ]);
    }

    return [
        "order_id" => $orderId,
        "previous_status" => (string) $order["order_status"],
        "payment_status" => $newPaymentStatus,
        "refunded_store_credit" => $refundStoreCredit,
        "final_amount" => (string) $order["final_amount"]
    ];
}
