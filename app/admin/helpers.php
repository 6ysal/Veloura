<?php

require_once __DIR__ . '/../http-errors.php';
require_once __DIR__ . '/../security/events.php';
require_once __DIR__ . '/../security/authorization.php';

function adminRequireAccess(PDO $pdo): array
{
    if (!isset($_SESSION["user_id"])) {
        header("Location: ../app/auth/login.php");
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT id, full_name, email, role, status, email_verified_at, session_version
            FROM users
            WHERE id = :user_id
            LIMIT 1
        ");
        $stmt->execute(["user_id" => (int) $_SESSION["user_id"]]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        invalidateAppSessionForPermissionsChange();
    }

    if (!isAppAccountEligible($admin)) {
        destroyAppSession();
        header("Location: ../app/auth/login.php");
        exit;
    }

    requireAppSessionRoleMatch($admin["role"] ?? null);
    requireAppSessionVersionMatch($admin["session_version"] ?? null);

    if ($admin["role"] !== "admin") {
        recordAppSecurityEventSafely($pdo, "authorization_denied", (int) $admin["id"], "warning");
        renderForbiddenPage();
    }

    if (empty($_SESSION["csrf_token"])) {
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
    }

    header("Cache-Control: no-store, private");
    return $admin;
}

function adminEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adminCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' .
        adminEscape($_SESSION["csrf_token"]) . '">';
}

function adminOrderCancellationConfirmationToken(int $adminId, int $orderId): string
{
    if ($adminId <= 0 || $orderId <= 0 || !is_string($_SESSION["csrf_token"] ?? null)) {
        throw new InvalidArgumentException("An authenticated administrator session is required.");
    }

    $expiresAt = time() + 300;
    $message = "order-cancellation|" . $adminId . "|" . $orderId . "|" . $expiresAt;
    $signature = hash_hmac("sha256", $message, $_SESSION["csrf_token"]);

    return $expiresAt . "." . $signature;
}

function adminOrderCancellationConfirmationIsValid(
    int $adminId,
    int $orderId,
    string $token
): bool {
    if (
        $adminId <= 0 ||
        $orderId <= 0 ||
        !is_string($_SESSION["csrf_token"] ?? null) ||
        !preg_match('/\A([0-9]{10})\.([a-f0-9]{64})\z/D', $token, $matches)
    ) {
        return false;
    }

    $expiresAt = (int) $matches[1];
    if ($expiresAt < time() || $expiresAt > time() + 300) {
        return false;
    }

    $message = "order-cancellation|" . $adminId . "|" . $orderId . "|" . $expiresAt;
    $expectedSignature = hash_hmac("sha256", $message, $_SESSION["csrf_token"]);
    $tokenHash = hash("sha256", $token);
    $used = $_SESSION["admin_cancel_confirmation_used"] ?? [];

    if (!is_array($used) || isset($used[$tokenHash])) {
        return false;
    }

    return hash_equals($expectedSignature, $matches[2]);
}

function adminConsumeOrderCancellationConfirmation(int $orderId, string $token): void
{
    $tokenParts = explode(".", $token, 2);
    if (count($tokenParts) !== 2) {
        return;
    }

    $now = time();
    $used = $_SESSION["admin_cancel_confirmation_used"] ?? [];
    if (!is_array($used)) {
        $used = [];
    }
    foreach ($used as $hash => $expiresAt) {
        if (!is_int($expiresAt) || $expiresAt < $now) {
            unset($used[$hash]);
        }
    }
    if (count($used) >= 128) {
        $used = array_slice($used, -64, null, true);
    }

    $used[hash("sha256", $token)] = (int) $tokenParts[0];
    $_SESSION["admin_cancel_confirmation_used"] = $used;
    $pending = $_SESSION["admin_cancel_fallback"] ?? null;
    if (is_array($pending) && (int) ($pending["order_id"] ?? 0) === $orderId) {
        unset($_SESSION["admin_cancel_fallback"]);
    }
}

function adminOrderCancellationFields(
    int $adminId,
    int $orderId,
    bool $confirmed = false,
    bool $fallbackConfirmation = false
): string {
    $token = adminEscape(adminOrderCancellationConfirmationToken($adminId, $orderId));

    return '<input type="hidden" name="cancel_confirmed" value="' . ($confirmed ? "1" : "0") . '">' .
        '<input type="hidden" name="cancel_fallback_confirmation" value="' . ($fallbackConfirmation ? "1" : "0") . '">' .
        '<input type="hidden" name="cancel_confirmation_token" value="' . $token . '">';
}

function adminSetOrderCancellationFallback(int $adminId, int $orderId): void
{
    $_SESSION["admin_cancel_fallback"] = [
        "admin_id" => $adminId,
        "order_id" => $orderId,
        "expires_at" => time() + 300
    ];
}

function adminOrderCancellationFallbackMatches(int $adminId, int $orderId): bool
{
    $pending = $_SESSION["admin_cancel_fallback"] ?? null;
    if (
        !is_array($pending) ||
        (int) ($pending["admin_id"] ?? 0) !== $adminId ||
        (int) ($pending["order_id"] ?? 0) !== $orderId ||
        (int) ($pending["expires_at"] ?? 0) < time()
    ) {
        unset($_SESSION["admin_cancel_fallback"]);
        return false;
    }

    return true;
}

function adminSetFlash(string $type, string $message): void
{
    $_SESSION["admin_flash"] = [
        "type" => $type === "error" ? "error" : "success",
        "message" => $message
    ];
}

function adminRedirect(string $section, array $params = []): void
{
    if (!in_array($section, APP_ADMIN_SECTIONS, true)) {
        $section = "overview";
    }

    $query = array_merge(["section" => $section], $params);
    header("Location: admin.php?" . http_build_query($query), true, 303);
    exit;
}

function adminAudit(
    PDO $pdo,
    int $adminId,
    string $action,
    string $entityType,
    ?int $entityId = null,
    array $details = []
): void {
    $stmt = $pdo->prepare("
        INSERT INTO admin_audit_logs
            (admin_user_id, action, entity_type, entity_id, details, ip_address)
        VALUES
            (:admin_user_id, :action, :entity_type, :entity_id, :details, :ip_address)
    ");
    if ($stmt === false) {
        throw new RuntimeException("The administrative audit record could not be prepared.");
    }
    $encodedDetails = $details === []
        ? null
        : json_encode($details, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $ipAddress = filter_var($_SERVER["REMOTE_ADDR"] ?? null, FILTER_VALIDATE_IP)
        ? $_SERVER["REMOTE_ADDR"]
        : null;
    $stmt->bindValue(":admin_user_id", $adminId, PDO::PARAM_INT);
    $stmt->bindValue(":action", $action);
    $stmt->bindValue(":entity_type", $entityType);
    $stmt->bindValue(
        ":entity_id",
        $entityId,
        $entityId === null ? PDO::PARAM_NULL : PDO::PARAM_INT
    );
    $stmt->bindValue(
        ":details",
        $encodedDetails,
        $encodedDetails === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );
    $stmt->bindValue(
        ":ip_address",
        $ipAddress,
        $ipAddress === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );
    if (!$stmt->execute()) {
        throw new RuntimeException("The administrative audit record could not be saved.");
    }
}

function adminFetchPage(
    PDO $pdo,
    string $sql,
    string $countSql,
    array $params,
    int $requestedPage,
    int $perPage = 20
): array {
    $countStmt = $pdo->prepare($countSql);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $requestedPage), $pages);

    $stmt = $pdo->prepare($sql . " LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(":limit", $perPage, PDO::PARAM_INT);
    $stmt->bindValue(":offset", ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    return [
        "rows" => $stmt->fetchAll(PDO::FETCH_ASSOC),
        "total" => $total,
        "page" => $page,
        "pages" => $pages
    ];
}

function adminParseDateTime(?string $value, string $label): ?string
{
    if ($value === null || trim($value) === "") {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $value,
        new DateTimeZone("Africa/Cairo")
    );
    $errors = DateTimeImmutable::getLastErrors();
    if (
        !$date ||
        ($errors !== false && ($errors["warning_count"] > 0 || $errors["error_count"] > 0))
    ) {
        throw new DomainException("Enter a valid " . $label . ".");
    }

    return $date
        ->setTimezone(new DateTimeZone("UTC"))
        ->format("Y-m-d H:i:s");
}

function adminFormatDateTimeInput(?string $value): string
{
    if ($value === null || trim($value) === "") {
        return "";
    }

    $date = DateTimeImmutable::createFromFormat(
        "!Y-m-d H:i:s",
        $value,
        new DateTimeZone("UTC")
    );
    if (!$date) {
        return "";
    }

    return $date
        ->setTimezone(new DateTimeZone("Africa/Cairo"))
        ->format("Y-m-d\\TH:i");
}

function adminStoreProductImage(array $upload): ?array
{
    $error = $upload["error"] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new DomainException("The product image could not be uploaded.");
    }

    $tmpName = $upload["tmp_name"] ?? "";
    $size = (int) ($upload["size"] ?? 0);
    if (
        !is_string($tmpName) ||
        !is_uploaded_file($tmpName) ||
        $size < 1 ||
        $size > 3 * 1024 * 1024 ||
        filesize($tmpName) !== $size
    ) {
        throw new DomainException("Choose a valid image smaller than 3 MB.");
    }

    $imageInfo = @getimagesize($tmpName);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpName);
    $extensions = [
        "image/jpeg" => "jpg",
        "image/png" => "png",
        "image/webp" => "webp"
    ];
    if (
        !$imageInfo ||
        !isset($extensions[$mime]) ||
        $imageInfo["mime"] !== $mime ||
        $imageInfo[0] < 1 ||
        $imageInfo[1] < 1 ||
        $imageInfo[0] > 6000 ||
        $imageInfo[1] > 6000 ||
        $imageInfo[0] * $imageInfo[1] > 25000000
    ) {
        throw new DomainException("Only valid JPEG, PNG, or WebP images are allowed.");
    }

    $directory = realpath(__DIR__ . '/../../public/assets/images');
    if ($directory === false || !is_writable($directory)) {
        throw new RuntimeException("The product image directory is not writable.");
    }

    $filename = "admin-" . bin2hex(random_bytes(16)) . "." . $extensions[$mime];
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($tmpName, $destination)) {
        throw new RuntimeException("The product image could not be saved.");
    }

    return [
        "filename" => $filename,
        "path" => $destination
    ];
}

function adminDeleteGeneratedProductImage(?string $filename, PDO $pdo): void
{
    if (
        $filename === null ||
        !preg_match('/\Aadmin-[a-f0-9]{32}\.(?:jpg|png|webp)\z/i', basename($filename))
    ) {
        return;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE image = :image");
    $stmt->execute(["image" => $filename]);
    if ((int) $stmt->fetchColumn() !== 0) {
        return;
    }

    $directory = realpath(__DIR__ . '/../../public/assets/images');
    if ($directory === false) {
        return;
    }

    $path = $directory . DIRECTORY_SEPARATOR . basename($filename);
    if (is_file($path) && !unlink($path)) {
        error_log("Could not remove unused product image: " . basename($filename));
    }
}
