-- Migration 002: resolver (URL stabil per canal) + valabilitate streamuri
--
-- 1. channels.public_id        : id opac, aleatoriu, fix pe viață -> /iptv/<public_id>.m3u8
-- 2. channels.needs_refresh    : setat de resolver când cineva cere un canal expirat/fără stream
--    channels.last_requested_at: ultima cerere pe link-ul stabil (ordonează coada de reîmprospătare)
-- 3. source_channels.refresh_every_min : intervalul de reverificare setat în scanner (per canal)
-- 4. source_streams.valid_until: până când se presupune că streamul merge (UTC, ISO 8601 cu Z)
--
-- NULL la valid_until = scannerul nu a dat nicio informație de valabilitate
-- (streamul ok e considerat proaspăt).

ALTER TABLE channels ADD COLUMN public_id TEXT;
ALTER TABLE channels ADD COLUMN needs_refresh INTEGER NOT NULL DEFAULT 0;
ALTER TABLE channels ADD COLUMN last_requested_at TEXT;

ALTER TABLE source_channels ADD COLUMN refresh_every_min INTEGER;

ALTER TABLE source_streams ADD COLUMN valid_until TEXT;

-- Canalele deja existente primesc câte un public_id (randomblob se evaluează per rând).
UPDATE channels SET public_id = lower(hex(randomblob(8))) WHERE public_id IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS idx_channels_public_id ON channels(public_id);

-- Canalele noi (create de SyncProcessor, care nu știe de public_id) primesc id-ul automat.
CREATE TRIGGER IF NOT EXISTS trg_channels_public_id
AFTER INSERT ON channels
WHEN NEW.public_id IS NULL
BEGIN
    UPDATE channels SET public_id = lower(hex(randomblob(8))) WHERE id = NEW.id;
END;

-- Coada „wanted": doar canalele marcate, ordonate după ultima cerere.
CREATE INDEX IF NOT EXISTS idx_channels_needs_refresh
    ON channels(last_requested_at) WHERE needs_refresh = 1;
