-- Reset only disposable Controller test data. The test runner checks the DB name.
TRUNCATE TABLE device_commands, device_states, sync_documents, devices,
    pairing_codes, accounts RESTART IDENTITY CASCADE;
