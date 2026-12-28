<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The inline content of a block, or its title.
 *
 * @internal
 */
final class WrittenLeaf
{
    /**
     * Stands before the content of a node in what tells it apart.
     *
     * @var string
     */
    public const CONTENT = "\0";

    /**
     * @var array<\MarkupCarve\Carve\Ast\Node\Text> The texts that can take an escape. The label of a collapsed or shortcut
     *   reference is its key.
     */
    public array $texts = [];

    /**
     * Whether a node of the leaf ends the paragraph with a blank line of its own.
     */
    public bool $holdsBlankLine = false;

    /**
     * @var array<\MarkupCarve\Carve\Ast\Node> The code, math, literal and raw spans.
     */
    public array $spans = [];

    /**
     * @var array<string, true> The path of each span.
     */
    public array $spanPaths = [];

    /**
     * @var array<string, string> What tells each node apart that is no text, by path. Those in other nodes stand here too.
     */
    public array $nodes = [];

    /**
     * @var array<string, array<string, \MarkupCarve\Carve\Ast\Node\InlineExtension>> The extensions, by their name in the
     *   source and their path.
     */
    public array $extensions = [];

    /**
     * @var array<string, array<\MarkupCarve\Carve\Ast\Node>> The lists of nodes that the leaf stands for, by path.
     */
    public array $lists = [];

    /**
     * @var array<string, array<string, array<\MarkupCarve\Carve\Ast\Node>>> The lists of nodes that the raw of each citation
     *   group reads as, by the path of the group and by their own.
     */
    public array $cited = [];

    /**
     * @var array<string, true> The path of each of `$nodes` that stands in such a list. No node of the tree is there.
     */
    public array $citedPaths = [];

    /**
     * @param \MarkupCarve\Carve\Writer\LentDefinitions|null $definitions Those that a citation can name. Without them the raw of
     *     one is not read.
     */
    public function __construct(public readonly ?LentDefinitions $definitions = null)
    {
    }

    /**
     * @var array<string> The spelling of each text that the write reports. It keeps the escapes of the reported openers.
     */
    public array $lost = [];

    /**
     * The spelling of the other texts, where one is reported.
     */
    public string $kept = '';

    public function text(): string
    {
        $text = '';
        foreach ($this->texts as $node) {
            $text .= $node->value;
        }

        return $text;
    }
}
