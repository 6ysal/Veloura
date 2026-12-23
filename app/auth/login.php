
<?php

require_once __DIR__ . '/../../config/session.php';
startAppSession();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../security/rate_limit.php';
require_once __DIR__ . '/../security/events.php';
require_once __DIR__ . '/../validation.php';

if (isset($_SESSION["user_id"])) {
    header("Location: ../../public/index.php");
    exit;
}

$message = "";
$successMessage = "";
$loginNotice = $_SESSION["login_notice"] ?? null;
unset($_SESSION["login_notice"]);

if ($loginNotice === APP_SESSION_ALL_DEVICES_SUCCESS_MESSAGE) {
    $successMessage = APP_SESSION_ALL_DEVICES_SUCCESS_MESSAGE;
} elseif (
    $loginNotice === APP_SESSION_PERMISSIONS_CHANGED_MESSAGE
    || $loginNotice === APP_SESSION_REVOKED_MESSAGE
    || $loginNotice === APP_SESSION_INVALID_MESSAGE
) {
    $message = $loginNotice;
}

if ($message === "" && (($_GET["expired"] ?? "") === "1")) {
    $message = APP_SESSION_EXPIRED_MESSAGE;
}
$needsVerification = false;
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $emailInput = $_POST["email"] ?? "";
    $password = $_POST["password"] ?? "";
    $csrfToken = $_POST["csrf_token"] ?? "";
    $email = is_string($emailInput) ? appNormalizeEmail($emailInput) : "";

    if (!appCsrfTokenMatches($csrfToken)) {
        $message = "Your session expired. Please refresh the page and try again.";
    } elseif ($email === "" || !is_string($password) || $password === "") {

        $message = "Please enter your email and password.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $message = "Invalid email or password.";

    } else {

        $clientAddress = appRateLimitClientAddress();
        $accountKey = strtolower($email);
        try {
            $ipBlocked = appRateLimitExceededByPolicy($pdo, "login_ip", $clientAddress);
            $accountBlocked = appRateLimitExceededByPolicy($pdo, "login_account", $accountKey);
        } catch (Throwable) {
            $ipBlocked = true;
            $accountBlocked = true;
        }

        if ($ipBlocked || $accountBlocked) {
            recordAppSecurityEventSafely($pdo, "login_rate_limited", null, "warning");
            $message = "Invalid email or password. Please try again later.";
        } else {

        $accountLookupFailed = false;
        try {
            $stmt = $pdo->prepare(
                "SELECT id, full_name, email, password_hash, role, status, email_verified_at, session_version
                 FROM users
                 WHERE email = :email
                 LIMIT 1"
            );
            $stmt->execute(["email" => $email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $accountLookupFailed = true;
            $user = false;
        }

        if ($accountLookupFailed) {

            $message = "Sign in is temporarily unavailable. Please try again.";

        } elseif ($user && password_verify($password, $user["password_hash"])) {

            if ($user["status"] !== "active") {

                $message = "Your account is not active.";

            } elseif ($user["email_verified_at"] === null) {

                $message = "Please verify your email before signing in.";
                $needsVerification = true;

            } else {

                if (!establishAppAuthenticatedSession($user)) {
                    $message = "Sign in is temporarily unavailable. Please try again.";
                } else {
                    try {
                        appRateLimitReset($pdo, "login_account", $accountKey);
                    } catch (Throwable) {
                        error_log("VELOURA login rate-limit reset failed.");
                    }
                    recordAppSecurityEventSafely($pdo, "login_success", (int) $user["id"]);
                    $destination = $user["role"] === "admin"
                        ? "../../public/admin.php"
                        : "../../public/index.php";
                    header("Location: " . $destination);
                    exit;
                }
            }

        } else {
            try {
                appRateLimitHitByPolicy($pdo, "login_account", $accountKey);
                appRateLimitHitByPolicy($pdo, "login_ip", $clientAddress);
            } catch (Throwable) {
                // A storage failure does not reveal internal details to the visitor.
            }
            recordAppSecurityEventSafely($pdo, "login_failure", isset($user["id"]) ? (int) $user["id"] : null, "warning");
            $message = "Invalid email or password.";
        }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | VELOURA</title>

    <link rel="stylesheet" href="../../public/assets/css/style.css?v=2">
    <link rel="stylesheet" href="../../public/assets/css/auth.css">
    <script src="../../public/assets/js/password-toggle.js" defer></script>
</head>

<body>

    <?php
    $headerPublicPrefix = "../../public/";
    $headerAuthPrefix = "./";
    require __DIR__ . '/../../public/partials/store-header.php';
    ?>

    <main class="auth-container">

        <section class="auth-visual">
            <div class="visual-content">
                <p class="eyebrow">THE ART OF BEAUTY</p>
                <h2>Discover Your Natural Glow.</h2>
                <p>
                    Beauty begins with confidence. Discover products
                    that make you feel naturally beautiful.
                </p>
            </div>
        </section>

        <section class="auth-content">

            <div class="auth-form-wrapper">

                <a href="../../public/index.php" class="auth-logo">
                    VELO<span>URA</span>
                </a>

                <div class="auth-heading">
                    <p class="eyebrow">WELCOME BACK</p>
                    <h1>Sign In</h1>
                    <p>Enter your details to access your account.</p>
                </div>

                <?php if ($message !== ""): ?>
                    <div class="auth-alert">
                        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($successMessage !== ""): ?>
                    <div class="auth-alert auth-success" role="status">
                        <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <?php if ($needsVerification): ?>
                    <p class="auth-switch">
                        <a href="resend-verification.php">Resend verification email</a>
                    </p>
                <?php endif; ?>

                <form method="POST" action="" class="auth-form">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?php echo htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8'); ?>"
                    >

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            placeholder="Enter your email"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="form-group password-field">
                        <label for="password">Password</label>
                        <div class="password-input-wrap">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Enter your password"
                                autocomplete="current-password"
                                required
                            >
                            <button
                                type="button"
                                class="password-toggle"
                                data-password-toggle
                                aria-label="Show password"
                                aria-controls="password"
                                aria-pressed="false"
                            >
                                <svg class="password-eye" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="password-eye-off" viewBox="0 0 24 24" aria-hidden="true" focusable="false" hidden>
                                    <path d="m3 3 18 18"></path>
                                    <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"></path>
                                    <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15 15 0 0 1-3.1 3.8"></path>
                                    <path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10 10 0 0 0 4-.8"></path>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="auth-button">
                        SIGN IN
                    </button>

                </form>

                <p class="auth-switch">
                    Don't have an account?
                    <a href="register.php">Create Account</a>
                </p>

                <p class="auth-footer">
                    © 2026 VELOURA. All rights reserved.
                </p>

            </div>

        </section>

    </main>

</body>
</html>
