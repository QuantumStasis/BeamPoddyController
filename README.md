# BeamPoddy Controller

BeamPoddy Controller is a self-hosted PostgreSQL service for connecting and controlling BeamPoddy Android players. It supports multiple accounts and devices, remote playback, queues, playlists, schedules, and synchronization. Management applications submit commands through PostgreSQL; paired devices receive them over HTTPS.

The Controller includes its own database installation, device pairing, account-management commands and a documented SQL interface. The device transport uses schema v2.

## Install

### Requirements

- PHP 8.2+ with `pdo_pgsql`, PostgreSQL 14+, and an HTTPS-capable web server.
- A dedicated PostgreSQL database and credentials for the Controller runtime.
- A BeamPoddy Android player supporting the v2 setup link and device API.
- An HTTPS reverse proxy that preserves the `Authorization` header.

### Database

Create an empty database and install the Controller's tables and command function:

```sh
createdb beampoddy
psql -v ON_ERROR_STOP=1 -d beampoddy -f database/install.sql
```

The installer creates accounts, pairing offers, devices, command queues, reported state, synchronization documents, and the `controller_enqueue` SQL function. See [Database setup and management](docs/DATABASE.md) for role grants, the command interface, and examples.

### Web server

Serve the `public/` directory, for example at `https://controller.example.org/controller/`. Keep `src/`, `bin/`, `database/`, tests, and credentials outside the web root.

Set these variables in the private PHP-FPM or web-server environment:

```dotenv
BEAMPODDY_DATABASE_DSN=pgsql:host=db.example.org;port=5432;dbname=beampoddy;sslmode=verify-full
BEAMPODDY_DATABASE_USER=beampoddy_controller
BEAMPODDY_DATABASE_PASSWORD=YOUR_PRIVATE_RUNTIME_PASSWORD
BEAMPODDY_PUBLIC_URL=https://controller.example.org/controller/remote.php
```

Configure `remote.php` and `setup.php` over HTTPS. The configured public URL must match the Controller's external API address.

### Create an account and pair a player

Set `BEAMPODDY_ADMIN_DATABASE_DSN`, `BEAMPODDY_ADMIN_DATABASE_USER`, and `BEAMPODDY_ADMIN_DATABASE_PASSWORD` in your private shell environment. The administrative account needs permission to create accounts and pairing codes and manage devices.

```sh
php bin/manage.php create-account
php bin/manage.php pair ACCOUNT_ID
```

The first command prints an account UUID. The second prints a five-minute, single-use setup link. Open that link on the Android player and confirm pairing. The player receives its own bearer token, device ID, API URL and polling interval.

The management command also supports `devices ACCOUNT_ID`, `revoke ACCOUNT_ID DEVICE_ID`, and `enqueue ACCOUNT_ID DEVICE_ID ACTION JSON_OBJECT`.

## Connect a management application

A management app connects to PostgreSQL using its own restricted database credentials. It authenticates its users and selects an authorized account/device before calling the Controller's command function:

```sql
SELECT controller_enqueue(
    :account_id, :device_id, 'playback.pause', '{}'::jsonb
);
```

Use bound parameters for account IDs, device IDs, action names, and JSON arguments. The function locks the device queue, assigns the next command ID, inserts the command, and returns its ID. It validates supported action names, JSON object arguments, account/device membership and revocation.

Any management interface can use the database contract. The BeamPoddy Hub is one example of a management interface.

See [Database setup and management](docs/DATABASE.md) for account provisioning, SQL access and privilege examples, and [Protocol](docs/PROTOCOL.md) for all supported actions and data formats.

## Device API

Devices communicate with `remote.php?op=...` over HTTPS. Except for `claim`, requests use `Authorization: Bearer DEVICE_TOKEN`.

| Operation | Method | Purpose |
| --- | --- | --- |
| `claim` | POST | Redeem a one-time pairing code and receive device credentials |
| `device.version` | GET | Read the latest command ID and outstanding command count |
| `device.poll` | GET | Read up to 50 queued commands in ID order |
| `device.push` | POST | Acknowledge executed attempts and update device-reported state |
| `device.sync` | GET/POST | Read and update account documents with revision checks |

After pairing:

```sh
curl -fsS -H "Authorization: Bearer $DEVICE_TOKEN" \
  "https://controller.example.org/controller/remote.php?op=device.version"
```

The phone applies its locally selected management permissions and records command outcomes before sending acknowledgements. Command sequence gaps and conflicting document revisions are rejected. The supported wire format and payloads are documented in [Protocol](docs/PROTOCOL.md) and [Android player integration](docs/CLIENT_INTEGRATION.md).

## Tests

Use a disposable `beampoddy_test` PostgreSQL database. The test scripts recreate their fixture tables and reset all sample data.

```sh
sh tests/public-surface.sh

export BEAMPODDY_TEST_DB=1
export BEAMPODDY_DATABASE_DSN='pgsql:host=127.0.0.1;port=5432;dbname=beampoddy_test'
export BEAMPODDY_DATABASE_USER=beampoddy_test
export BEAMPODDY_DATABASE_PASSWORD='YOUR_PRIVATE_TEST_PASSWORD'
sh tests/controller-transport.sh
python3 tests/controller-adversarial.py
```

The transport suite covers pairing, device credentials, SQL command delivery, acknowledgements, state, document revisions, revocation and account isolation. The adversarial suite exercises concurrency, large queues, malformed requests and replay handling.

Before release, test real HTTPS, database grants, and URL-based pairing, playback, queues, playlists, schedules, notification wake, foreground/background polling and device management permissions with a current Android build.

## Security and licensing

Keep database credentials outside the web root. Grant management applications only the SQL privileges they need, and restrict account/device operations to authorized users. Pairing codes expire after five minutes; device bearer tokens are stored as SHA-256 digests and can be revoked.

The Controller is licensed under AGPL-3.0-or-later. See [Security](SECURITY.md), [LICENSE](LICENSE) and [NOTICE](NOTICE.md).
