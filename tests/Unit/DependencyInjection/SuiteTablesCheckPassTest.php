<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Tollbooth\Auth\Health\ApiKeyStoreCheck;
use Tollbooth\Core\DependencyInjection\SuiteTablesCheckPass;

final class SuiteTablesCheckPassTest extends TestCase
{
    public function testTheStoreChecksLeaveTheTablesToTheSuitesCheckWhenItRuns(): void
    {
        $container = $this->container();
        $container->setDefinition(SuiteTablesCheckPass::SUITE_CHECK, new Definition(\stdClass::class));

        new SuiteTablesCheckPass()->process($container);

        self::assertTrue($container->getDefinition(ApiKeyStoreCheck::class)->getArgument('$suiteChecksTables'));
    }

    public function testWithoutTheSuiteTheyStillCompareTheirTables(): void
    {
        $container = $this->container();

        new SuiteTablesCheckPass()->process($container);

        self::assertArrayNotHasKey('$suiteChecksTables', $container->getDefinition(ApiKeyStoreCheck::class)->getArguments());
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition(ApiKeyStoreCheck::class, new Definition(ApiKeyStoreCheck::class))->addTag(SuiteTablesCheckPass::TAG);

        return $container;
    }
}
