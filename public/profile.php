<?php
require_once __DIR__ . '/../config/session.php';
startAppSession();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../app/validation.php';
require_once __DIR__ . '/../app/orders.php';

$userId = requireActiveAccount($pdo, "../app/auth/login.php");

$profileStmt = $pdo->prepare("
    SELECT id, full_name, email, phone, store_credit, role, status, email_verified_at
    FROM users
    WHERE id = :user_id
    LIMIT 1
");
$profileStmt->execute(["user_id" => $userId]);
$profile = $profileStmt->fetch();

if (!$profile) {
    http_response_code(404);
    exit("User profile not found.");
}

$profileFlash = null;
$profileFormValues = null;

$redirectProfileWithFlash = static function (string $type, string $text): void {
    $_SESSION["profile_flash"] = [
        "type" => $type === "error" ? "error" : "success",
        "message" => $text
    ];
    header("Location: profile.php", true, 303);
    exit;
};

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    unset($_SESSION["profile_flash"]);
    $action = $_POST["action"] ?? null;
    $csrfToken = $_POST["csrf_token"] ?? "";

    if (!appCsrfTokenMatches($csrfToken)) {
        unset($_SESSION["pending_order_cancellation"]);
        $redirectProfileWithFlash("error", "Your session expired. Please refresh the page and try again.");
    }

    if ($action === "sign_out_all_devices") {
        $sessionRole = $_SESSION["user_role"] ?? null;
        $sessionVersion = $_SESSION["session_version"] ?? null;
        if (!is_string($sessionRole) || !is_int($sessionVersion)) {
            invalidateAppSessionForUnknownReason();
        }

        try {
            revokeCurrentAppUserSessions($pdo, $userId, $sessionRole, $sessionVersion);
        } catch (AppSessionStateChangedException) {
            invalidateAppSessionForUnknownReason();
        } catch (Throwable $exception) {
            error_log("Sign out of all devices failed: " . get_class($exception));
            $redirectProfileWithFlash("error", "We couldn't sign you out of all devices right now. Please try again.");
        }
        redirectAppSessionToLoginWithNotice(APP_SESSION_ALL_DEVICES_SUCCESS_MESSAGE);
    }

    elseif ($action === "cancel_order") {
        $orderId = filter_var($_POST["order_id"] ?? null, FILTER_VALIDATE_INT);
        if (!$orderId || $orderId < 1) {
            unset($_SESSION["pending_order_cancellation"]);
            $redirectProfileWithFlash("error", "That order cannot be cancelled.");
        }

        if (($_POST["cancel_confirmed"] ?? "") !== "1") {
            try {
                $checkStmt = $pdo->prepare("
                    SELECT id, user_id, order_status, payment_method, payment_status,
                           UNIX_TIMESTAMP(created_at) AS created_epoch
                    FROM orders
                    WHERE id = :order_id AND user_id = :user_id
                    LIMIT 1
                ");
                $checkStmt->execute(["order_id" => (int) $orderId, "user_id" => $userId]);
                $order = $checkStmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $exception) {
                error_log("Customer cancellation confirmation lookup failed: " . get_class($exception));
                $redirectProfileWithFlash("error", "We couldn't confirm this order right now. Please try again.");
            }

            if (!$order) {
                unset($_SESSION["pending_order_cancellation"]);
                $redirectProfileWithFlash("error", "That order cannot be cancelled.");
            }
            if (!appAuthorizationCustomerCanCancelOrder($profile, $order, time())) {
                unset($_SESSION["pending_order_cancellation"]);
                $redirectProfileWithFlash("error", "This order can't be cancelled in its current state.");
            }

            $_SESSION["pending_order_cancellation"] = (int) $orderId;
            header("Location: profile.php", true, 303);
            exit;
        }

        unset($_SESSION["pending_order_cancellation"]);
        try {
            $pdo->beginTransaction();
            $cancelled = cancelAppOrderWithinTransaction($pdo, (int) $orderId, $userId, "customer");
            $pdo->commit();
            $successMessage = $cancelled["refunded_store_credit"]
                ? "Your order was cancelled successfully. "
                    . number_format((float) $cancelled["final_amount"], 2) . " EGP was returned to your Store Credit."
                : "Your order was cancelled successfully. No payment refund was due.";
            $redirectProfileWithFlash("success", $successMessage);
        } catch (DomainException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $redirectProfileWithFlash("error", $exception->getMessage());
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Customer order cancellation failed: " . get_class($exception));
            $redirectProfileWithFlash("error", "We couldn't cancel this order right now. Please try again.");
        }
    }

    elseif ($action === "dismiss_cancel_order") {
        $orderId = filter_var($_POST["order_id"] ?? null, FILTER_VALIDATE_INT);
        if ($orderId && (int) ($_SESSION["pending_order_cancellation"] ?? 0) === (int) $orderId) {
            unset($_SESSION["pending_order_cancellation"]);
        }
        header("Location: profile.php", true, 303);
        exit;
    }

    elseif ($action === "update_profile") {
        $name = $_POST["full_name"] ?? "";
        $phone = $_POST["phone"] ?? "";
        $name = is_string($name) ? trim($name) : "";
        $phone = is_string($phone) ? $phone : "";

        if (preg_match('/\A.{1,150}\z/us', $name) !== 1) {
            $_SESSION["profile_form_values"] = ["full_name" => $name, "phone" => $phone];
            $redirectProfileWithFlash("error", "Enter a valid name.");
        }
        if (!isValidEgyptianMobileNumber($phone)) {
            $_SESSION["profile_form_values"] = ["full_name" => $name, "phone" => $phone];
            $redirectProfileWithFlash("error", "Please enter a valid 11-digit Egyptian mobile number starting with 010, 011, 012 or 015.");
        }

        try {
            $updateStmt = $pdo->prepare("UPDATE users SET full_name = :full_name, phone = :phone WHERE id = :user_id");
            $updateStmt->execute(["full_name" => $name, "phone" => $phone, "user_id" => $userId]);
            $_SESSION["user_name"] = $name;
            unset($_SESSION["profile_form_values"]);
            $redirectProfileWithFlash("success", "Your profile has been updated.");
        } catch (PDOException $exception) {
            error_log("Profile update failed: " . get_class($exception));
            $_SESSION["profile_form_values"] = ["full_name" => $name, "phone" => $phone];
            $redirectProfileWithFlash("error", "We couldn't update your profile right now. Please try again later.");
        }
    }

    else {
        unset($_SESSION["pending_order_cancellation"]);
        $redirectProfileWithFlash("error", "That request is not available.");
    }
}

if ($_SERVER["REQUEST_METHOD"] === "GET") {
    $profileFlash = $_SESSION["profile_flash"] ?? null;
    unset($_SESSION["profile_flash"]);
    $profileFormValues = $_SESSION["profile_form_values"] ?? null;
    unset($_SESSION["profile_form_values"]);
    if (is_array($profileFormValues)) {
        $profile["full_name"] = (string) ($profileFormValues["full_name"] ?? $profile["full_name"]);
        $profile["phone"] = (string) ($profileFormValues["phone"] ?? $profile["phone"]);
    }
}

$ordersStmt = $pdo->prepare("
    SELECT id, user_id, final_amount, payment_method, payment_status, order_status,
           created_at, UNIX_TIMESTAMP(created_at) AS created_epoch
    FROM orders
    WHERE user_id = :user_id
    ORDER BY created_at DESC, id DESC
");
$ordersStmt->execute(["user_id" => $userId]);
$orders = $ordersStmt->fetchAll();

$pendingCancellationOrder = null;
$pendingOrderId = filter_var($_SESSION["pending_order_cancellation"] ?? null, FILTER_VALIDATE_INT);
if ($pendingOrderId) {
    foreach ($orders as $order) {
        if ((int) $order["id"] === (int) $pendingOrderId) {
            if (appAuthorizationCustomerCanCancelOrder($profile, $order, time())) {
                $pendingCancellationOrder = $order;
            }
            break;
        }
    }
    if ($pendingCancellationOrder === null) {
        unset($_SESSION["pending_order_cancellation"]);
    }
}
$orderItems = [];
if (!empty($orders)) {
    $orderPlaceholders = [];
    $orderParameters = [];

    foreach ($orders as $index => $order) {
        $placeholder = ":order_id_" . $index;
        $orderPlaceholders[] = $placeholder;
        $orderParameters["order_id_" . $index] = (int) $order["id"];
    }

    $itemsStmt = $pdo->prepare("
        SELECT order_id, product_name, quantity, subtotal
        FROM order_items
        WHERE order_id IN (" . implode(", ", $orderPlaceholders) . ")
        ORDER BY id ASC
    ");
    $itemsStmt->execute($orderParameters);

    foreach ($itemsStmt->fetchAll() as $item) {
        $orderItems[(int) $item["order_id"]][] = $item;
    }
}

$orderStatusLabels = [
    "pending" => "Order placed",
    "processing" => "Being prepared",
    "shipped" => "On the way",
    "delivered" => "Delivered",
    "cancelled" => "Cancelled"
];
$orderStatusSteps = [
    "pending" => 0,
    "processing" => 1,
    "shipped" => 2,
    "delivered" => 3
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | VELOURA</title>
    <link rel="stylesheet" href="assets/css/style.css?v=2">
    <script src="assets/js/egyptian-mobile-validation.js" defer></script>
    <script src="assets/js/session-security.js?v=3" defer></script>
</head>
<body>

<?php require __DIR__ . '/partials/store-header.php'; ?>

<main class="profile-page">
    <div class="profile-container">
        <div class="profile-heading">
            <p class="subtitle">MY VELOURA</p>
            <h1>Your Profile</h1>
            <p>Manage your personal information and account details.</p>
        </div>

        <?php if (is_array($profileFlash) && isset($profileFlash["message"])): ?>
            <p class="profile-feedback<?= ($profileFlash["type"] ?? "") === "error" ? " profile-error" : "" ?>"
                role="<?= ($profileFlash["type"] ?? "") === "error" ? "alert" : "status" ?>">
                <?= htmlspecialchars((string) $profileFlash["message"], ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <div class="profile-grid">
            <section class="profile-overview">
                <div class="profile-avatar" aria-hidden="true">V</div>
                <p class="profile-overview-label">SIGNED IN AS</p>
                <h2><?= htmlspecialchars($profile["full_name"], ENT_QUOTES, 'UTF-8') ?></h2>
                <p class="profile-overview-email">
                    <?= htmlspecialchars($profile["email"], ENT_QUOTES, 'UTF-8') ?>
                </p>
                <p class="profile-overview-phone">
                    <?= htmlspecialchars($profile["phone"] ?? "Phone not added", ENT_QUOTES, 'UTF-8') ?>
                </p>

                <div class="profile-credit">
                    <span>Store credit</span>
                    <strong><?= number_format((float) $profile["store_credit"], 2) ?> EGP</strong>
                </div>
            </section>

            <section class="profile-form-card">
                <h2>Personal information</h2>
                <p>Keep your account details up to date.</p>

                <form method="POST" action="profile.php" class="profile-form">
                    <input type="hidden" name="action" value="update_profile">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>"
                    >

                    <div class="profile-form-group">
                        <label for="full_name">Full name</label>
                        <input
                            type="text"
                            id="full_name"
                            name="full_name"
                            autocomplete="name"
                            maxlength="150"
                            value="<?= htmlspecialchars($profile["full_name"], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label for="email">Email address</label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            autocomplete="email"
                            maxlength="254"
                            value="<?= htmlspecialchars($profile["email"], ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                        <small>Email addresses cannot be changed from this page.</small>
                    </div>

                    <div class="profile-form-group">
                        <div class="phone-label-row">
                            <label for="phone">Phone number</label>
                            <span class="egypt-phone-flag" role="img" aria-label="Egypt">🇪🇬</span>
                        </div>
                        <input
                            type="tel"
                            id="phone"
                            name="phone"
                            autocomplete="tel"
                            inputmode="numeric"
                            pattern="01[0125][0-9]{8}"
                            title="Please enter a valid 11-digit Egyptian mobile number starting with 010, 011, 012 or 015."
                            aria-describedby="profile-phone-error"
                            data-egyptian-mobile
                            value="<?= htmlspecialchars($profile["phone"] ?? "", ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                        <small id="profile-phone-error" class="phone-validation-message" aria-live="polite"></small>
                    </div>

                    <button type="submit">Save Changes</button>
                </form>

                <a class="profile-back-link" href="products.php">Continue shopping</a>
            </section>
        </div>

        <section class="profile-security-card" aria-labelledby="profile-security-heading">
            <div class="profile-security-copy">
                <p class="profile-security-eyebrow">ACCOUNT SECURITY</p>
                <h2 id="profile-security-heading">Account Security</h2>
                <p>Manage your account sessions and protect your account.</p>
            </div>

            <div class="profile-security-action">
                <h3>Sign out of all devices</h3>
                <p>Sign out of your account on all devices, including this one. You will need to sign in again.</p>
                <form
                    id="sign-out-all-devices-form"
                    method="POST"
                    action="profile.php"
                    data-sign-out-all-devices
                >
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>"
                    >
                    <input type="hidden" name="action" value="sign_out_all_devices">
                    <button type="submit" class="profile-security-button">SIGN OUT OF ALL DEVICES</button>
                </form>
            </div>
        </section>

        <dialog
            class="profile-security-dialog"
            id="sign-out-all-devices-dialog"
            aria-labelledby="sign-out-all-devices-title"
            aria-describedby="sign-out-all-devices-description"
        >
            <h2 id="sign-out-all-devices-title">Sign out of all devices?</h2>
            <p id="sign-out-all-devices-description">
                This will end all your active sessions, including your current session.
            </p>
            <div class="profile-security-dialog-actions">
                <button type="button" class="profile-security-cancel" data-dialog-cancel>Cancel</button>
                <button
                    type="submit"
                    class="profile-security-confirm"
                    form="sign-out-all-devices-form"
                    data-dialog-confirm
                >Sign Out</button>
            </div>
        </dialog>

        <dialog
            class="profile-security-dialog"
            id="cancel-order-dialog"
            aria-labelledby="cancel-order-title"
            aria-describedby="cancel-order-description"
        >
            <h2 id="cancel-order-title">Cancel this order?</h2>
            <p id="cancel-order-description"></p>
            <div class="profile-security-dialog-actions">
                <button type="button" class="profile-security-cancel" data-cancel-order-keep>Keep Order</button>
                <button type="button" class="profile-security-confirm" data-cancel-order-confirm>
                    Confirm Cancellation
                </button>
            </div>
        </dialog>

        <?php if ($pendingCancellationOrder !== null): ?>
            <?php
            $pendingRefund = $pendingCancellationOrder["payment_method"] === "store_credit"
                && $pendingCancellationOrder["payment_status"] === "paid";
            ?>
            <section class="profile-cancel-fallback" aria-labelledby="cancel-order-fallback-title">
                <h2 id="cancel-order-fallback-title">Cancel order #<?= (int) $pendingCancellationOrder["id"] ?>?</h2>
                <?php if ($pendingRefund): ?>
                    <p><?= number_format((float) $pendingCancellationOrder["final_amount"], 2) ?> EGP will be refunded to your Store Credit.</p>
                <?php elseif (
                    $pendingCancellationOrder["payment_method"] === "cash_on_delivery"
                    && $pendingCancellationOrder["payment_status"] === "pending"
                ): ?>
                    <p>This Cash on Delivery order is unpaid; no payment refund is due.</p>
                <?php else: ?>
                    <p>No payment refund is due. This action cannot be undone.</p>
                <?php endif; ?>
                <div class="profile-security-dialog-actions">
                    <form method="POST" action="profile.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="dismiss_cancel_order">
                        <input type="hidden" name="order_id" value="<?= (int) $pendingCancellationOrder["id"] ?>">
                        <button type="submit" class="profile-security-cancel">Keep Order</button>
                    </form>
                    <form method="POST" action="profile.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="cancel_order">
                        <input type="hidden" name="order_id" value="<?= (int) $pendingCancellationOrder["id"] ?>">
                        <input type="hidden" name="cancel_confirmed" value="1">
                        <button type="submit" class="profile-security-confirm">Confirm Cancellation</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>

        <section class="profile-orders">
            <div class="profile-orders-heading">
                <div>
                    <p class="subtitle">YOUR PURCHASES</p>
                    <h2>Order history</h2>
                </div>
                <span><?= count($orders) ?> <?= count($orders) === 1 ? "order" : "orders" ?></span>
            </div>

            <?php if (empty($orders)): ?>
                <div class="profile-no-orders">
                    <h3>No orders yet</h3>
                    <p>Your orders and their delivery progress will appear here.</p>
                    <a href="products.php" class="secondary-btn">Explore the collection</a>
                </div>
            <?php else: ?>
                <div class="profile-order-list">
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $status = $order["order_status"];
                        $statusLabel = $orderStatusLabels[$status]
                            ?? ucfirst(str_replace("_", " ", $status));
                        $isCancelled = $status === "cancelled";
                        $currentStep = $orderStatusSteps[$status] ?? 0;
                        ?>

                        <article class="profile-order-card">
                            <div class="profile-order-header">
                                <div>
                                    <p class="profile-order-number">ORDER #<?= (int) $order["id"] ?></p>
                                    <time datetime="<?= htmlspecialchars($order["created_at"], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= date("M j, Y", strtotime($order["created_at"])) ?>
                                    </time>
                                </div>
                                <span class="order-status-badge<?= $isCancelled ? " is-cancelled" : "" ?>">
                                    <?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <?php if ($isCancelled): ?>
                                <p class="order-cancelled-note">This order was cancelled.</p>
                            <?php else: ?>
                                <ol class="order-tracking" aria-label="Order progress">
                                    <?php
                                    $trackingSteps = ["Placed", "Preparing", "Shipped", "Delivered"];
                                    foreach ($trackingSteps as $stepIndex => $stepLabel):
                                        $stepClass = $stepIndex < $currentStep
                                            ? "is-complete"
                                            : ($stepIndex === $currentStep ? "is-current" : "");
                                    ?>
                                        <li class="<?= $stepClass ?>"
                                            <?= $stepIndex === $currentStep ? 'aria-current="step"' : "" ?>>
                                            <span><?= $stepLabel ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>

                            <ul class="profile-order-items">
                                <?php foreach ($orderItems[(int) $order["id"]] ?? [] as $item): ?>
                                    <li>
                                        <span>
                                            <?= htmlspecialchars($item["product_name"], ENT_QUOTES, 'UTF-8') ?>
                                            <small> x <?= (int) $item["quantity"] ?></small>
                                        </span>
                                        <strong><?= number_format((float) $item["subtotal"], 2) ?> EGP</strong>
                                    </li>
                                <?php endforeach; ?>
                            </ul>

                            <div class="profile-order-footer">
                                <span><?= htmlspecialchars(appOrderPaymentSummaryLabel($order), ENT_QUOTES, 'UTF-8') ?></span>
                                <strong><?= number_format((float) $order["final_amount"], 2) ?> EGP</strong>
                            </div>
                            <?php if (appAuthorizationCustomerCanCancelOrder($profile, $order, time())): ?>
                                <?php $orderRefundAmount = $order["payment_method"] === "store_credit" && $order["payment_status"] === "paid"
                                    ? number_format((float) $order["final_amount"], 2, ".", "")
                                    : "0.00"; ?>
                                <form class="profile-cancel-order" method="POST" action="profile.php" data-cancel-order data-order-number="<?= (int) $order["id"] ?>" data-refund-amount="<?= htmlspecialchars($orderRefundAmount, ENT_QUOTES, 'UTF-8') ?>" data-payment-method="<?= htmlspecialchars($order["payment_method"], ENT_QUOTES, 'UTF-8') ?>" data-payment-status="<?= htmlspecialchars($order["payment_status"], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="cancel_order">
                                    <input type="hidden" name="order_id" value="<?= (int) $order["id"] ?>">
                                    <input type="hidden" name="cancel_confirmed" value="0">
                                    <button type="submit" class="profile-cancel-order-button">Cancel order</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</main>

</body>
</html>
