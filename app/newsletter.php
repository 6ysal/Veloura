<?php
declare(strict_types=1);

require_once __DIR__ . "/validation.php";

/** Create one welcome coupon for a new subscriber or reuse an unused one. */
function newsletterEnsureSubscription(PDO $pdo, string $email): array
{
    $email = appNormalizeEmail($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        throw new DomainException("Enter a valid email address.");
    }
    if ($pdo->inTransaction()) {
        throw new LogicException("Newsletter subscription requires its own transaction.");
    }

    $pdo->beginTransaction();
    try {
        $subscriberStmt = $pdo->prepare("
            SELECT
                ns.coupon_id,
                c.code,
                c.status AS coupon_status,
                c.assigned_email,
                c.max_uses,
                c.used_count,
                (c.starts_at IS NULL OR c.starts_at <= UTC_TIMESTAMP()) AS coupon_has_started,
                (c.expires_at IS NULL OR c.expires_at > UTC_TIMESTAMP()) AS coupon_is_current
            FROM newsletter_subscribers ns
            LEFT JOIN coupons c ON c.id = ns.coupon_id
            WHERE ns.email = :email
            LIMIT 1
            FOR UPDATE
        ");
        $subscriberStmt->execute(["email" => $email]);
        $subscriber = $subscriberStmt->fetch(PDO::FETCH_ASSOC);

        if ($subscriber) {
            $updateSubscriber = $pdo->prepare("
                UPDATE newsletter_subscribers
                SET status = 'subscribed'
                WHERE email = :email
            ");
            $updateSubscriber->execute(["email" => $email]);

            $couponIsAvailable = $subscriber["coupon_id"] !== null
                && $subscriber["coupon_status"] === "active"
                && strcasecmp((string) $subscriber["assigned_email"], $email) === 0
                && (bool) $subscriber["coupon_has_started"]
                && (bool) $subscriber["coupon_is_current"]
                && (
                    $subscriber["max_uses"] === null ||
                    (int) $subscriber["used_count"] < (int) $subscriber["max_uses"]
                );

            $pdo->commit();
            return [
                "is_new" => false,
                "coupon_code" => $couponIsAvailable ? (string) $subscriber["code"] : null
            ];
        }

        $couponCode = "VELO10-" . strtoupper(bin2hex(random_bytes(12)));
        $couponStmt = $pdo->prepare("
            INSERT INTO coupons (
                code,
                discount_type,
                discount_value,
                min_order_amount,
                max_uses,
                used_count,
                assigned_email,
                expires_at,
                status
            ) VALUES (
                :code,
                'percentage',
                10,
                0,
                1,
                0,
                :email,
                DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY),
                'active'
            )
        ");
        $couponStmt->execute(["code" => $couponCode, "email" => $email]);
        $couponId = (int) $pdo->lastInsertId();

        $insertSubscriber = $pdo->prepare("
            INSERT INTO newsletter_subscribers (email, coupon_id, status)
            VALUES (:email, :coupon_id, 'subscribed')
        ");
        $insertSubscriber->execute(["email" => $email, "coupon_id" => $couponId]);
        $pdo->commit();

        return ["is_new" => true, "coupon_code" => $couponCode];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
