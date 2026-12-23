<?php
declare(strict_types=1);

function sendAppSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }

    header("X-Content-Type-Options: nosniff");
    header("X-Frame-Options: DENY");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Permissions-Policy: camera=(), microphone=(), geolocation=(self)");
    header("Cache-Control: no-store, private");
    header_remove("X-Powered-By");
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: https://images.unsplash.com; connect-src 'self'");

    $httpsValue = strtolower((string) ($_SERVER["HTTPS"] ?? ""));
    if (in_array($httpsValue, ["on", "1", "https"], true)) {
        header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
    }
}
