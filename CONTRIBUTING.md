# Contributing

Issues and focused pull requests are welcome. Explain the behavior changed, include tests for permissions and queue handling, and preserve the documented protocol fields.

Before submitting a pull request:

1. Run `sh tests/public-surface.sh` and PHP syntax checks.
2. Run `sh tests/controller-transport.sh` and `python3 tests/controller-adversarial.py` against a disposable PostgreSQL test database.
3. Include allowed and denied device-mode examples for new command actions.
4. Remove private hostnames, passwords, bearer tokens and device state from fixtures and logs.

Changes to `src/`, `public/` and `bin/` are offered under AGPL-3.0-or-later. The maintainer may request a separate, explicit contributor agreement for alternative licensing; an ordinary pull request does not transfer copyright or grant additional relicensing rights.

Report security vulnerabilities privately through GitHub's security reporting route where available.
