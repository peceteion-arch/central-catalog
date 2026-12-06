-- Migration 001: Initial catalog schema
-- Creates the core tables for the central catalog system

-- ------------------------------------------------------------------
-- F. schema_migrations - migration tracking
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
);

-- ------------------------------------------------------------------
-- A. sources - independent scan sources
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_key TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    type TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
);

-- ------------------------------------------------------------------
-- B. channels - central catalog channels
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS channels (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    tvg_id TEXT,
    tvg_name TEXT,
    group_name TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
);

-- ------------------------------------------------------------------
-- C. source_channels - mapping between source and central channels
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS source_channels (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    channel_id INTEGER NOT NULL,
    source_channel_key TEXT NOT NULL,
    embed_url TEXT,
    last_seen_at TEXT,
    missing_since TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),

    FOREIGN KEY (source_id) REFERENCES sources(id),
    FOREIGN KEY (channel_id) REFERENCES channels(id),

    UNIQUE(source_id, source_channel_key)
);

-- Indexes for performance
CREATE INDEX IF NOT EXISTS idx_source_channels_source_id ON source_channels(source_id);
CREATE INDEX IF NOT EXISTS idx_source_channels_channel_id ON source_channels(channel_id);

-- ------------------------------------------------------------------
-- D. source_streams - streams for a source channel entry
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS source_streams (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_channel_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    referer TEXT,
    status TEXT NOT NULL DEFAULT 'unknown',
    detail TEXT,
    found_at TEXT,
    last_check TEXT,
    last_ok TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),

    FOREIGN KEY (source_channel_id) REFERENCES source_channels(id),

    CHECK (status IN ('unknown', 'ok', 'dead', 'decoy', 'blocked', 'error'))
);

-- Indexes for performance
CREATE INDEX IF NOT EXISTS idx_source_streams_source_channel_id ON source_streams(source_channel_id);
CREATE INDEX IF NOT EXISTS idx_source_streams_status ON source_streams(status);

-- ------------------------------------------------------------------
-- E. scan_runs - synchronization job executions
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS scan_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    scan_id TEXT NOT NULL,
    schema_version INTEGER NOT NULL,
    scanner_version TEXT NOT NULL,
    started_at TEXT NOT NULL,
    finished_at TEXT,
    received_at TEXT NOT NULL,
    channel_count INTEGER NOT NULL DEFAULT 0,
    stream_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),

    FOREIGN KEY (source_id) REFERENCES sources(id),

    UNIQUE(source_id, scan_id)
);

-- Indexes for performance
CREATE INDEX IF NOT EXISTS idx_scan_runs_source_id ON scan_runs(source_id);
CREATE INDEX IF NOT EXISTS idx_scan_runs_scan_id ON scan_runs(scan_id);
CREATE INDEX IF NOT EXISTS idx_scan_runs_started_at ON scan_runs(started_at);
