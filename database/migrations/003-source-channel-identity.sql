-- Migration 003: identitate persistentă a canalelor (source_channels.source_channel_id)
--
-- source_channel_id este UUID v4 generat de scanner. ATENȚIE: nu are legătură cu
-- source_streams.source_channel_id, care este cheia străină (INTEGER) spre source_channels.id.
--
-- Unicitatea (source_id, source_channel_key) era o constrângere de tabel, deci tabelul trebuie
-- reconstruit. Toate id-urile se copiază identic; source_streams și channels nu se modifică.
--
-- Marcajul de mai jos cere Migratorului să oprească foreign_keys pe durata migrării (altfel
-- DROP TABLE este refuzat din cauza source_streams) și să verifice relațiile înainte de COMMIT.
-- migrator: foreign_keys=off

CREATE TABLE source_channels_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    channel_id INTEGER NOT NULL,
    source_channel_key TEXT NOT NULL,
    source_channel_id TEXT,
    embed_url TEXT,
    last_seen_at TEXT,
    missing_since TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
    refresh_every_min INTEGER,

    FOREIGN KEY (source_id) REFERENCES sources(id),
    FOREIGN KEY (channel_id) REFERENCES channels(id)
);

INSERT INTO source_channels_new (
    id, source_id, channel_id, source_channel_key, embed_url,
    last_seen_at, missing_since, created_at, updated_at, refresh_every_min
)
SELECT
    id, source_id, channel_id, source_channel_key, embed_url,
    last_seen_at, missing_since, created_at, updated_at, refresh_every_min
FROM source_channels;

-- Păstrează contorul AUTOINCREMENT: un id șters cândva nu trebuie refolosit.
INSERT INTO sqlite_sequence (name, seq)
SELECT 'source_channels_new', 0
WHERE NOT EXISTS (SELECT 1 FROM sqlite_sequence WHERE name = 'source_channels_new');

UPDATE sqlite_sequence
SET seq = MAX(seq, COALESCE((SELECT MAX(seq) FROM sqlite_sequence WHERE name = 'source_channels'), 0))
WHERE name = 'source_channels_new';

DROP TABLE source_channels;
ALTER TABLE source_channels_new RENAME TO source_channels;

CREATE INDEX idx_source_channels_source_id ON source_channels(source_id);
CREATE INDEX idx_source_channels_channel_id ON source_channels(channel_id);
CREATE INDEX idx_source_channels_key ON source_channels(source_id, source_channel_key);

-- O asociere per UUID în cadrul sursei (rândurile fără UUID nu intră în conflict: NULL != NULL).
CREATE UNIQUE INDEX idx_source_channels_uuid
    ON source_channels(source_id, source_channel_id);

-- Înregistrările legacy (fără UUID) rămân unice după cheia locală.
CREATE UNIQUE INDEX idx_source_channels_legacy_key
    ON source_channels(source_id, source_channel_key) WHERE source_channel_id IS NULL;
