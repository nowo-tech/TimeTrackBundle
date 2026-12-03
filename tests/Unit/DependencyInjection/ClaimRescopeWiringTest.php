<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Tests\Unit\DependencyInjection;

use App\Entity\User;
use Nowo\TimeTrackBundle\DependencyInjection\TimeTrackExtension;
use Nowo\TimeTrackBundle\Import\ImportedTimeEntryWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Since 2.11.0 (TT-CLAIM-RESCOPE): the import writer re-scopes claimed people's entries only with
 * `timesheets.scope_mode: provider` and a `scope_provider`; every other configuration keeps the rule of 2.10.
 */
final class ClaimRescopeWiringTest extends TestCase
{
    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function providerConfigurations(): iterable
    {
        yield 'defaults (timesheets off)' => [[], false];
        yield 'timesheets single' => [['timesheets' => ['enabled' => true, 'scope_mode' => 'single', 'approver_provider' => 'app.approvers']], false];
        yield 'timesheets with a provider' => [['timesheets' => ['enabled' => true, 'scope_provider' => 'app.scopes', 'approver_provider' => 'app.approvers']], true];
        yield 'working time with a provider' => [['timesheets' => ['scope_provider' => 'app.scopes'], 'working_time' => ['enabled' => true, 'calendar_provider' => 'app.calendar']], true];
        yield 'working time with no provider' => [['working_time' => ['enabled' => true, 'calendar_provider' => 'app.calendar']], false];
        yield 'provider, switched off' => [['timesheets' => ['enabled' => true, 'scope_provider' => 'app.scopes', 'approver_provider' => 'app.approvers'], 'imports' => ['claim_rescope' => false]], false];
        yield 'single, switch on' => [['timesheets' => ['enabled' => true, 'scope_mode' => 'single', 'approver_provider' => 'app.approvers'], 'imports' => ['claim_rescope' => true]], false];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('providerConfigurations')]
    public function testTheWriterRescopesOnlyWithAScopeProvider(array $config, bool $rescope): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new TimeTrackExtension())->load([['user_class' => User::class] + $config], $container);

        $arguments = $container->getDefinition(ImportedTimeEntryWriter::class)->getArguments();
        self::assertSame($rescope, $arguments['$rescopeClaimedPeople'] ?? false);
    }
}
