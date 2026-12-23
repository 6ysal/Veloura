
<?php
require_once __DIR__ . '/../config/session.php';
startAppSession();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../app/coupons.php';
require_once __DIR__ . '/../app/validation.php';
require_once __DIR__ . '/../app/orders.php';

$userId = requireActiveAccount($pdo, "../app/auth/login.php");

$storeSettings = [
    "shipping_fee" => "50",
    "free_shipping_threshold" => "1000"
];
$settingsStmt = $pdo->query("
    SELECT setting_key, setting_value
    FROM store_settings
    WHERE setting_key IN ('shipping_fee', 'free_shipping_threshold')
");
foreach ($settingsStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
    $storeSettings[$setting["setting_key"]] = $setting["setting_value"];
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$error = "";
$storedCouponCode = $_SESSION["applied_coupon"] ?? "";
$couponCode = is_string($storedCouponCode) ? $storedCouponCode : "";
$couponDiscount = 0.0;
$couponNotice = "";
$success = false;
$orderId = null;

// Shipping settings
$shippingFee = (float) $storeSettings["shipping_fee"];
$freeShippingThreshold = (float) $storeSettings["free_shipping_threshold"];

// Apply a coupon without placing the order.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["apply_coupon"])) {
    $csrfToken = $_POST["csrf_token"] ?? "";
    $couponInput = $_POST["coupon_code"] ?? "";
    $couponCode = is_string($couponInput) ? strtoupper(trim($couponInput)) : "";

    if (!is_string($csrfToken) || !hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        $error = "Invalid request. Please refresh the page and try again.";
    } elseif ($couponCode === "" || strlen($couponCode) > 64) {
        $error = "Enter a valid coupon code.";
    } else {
        try {
            $subtotalStmt = $pdo->prepare("
                SELECT COALESCE(SUM(p.price * ci.quantity), 0)
                FROM carts c
                JOIN cart_items ci ON ci.cart_id = c.id
                JOIN products p ON p.id = ci.product_id
                WHERE c.user_id = :user_id AND p.status = 'active'
            ");
            $subtotalStmt->execute(["user_id" => $userId]);
            $couponSubtotal = (float) $subtotalStmt->fetchColumn();

            $emailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :user_id");
            $emailStmt->execute(["user_id" => $userId]);
            $userEmail = (string) $emailStmt->fetchColumn();

            $coupon = findEligibleCoupon(
                $pdo,
                $couponCode,
                $userId,
                $userEmail,
                $couponSubtotal
            );
            appApplyCouponToSession($_SESSION, $coupon);
            $couponCode = $coupon["code"];
            $couponDiscount = $coupon["discount"];
            $couponNotice = "Coupon applied successfully.";
        } catch (DomainException $e) {
            unset($_SESSION["applied_coupon"]);
            $error = $e->getMessage();
        } catch (PDOException $e) {
            error_log("Coupon validation failed: " . $e->getMessage());
            $error = "We couldn't check this coupon right now. Please try again.";
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["remove_coupon"])) {
    $csrfToken = $_POST["csrf_token"] ?? "";
    if (!is_string($csrfToken) || !hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        $error = "Invalid request. Please refresh the page and try again.";
    } else {
        unset($_SESSION["applied_coupon"]);
        $couponCode = "";
        $couponDiscount = 0.0;
        $couponNotice = "Coupon removed.";
    }
}

// Handle order submission
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    !isset($_POST["apply_coupon"]) &&
    !isset($_POST["remove_coupon"])
) {

    if (
        !isset($_POST["csrf_token"]) ||
        !is_string($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page and try again.";
    } else {

        $couponInput = $_POST["coupon_code"] ?? "";
        $couponCode = is_string($couponInput) ? strtoupper(trim($couponInput)) : "";
        $shippingNameInput = $_POST["shipping_name"] ?? "";
        $shippingPhoneInput = $_POST["shipping_phone"] ?? "";
        $shippingAddressInput = $_POST["shipping_address"] ?? "";
        $paymentMethodInput = $_POST["payment_method"] ?? "";
        $shippingName = is_string($shippingNameInput) ? trim($shippingNameInput) : "";
        $shippingPhone = is_string($shippingPhoneInput) ? $shippingPhoneInput : "";
        $shippingAddress = is_string($shippingAddressInput) ? trim($shippingAddressInput) : "";
        $paymentMethod = is_string($paymentMethodInput) ? $paymentMethodInput : "";

        if (
            preg_match('/\A.{1,150}\z/us', $shippingName) !== 1 ||
            $shippingAddress === "" ||
            strlen($shippingAddress) > 2000
        ) {
            $error = "Please enter valid shipping information.";
        } elseif (
            !isValidEgyptianMobileNumber($shippingPhone)
        ) {
            $error = "Please enter a valid 11-digit Egyptian mobile number starting with 010, 011, 012 or 015.";
        } elseif (
            !in_array($paymentMethod, ["cash_on_delivery", "store_credit"], true)
        ) {
            $error = "Please select a valid payment method.";
        } else {

            try {

                $pdo->beginTransaction();

                // Lock user's cart
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM carts
                    WHERE user_id = :user_id
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute(["user_id" => $userId]);
                $cart = $stmt->fetch();

                if (!$cart) {
                    throw new DomainException("Your shopping cart is empty.");
                }

                $cartId = (int) $cart["id"];

                // Get cart products and lock inventory rows
                $stmt = $pdo->prepare("
                    SELECT
                        ci.product_id,
                        ci.quantity,
                        p.name,
                        p.price,
                        p.stock,
                        p.status
                    FROM cart_items ci
                    JOIN products p ON p.id = ci.product_id
                    WHERE ci.cart_id = :cart_id
                    FOR UPDATE
                ");

                $stmt->execute(["cart_id" => $cartId]);
                $items = $stmt->fetchAll();

                if (empty($items)) {
                    throw new DomainException("Your shopping cart is empty.");
                }

                $subtotal = 0;

                foreach ($items as $item) {

                    if ($item["status"] !== "active") {
                        throw new DomainException(
                            "A product in your cart is no longer available."
                        );
                    }

                    if ((int) $item["quantity"] > (int) $item["stock"]) {
                        throw new DomainException(
                            "Insufficient stock for " . $item["name"]
                        );
                    }

                    $subtotal +=
                        (float) $item["price"] * (int) $item["quantity"];
                }
                $subtotal = round($subtotal, 2);

                // Calculate shipping
                $shippingAmount = $subtotal >= $freeShippingThreshold ? 0.0 : round($shippingFee, 2);

                // Lock user balance
                $stmt = $pdo->prepare("
                    SELECT store_credit, email
                    FROM users
                    WHERE id = :user_id
                    FOR UPDATE
                ");

                $stmt->execute(["user_id" => $userId]);
                $user = $stmt->fetch();

                if (!$user) {
                    throw new DomainException("User account not found.");
                }

                $coupon = null;
                $couponId = null;
                $discountAmount = 0;
                if ($couponCode !== "") {
                    if (strlen($couponCode) > 64) {
                        throw new DomainException("Enter a valid coupon code.");
                    }

                    $coupon = findEligibleCoupon(
                        $pdo,
                        $couponCode,
                        $userId,
                        (string) $user["email"],
                        $subtotal,
                        true
                    );
                    $couponId = $coupon["id"];
                    $discountAmount = $coupon["discount"];
                }

                $finalAmount = appCalculateCheckoutFinalAmount($subtotal, $discountAmount, $shippingAmount);
                $storeCredit = (float) $user["store_credit"];

                // Check store credit
                if (
                    $paymentMethod === "store_credit" &&
                    $storeCredit < $finalAmount
                ) {
                    throw new DomainException(
                        "Insufficient store credit. Your available balance is " .
                        number_format($storeCredit, 2) . " EGP."
                    );
                }

                // Set payment and order status
                if ($paymentMethod === "store_credit") {
                    $paymentStatus = "paid";
                    $orderStatus = "processing";
                } else {
                    $paymentStatus = "pending";
                    $orderStatus = "pending";
                }

                // Create order
                $stmt = $pdo->prepare("
                    INSERT INTO orders (
                        user_id,
                        coupon_id,
                        total_amount,
                        discount_amount,
                        shipping_amount,
                        final_amount,
                        payment_method,
                        payment_status,
                        order_status,
                        shipping_name,
                        shipping_phone,
                        shipping_address
                    ) VALUES (
                        :user_id,
                        :coupon_id,
                        :total_amount,
                        :discount_amount,
                        :shipping_amount,
                        :final_amount,
                        :payment_method,
                        :payment_status,
                        :order_status,
                        :shipping_name,
                        :shipping_phone,
                        :shipping_address
                    )
                ");

                $stmt->execute([
                    "user_id" => $userId,
                    "coupon_id" => $couponId,
                    "total_amount" => $subtotal,
                    "discount_amount" => $discountAmount,
                    "shipping_amount" => $shippingAmount,
                    "final_amount" => $finalAmount,
                    "payment_method" => $paymentMethod,
                    "payment_status" => $paymentStatus,
                    "order_status" => $orderStatus,
                    "shipping_name" => $shippingName,
                    "shipping_phone" => $shippingPhone,
                    "shipping_address" => $shippingAddress
                ]);

                $orderId = (int) $pdo->lastInsertId();

                if ($coupon !== null) {
                    $couponUpdate = $pdo->prepare("
                        UPDATE coupons
                        SET used_count = used_count + 1
                        WHERE id = :coupon_id
                          AND status = 'active'
                          AND (max_uses IS NULL OR used_count < max_uses)
                    ");
                    $couponUpdate->execute(["coupon_id" => $couponId]);

                    if ($couponUpdate->rowCount() !== 1) {
                        throw new DomainException("This coupon has already been used.");
                    }

                    $redemptionStmt = $pdo->prepare("
                        INSERT INTO coupon_redemptions (coupon_id, user_id, order_id)
                        VALUES (:coupon_id, :user_id, :order_id)
                    ");
                    $redemptionStmt->execute([
                        "coupon_id" => $couponId,
                        "user_id" => $userId,
                        "order_id" => $orderId
                    ]);
                }

                // Save order items and decrease stock
                foreach ($items as $item) {

                    $quantity = (int) $item["quantity"];
                    $price = (float) $item["price"];
                    $itemSubtotal = $price * $quantity;

                    $stmt = $pdo->prepare("
                        INSERT INTO order_items (
                            order_id,
                            product_id,
                            product_name,
                            unit_price,
                            quantity,
                            subtotal
                        ) VALUES (
                            :order_id,
                            :product_id,
                            :product_name,
                            :unit_price,
                            :quantity,
                            :subtotal
                        )
                    ");

                    $stmt->execute([
                        "order_id" => $orderId,
                        "product_id" => $item["product_id"],
                        "product_name" => $item["name"],
                        "unit_price" => $price,
                        "quantity" => $quantity,
                        "subtotal" => $itemSubtotal
                    ]);

                    $stmt = $pdo->prepare("
                        UPDATE products
                        SET stock = stock - :quantity
                        WHERE id = :product_id
                        AND stock >= :check_quantity
                    ");

                    $stmt->execute([
                        "quantity" => $quantity,
                        "product_id" => $item["product_id"],
                        "check_quantity" => $quantity
                    ]);

                    if ($stmt->rowCount() !== 1) {
                        throw new DomainException(
                            "Stock could not be updated. Please try again."
                        );
                    }
                }

                // Deduct store credit if selected
                if ($paymentMethod === "store_credit") {
                    deductAppStoreCreditWithinTransaction(
                        $pdo,
                        $userId,
                        $orderId,
                        $finalAmount
                    );
                }

                // Empty cart after successful order
                $stmt = $pdo->prepare("
                    DELETE FROM cart_items
                    WHERE cart_id = :cart_id
                ");

                $stmt->execute(["cart_id" => $cartId]);

                $pdo->commit();
                unset($_SESSION["applied_coupon"]);

                header(
                    "Location: checkout.php?success=1&order_id=" . $orderId
                );
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e instanceof DomainException) {
                    $error = $e->getMessage();
                } else {
                    error_log("Checkout failed: " . get_class($e));
                    $error = "We couldn't place your order right now. Please try again.";
                }
            }
        }
    }
}

// Successful order confirmation
if (isset($_GET["success"], $_GET["order_id"])) {

    $requestedOrderId = filter_var(
        $_GET["order_id"],
        FILTER_VALIDATE_INT
    );

    if ($requestedOrderId) {

        $stmt = $pdo->prepare("
            SELECT id, final_amount, payment_method, order_status
            FROM orders
            WHERE id = :order_id AND user_id = :user_id
            LIMIT 1
        ");

        $stmt->execute([
            "order_id" => $requestedOrderId,
            "user_id" => $userId
        ]);

        $confirmedOrder = $stmt->fetch();

        if ($confirmedOrder) {
            $success = true;
            $orderId = (int) $confirmedOrder["id"];
        }
    }
}

// Get current cart
$cartItems = [];
$subtotal = 0;
$cartId = null;

$stmt = $pdo->prepare("
    SELECT id
    FROM carts
    WHERE user_id = :user_id
    LIMIT 1
");

$stmt->execute(["user_id" => $userId]);
$cart = $stmt->fetch();

if ($cart) {

    $cartId = (int) $cart["id"];

    $stmt = $pdo->prepare("
        SELECT
            ci.product_id,
            ci.quantity,
            p.name,
            p.price,
            p.stock
        FROM cart_items ci
        JOIN products p ON p.id = ci.product_id
        WHERE ci.cart_id = :cart_id
    ");

    $stmt->execute(["cart_id" => $cartId]);
    $cartItems = $stmt->fetchAll();

    foreach ($cartItems as $item) {
        $subtotal +=
            (float) $item["price"] * (int) $item["quantity"];
    }
}

$shippingAmount = $subtotal >= $freeShippingThreshold ? 0 : $shippingFee;
$coupon = null;
if ($couponCode !== "" && !$success) {
    try {
        $emailStmt = $pdo->prepare("SELECT email FROM users WHERE id = :user_id");
        $emailStmt->execute(["user_id" => $userId]);
        $coupon = findEligibleCoupon(
            $pdo,
            $couponCode,
            $userId,
            (string) $emailStmt->fetchColumn(),
            $subtotal
        );
        $couponDiscount = $coupon["discount"];
    } catch (DomainException $e) {
        if ($couponNotice === "") {
            $couponNotice = $e->getMessage();
        }
        unset($_SESSION["applied_coupon"]);
        $coupon = null;
        $couponDiscount = 0.0;
    } catch (PDOException $e) {
        error_log("Coupon summary validation failed: " . $e->getMessage());
        if ($couponNotice === "") {
            $couponNotice = "We couldn't check this coupon right now.";
        }
        $coupon = null;
        $couponDiscount = 0.0;
    }
}
$finalAmount = max(0, $subtotal - $couponDiscount) + $shippingAmount;

// Get user's available credit
$stmt = $pdo->prepare("
    SELECT store_credit
    FROM users
    WHERE id = :user_id
");

$stmt->execute(["user_id" => $userId]);
$credit = (float) $stmt->fetchColumn();
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Checkout | VELOURA</title>

    <link rel="stylesheet" href="assets/css/style.css?v=2">
    <script src="assets/js/egyptian-mobile-validation.js" defer></script>

    <link rel="stylesheet" href="assets/css/pages.css">
</head>

<body>

<?php require __DIR__ . '/partials/store-header.php'; ?>

<?php if ($success): ?>

    <main class="checkout-success">

        <h1>Thank You for Your Order!</h1>

        <p>Your order has been placed successfully.</p>

        <p>
            Order Number:
            <strong>#<?= $orderId ?></strong>
        </p>

        <p>
            Total:
            <strong>
                <?= number_format(
                    (float) $confirmedOrder["final_amount"],
                    2
                ) ?> EGP
            </strong>
        </p>

        <p>
            Payment Method:
            <strong>
                <?= $confirmedOrder["payment_method"] === "store_credit"
                    ? "Store Credit"
                    : "Cash on Delivery" ?>
            </strong>
        </p>

        <a href="products.php" class="primary-btn">
            Continue Shopping
        </a>

    </main>

<?php else: ?>

    <main class="checkout-page">

        <h1>Checkout</h1>

        <?php if ($error): ?>
            <div class="checkout-alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if (empty($cartItems)): ?>

            <div class="checkout-box">
                <h2>Your cart is empty</h2>
                <a href="products.php" class="primary-btn">
                    Explore Products
                </a>
            </div>

        <?php else: ?>

            <div class="checkout-grid">

                <div>

                    <form method="POST" action="checkout.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= htmlspecialchars(
                                $_SESSION["csrf_token"],
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        >

                        <div class="checkout-box">

                            <h2>Shipping Information</h2>

                            <div class="checkout-form-group">
                                <label for="shipping_name">
                                    Full Name
                                </label>

                                <input
                                    type="text"
                                    id="shipping_name"
                                    name="shipping_name"
                                    maxlength="150"
                                    value="<?= htmlspecialchars(
                                        is_string($_POST["shipping_name"] ?? null)
                                            ? $_POST["shipping_name"]
                                            : (string) ($_SESSION["user_name"] ?? ""),
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    required
                                >
                            </div>

                            <div class="checkout-form-group">
                                <div class="phone-label-row">
                                    <label for="shipping_phone">Phone Number</label>
                                    <span class="egypt-phone-flag" role="img" aria-label="Egypt">🇪🇬</span>
                                </div>

                                <input
                                    type="tel"
                                    id="shipping_phone"
                                    name="shipping_phone"
                                    inputmode="numeric"
                                    pattern="01[0125][0-9]{8}"
                                    title="Please enter a valid 11-digit Egyptian mobile number starting with 010, 011, 012 or 015."
                                    aria-describedby="checkout-phone-error"
                                    data-egyptian-mobile
                                    value="<?= htmlspecialchars(
                                        is_string($_POST["shipping_phone"] ?? null) ? $_POST["shipping_phone"] : "",
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    required
                                >
                                <small id="checkout-phone-error" class="phone-validation-message" aria-live="polite"></small>
                            </div>

                            <div class="checkout-form-group">
                                <label for="shipping_address">
                                    Delivery Address
                                </label>

                                <textarea
                                    id="shipping_address"
                                    name="shipping_address"
                                    maxlength="2000"
                                    required
                                ><?= htmlspecialchars(
                                    is_string($_POST["shipping_address"] ?? null) ? $_POST["shipping_address"] : "",
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?></textarea>
                            </div>

                        </div>

                        <div class="checkout-box">

                            <h2>Discount Code</h2>
                            <div class="checkout-form-group">
                                <label for="coupon_code">Enter Coupon Code</label>
                                <input
                                    type="text"
                                    id="coupon_code"
                                    name="coupon_code"
                                    maxlength="64"
                                    value="<?= htmlspecialchars($couponCode, ENT_QUOTES, 'UTF-8') ?>"
                                    autocomplete="off"
                                >
                            </div>
                            <?php if ($couponNotice !== ""): ?>
                                <p class="coupon-message <?= $error !== "" ? "error" : "" ?>">
                                    <?= htmlspecialchars($couponNotice, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>
                            <button
                                type="submit"
                                name="apply_coupon"
                                value="1"
                                class="checkout-submit checkout-apply"
                                formnovalidate
                            >
                                Apply Coupon
                            </button>
                            <?php if ($couponCode !== ""): ?>
                                <button
                                    type="submit"
                                    name="remove_coupon"
                                    value="1"
                                    class="checkout-submit checkout-apply checkout-remove"
                                    formnovalidate
                                >
                                    Remove Coupon
                                </button>
                            <?php endif; ?>

                        </div>

                        <div class="checkout-box">

                            <h2>Payment Method</h2>

                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="cash_on_delivery"
                                    <?= ($_POST["payment_method"] ?? "cash_on_delivery") === "cash_on_delivery" ? "checked" : "" ?>
                                >
                                <span>Cash on Delivery</span>
                            </label>

                            <label class="payment-option">
                                <input
                                    type="radio"
                                    name="payment_method"
                                    value="store_credit"
                                    <?= ($_POST["payment_method"] ?? "") === "store_credit" ? "checked" : "" ?>
                                >
                                <span>
                                    Store Credit
                                    (Available:
                                    <?= number_format($credit, 2) ?> EGP)
                                </span>
                            </label>

                            <p class="checkout-note">
                                Store Credit will be deducted from your account
                                after successful order confirmation.
                            </p>

                            <button
                                type="submit"
                                class="checkout-submit"
                            >
                                Place Order
                            </button>

                        </div>

                    </form>

                </div>

                <div>

                    <div class="checkout-box">

                        <h2>Order Summary</h2>

                        <?php foreach ($cartItems as $item): ?>

                            <div class="checkout-summary-item">

                                <span>
                                    <?= htmlspecialchars(
                                        $item["name"],
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                    × <?= (int) $item["quantity"] ?>
                                </span>

                                <strong>
                                    <?= number_format(
                                        (float) $item["price"] *
                                        (int) $item["quantity"],
                                        2
                                    ) ?> EGP
                                </strong>

                            </div>

                        <?php endforeach; ?>

                        <div class="checkout-summary-item">
                            <span>Subtotal</span>
                            <strong>
                                <?= number_format($subtotal, 2) ?> EGP
                            </strong>
                        </div>

                        <?php if ($couponDiscount > 0): ?>
                            <div class="checkout-summary-item">
                                <span>Discount<?= $coupon ? " (" . htmlspecialchars($coupon["code"], ENT_QUOTES, 'UTF-8') . ")" : "" ?></span>
                                <strong>-<?= number_format($couponDiscount, 2) ?> EGP</strong>
                            </div>
                        <?php endif; ?>

                        <div class="checkout-summary-item">
                            <span>Shipping</span>
                            <strong>
                                <?= $shippingAmount == 0
                                    ? "FREE"
                                    : number_format($shippingAmount, 2) . " EGP" ?>
                            </strong>
                        </div>

                        <div class="checkout-summary-total">
                            <span>Total</span>
                            <span>
                                <?= number_format($finalAmount, 2) ?> EGP
                            </span>
                        </div>

                        <p class="checkout-note">
                            Free shipping on orders over <?= number_format($freeShippingThreshold, 2) ?> EGP.
                        </p>

                    </div>

                </div>

            </div>

        <?php endif; ?>

    </main>

<?php endif; ?>

</body>
</html>
