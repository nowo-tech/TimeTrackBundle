<?php

declare(strict_types=1);

/*
 * 2.13.0 (audit ZOD-L1): another process that fetches the token of an approved device request
 * ({@see \Nowo\TimeTrackBundle\Tests\Database\LinkedDevicePollDatabaseTest}). It boots the test's kernel on
 * TIME_TRACK_TEST_DATABASE_URL, polls once and prints the error, or `issued`.
 *
 * Since 2.14.0 (audit ZOD-v-L2) it can revoke a session instead, as the person's account page does, and prints `true`,
 * `false` or `transient` (TransientStorageFailure: nothing deleted).
 *
 * Usage: php tests/Database/device-poll-worker.php <deviceCode> <family>
 *        php tests/Database/device-poll-worker.php --revoke <tokenId> <userId>
 *        php tests/Database/device-poll-worker.php --all <userId>   (since 2.14.0: "sign out everywhere", prints n=<count>)
 */

use Doctrine\Persistence\ManagerRegistry;
use Nowo\TimeTrackBundle\Client\ClientTokenRevoker;
use Nowo\TimeTrackBundle\Service\DeviceAuthorizationService;
use Nowo\TimeTrackBundle\Tests\Database\LinkedDevicePollDatabaseTest;
use Nowo\TimeTrackBundle\Tests\Fixtures\FunctionalEntity\AppUser;
use Nowo\TransactionContract\TransientStorageFailure;
use Symfony\Component\DependencyInjection\ContainerInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $first, $second, $third] = $argv + [null, '', '', ''];

$kernel = LinkedDevicePollDatabaseTest::kernel();
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
if (!$container instanceof ContainerInterface) {
    throw new LogicException('The functional kernel lacks the test container.');
}

if ($first === '--all') {
    $revoker = $container->get(ClientTokenRevoker::class);
    if (!$revoker instanceof ClientTokenRevoker) {
        throw new LogicException('The functional kernel lacks the revoker.');
    }
    try {
        echo 'n=' . $revoker->revokeAllForUser($second);
    } catch (TransientStorageFailure) {
        echo 'transient';
    }

    return;
}

if ($first === '--revoke') {
    $revoker  = $container->get(ClientTokenRevoker::class);
    $doctrine = $container->get('doctrine');
    $user     = $doctrine instanceof ManagerRegistry ? $doctrine->getManager()->find(AppUser::class, $third) : null;
    if (!$revoker instanceof ClientTokenRevoker || !$user instanceof AppUser) {
        throw new LogicException('The functional kernel lacks the revoker or the user.');
    }
    try {
        echo $revoker->revokeById($second, $user)->isRevoked() ? 'true' : 'false';
    } catch (TransientStorageFailure) {
        echo 'transient';
    }

    return;
}

$devices = $container->get(DeviceAuthorizationService::class);
if (!$devices instanceof DeviceAuthorizationService) {
    throw new LogicException('The functional kernel lacks the device service.');
}

echo $devices->poll($first, null, $second)->error ?? 'issued';
