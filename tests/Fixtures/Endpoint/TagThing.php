<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Endpoint;

use Tollbooth\Core\Attribute\Body;
use Tollbooth\Core\Attribute\Endpoint;
use Tollbooth\Tests\Fixtures\Model\TagInput;
use Tollbooth\Tests\Fixtures\Model\TagsInput;

/**
 * Labels a thing.
 *
 * Tags are kept in the order given.
 */
#[Endpoint('POST', '/things/{id}/tags')]
final class TagThing
{
    /**
     * @param int $id the thing to label
     *
     * @return list<string>
     */
    public function __invoke(int $id, #[Body] TagsInput $input): array
    {
        return array_map(static fn (TagInput $tag): string => $tag->label.':'.$tag->color->value, $input->tags);
    }
}
