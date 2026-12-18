# BeamPoddy player integration

The Android player uses the Controller's v2 HTTPS device API. The supported operations and JSON fields are defined in [Protocol](PROTOCOL.md). Account provisioning, pairing offers and command insertion use the [Controller PostgreSQL database](DATABASE.md).

## Pairing

1. Deploy `remote.php` and `setup.php` over HTTPS using the Controller's `BEAMPODDY_PUBLIC_URL`.
2. Create an account and a five-minute pairing offer with `bin/manage.php` or a management application's database connection.
3. Open the complete `setup.php#code=ONE_TIME_CODE&type=hub` link on the Android player.
4. POST `{"code":"ONE_TIME_CODE","deviceName":"Living room"}` to `remote.php?op=claim`. Verify that the returned `api` matches the trusted HTTPS Controller URL.
5. Store the returned per-device bearer in app-private storage. It is used in the `Authorization` header for subsequent device requests.

The pairing offer is single-use. Device revocation invalidates its bearer.

## Polling and command results

- Poll `device.version` for the latest command ID and outstanding count at the configured interval.
- Request `device.poll` when new commands exist; each response contains up to 50 sequential commands.
- Save the in-flight marker before a potentially destructive command, then apply its validated arguments according to the phone's selected manager permissions.
- POST `device.push` with `schemaVersion=2`, the last applied command ID and a JSON object containing the actual reported state.
- Resume polling after network loss using the stored acknowledgement cursor. Handle retried or interrupted commands without repeating side effects.

The player supports `sync_only`, `selected_playlists` and `full_control`, with optional `onlyOwnPlaylists` restrictions. A saved Full control grant is applied to eligible remote actions without individual prompts.

## Account synchronization

Use `device.sync` to read account documents and post document updates. Supported keys are `playlists`, `queue`, `subscriptions`, `schedules` and `settings`.

Pass `expectedRevision` when updating a document. On HTTP 409, fetch the current revision, reconcile changes and retry. Preserve local playback, queue, subscription and schedule state during a connection interruption.

## Verification

Run the Controller's database and transport tests against a disposable PostgreSQL database. On Android, test URL-based pairing, playback, queue and playlist edits, schedules, notification wake, foreground/background polling, disconnection/reconnection, bearer revocation and each supported manager permission mode.
