# PostgreSQL setup and management API

BeamPoddy Controller stores accounts, devices, command queues, reported state and synchronization documents in its own PostgreSQL database. Any server-side management application with an authorized database login can use the same schema and command function.

## Database installation

Create an empty PostgreSQL 14+ database and run the Controller installer as its database owner:

```sh
createdb beampoddy
psql -v ON_ERROR_STOP=1 -d beampoddy -f database/install.sql
```

The installer creates these tables:

| Table | Contents |
| --- | --- |
| `accounts` | Account IDs and synchronization revisions |
| `pairing_codes` | Hashed one-time setup codes and expiry |
| `devices` | Paired device IDs, hashed bearer tokens, queue cursors and revocation |
| `device_commands` | Ordered commands and JSON arguments |
| `device_states` | Most recently reported device state |
| `sync_documents` | Per-account playlists, queues, subscriptions, schedules and settings |

It also installs `controller_valid_action(text)` and `controller_enqueue(uuid, uuid, text, jsonb)`.

Use a dedicated database for the Controller. Back up the schema and runtime data together.

## Database roles

Run the following example grants as the database owner after creating the indicated login roles. Set passwords privately and replace the example role names as needed.

```sql
-- The PHP device API uses this role.
GRANT CONNECT ON DATABASE beampoddy TO beampoddy_controller;
GRANT USAGE ON SCHEMA public TO beampoddy_controller;
GRANT SELECT ON accounts, pairing_codes, devices, device_commands,
                device_states, sync_documents TO beampoddy_controller;
GRANT INSERT ON devices, device_states, sync_documents TO beampoddy_controller;
GRANT UPDATE (used_at) ON pairing_codes TO beampoddy_controller;
GRANT UPDATE (last_seen_at, last_applied_id) ON devices TO beampoddy_controller;
GRANT UPDATE (sync_revision) ON accounts TO beampoddy_controller;
GRANT UPDATE (state, received_at) ON device_states TO beampoddy_controller;
GRANT UPDATE (revision, body, updated_by_device, updated_at)
    ON sync_documents TO beampoddy_controller;
GRANT DELETE ON device_commands TO beampoddy_controller;

-- Each trusted management backend gets a separate database login.
GRANT CONNECT ON DATABASE beampoddy TO beampoddy_manager;
GRANT USAGE ON SCHEMA public TO beampoddy_manager;
GRANT SELECT ON devices TO beampoddy_manager;
GRANT EXECUTE ON FUNCTION controller_enqueue(uuid, uuid, text, jsonb)
    TO beampoddy_manager;
```

The management login belongs on a trusted server, with credentials unavailable to browsers and mobile clients. The application authenticates its users and checks their authorization for each requested account and device.

For account creation, pairing offers and revocation, use the local management command with a database administrator login or grant its role `INSERT` on `accounts` and `pairing_codes`, `SELECT` on `devices`, and `UPDATE(revoked_at)` on `devices`. An administrator using `enqueue` also needs the management grants above.

## Create an account and pair a device

Set these variables in the private shell environment:

```dotenv
BEAMPODDY_ADMIN_DATABASE_DSN=pgsql:host=127.0.0.1;port=5432;dbname=beampoddy
BEAMPODDY_ADMIN_DATABASE_USER=beampoddy_admin
BEAMPODDY_ADMIN_DATABASE_PASSWORD=YOUR_PRIVATE_ADMIN_PASSWORD
BEAMPODDY_PUBLIC_URL=https://controller.example.org/controller/remote.php
```

Run:

```sh
php bin/manage.php create-account
php bin/manage.php pair ACCOUNT_ID
php bin/manage.php devices ACCOUNT_ID
```

The pairing command prints a five-minute setup URL containing a random one-use code. The Android player redeems it for its individual token and device ID.

To revoke a paired device or enqueue a command:

```sh
php bin/manage.php revoke ACCOUNT_ID DEVICE_ID
php bin/manage.php enqueue ACCOUNT_ID DEVICE_ID playback.pause '{}'
```

## Enqueue commands from another application

A management backend uses a parameterized query over its restricted PostgreSQL connection:

```sql
SELECT controller_enqueue(
    :account_id, :device_id, :action, CAST(:arguments AS jsonb)
) AS command_id;
```

The function verifies the device belongs to the account, checks revocation and the supported action name, requires JSON object arguments, locks the device row and inserts the next numbered command atomically. It returns the command ID. Each device can have up to 200 queued commands, and command arguments are limited to 64 KiB. Invalid commands use PostgreSQL error code `22023`; a full queue returns `54000`.

Example values:

```text
account_id = an authorized account UUID
device_id  = a paired device UUID
action     = playback.pause
arguments  = {}
```

After the device processes the command and reports an acknowledgement, `last_applied_id` advances and the acknowledged queue entries are deleted. Read pending commands from `device_commands` and reported state from `device_states`. Each device maintains its own queue and cursor.

A management application can also create accounts, issue pairing codes, list or revoke devices, and read synchronization documents using appropriately granted table privileges. Use `bin/manage.php` as a working reference for these operations.

For the full action vocabulary, scheduling arguments, JSON document keys and device responses, see [Protocol](PROTOCOL.md).

## Database integration checks

Use a disposable `beampoddy_test` database for the test suite. Validate account/device matching, token revocation, unknown actions, JSON arguments, concurrent enqueue order, acknowledgement gaps and document revision conflicts. The tests install the same Controller schema used by new deployments.
