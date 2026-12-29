<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\Xref;

/**
 * The fields of a node that its source spells.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class SourceFields
{
    /**
     * The fields of a node that its source does not spell.
     *
     * @var array<string, true>
     */
    private const UNWRITTEN = ['id' => true, 'data' => true, 'metadata' => true, 'pos' => true, 'segments' => true];

    /**
     * The fields that a definition gives, or that the raw text of a citation group spells.
     *
     * @var array<class-string, array<string, true>>
     */
    private const RESOLVED = [
        Abbreviation::class => ['expansion' => true],
        Citation::class => ['prefix' => true, 'locator' => true, 'suffix' => true],
        Xref::class => ['href' => true],
    ];

    private readonly NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * @return array<DecodedValue>
     */
    public function of(Node $node): array
    {
        $fields = $this->read->fields($node);
        $target = isset($fields['refForm']) ? ['href' => true, 'src' => true] : [];

        return array_diff_key($fields, self::UNWRITTEN, self::RESOLVED[$node::class] ?? [], $target);
    }
}
