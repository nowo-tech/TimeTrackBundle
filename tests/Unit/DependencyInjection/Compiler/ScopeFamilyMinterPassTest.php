<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection\Compiler;

use LogicException;
use Nowo\TimeTrackBundle\Client\ClientCapabilitiesResolver;
use Nowo\TimeTrackBundle\Client\ConfigDeviceScopeFamilyProvider;
use Nowo\TimeTrackBundle\Client\OpaqueClientCredentialIssuer;
use Nowo\TimeTrackBundle\DependencyInjection\Compiler\ScopeFamilyMinterPass;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Service\DeviceFamilyExchangeService;
use Nowo\TimeTrackBundle\Tests\Stub\RecordingFamilyCredentialMinter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function implode;

/**
 * Since 2.2.0 (audit ZBV-I1): a non-time scope family needs a family-aware credential minter, or the build fails.
 * Since 2.9.0 (audit ZHK-I1): the device token exchange without a capabilities provider is written to the compiler log.
 */
final class ScopeFamilyMinterPassTest extends TestCase
{
    public function testNothingToCheckWithoutTheDeviceFlowOrFamilies(): void
    {
        $this->process($this->container(false, [], null));
        $this->process($this->container(true, [], null));
        $container = new ContainerBuilder();
        $container->setParameter('nowo_time_track.client_api.device_flow.enabled', true);
        $this->process($container);
        self::addToAssertionCount(1);
    }

    public function testAFamilyAwareMinterPasses(): void
    {
        $container = $this->container(true, ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]], 'app.minter');
        $container->setDefinition('app.minter', new Definition(RecordingFamilyCredentialMinter::class));
        $this->process($container);

        // A service whose class cannot be known is left to the runtime check.
        $container = $this->container(true, ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]], 'app.unknown');
        $this->process($container);
        self::addToAssertionCount(1);
    }

    public function testTheOpaqueDefaultFailsWithAConfiguredFamily(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('client_api.credential_issuer is not set');
        $this->process($this->container(true, ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]], null));
    }

    public function testAPlainMinterFailsWithATaggedProvider(): void
    {
        $container = $this->container(true, [], 'app.minter');
        $container->setDefinition('app.minter', new Definition(OpaqueClientCredentialIssuer::class));
        $container->setDefinition('app.families', (new Definition('App\\ChatFamilies'))->addTag(TimeTrackExtension::SCOPE_FAMILY_PROVIDER_TAG));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not implement');
        $this->process($container);
    }

    public function testTheExchangeWithoutACapabilitiesProviderIsLogged(): void
    {
        $families = ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]];
        $logged   = function (bool $exchange, bool $excluded, mixed $provider) use ($families): string {
            $container = $this->container(true, $families, 'app.minter');
            $container->setDefinition('app.minter', new Definition(RecordingFamilyCredentialMinter::class));
            if ($exchange) {
                $definition = new Definition(DeviceFamilyExchangeService::class);
                $container->setDefinition(DeviceFamilyExchangeService::class, $excluded ? $definition->addTag('container.excluded') : $definition);
            }
            $container->setDefinition(ClientCapabilitiesResolver::class, new Definition(ClientCapabilitiesResolver::class, ['$provider' => $provider]));
            $this->process($container);

            return implode("\n", $container->getCompiler()->getLog());
        };

        self::assertStringContainsString('exchange is on without client_api.capabilities.provider: every registered scope family (client_api.device_flow.scope_families) is granted', $logged(true, false, null));
        self::assertSame('', $logged(true, false, new Reference('app.capabilities')), 'a provider decides');
        self::assertSame('', $logged(false, false, null), 'no exchange');
        self::assertSame('', $logged(true, true, null), 'an excluded definition is no exchange');
    }

    /**
     * @param array<string, mixed> $families
     */
    private function container(bool $deviceFlow, array $families, ?string $issuer): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('nowo_time_track.client_api.device_flow.enabled', $deviceFlow);
        $container->setParameter('nowo_time_track.client_api.device_flow.scope_families', $families);
        $container->setParameter(ScopeFamilyMinterPass::ISSUER_PARAMETER, $issuer);
        $container->setDefinition(ConfigDeviceScopeFamilyProvider::class, (new Definition(ConfigDeviceScopeFamilyProvider::class))->addTag(TimeTrackExtension::SCOPE_FAMILY_PROVIDER_TAG));

        return $container;
    }

    private function process(ContainerBuilder $container): void
    {
        (new ScopeFamilyMinterPass())->process($container);
    }
}
