<?php
declare(strict_types=1);

require_once __DIR__ . "/../app/validation.php";
require_once __DIR__ . "/../app/security/authorization.php";
require_once __DIR__ . "/../app/admin/helpers.php";
require_once __DIR__ . "/../app/coupons.php";
require_once __DIR__ . "/../app/orders.php";

$checks = 0;
function phase5AuthorizationAssert(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException("FAIL " . $label);
    }
    $checks++;
    echo "PASS " . $label . PHP_EOL;
}

$admin = [
    "id" => 10,
    "role" => "admin",
    "status" => "active",
    "email_verified_at" => "2026-01-01 00:00:00"
];
$customer = [
    "id" => 20,
    "role" => "customer",
    "status" => "active",
    "email_verified_at" => "2026-01-01 00:00:00"
];
$pendingCashOrder = [
    "id" => 30,
    "user_id" => 20,
    "order_status" => "pending",
    "payment_method" => "cash_on_delivery",
    "payment_status" => "pending",
    "created_epoch" => 1000
];
$paidCreditOrder = [
    "id" => 31,
    "user_id" => 20,
    "order_status" => "processing",
    "payment_method" => "store_credit",
    "payment_status" => "paid",
    "created_epoch" => 1000
];

$cancelledCodOrder = array_replace($pendingCashOrder, ["order_status" => "cancelled"]);
$cancelledPaidOrder = array_replace($paidCreditOrder, ["order_status" => "cancelled", "payment_status" => "refunded"]);
phase5AuthorizationAssert(appNormalizeEmail("  Customer.Name+Demo@Example.COM ") === "customer.name+demo@example.com", "Email inputs are trimmed and normalized consistently");
phase5AuthorizationAssert(appOrderPaymentStatusLabel($cancelledCodOrder) === "No Payment Due", "Cancelled unpaid COD order is presented as having no payment due");
phase5AuthorizationAssert(appOrderPaymentStatusLabel($pendingCashOrder) === "Pending", "Active unpaid COD order retains its pending payment label");
phase5AuthorizationAssert(appOrderPaymentStatusLabel($cancelledPaidOrder) === "Refunded", "Cancelled paid order retains its refunded payment label");
phase5AuthorizationAssert(appOrderPaymentSummaryLabel($cancelledCodOrder) === "Cash on delivery · No Payment Due", "Cancelled unpaid COD summary omits the misleading Payment prefix");
phase5AuthorizationAssert(appOrderPaymentSummaryLabel($pendingCashOrder) === "Cash on delivery · Payment Pending", "Active COD summary preserves its pending payment label");
phase5AuthorizationAssert(appOrderPaymentSummaryLabel($cancelledPaidOrder) === "Store credit · Payment Refunded", "Refunded Store Credit summary preserves its payment label");
$renderedCodSummary = '<span>' . htmlspecialchars(appOrderPaymentSummaryLabel($cancelledCodOrder), ENT_QUOTES, "UTF-8") . '</span>';
$renderedCreditSummary = '<span>' . htmlspecialchars(appOrderPaymentSummaryLabel($cancelledPaidOrder), ENT_QUOTES, "UTF-8") . '</span>';
phase5AuthorizationAssert($renderedCodSummary === "<span>Cash on delivery · No Payment Due</span>", "Rendered cancelled COD payment text is exact");
phase5AuthorizationAssert($renderedCreditSummary === "<span>Store credit · Payment Refunded</span>", "Rendered Store Credit refund text is preserved");

$previousSession = $_SESSION ?? [];
$_SESSION = ["csrf_token" => str_repeat("a", 64)];
$confirmationToken = adminOrderCancellationConfirmationToken(10, 31);
phase5AuthorizationAssert(adminOrderCancellationConfirmationIsValid(10, 31, $confirmationToken), "Admin cancellation token is bound to its administrator and order");
phase5AuthorizationAssert(!adminOrderCancellationConfirmationIsValid(10, 32, $confirmationToken), "Admin cancellation token cannot be reused for another order");
phase5AuthorizationAssert(!adminOrderCancellationConfirmationIsValid(11, 31, $confirmationToken), "Admin cancellation token cannot be reused by another administrator");
$expiredAt = time() - 1;
$expiredMessage = "order-cancellation|10|31|" . $expiredAt;
$expiredToken = $expiredAt . "." . hash_hmac("sha256", $expiredMessage, $_SESSION["csrf_token"]);
phase5AuthorizationAssert(!adminOrderCancellationConfirmationIsValid(10, 31, $expiredToken), "Expired admin cancellation confirmation is rejected");
$confirmationFields = adminOrderCancellationFields(10, 31);
phase5AuthorizationAssert(str_contains($confirmationFields, 'name="cancel_confirmed" value="0"'), "Admin cancellation starts unconfirmed for the no-JavaScript fallback");
$confirmedFallbackFields = adminOrderCancellationFields(10, 31, true, true);
phase5AuthorizationAssert(str_contains($confirmedFallbackFields, 'name="cancel_fallback_confirmation" value="1"'), "Server-rendered fallback carries explicit confirmation state");
adminSetOrderCancellationFallback(10, 31);
phase5AuthorizationAssert(adminOrderCancellationFallbackMatches(10, 31), "Admin fallback is bound to its administrator and order");
adminConsumeOrderCancellationConfirmation(31, $confirmationToken);
phase5AuthorizationAssert(!adminOrderCancellationConfirmationIsValid(10, 31, $confirmationToken), "Consumed admin cancellation confirmation cannot be replayed");
$adminActionsSource = file_get_contents(__DIR__ . "/../app/admin/actions.php");
$adminPageSource = file_get_contents(__DIR__ . "/../public/admin.php");
$confirmationGatePosition = strpos($adminActionsSource, 'if (!$isConfirmed)');
$finalMutationPosition = strpos($adminActionsSource, 'adminUpdateOrderStatus($pdo, $adminId)');
phase5AuthorizationAssert(
    $confirmationGatePosition !== false && $finalMutationPosition !== false && $confirmationGatePosition < $finalMutationPosition,
    "Admin confirmation gate runs before the order mutation"
);
phase5AuthorizationAssert(
    str_contains($adminPageSource, 'name="confirm_cancel"') === false &&
    str_contains($adminPageSource, 'confirm_cancel') &&
    str_contains($adminPageSource, "value=\"dismiss_order_cancellation\"") &&
    str_contains($adminPageSource, "Confirm Cancellation"),
    "No-JavaScript fallback is order-bound and offers Keep Order and Confirm Cancellation"
);
$_SESSION = $previousSession;


phase5AuthorizationAssert(appAuthorizationAllowsAdminSection("admin", "orders"), "Administrator can view an approved admin section");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminSection("customer", "orders"), "Customer is denied admin sections");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminSection("support", "orders"), "Unsupported support role is denied by default");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminSection("admin", "unknown"), "Unknown admin section is denied by default");
phase5AuthorizationAssert(appAuthorizationAllowsAdminAction("admin", "delete_coupon"), "Administrator can use a defined admin action");
phase5AuthorizationAssert(appAuthorizationAllowsAdminAction("admin", "dismiss_order_cancellation"), "Administrator can safely dismiss a pending cancellation confirmation");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminAction("customer", "dismiss_order_cancellation"), "Customer cannot use administrator cancellation confirmation actions");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminAction("admin", "grant_root_access"), "Unknown admin action is denied by default");
phase5AuthorizationAssert(!appAuthorizationAllowsAdminAction("customer", "delete_coupon"), "Customer is denied admin actions");
phase5AuthorizationAssert(appAuthorizationSubjectIsEligible($customer), "Active verified customer is eligible");
phase5AuthorizationAssert(!appAuthorizationSubjectIsEligible(array_replace($customer, ["status" => "blocked"])), "Blocked customer is ineligible");
phase5AuthorizationAssert(!appAuthorizationSubjectIsEligible(array_replace($customer, ["email_verified_at" => null])), "Unverified customer is ineligible");
phase5AuthorizationAssert(!appAuthorizationSubjectIsEligible(array_replace($customer, ["role" => "support"])), "Unsupported role is ineligible");
phase5AuthorizationAssert(appAuthorizationCustomerCanCancelOrder($customer, $pendingCashOrder, 1000 + 86400), "Owner may cancel a pending cash order at the 24-hour boundary");
phase5AuthorizationAssert(!appAuthorizationCustomerCanCancelOrder($customer, $pendingCashOrder, 1000 + 86401), "Owner cannot cancel after the 24-hour window");
phase5AuthorizationAssert(!appAuthorizationCustomerCanCancelOrder($customer, array_replace($pendingCashOrder, ["user_id" => 99]), 1001), "Another customer cannot cancel the order");
phase5AuthorizationAssert(appAuthorizationCustomerCanCancelOrder($customer, $paidCreditOrder, 1001), "Owner may cancel eligible paid store-credit order");
phase5AuthorizationAssert(!appAuthorizationOrderCanBeCancelled(array_replace($paidCreditOrder, ["order_status" => "shipped"])), "Shipped order cannot be cancelled");
phase5AuthorizationAssert(!appAuthorizationOrderCanBeCancelled(array_replace($paidCreditOrder, ["payment_status" => "refunded"])), "Already refunded order cannot be cancelled again");
phase5AuthorizationAssert(appAuthorizationAdminCanCancelOrder($admin, $paidCreditOrder), "Administrator may cancel an eligible paid store-credit order");
phase5AuthorizationAssert(!appAuthorizationAdminCanCancelOrder($customer, $paidCreditOrder), "Customer cannot use administrator cancellation policy");
phase5AuthorizationAssert(appAdminOrderTransitions($pendingCashOrder) === ["processing", "cancelled"], "Pending cash order shows its allowed transitions");
phase5AuthorizationAssert(appAdminOrderTransitions($paidCreditOrder) === ["shipped", "cancelled"], "Paid store-credit order shows shipment and cancellation transitions");
phase5AuthorizationAssert(appAdminOrderTransitions(array_replace($paidCreditOrder, ["order_status" => "delivered"])) === [], "Delivered order has no outgoing transitions");
$session = [];
appApplyCouponToSession($session, ["code" => "TEN-OFF"]);
phase5AuthorizationAssert($session["applied_coupon"] === "TEN-OFF", "Applying coupon A selects only coupon A");
appApplyCouponToSession($session, ["code" => "TWENTY-OFF"]);
phase5AuthorizationAssert($session["applied_coupon"] === "TWENTY-OFF", "Applying coupon B replaces coupon A");
appApplyCouponToSession($session, ["code" => "TEN-OFF"]);
phase5AuthorizationAssert($session["applied_coupon"] === "TEN-OFF", "Applying A after B replaces coupon B");
appApplyCouponToSession($session, ["code" => "TWENTY-OFF"]);
phase5AuthorizationAssert($session["applied_coupon"] === "TWENTY-OFF", "Applying B after A replaces coupon A");
phase5AuthorizationAssert(count($session) === 1, "Repeated coupon application keeps one code and cannot accumulate discounts");
phase5AuthorizationAssert(appCalculateCheckoutFinalAmount(1000, 100, 50) === 950.0, "Checkout total includes the server-calculated 10% discount and shipping");
phase5AuthorizationAssert(appCalculateCheckoutFinalAmount(1000, 200, 50) === 850.0, "Replacing with a 20% coupon recomputes the total from the subtotal");
try {
    appApplyCouponToSession($session, ["code" => str_repeat("X", 51)]);
    phase5AuthorizationAssert(false, "Invalid coupon session value is rejected");
} catch (DomainException) {
    phase5AuthorizationAssert(true, "Invalid coupon session value is rejected");
}

echo "PASS_COUNT=" . $checks . PHP_EOL;
