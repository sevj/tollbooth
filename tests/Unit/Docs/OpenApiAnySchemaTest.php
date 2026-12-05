<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;
use Tollbooth\Core\Attribute\Endpoint;
use Tollbooth\Core\Attribute\Query;
use Tollbooth\Core\Metadata\EndpointMetadataFactory;
use Tollbooth\Core\Metadata\EndpointRegistry;
use Tollbooth\Core\Output\ResourceTypeResolver;
use Tollbooth\Docs\OpenApiGenerator;

final class OpenApiAnySchemaTest extends TestCase
{
    public function testATypeThatSaysNothingIsTheEmptySchemaNotAnEmptyList(): void
    {
        $registry = new EndpointRegistry([(new EndpointMetadataFactory())->create('app.boxes', new \ReflectionClass(ListBoxes::class))->toArray()]);
        $json = (string) json_encode((new OpenApiGenerator($registry, new ResourceTypeResolver(), etag: false))->generate('default'));

        self::assertStringContainsString('"items":{"type":"array","items":{}}', $json, 'list<T> of a template');
        self::assertStringContainsString('"payload":{}', $json, 'mixed property');
        self::assertStringContainsString('"name":"filter","in":"query","required":false,"schema":{}', $json, 'mixed query parameter');
        self::assertDoesNotMatchRegularExpression('/"(items|payload|schema)":\[\]/', $json);
    }
}

/**
 * @template T of object
 */
final readonly class Box
{
    /**
     * @param list<T> $items
     */
    public function __construct(
        public array $items,
        public mixed $payload,
    ) {
    }
}

#[Endpoint('GET', '/boxes')]
final class ListBoxes
{
    /**
     * @return Box<\stdClass>
     */
    public function __invoke(#[Query] mixed $filter = null): Box
    {
        return new Box([], null);
    }
}
