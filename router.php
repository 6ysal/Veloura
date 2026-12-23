<?php
declare(strict_types=1);

$root = __DIR__;
$denyApplicationRoute = static function (): void {
    require_once __DIR__ . "/app/security/headers.php";
    sendAppSecurityHeaders();
    http_response_code(404);
    exit;
};
$requestPath = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);
if (!is_string($requestPath)) {
    $denyApplicationRoute();
}
if ($requestPath === "/") {
    require $root . "/public/index.php";
    return true;
}

$relativePath = rawurldecode(ltrim($requestPath, "/"));
if ($relativePath === "" || str_contains($relativePath, "\\") || preg_match('/(?:^|\/)\.\.(?:\/|$)/', $relativePath)) {
    $denyApplicationRoute();
}
$segments = explode("/", $relativePath);
$blockedRoots = ["config", "database", "docs", "tests", "tools", "vendor", ".git", ".codex", "private-runtime"];
if (in_array(strtolower($segments[0]), $blockedRoots, true)) {
    $denyApplicationRoute();
}

$isPublicPage = count($segments) === 2 && $segments[0] === "public" && strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) === "php";
$isAuthEndpoint = in_array($relativePath, [
    "app/auth/login.php", "app/auth/logout.php", "app/auth/register.php",
    "app/auth/verify.php", "app/auth/resend-verification.php"
], true);
$isPublicAsset = str_starts_with($relativePath, "public/assets/")
    && in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), ["css", "js", "png", "jpg", "jpeg", "webp", "svg", "woff", "woff2"], true);
if (!$isPublicPage && !$isAuthEndpoint && !$isPublicAsset) {
    $denyApplicationRoute();
}

$resolvedPath = realpath($root . DIRECTORY_SEPARATOR . $relativePath);
if (!is_string($resolvedPath) || !str_starts_with($resolvedPath, $root . DIRECTORY_SEPARATOR) || !is_file($resolvedPath)) {
    $denyApplicationRoute();
}
return false;
