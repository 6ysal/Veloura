<?php

function issueEmailVerificationToken(PDO $pdo, int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash("sha256", $token);

    $stmt = $pdo->prepare("
        INSERT INTO email_verification_tokens (user_id, token_hash, expires_at)
        VALUES (:user_id, :token_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))
        ON DUPLICATE KEY UPDATE
            token_hash = VALUES(token_hash),
            expires_at = VALUES(expires_at),
            created_at = CURRENT_TIMESTAMP
    ");
    $stmt->execute([
        "user_id" => $userId,
        "token_hash" => $tokenHash
    ]);

    return $token;
}

function sendEmailVerificationLink(string $email, string $token): void
{
    require_once __DIR__ . '/../../config/mailer.php';

    $verifyUrl = getAppBaseUrl()
        . "/app/auth/verify.php?token="
        . rawurlencode($token);
    $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');
    $htmlBody = <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Welcome to Veloura</title>
    <style>
        @media only screen and (max-width: 620px) {
            .email-shell { padding: 20px 12px !important; }
            .email-brand { padding: 32px 24px 16px !important; }
            .email-gutter { padding-left: 24px !important; padding-right: 24px !important; }
            .email-cta-cell { padding-left: 12px !important; padding-right: 12px !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f2ebe5; color:#382b29; font-family:Arial, Helvetica, sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; border-collapse:collapse; background-color:#f2ebe5;">
        <tr>
            <td class="email-shell" align="center" style="padding:44px 16px;">
                <table role="presentation" class="email-card" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; max-width:600px; border:1px solid #eee6e0; border-radius:12px; background-color:#ffffff;">
                    <tr>
                        <td class="email-brand" align="center" style="padding:42px 40px 18px;">
                            <div style="font-family:Georgia, 'Times New Roman', serif; font-size:25px; font-weight:bold; letter-spacing:3px; color:#382b29;">VELOURA<span style="color:#b77b80;">.</span></div>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-gutter" align="center" style="padding:8px 40px 12px;">
                            <h1 style="margin:0; font-family:Georgia, 'Times New Roman', serif; font-size:30px; line-height:1.3; font-weight:normal; color:#382b29;">Welcome to Veloura</h1>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-gutter" align="center" style="padding:8px 48px 28px;">
                            <p style="margin:0; font-size:16px; line-height:1.8; color:#6f625e;">Thank you for joining Veloura.<br>Please confirm your email address to complete your account registration.</p>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-cta-cell" align="center" style="padding:0 32px 30px;">
                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="border-collapse:separate;">
                                <tr>
                                    <td align="center" bgcolor="#b77b80" style="border-radius:6px; background-color:#b77b80;">
                                        <a href="{$safeUrl}" style="display:inline-block; padding:16px 30px; border:1px solid #b77b80; border-radius:6px; color:#ffffff; font-family:Arial, Helvetica, sans-serif; font-size:13px; font-weight:bold; letter-spacing:1px; line-height:1.2; text-align:center; text-decoration:none;">VERIFY EMAIL ADDRESS</a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-gutter" style="padding:0 40px 28px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; border-collapse:collapse; background-color:#fbf8f4;">
                                <tr>
                                    <td style="padding:15px 18px; border-left:3px solid #b77b80; color:#6f625e; font-size:14px; line-height:1.6;">
                                        <strong style="color:#382b29;">This link expires in 15 minutes.</strong> For your security, please confirm your address soon.
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-gutter" align="center" style="padding:0 40px 34px;">
                            <p style="margin:0; color:#6f625e; font-size:13px; line-height:1.7;">If you did not create this account, you can safely ignore this email.</p>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:22px 24px; border-top:1px solid #eee6e0;">
                            <p style="margin:0; color:#8b5e62; font-family:Georgia, 'Times New Roman', serif; font-size:14px; font-weight:bold; letter-spacing:2px;">VELOURA.</p>
                            <p style="margin:7px 0 0; color:#9a8c86; font-size:11px; line-height:1.5;">The art of beauty.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;

    sendAppEmail(
        $email,
        "Verify your VELOURA account",
        $htmlBody,
        "Confirm your VELOURA email address: {$verifyUrl}\nThis link expires in 15 minutes."
    );
}
