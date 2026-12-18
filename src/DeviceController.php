<?php
declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
namespace Beampoddy;

use PDO;
use RuntimeException;
use Throwable;

final class DeviceError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

/** Device transport backed by the Controller PostgreSQL database. */
final class DeviceController
{
    private readonly PDO $db;

    public function __construct(string $dsn, private readonly string $publicUrl)
    {
        if (!str_starts_with($dsn, 'pgsql:')
            || !preg_match('~^https://[^/\s]+/[^?\s#]+/remote\.php$~i', $publicUrl)) {
            throw new RuntimeException('Invalid controller configuration');
        }
        $this->db = new PDO($dsn, (string) getenv('BEAMPODDY_DATABASE_USER'),
            (string) getenv('BEAMPODDY_DATABASE_PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private static function bearer(): string
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $key => $value) {
                if (strcasecmp($key, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }
        return preg_match('/\ABearer ([A-Za-z0-9_-]{48})\z/D', $header, $match)
            ? $match[1] : '';
    }

    private static function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if (!is_string($raw) || strlen($raw) > 1048576 || $raw === '') {
            throw new DeviceError('JSON object required', 413);
        }
        try {
            $data = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DeviceError('Invalid JSON');
        }
        if (!is_object($data)) {
            throw new DeviceError('JSON object required');
        }
        return (array) $data;
    }

    private static function respond(array $value, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private function authorizeDevice(): array
    {
        $bearer = self::bearer();
        if ($bearer === '') {
            throw new DeviceError('Device authentication required', 401);
        }
        $device = $this->query(
            'SELECT id, account_id, next_command_id, last_applied_id
               FROM devices WHERE token_digest = ? AND revoked_at IS NULL',
            [hash('sha256', $bearer)]
        )->fetch();
        if (!$device) {
            throw new DeviceError('Device authentication required', 401);
        }
        return $device;
    }

    private function claim(): array
    {
        $data = self::body();
        $code = $data['code'] ?? null;
        $name = $data['deviceName'] ?? null;
        if (!is_string($code) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $code)
            || !is_string($name) || trim($name) === '' || strlen($name) > 100) {
            throw new DeviceError('Invalid setup details');
        }
        $this->db->beginTransaction();
        try {
            $row = $this->query(
                "UPDATE pairing_codes SET used_at=now()
                  WHERE code_digest=? AND used_at IS NULL AND expires_at>now()
                  RETURNING account_id",
                [hash('sha256', $code)]
            )->fetch();
            if (!$row) {
                throw new DeviceError('Setup link expired or already used', 410);
            }
            $token = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
            $device = $this->query(
                'INSERT INTO devices (account_id,name,token_digest)
                 VALUES (?,?,?) RETURNING id',
                [$row['account_id'], trim($name), hash('sha256', $token)]
            )->fetch();
            $this->db->commit();
            return ['ok' => true, 'schemaVersion' => 2, 'deviceId' => $device['id'],
                'token' => $token, 'api' => $this->publicUrl, 'pollIntervalSeconds' => 5];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function poll(array $device): array
    {
        $after = filter_var($_GET['after'] ?? '0', FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]);
        if ($after === false) {
            throw new DeviceError('Invalid cursor');
        }
        // Never allow a client cursor to discard unacknowledged commands.
        $after = min($after, (int) $device['last_applied_id']);
        $commands = $this->query(
            'SELECT command_id AS id, action, arguments, created_at
             FROM device_commands WHERE device_id = ? AND account_id = ?
               AND command_id > ? ORDER BY command_id LIMIT 50',
            [$device['id'], $device['account_id'], $after]
        )->fetchAll();
        foreach ($commands as &$command) {
            $command['id'] = (int) $command['id'];
            $command['args'] = json_decode($command['arguments'], false, 32, JSON_THROW_ON_ERROR);
            $command['createdAt'] = $command['created_at'];
            unset($command['arguments'], $command['created_at']);
        }
        unset($command);
        // Device polling stays live; skip redundant heartbeat writes between polls.
        $this->query("UPDATE devices SET last_seen_at=now()
            WHERE id=? AND revoked_at IS NULL
              AND (last_seen_at IS NULL OR last_seen_at < now() - interval '8 seconds')",
            [$device['id']]);
        return ['schemaVersion' => 2, 'commands' => $commands,
            'nextId' => (int) $device['next_command_id'], 'serverTime' => time()];
    }

    private function push(array $device): array
    {
        $data = self::body();
        $ack = $data['lastApplied'] ?? null;
        $state = $data['state'] ?? null;
        if (($data['schemaVersion'] ?? null) !== 2 || !is_int($ack) || $ack < 0
            || !is_object($state)) {
            throw new DeviceError('Invalid state or acknowledgement');
        }
        $stateJson = json_encode($state,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($stateJson) > 1048576) {
            throw new DeviceError('State too large', 413);
        }
        $this->db->beginTransaction();
        try {
            $row = $this->query(
                'SELECT last_applied_id,next_command_id FROM devices
                 WHERE id=? AND account_id=? AND revoked_at IS NULL FOR UPDATE',
                [$device['id'], $device['account_id']]
            )->fetch();
            if (!$row) {
                throw new DeviceError('Device revoked', 401);
            }
            $previous = (int) $row['last_applied_id'];
            if ($ack < $previous || $ack >= (int) $row['next_command_id']) {
                throw new DeviceError('Invalid acknowledgement', 409);
            }
            if ($ack > $previous) {
                $count = (int) $this->query(
                    'SELECT count(*) FROM device_commands
                     WHERE device_id=? AND command_id>? AND command_id<=?',
                    [$device['id'], $previous, $ack]
                )->fetchColumn();
                if ($count !== $ack - $previous) {
                    throw new DeviceError('Acknowledgement sequence gap', 409);
                }
            }
            $this->query(
                'INSERT INTO device_states(device_id,state,received_at)
                 VALUES(?,CAST(? AS jsonb),now())
                 ON CONFLICT(device_id) DO UPDATE
                   SET state=EXCLUDED.state,received_at=now()',
                [$device['id'], $stateJson]
            );
            $this->query(
                'UPDATE devices SET last_applied_id=?,last_seen_at=now() WHERE id=?',
                [$ack, $device['id']]
            );
            $this->query(
                'DELETE FROM device_commands WHERE device_id=? AND command_id<=?',
                [$device['id'], $ack]
            );
            $this->db->commit();
            return ['ok' => true, 'acknowledged' => $ack];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function sync(array $device, string $method): array
    {
        $accountId = $device['account_id'];
        if ($method === 'GET') {
            // Every sync write bumps the account revision in the same transaction.
            // Never cache bearer authorization, pending commands, or device acknowledgements.
            $revisionRow = $this->query('SELECT sync_revision FROM accounts WHERE id=?',
                [$accountId])->fetch();
            $revision = (int) ($revisionRow['sync_revision'] ?? 0);
            $keyFor = static fn(int $value): string => 'beampoddy:transport:sync:v1:'
                .hash('sha256', $accountId.':'.$value);
            if (function_exists('apcu_fetch')) {
                $hit = false;
                $cached = apcu_fetch($keyFor($revision), $hit);
                if ($hit && is_array($cached)) return $cached;
            }
            // One statement reads a consistent document/revision snapshot.
            $rows = $this->query(
                'SELECT a.sync_revision,d.document_key,d.revision AS document_revision,
                        d.body,d.updated_at FROM accounts a
                 LEFT JOIN sync_documents d ON d.account_id=a.id
                 WHERE a.id=? ORDER BY d.document_key', [$accountId]
            )->fetchAll();
            $documents = [];
            $cacheBytes = 0;
            $revision = 0;
            foreach ($rows as $row) {
                $revision = (int) $row['sync_revision'];
                if ($row['document_key'] === null) continue;
                $cacheBytes += strlen((string) $row['body']);
                $documents[$row['document_key']] = [
                    'revision' => (int) $row['document_revision'],
                    'body' => json_decode($row['body'], false),
                    'updatedAt' => $row['updated_at'],
                ];
            }
            $result = ['revision' => $revision, 'documents' => (object) $documents];
            // Use a separate Controller namespace, 60-second TTL, and <=64 KiB entries.
            if ($rows !== [] && $cacheBytes <= 65536 && function_exists('apcu_store'))
                apcu_store($keyFor($revision), $result, 60);
            return $result;
        }
        $data = self::body();
        $key = $data['key'] ?? null;
        $expected = $data['expectedRevision'] ?? null;
        $body = $data['body'] ?? null;
        if (!is_string($key)
            || !in_array($key, ['playlists','queue','subscriptions','schedules','settings'], true)
            || !is_int($expected) || $expected < 0 || !is_object($body)) {
            throw new DeviceError('Invalid synchronization request');
        }
        $encoded = json_encode($body, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 1048576) {
            throw new DeviceError('Document too large', 413);
        }
        $this->db->beginTransaction();
        try {
            $account = $this->query(
                'SELECT sync_revision FROM accounts WHERE id=? FOR UPDATE',
                [$accountId]
            )->fetch();
            $previous = $this->query(
                'SELECT revision FROM sync_documents WHERE account_id=? AND document_key=?',
                [$accountId, $key]
            )->fetch();
            if (!$account || $expected !== (int) ($previous['revision'] ?? 0)) {
                throw new DeviceError('Synchronization revision conflict', 409);
            }
            $revision = (int) $account['sync_revision'] + 1;
            $this->query('UPDATE accounts SET sync_revision=? WHERE id=?',
                [$revision, $accountId]);
            $this->query(
                'INSERT INTO sync_documents(account_id,document_key,revision,body,updated_by_device)
                 VALUES(?,?,?,CAST(? AS jsonb),?)
                 ON CONFLICT(account_id,document_key) DO UPDATE
                  SET revision=EXCLUDED.revision,body=EXCLUDED.body,
                    updated_by_device=EXCLUDED.updated_by_device,updated_at=now()',
                [$accountId, $key, $revision, $encoded, $device['id']]
            );
            $this->db->commit();
            return ['ok' => true, 'revision' => $revision];
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function run(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        try {
            if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
                throw new DeviceError('HTTPS required', 403);
            }
            $op = (string) ($_GET['op'] ?? '');
            $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
            $expected = match ($op) {
                'claim','device.push' => 'POST',
                'device.version','device.poll' => 'GET',
                'device.sync' => $method === 'POST' ? 'POST' : 'GET',
                default => null,
            };
            if ($expected === null) {
                throw new DeviceError('Unsupported operation', 404);
            }
            if ($method !== $expected) {
                throw new DeviceError('Method not allowed', 405);
            }
            if ($op === 'claim') {
                self::respond($this->claim());
            }
            $device = $this->authorizeDevice();
            $result = match ($op) {
                'device.version' => [
                    'schemaVersion' => 2,
                    'latestId' => (int) $device['next_command_id'] - 1,
                    'pending' => (int) $device['next_command_id']
                        - (int) $device['last_applied_id'] - 1,
                ],
                'device.poll' => $this->poll($device),
                'device.push' => $this->push($device),
                'device.sync' => $this->sync($device, $method),
            };
            self::respond($result);
        } catch (DeviceError $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            self::respond(['error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log('BeamPoddy device transport: ' . get_class($e));
            self::respond(['error' => 'Controller unavailable'], 503);
        }
    }
}
