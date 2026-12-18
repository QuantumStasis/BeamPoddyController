# BeamPoddy device protocol — schema v2

Paired devices connect to the Controller through HTTPS `remote.php?op=...`. Management applications enqueue commands in the Controller's PostgreSQL database using `controller_enqueue`. JSON responses use `Cache-Control: no-store`.

## Operations

| Operation | Method | Authentication | Result |
| --- | --- | --- | --- |
| `claim` | POST | One-time setup code | Per-device token, `schemaVersion:2`, device ID, API URL and polling interval |
| `device.version` | GET | Device bearer | Latest command ID and outstanding count |
| `device.poll` | GET | Device bearer | Up to 50 ordered commands for the authenticated device |
| `device.push` | POST | Device bearer | Atomic acknowledgement and new device-reported state |
| `device.sync` | GET/POST | Device bearer | Account documents and expected-revision conflict handling |

The code is a 43-character URL-safe secret, SHA-256-digested in `pairing_codes`, expires in five minutes and is consumed once. Claim request:

```json
{"code":"ONE_TIME_CODE","deviceName":"Living room"}
```

Pairing offers are created in `pairing_codes` by `bin/manage.php` or an authorized management application. The setup link ends in `#code=ONE_TIME_CODE&type=hub`. The Android app claims using `POST /controller/remote.php?op=claim` and stores the returned bearer privately. The returned `api` must match the authenticated configured HTTPS origin/path. Do not follow bearer-bearing redirects.

## Poll, acknowledgement and state

A device can cheaply request `GET ?op=device.version` to learn whether new commands exist, then `GET ?op=device.poll&after=LAST_ID`. A command looks like:

```json
{"schemaVersion":2,"commands":[{"id":1,"action":"playback.pause","args":{},"createdAt":"2026-12-17T14:00:00+00:00"}],"nextId":2,"serverTime":1797516000}
```

The server caps each poll at 50 commands and bounds the cursor by the last acknowledged command. Each device receives sequential command IDs using a row-locked PostgreSQL transaction. Each device has its own `last_applied_id` and separate queue.

After recording the device's actual attempt and current state, the app posts:

```json
{"schemaVersion":2,"lastApplied":1,"state":{"playback":{"isPlaying":false}}}
```

The server locks that device row, rejects backwards, future and gapped acknowledgements, upserts `device_states`, advances `last_applied_id` and deletes only acknowledged commands in one transaction. A successful response such as `{"ok":true,"acknowledged":1}` confirms the state and acknowledgement were saved.

The phone must persist its in-flight marker before potentially destructive work and treat crash/retry uncertainty as uncertain rather than automatically running the command again. The local manager policy remains authoritative, including a standing Full control grant if the user enabled one on the phone.

## Account synchronization

`GET ?op=device.sync` returns the account's `revision` and documents keyed by `document_key`. The supported document keys are `playlists`, `queue`, `subscriptions`, `schedules`, `settings`. To update one document, POST:

```json
{"key":"playlists","expectedRevision":0,"body":{"items":[]}}
```

The server locks the owning account, checks the expected document revision and returns `409` on a conflict. Accepted updates increment the account synchronization revision and record the updating device. A document is limited to 1 MiB.

## Command actions

Management applications authorize the caller and use `controller_enqueue(account_id, device_id, action, arguments)`. The database function validates the allowlisted action, JSON arguments, device/account association and revocation. The Android app applies its local permissions and argument checks.

| Namespace | Actions |
| --- | --- |
| state | `state.request` |
| playlists | `playlist.create`, `playlist.delete`, `playlist.rename`, `playlist.replace`, `playlist.add`, `playlist.remove`, `playlist.move`, `playlist.link`, `playlist.pause`, `playlist.detach`, `playlist.sync`, `playlist.options`, `playlist.source` |
| subscriptions | `feed.subscribe`, `feed.unsubscribe`, `feed.rename`, `feed.refresh` |
| queue | `queue.replace`, `queue.add`, `queue.remove`, `queue.move`, `queue.clear` |
| playback | `playback.play`, `playback.pause`, `playback.resume`, `playback.next`, `playback.previous`, `playback.seek`, `playback.stop` |
| device settings | `settings.update` |
| schedules | `schedule.list`, `schedule.create`, `schedule.update`, `schedule.enable`, `schedule.delete` |

All `args` values are JSON objects, including `{}`. Phone-side schedule types are `playlist`, `podcast`, `episode`; supported frequencies are `once`, `daily`, `weekly`. `onceAt` uses epoch milliseconds and the weekly `daysMask` uses Monday=1 through Sunday=64. An existing locally granted Full control mode allows supported actions without a new prompt per command, subject to the phone's validation and any playlist ownership restrictions.

## PostgreSQL interface

The Controller installation provides accounts, pairing offers, devices, command queues, reported state and sync documents. Its restricted PHP role consumes pairing codes, authenticates devices, delivers commands and accepts state and document updates.

Management applications use their own PostgreSQL logins to enqueue commands for authorized accounts. See [Database setup](DATABASE.md) for role grants, account provisioning and the atomic command function. The Android player checks its local management permissions when executing commands. See [Player integration](CLIENT_INTEGRATION.md) and [Security](../SECURITY.md).
