
<?php

require_once __DIR__ . '/../../config/session.php';
startAppSession();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/verification.php';
require_once __DIR__ . '/../security/rate_limit.php';
require_once __DIR__ . '/../security/events.php';
require_once __DIR__ . '/../validation.php';

if (isset($_SESSION["user_id"])) {
    header("Location: ../../public/index.php");
    exit;
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$message = "";
$showResendLink = false;

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $nameInput = $_POST["name"] ?? "";
    $emailInput = $_POST["email"] ?? "";
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";
    $csrfToken = $_POST["csrf_token"] ?? "";

    $name = is_string($nameInput) ? trim($nameInput) : "";
    $email = is_string($emailInput) ? appNormalizeEmail($emailInput) : "";

    if (!is_string($csrfToken) || !hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        $message = "Your session expired. Please refresh the page and try again.";
    } elseif (
        $name === "" ||
        $email === "" ||
        !is_string($password) ||
        !is_string($confirmPassword) ||
        $password === "" ||
        $confirmPassword === ""
    ) {
        $message = "All fields are required.";
    } elseif (
        preg_match('/\A.{1,150}\z/us', $name) !== 1 ||
        strlen($email) > 254 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $message = "Please enter a valid email address.";
    } elseif (strlen($password) < 8) {
        $message = "Password must be at least 8 characters.";
    } elseif ($password !== $confirmPassword) {
        $message = "Passwords do not match.";
    } else {
        $requestAllowed = true;
        try {
            $requestAllowed = !appRateLimitHitByPolicy($pdo, "register_ip", appRateLimitClientAddress())
                && !appRateLimitHitByPolicy($pdo, "register_email", strtolower($email));
        } catch (Throwable) {
            $requestAllowed = false;
        }

        if (!$requestAllowed) {
            recordAppSecurityEventSafely($pdo, "registration_rate_limited", null, "warning");
            $message = "We couldn't process this request right now. Please try again later.";
        } else {
        $checkEmail = $pdo->prepare(
            "SELECT id FROM users WHERE email = :email LIMIT 1"
        );
        $checkEmail->execute(["email" => $email]);

        if ($checkEmail->fetch()) {
            $message = "This email is already registered.";
        } else {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $verificationToken = null;

            try {
                $pdo->beginTransaction();

                $insertUser = $pdo->prepare("
                    INSERT INTO users (full_name, email, password_hash, email_verified_at)
                    VALUES (:full_name, :email, :password_hash, NULL)
                ");
                $insertUser->execute([
                    "full_name" => $name,
                    "email" => $email,
                    "password_hash" => $passwordHash
                ]);
                $userId = (int) $pdo->lastInsertId();
                $verificationToken = issueEmailVerificationToken($pdo, $userId);
                $pdo->commit();

                try {
                    sendEmailVerificationLink($email, $verificationToken);
                    $message = "Your account was created. Check your email for a verification link that expires in 15 minutes.";
                    recordAppSecurityEventSafely($pdo, "verification_sent", $userId);
                } catch (Throwable $e) {
                    $message = "Your account was created, but we couldn't send the verification email right now. Use the resend link below to try again.";
                }

                $showResendLink = true;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($e->getCode() === "23000") {
                    $message = "This email is already registered.";
                } else {
                    $message = "We couldn't create your account right now. Please try again later.";
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = "We couldn't create your account right now. Please try again later.";
            }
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
    <title>Create Account | VELOURA</title>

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
                    <p class="eyebrow">JOIN VELOURA</p>
                    <h1>Create Account</h1>
                    <p>Create your account and start your beauty journey.</p>
                </div>

                <?php if ($message !== ""): ?>
                    <div class="auth-alert">
                        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($showResendLink): ?>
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
                            <label for="name">Full Name</label>
                            <input
                                type="text"
                                id="name"
                                name="name"
                                placeholder="Enter your full name"
                                autocomplete="name"
                                required
                            >
                        </div>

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
                                    placeholder="At least 8 characters"
                                    autocomplete="new-password"
                                    minlength="8"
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

                        <div class="form-group password-field">
                            <label for="confirm_password">Confirm Password</label>
                            <div class="password-input-wrap">
                                <input
                                    type="password"
                                    id="confirm_password"
                                    name="confirm_password"
                                    placeholder="Confirm your password"
                                    autocomplete="new-password"
                                    required
                                >
                                <button
                                    type="button"
                                    class="password-toggle"
                                    data-password-toggle
                                    aria-label="Show password"
                                    aria-controls="confirm_password"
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
                            CREATE ACCOUNT
                        </button>

                    </form>

                    <p class="auth-switch">
                        Already have an account?
                        <a href="login.php">Sign In</a>
                    </p>

                <p class="auth-footer">
                    © 2026 VELOURA. All rights reserved.
                </p>

            </div>

        </section>

    </main>

</body>
</html>
