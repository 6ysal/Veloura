-- Additive foundation for session revocation, rate limiting and security events.
-- Run only after checking the migration state with tools/validate_security_foundation.php.
-- This migration is intentionally one-shot; do not run it when its version is recorded.

CREATE TABLE schema_migrations (
    version VARCHAR(100) NOT NULL,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (version)
) ENGINE=InnoDB;

ALTER TABLE users
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER status;

CREATE TABLE rate_limits (
    bucket CHAR(64) NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    window_start DATETIME NOT NULL,
    PRIMARY KEY (bucket),
    KEY rate_limits_window_idx (window_start)
) ENGINE=InnoDB;

CREATE TABLE security_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type VARCHAR(60) NOT NULL,
    severity VARCHAR(10) NOT NULL DEFAULT 'info',
    user_id BIGINT UNSIGNED NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    details TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY security_events_type_created_idx (event_type, created_at),
    KEY security_events_user_idx (user_id, created_at),
    CONSTRAINT security_events_user_fk
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO schema_migrations (version)
VALUES ('20261218_security_foundation');
