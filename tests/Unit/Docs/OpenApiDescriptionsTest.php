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

final class OpenApiDescriptionsTest extends TestCase
{
    public function testTheDocblocksDescribeTheOperationItsParametersAndItsModel(): void
    {
        $document = $this->document(ListPrices::class, ListShelves::class);
        $operation = $this->operation($document, '/prices/{area}');

        self::assertSame('Median prices by area.', $operation['summary']);
        self::assertSame("Under 5 sales, the prices are null.\n\nNo Moselle.", $operation['description']);
        self::assertSame(['area' => 'The code of the area', 'year' => 'Year of the sales, all years when absent', 'kind' => 'House or flat.'], array_column((array) $operation['parameters'], 'description', 'name'));

        $properties = (array) ((array) ((array) ((array) $document['components'])['schemas'])['PriceView'])['properties'];
        self::assertSame('Number of sales.', ((array) $properties['sales'])['description']);
        self::assertSame("Median price, in euros.\n\nNull under 5 sales.", ((array) $properties['median'])['description']);
        self::assertArrayNotHasKey('description', (array) $properties['year']);
    }

    public function testTheAttributeWinsAndAnUndocumentedEndpointKeepsItsClassName(): void
    {
        $document = $this->document(ListPrices::class, ListShelves::class, GetAisle::class);

        self::assertSame('Shelves of the store', $this->operation($document, '/shelves')['summary']);
        self::assertSame('Read from the planogram.', $this->operation($document, '/shelves')['description']);
        self::assertSame('Get aisle', $this->operation($document, '/aisles')['summary']);
        self::assertArrayNotHasKey('description', $this->operation($document, '/aisles'));
    }

    public function testTheDocumentHasTheIntroductionOfItsGroupOrTheGlobalOne(): void
    {
        $registry = new EndpointRegistry([(new EndpointMetadataFactory())->create('app.aisle', new \ReflectionClass(GetAisle::class))->toArray()]);

        $info = (array) ((new OpenApiGenerator($registry, new ResourceTypeResolver(), description: 'Ask for a key.'))->generate('default')['info'] ?? []);
        self::assertSame('Ask for a key.', $info['description']);

        $info = (array) ((new OpenApiGenerator($registry, new ResourceTypeResolver(), description: 'Ask for a key.', groupDescriptions: ['default' => 'Open to all.']))->generate('default')['info'] ?? []);
        self::assertSame('Open to all.', $info['description']);
    }

    /**
     * @param class-string ...$classes
     *
     * @return array<string, mixed>
     */
    private function document(string ...$classes): array
    {
        $factory = new EndpointMetadataFactory();
        $compiled = [];
        foreach ($classes as $class) {
            $compiled[] = $factory->create('app.'.$class, new \ReflectionClass($class))->toArray();
        }
        $registry = new EndpointRegistry($compiled);

        return (array) (new OpenApiGenerator($registry, new ResourceTypeResolver(), etag: false))->generate('default');
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<mixed>
     */
    private function operation(array $document, string $path): array
    {
        return (array) ((array) ((array) $document['paths'])[$path])['get'];
    }
}

enum Kind: string
{
    case House = 'house';
    case Flat = 'flat';
}

/**
 * Median prices by area.
 *
 * Under 5 sales, the prices are null.
 *
 * No Moselle.
 */
#[Endpoint('GET', '/prices/{area}')]
final class ListPrices
{
    /**
     * @param string $area the code of the area
     * @param ?int   $year year of the sales, all years when absent
     *
     * @return list<PriceView>
     */
    public function __invoke(string $area, #[Query] ?int $year = null, #[Query(description: 'House or flat.')] ?Kind $kind = null): array
    {
        return [];
    }
}

final readonly class PriceView
{
    /**
     * @param int|null $median Median price, in euros.
     *
     *                         Not read: a blank line ends a "@param".
     */
    public function __construct(
        /** Number of sales. */
        public int $sales,
        public int $year,
        /**
         * Median price, in euros.
         *
         * Null under 5 sales.
         */
        public ?int $median,
    ) {
    }
}

/**
 * Not the summary.
 *
 * Read from the planogram.
 */
#[Endpoint('GET', '/shelves', summary: 'Shelves of the store')]
final class ListShelves
{
    public function __invoke(): void
    {
    }
}

#[Endpoint('GET', '/aisles')]
final class GetAisle
{
    public function __invoke(): void
    {
    }
}
