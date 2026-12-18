-- BeamPoddy Controller PostgreSQL 14+ database installation.
-- Run once with a database owner. Keep application credentials outside the web root.
BEGIN;

CREATE TABLE IF NOT EXISTS accounts (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    sync_revision bigint NOT NULL DEFAULT 0 CHECK (sync_revision >= 0)
);

CREATE TABLE IF NOT EXISTS pairing_codes (
    code_digest char(64) PRIMARY KEY,
    account_id uuid NOT NULL REFERENCES accounts(id),
    used_at timestamptz,
    expires_at timestamptz NOT NULL
);
CREATE INDEX IF NOT EXISTS pairing_codes_account_idx ON pairing_codes(account_id);

CREATE TABLE IF NOT EXISTS devices (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    account_id uuid NOT NULL REFERENCES accounts(id),
    name text NOT NULL CHECK (length(trim(name)) BETWEEN 1 AND 100),
    token_digest char(64) NOT NULL UNIQUE,
    next_command_id bigint NOT NULL DEFAULT 1 CHECK (next_command_id >= 1),
    last_applied_id bigint NOT NULL DEFAULT 0 CHECK (last_applied_id >= 0),
    last_seen_at timestamptz,
    revoked_at timestamptz,
    UNIQUE (account_id, id),
    CHECK (last_applied_id < next_command_id)
);
CREATE INDEX IF NOT EXISTS devices_account_idx ON devices(account_id);

CREATE OR REPLACE FUNCTION controller_valid_action(value text) RETURNS boolean
LANGUAGE sql IMMUTABLE STRICT AS $$
 SELECT value = ANY(ARRAY[
   'state.request',
   'playlist.create', 'playlist.delete', 'playlist.rename', 'playlist.replace',
   'playlist.add', 'playlist.remove', 'playlist.move', 'playlist.link',
   'playlist.pause', 'playlist.detach', 'playlist.sync', 'playlist.options',
   'playlist.source',
   'feed.subscribe', 'feed.unsubscribe', 'feed.rename', 'feed.refresh',
   'queue.replace', 'queue.add', 'queue.remove', 'queue.move', 'queue.clear',
   'playback.play', 'playback.pause', 'playback.resume', 'playback.next',
   'playback.previous', 'playback.seek', 'playback.stop',
   'settings.update',
   'schedule.list', 'schedule.create', 'schedule.update', 'schedule.enable',
   'schedule.delete'
 ]::text[]);
$$;

CREATE TABLE IF NOT EXISTS device_commands (
    account_id uuid NOT NULL,
    device_id uuid NOT NULL,
    command_id bigint NOT NULL CHECK (command_id > 0),
    action text NOT NULL CHECK (controller_valid_action(action)),
    arguments jsonb NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(arguments) = 'object' AND octet_length(arguments::text) <= 65536),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (device_id, command_id),
    FOREIGN KEY (account_id, device_id) REFERENCES devices(account_id, id)
);
CREATE INDEX IF NOT EXISTS device_commands_account_idx ON device_commands(account_id, device_id);

CREATE TABLE IF NOT EXISTS device_states (
    device_id uuid PRIMARY KEY REFERENCES devices(id),
    state jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(state) = 'object'),
    received_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS sync_documents (
    account_id uuid NOT NULL REFERENCES accounts(id),
    document_key text NOT NULL CHECK (document_key IN
        ('playlists', 'queue', 'subscriptions', 'schedules', 'settings')),
    revision bigint NOT NULL CHECK (revision > 0),
    body jsonb NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    updated_by_device uuid REFERENCES devices(id),
    PRIMARY KEY (account_id, document_key)
);

-- Management clients queue commands through one atomic SQL call.
-- Callers authorize their own users/accounts before invoking it.
CREATE OR REPLACE FUNCTION controller_enqueue(
    p_account_id uuid, p_device_id uuid, p_action text,
    p_arguments jsonb DEFAULT '{}'::jsonb
) RETURNS bigint LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    command_number bigint;
    applied_number bigint;
BEGIN
    IF NOT controller_valid_action(p_action)
       OR jsonb_typeof(p_arguments) IS DISTINCT FROM 'object'
       OR octet_length(p_arguments::text) > 65536 THEN
        RAISE EXCEPTION 'Invalid command' USING ERRCODE = '22023';
    END IF;
    SELECT next_command_id, last_applied_id INTO command_number, applied_number FROM devices
     WHERE id = p_device_id AND account_id = p_account_id
       AND revoked_at IS NULL FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Device unavailable' USING ERRCODE = '22023';
    END IF;
    IF command_number - applied_number > 200 THEN
        RAISE EXCEPTION 'Command queue full' USING ERRCODE = '54000';
    END IF;
    INSERT INTO device_commands(account_id, device_id, command_id, action, arguments)
    VALUES(p_account_id, p_device_id, command_number, p_action, p_arguments);
    UPDATE devices SET next_command_id = next_command_id + 1
     WHERE id = p_device_id AND account_id = p_account_id;
    RETURN command_number;
END;
$$;
REVOKE ALL ON FUNCTION controller_enqueue(uuid, uuid, text, jsonb) FROM PUBLIC;

COMMIT;
