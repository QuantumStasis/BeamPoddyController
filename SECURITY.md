# Security

BeamPoddy Controller stores device credentials, account-scoped commands and synchronization documents in PostgreSQL. Pairing is single-use, and each device has its own token and command queue.

- Serve `public/` over HTTPS. Keep `src/`, `bin/`, `database/`, configuration, backups and logs outside the document root.
- Set `BEAMPODDY_DATABASE_DSN`, `BEAMPODDY_DATABASE_USER`, `BEAMPODDY_DATABASE_PASSWORD` and the public API URL privately in the PHP runtime environment.
- Use a separate administrative database login for the command-line management tool. Grant the PHP runtime only its required table and column privileges.
- Give each trusted management backend its own PostgreSQL credentials. The backend checks user authentication and account/device authorization before issuing commands.
- Use `controller_enqueue` to validate supported actions, account/device membership, revocation and JSON object arguments while locking the command queue.
- Pairing codes expire after five minutes and are consumed atomically. Device bearers are stored as SHA-256 digests, with individual revocation.
- Store device bearers in app-private storage and pass them through HTTPS `Authorization` headers. Protect pairing codes, session credentials and command contents in logs.
- Rate-limit pairing and device operations at the reverse proxy. Preserve the `Authorization` header and reject unexpected redirects that would carry credentials.
- The Android player applies locally selected management permissions. In-flight command markers and acknowledgements prevent unintended replay after connection failures.
- Back up PostgreSQL and server configuration securely. Restore into an isolated database and verify permissions, queued commands, account isolation and token revocation.

Before publishing, check HTTPS and database privileges against the actual deployment and test allowed/denied device operations.

Report vulnerabilities privately through GitHub's security reporting route where available.
