<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\Client;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\TimeTrackBundle\Client\SignInMethods;
use Nowo\TimeTrackBundle\Enum\ClientType;
use Nowo\TimeTrackBundle\Enum\DeviceAuthorizationStatus;
use Nowo\TimeTrackBundle\Query\ClientSessionView;
use Nowo\TimeTrackBundle\Query\ConnectedDeviceView;
use Nowo\TimeTrackBundle\Query\DeviceSignInView;
use PHPUnit\Framework\TestCase;

/**
 * Since 2.19.0 (Beacon #160): the allowed sign-in methods, their labels and translation keys.
 */
final class SignInMethodsTest extends TestCase
{
    public function testTheDefaultsAndAHostList(): void
    {
        self::assertSame(['app_password', 'device_code', 'browser', 'password'], (new SignInMethods())->allowed());
        $methods = new SignInMethods(['app_password', 'device_code', 'sso']);
        self::assertSame('sso', $methods->assertAllowed('sso'));
        self::assertSame(['app_password', 'device_code', 'sso'], $methods->allowed());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown sign-in method "browser"; allowed: app_password, device_code, sso');
        $methods->assertAllowed('browser');
    }

    public function testTheFormCheck(): void
    {
        self::assertSame('retired_method', SignInMethods::assertWellFormed('retired_method'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Malformed sign-in method "9lives"');
        SignInMethods::assertWellFormed('9lives');
    }

    public function testLabelsAndKeys(): void
    {
        self::assertSame('unknown', SignInMethods::labelOf(null));
        self::assertSame('browser', SignInMethods::labelOf('browser'));
        self::assertSame('sign_in_method.unknown', SignInMethods::translationKeyOf(null));
        self::assertSame('sign_in_method.app_password', SignInMethods::translationKeyOf('app_password'));
    }

    public function testTheViews(): void
    {
        $at  = new DateTimeImmutable('2027-01-02 10:00:00');
        $old = new ClientSessionView('s1', 'u1', ClientType::Desktop, null, [], $at, null, $at, 'chat', 'd1');
        $new = new ClientSessionView('s2', 'u1', ClientType::Desktop, null, [], $at, null, $at, 'time', 'd1', null, 'browser');
        self::assertSame('unknown', $old->signInMethodLabel());
        self::assertSame('browser', $new->signInMethodLabel());

        self::assertSame('browser', (new ConnectedDeviceView('d1', ClientType::Desktop, null, ['time', 'chat'], [$old, $new], $at, null))->signInMethodLabel());
        self::assertSame('unknown', (new ConnectedDeviceView('d1', ClientType::Desktop, null, ['chat'], [$old], $at, null))->signInMethodLabel());

        $pending  = new DeviceSignInView('r1', 'u1', ClientType::Desktop, 'Laptop', DeviceAuthorizationStatus::Pending, [], null, $at, $at, null);
        $approved = new DeviceSignInView('r2', 'u1', ClientType::Desktop, 'Laptop', DeviceAuthorizationStatus::Approved, [], null, $at, $at, null, 'time', 'device_code');
        self::assertSame('unknown', $pending->signInMethodLabel());
        self::assertSame('device_code', $approved->signInMethodLabel());
    }
}
