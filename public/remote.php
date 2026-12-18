<?php
declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

require dirname(__DIR__) . '/src/DeviceController.php';

try {
    $controller = new \Beampoddy\DeviceController(
        (string) getenv('BEAMPODDY_DATABASE_DSN'),
        (string) getenv('BEAMPODDY_PUBLIC_URL')
    );
    $controller->run();
} catch (Throwable $e) {
    error_log('BeamPoddy controller startup: ' . get_class($e));
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"Controller unavailable"}';
}
