-- Migration 004: acces pe bază de invitații (utilizatori, coduri, limitare încercări).
-- Momentele sunt UTC, ISO 8601 cu Z (comparabile ca text).

CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL COLLATE NOCASE UNIQUE,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL
);

-- Se păstrează doar SHA-256 al codului. Starea se deduce din used_at / revoked_at / expires_at.
CREATE TABLE invite_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code_hash TEXT NOT NULL UNIQUE,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT,
    used_by_user_id INTEGER UNIQUE REFERENCES users(id),
    revoked_at TEXT,
    CHECK (used_at IS NULL OR revoked_at IS NULL)
);

CREATE TABLE registration_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    client_hash TEXT NOT NULL,
    attempted_at INTEGER NOT NULL
);

CREATE INDEX idx_registration_attempts_client ON registration_attempts(client_hash, attempted_at);
CREATE INDEX idx_registration_attempts_time ON registration_attempts(attempted_at);
