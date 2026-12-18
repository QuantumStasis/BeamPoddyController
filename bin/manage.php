<?php
declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Run from the command line with a restricted administrative database login.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$dsn = (string) getenv('BEAMPODDY_ADMIN_DATABASE_DSN');
$user = (string) getenv('BEAMPODDY_ADMIN_DATABASE_USER');
$password = (string) getenv('BEAMPODDY_ADMIN_DATABASE_PASSWORD');
if (!str_starts_with($dsn, 'pgsql:') || $user === '' || $password === '') {
    fwrite(STDERR, "Set BEAMPODDY_ADMIN_DATABASE_DSN, USER and PASSWORD.\n");
    exit(2);
}

$usage = "Usage:\n"
    . "  php bin/manage.php create-account\n"
    . "  php bin/manage.php pair ACCOUNT_ID\n"
    . "  php bin/manage.php devices ACCOUNT_ID\n"
    . "  php bin/manage.php revoke ACCOUNT_ID DEVICE_ID\n"
    . "  php bin/manage.php enqueue ACCOUNT_ID DEVICE_ID ACTION JSON_OBJECT\n";
$op = $argv[1] ?? '';
$argcExpected = ['create-account' => 2, 'pair' => 3, 'devices' => 3,
    'revoke' => 4, 'enqueue' => 6];
if (!isset($argcExpected[$op]) || $argc !== $argcExpected[$op]) {
    fwrite(STDERR, $usage);
    exit(2);
}
$uuid = static function (string $value): string {
    if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/iD', $value)) {
        throw new InvalidArgumentException('Invalid UUID');
    }
    return $value;
};
try {
    $db = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($op === 'create-account') {
        $id = $db->query('INSERT INTO accounts DEFAULT VALUES RETURNING id')->fetchColumn();
        echo $id, PHP_EOL;
    } elseif ($op === 'pair') {
        $account = $uuid($argv[2]);
        $publicUrl = (string) getenv('BEAMPODDY_PUBLIC_URL');
        if (!preg_match('~\Ahttps://[^/\s]+/[^?\s#]+/remote\.php\z~iD', $publicUrl)) {
            throw new InvalidArgumentException('Set BEAMPODDY_PUBLIC_URL to the HTTPS remote.php endpoint');
        }
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $q = $db->prepare("INSERT INTO pairing_codes(code_digest, account_id, expires_at)
                           VALUES(?, ?, now() + interval '5 minutes')");
        $q->execute([hash('sha256', $code), $account]);
        $setup = substr($publicUrl, 0, -strlen('remote.php')) . 'setup.php';
        echo $setup, '#code=', $code, '&type=hub', PHP_EOL;
    } elseif ($op === 'devices') {
        $q = $db->prepare(
            'SELECT id, name, last_seen_at, revoked_at,
                    next_command_id - last_applied_id - 1 AS pending
             FROM devices WHERE account_id=? ORDER BY name,id'
        );
        $q->execute([$uuid($argv[2])]);
        echo json_encode($q->fetchAll(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    } elseif ($op === 'revoke') {
        $q = $db->prepare(
            'UPDATE devices SET revoked_at=now()
             WHERE account_id=? AND id=? AND revoked_at IS NULL'
        );
        $q->execute([$uuid($argv[2]), $uuid($argv[3])]);
        if ($q->rowCount() !== 1) {
            throw new RuntimeException('Active device not found');
        }
        echo "Device revoked\n";
    } elseif ($op === 'enqueue') {
        $account = $uuid($argv[2]);
        $device = $uuid($argv[3]);
        $args = json_decode($argv[5], false, 32, JSON_THROW_ON_ERROR);
        if (!is_object($args)) {
            throw new InvalidArgumentException('Command arguments must be a JSON object');
        }
        $q = $db->prepare(
            'SELECT controller_enqueue(CAST(? AS uuid), CAST(? AS uuid), ?, CAST(? AS jsonb))'
        );
        $q->execute([$account, $device, $argv[4],
            json_encode($args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
        echo 'Queued command ', $q->fetchColumn(), PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
