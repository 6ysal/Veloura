<?php

require_once __DIR__ . '/../../config/session.php';
startAppSession();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/verification.php';
require_once __DIR__ . '/../security/rate_limit.php';
require_once __DIR__ . '/../security/events.php';
require_once __DIR__ . '/../validation.php';

$message = "";
$error = "";

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    $emailInput = $_POST["email"] ?? "";
    $csrfToken = $_POST["csrf_token"] ?? "";
    $email = is_string($emailInput) ? appNormalizeEmail($emailInput) : "";

    if (!is_string($csrfToken) || !hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        $error = "Your session expired. Please refresh the page and try again.";
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Enter a valid email address.";
    } else {
        try {
            $rateLimited = appRateLimitHitByPolicy($pdo, "resend_ip", appRateLimitClientAddress())
                || appRateLimitHitByPolicy($pdo, "resend_email", strtolower($email));
        } catch (Throwable) {
            $rateLimited = true;
        }

        if ($rateLimited) {
            recordAppSecurityEventSafely($pdo, "verification_rate_limited", null, "warning");
            $message = "If an unverified account exists and is eligible for a new link, an email will be sent. If it does not arrive, wait at least 60 seconds before trying again.";
        } else {
        $verificationToken = null;

        try {
            $pdo->beginTransaction();

            $userStmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE email = :email
                  AND email_verified_at IS NULL
                  AND status = 'active'
                LIMIT 1
                FOR UPDATE
            ");
            $userStmt->execute(["email" => $email]);
            $user = $userStmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {
                $cooldownStmt = $pdo->prepare("
                    SELECT created_at > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 60 SECOND)
                    FROM email_verification_tokens
                    WHERE user_id = :user_id
                    LIMIT 1
                    FOR UPDATE
                ");
                $cooldownStmt->execute(["user_id" => $user["id"]]);
                $isCoolingDown = $cooldownStmt->fetchColumn();

                if ($isCoolingDown === false || !(bool) $isCoolingDown) {
                    $verificationToken = issueEmailVerificationToken(
                        $pdo,
                        (int) $user["id"]
                    );
                }
            }

            $pdo->commit();

            if ($user && $verificationToken !== null) {
                try {
                    sendEmailVerificationLink($email, $verificationToken);
                    recordAppSecurityEventSafely($pdo, "verification_sent", (int) $user["id"]);
                } catch (Throwable $e) {
                    $error = "We couldn't send the email right now. If it does not arrive, wait at least 60 seconds before trying again.";
                }
            }

            if ($error === "") {
                $message = "If an unverified account exists and is eligible for a new link, an email will be sent. If it does not arrive, wait at least 60 seconds before trying again.";
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "We couldn't process the request right now. Please try again later.";
        }
        }
    }
} elseif (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET") {
    header("Allow: GET, POST");
    http_response_code(405);
    exit("Method not allowed.");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resend Verification | VELOURA</title>
    <link rel="stylesheet" href="../../public/assets/css/style.css?v=2">
    <link rel="stylesheet" href="../../public/assets/css/auth.css">
</head>
<body>
    <?php
    $headerPublicPrefix = "../../public/";
    $headerAuthPrefix = "./";
    require __DIR__ . '/../../public/partials/store-header.php';
    ?>
    <main class="auth-content">
        <section class="auth-form-wrapper">
            <a href="../../public/index.php" class="auth-logo">VELO<span>URA</span></a>
            <div class="auth-heading">
                <p class="eyebrow">ACCOUNT SECURITY</p>
                <h1>Resend Verification</h1>
                <p>Enter your email and we will send a fresh verification link if your account needs one.</p>
            </div>

            <?php if ($message !== ""): ?>
                <div class="auth-alert"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if ($error !== ""): ?>
                <div class="auth-alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <form method="POST" action="" class="auth-form">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>"
                >
                <div class="form-group">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" name="email" autocomplete="email" required>
                </div>
                <button type="submit" class="auth-button">SEND VERIFICATION LINK</button>
            </form>

            <p class="auth-switch"><a href="login.php">Back to Sign In</a></p>
        </section>
    </main>
</body>
</html>
