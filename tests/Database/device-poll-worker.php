<?php

declare(strict_types=1);

/*
 * 2.13.0 (audit ZOD-L1): another process that fetches the token of an approved device request
 * ({@see \Nowo\TimeTrackBundle\Tests\Database\LinkedDevicePollDatabaseTest}). It boots the test's kernel on
 * TIME_TRACK_TEST_DATABASE_URL, polls once and prints the error, or `issued`.
 *
 * Usage: php tests/Database/device-poll-worker.php <deviceCode> <family>
 */

use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Database\LinkedDevicePollDatabaseTest;
use Symfony\Component\DependencyInjection\ContainerInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $deviceCode, $family] = $argv + [null, '', ''];

$kernel = LinkedDevicePollDatabaseTest::kernel();
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$devices   = $container instanceof ContainerInterface ? $container->get(DeviceAuthorizationService::class) : null;
if (!$devices instanceof DeviceAuthorizationService) {
    throw new LogicException('The functional kernel lacks the device service.');
}

echo $devices->poll($deviceCode, null, $family)->error ?? 'issued';
