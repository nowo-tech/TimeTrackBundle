<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\DependencyInjection\Compiler;

use LogicException;
use Nowo\TimeTrackBundle\Client\ClientUserSeasonSourceInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function class_exists;
use function is_a;
use function is_string;
use function sprintf;

/**
 * Since 2.17.0 (Beacon spec 324): the service of `client_api.season.provider` must implement
 * {@see ClientUserSeasonSourceInterface}; anything else fails the build. A service whose class cannot be known before
 * compilation (factory, synthetic) is left to the typed constructor of the presenter. Runs before optimization.
 *
 * @internal
 */
final class ClientSeasonSourcePass implements CompilerPassInterface
{
    /** The configured service id (null = off), set by the extension. */
    public const PROVIDER_PARAMETER = 'nowo_time_track.client_api.season.provider';

    /**
     * @throws LogicException when the service is missing or does not implement the port
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PROVIDER_PARAMETER)) {
            return;
        }
        $id = $container->getParameter(self::PROVIDER_PARAMETER);
        if (!is_string($id) || $id === '') {
            return;
        }

        $target = $id;
        $seen   = [];
        while ($container->hasAlias($target) && !isset($seen[$target])) {
            $seen[$target] = true;
            $target        = (string) $container->getAlias($target);
        }
        if (!$container->hasDefinition($target)) {
            throw new LogicException(sprintf('nowo_time_track: client_api.season.provider "%s" is not a service.', $id));
        }
        $definition = $container->getDefinition($target);
        if ($definition->getFactory() !== null || $definition->isSynthetic()) {
            return;
        }
        $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $target);
        if (is_string($class) && class_exists($class) && !is_a($class, ClientUserSeasonSourceInterface::class, true)) {
            throw new LogicException(sprintf('nowo_time_track: the service "%s" (%s) of client_api.season.provider must implement "%s".', $id, $class, ClientUserSeasonSourceInterface::class));
        }
    }
}
