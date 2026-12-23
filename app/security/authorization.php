<?php
declare(strict_types=1);

const APP_ADMIN_SECTIONS = [
    "overview",
    "products",
    "categories",
    "orders",
    "customers",
    "coupons",
    "newsletter",
    "credits",
    "settings"
];

const APP_ADMIN_ACTION_SECTIONS = [
    "create_product" => "products",
    "update_product" => "products",
    "delete_product" => "products",
    "create_category" => "categories",
    "update_category" => "categories",
    "delete_category" => "categories",
    "update_order_status" => "orders",
    "dismiss_order_cancellation" => "orders",
    "update_customer" => "customers",
    "create_coupon" => "coupons",
    "update_coupon" => "coupons",
    "delete_coupon" => "coupons",
    "export_newsletter_csv" => "newsletter",
    "update_settings" => "settings"
];

/** Return true only for a current, supported application account. */
function appAuthorizationSubjectIsEligible(array $subject): bool
{
    return (int) ($subject["id"] ?? 0) > 0
        && in_array($subject["role"] ?? null, ["customer", "admin"], true)
        && ($subject["status"] ?? null) === "active"
        && !empty($subject["email_verified_at"]);
}

/** RBAC policy for the existing administrator sections. Unknown sections deny. */
function appAuthorizationAllowsAdminSection(mixed $role, string $section): bool
{
    return $role === "admin" && in_array($section, APP_ADMIN_SECTIONS, true);
}

/** RBAC policy for administrator POST operations. Unknown operations deny. */
function appAuthorizationAllowsAdminAction(mixed $role, string $action): bool
{
    return $role === "admin" && isset(APP_ADMIN_ACTION_SECTIONS[$action]);
}

/** DAC and ABAC policy for an owner cancelling an eligible order. */
function appAuthorizationCustomerCanCancelOrder(
    array $subject,
    array $order,
    int $now
): bool {
    if (
        !appAuthorizationSubjectIsEligible($subject) ||
        $subject["role"] !== "customer" ||
        (int) ($order["user_id"] ?? 0) !== (int) $subject["id"] ||
        !appAuthorizationOrderCanBeCancelled($order)
    ) {
        return false;
    }

    $createdAt = filter_var($order["created_epoch"] ?? null, FILTER_VALIDATE_INT);
    return $createdAt !== false && $createdAt <= $now && $now - $createdAt <= 86400;
}

/** ABAC policy shared by customer and administrator cancellation paths. */
function appAuthorizationOrderCanBeCancelled(array $order): bool
{
    $status = $order["order_status"] ?? null;
    $paymentMethod = $order["payment_method"] ?? null;
    $paymentStatus = $order["payment_status"] ?? null;

    $unpaidCashOrder = $status === "pending"
        && $paymentMethod === "cash_on_delivery"
        && $paymentStatus === "pending";
    $paidStoreCreditOrder = $status === "processing"
        && $paymentMethod === "store_credit"
        && $paymentStatus === "paid";

    return $unpaidCashOrder || $paidStoreCreditOrder;
}

/** Admins may cancel eligible orders without the customer's 24-hour window. */
function appAuthorizationAdminCanCancelOrder(array $subject, array $order): bool
{
    return appAuthorizationSubjectIsEligible($subject)
        && $subject["role"] === "admin"
        && appAuthorizationOrderCanBeCancelled($order);
}

/** Build the displayed transitions from the same rules used by the server. */
function appAdminOrderTransitions(array $order): array
{
    $transitions = [];
    if (
        ($order["order_status"] ?? null) === "pending" &&
        ($order["payment_method"] ?? null) === "cash_on_delivery" &&
        ($order["payment_status"] ?? null) === "pending"
    ) {
        $transitions[] = "processing";
    } elseif (
        ($order["order_status"] ?? null) === "processing" &&
        ($order["payment_status"] ?? null) === "paid"
    ) {
        $transitions[] = "shipped";
    } elseif (($order["order_status"] ?? null) === "shipped") {
        $transitions[] = "delivered";
    }

    if (appAuthorizationOrderCanBeCancelled($order)) {
        $transitions[] = "cancelled";
    }

    return $transitions;
}
