<?php
declare(strict_types=1);

/** Record an allowlisted security event without request data, credentials, or tokens. */
function recordAppSecurityEventSafely(PDO $pdo, string $eventType, ?int $userId = null, string $severity = "info"): void
{
    if (
        preg_match('/\A[a-z][a-z0-9_]{0,59}\z/', $eventType) !== 1 ||
        !in_array($severity, ["info", "warning", "critical"], true) ||
        ($userId !== null && $userId < 1)
    ) {
        throw new InvalidArgumentException("The security event is invalid.");
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO security_events (event_type, severity, user_id) VALUES (:event_type, :severity, :user_id)");
        $stmt->bindValue(":event_type", $eventType);
        $stmt->bindValue(":severity", $severity);
        $stmt->bindValue(":user_id", $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        if (!$stmt->execute()) {
            throw new RuntimeException("Security event write failed.");
        }
    } catch (Throwable) {
        // Telemetry must never break authentication or expose database details.
        error_log("VELOURA security event could not be recorded.");
    }
}
