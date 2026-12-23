<?php

require_once __DIR__ . '/../../config/session.php';
startAppSession();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../security/rate_limit.php';
require_once __DIR__ . '/../security/events.php';
header("Referrer-Policy: no-referrer");

$verified = false;
$showConfirmation = false;
$message = "This verification link is invalid or has expired.";
$requestMethod = $_SERVER["REQUEST_METHOD"] ?? "GET";
$tokenInput = $requestMethod === "POST"
    ? ($_POST["verification_token"] ?? "")
    : ($_GET["token"] ?? "");
$token = is_string($tokenInput) ? $tokenInput : "";

if (preg_match('/\A[a-f0-9]{64}\z/i', $token) === 1) {
    $tokenHash = hash("sha256", $token);

    if ($requestMethod === "POST") {
        $csrfToken = $_POST["csrf_token"] ?? "";

        if (
            !is_string($csrfToken) ||
            !hash_equals($_SESSION["csrf_token"], $csrfToken)
        ) {
            $message = "Your session expired. Refresh this page and try again.";
        } else {
            $canVerify = false;
            try {
                $verifyAddress = appRateLimitClientAddress();
                if (appRateLimitExceededByPolicy($pdo, "verify_ip", $verifyAddress)) {
                    recordAppSecurityEventSafely($pdo, "verification_rate_limited", null, "warning");
                    $message = "This verification link is invalid or has expired.";
                } else {
                    appRateLimitHitByPolicy($pdo, "verify_ip", $verifyAddress);
                    $canVerify = true;
                }
            } catch (Throwable) {
                $message = "We couldn't verify your email right now. Please try again later.";
                http_response_code(500);
            }

            if ($canVerify) {
            try {
                $pdo->beginTransaction();

                $tokenStmt = $pdo->prepare("
                    SELECT user_id
                    FROM email_verification_tokens
                    WHERE token_hash = :token_hash
                      AND expires_at > UTC_TIMESTAMP()
                    LIMIT 1
                    FOR UPDATE
                ");
                $tokenStmt->execute(["token_hash" => $tokenHash]);
                $verification = $tokenStmt->fetch(PDO::FETCH_ASSOC);

                if ($verification) {
                    $updateStmt = $pdo->prepare("
                        UPDATE users
                        SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP())
                        WHERE id = :user_id
                    ");
                    $updateStmt->execute(["user_id" => $verification["user_id"]]);

                    $deleteStmt = $pdo->prepare("
                        DELETE FROM email_verification_tokens
                        WHERE user_id = :user_id AND token_hash = :token_hash
                    ");
                    $deleteStmt->execute([
                        "user_id" => $verification["user_id"],
                        "token_hash" => $tokenHash
                    ]);

                    $pdo->commit();
                    $verified = true;
                    $message = "Your email is verified. You can now sign in.";
                    recordAppSecurityEventSafely($pdo, "verification_confirmed", (int) $verification["user_id"]);
                } else {
                    $pdo->rollBack();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = "We couldn't verify your email right now. Please try again later.";
                http_response_code(500);
            }
            }
        }
    } elseif ($requestMethod === "GET") {
        try {
            $tokenStmt = $pdo->prepare("
                SELECT user_id
                FROM email_verification_tokens
                WHERE token_hash = :token_hash
                  AND expires_at > UTC_TIMESTAMP()
                LIMIT 1
            ");
            $tokenStmt->execute(["token_hash" => $tokenHash]);
            $showConfirmation = (bool) $tokenStmt->fetch(PDO::FETCH_ASSOC);

            if ($showConfirmation) {
                $message = "Confirm your email address to activate your account. This link expires in 15 minutes.";
            }
        } catch (Throwable $e) {
            $message = "We couldn't verify this link right now. Please try again later.";
            http_response_code(500);
        }
    } else {
        header("Allow: GET, POST");
        http_response_code(405);
        exit("Method not allowed.");
    }
} elseif ($requestMethod !== "GET" && $requestMethod !== "POST") {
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
    <title>Email Verification | VELOURA</title>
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
                <h1><?= $verified ? "Email Verified" : "Verification" ?></h1>
                <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <?php if ($showConfirmation): ?>
                <form method="POST" action="verify.php" class="auth-form">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION["csrf_token"], ENT_QUOTES, 'UTF-8') ?>"
                    >
                    <input
                        type="hidden"
                        name="verification_token"
                        value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>"
                    >
                    <button type="submit" class="auth-button">CONFIRM EMAIL</button>
                </form>
            <?php endif; ?>
            <p class="auth-switch">
                <a href="login.php"><?= $verified ? "Sign In" : "Return to Sign In" ?></a>
            </p>
        </section>
    </main>
</body>
</html>
