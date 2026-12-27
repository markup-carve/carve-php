<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * One open container of `DjotListTip`.
 *
 * @internal
 */
final class DjotOpenBlock
{
    /**
     * @var string
     */
    public const LIST = 'list';

    /**
     * @var string
     */
    public const ITEM = 'item';

    /**
     * A footnote definition, continued like an item.
     *
     * @var string
     */
    public const NOTE = 'note';

    /**
     * @var string
     */
    public const QUOTE = 'quote';

    /**
     * @var string
     */
    public const CODE = 'code';

    /**
     * @var string
     */
    public const DIV = 'div';

    /**
     * @var string
     */
    public const TABLE = 'table';

    /**
     * @var string
     */
    public const PARAGRAPH = 'paragraph';

    /**
     * A heading, continued only by a line opening with as many `#`, `indent` holding that count.
     *
     * @var string
     */
    public const HEADING = 'heading';

    /**
     * A block attribute group, which no lazy line continues, `indent` holding the column of its brace.
     *
     * @var string
     */
    public const GROUP = 'group';

    /**
     * A thematic break, which holds nothing and stays open for no later line.
     *
     * @var string
     */
    public const BREAK = 'break';

    /**
     * @param string $kind One of the constants.
     * @param int $indent The column djot.js measures continuation against, a tab counting as one.
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker The marker a list
     *     continues with.
     * @param array{char: string, length: int}|null $fence The fence a code block or div closes with.
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $indent = 0,
        public readonly ?array $marker = null,
        public readonly ?array $fence = null,
    ) {
    }
}
