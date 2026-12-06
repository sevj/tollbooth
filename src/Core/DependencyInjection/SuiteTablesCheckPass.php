<?php

declare(strict_types=1);

namespace Tollbooth\Core\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * When switchyard-kit's "Database tables" check runs, it already compares Tollbooth's tables with their definition,
 * in one read of the database for every product: the stores' own checks then leave it to that check instead of
 * reading their tables again. A store check says so with the TAG and a "$suiteChecksTables" argument.
 *
 * @internal
 */
final class SuiteTablesCheckPass implements CompilerPassInterface
{
    public const string SUITE_CHECK = 'switchyard_kit.schema_health';

    public const string TAG = 'tollbooth.table_check';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::SUITE_CHECK)) {
            return;
        }
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $check) {
            $container->getDefinition($check)->setArgument('$suiteChecksTables', true);
        }
    }
}
