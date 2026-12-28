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
     * @var array<string, array<string, true>> The paths of the extensions that are written as what they hold, by name.
     */
    public array $extensions = [];

    /**
     * @var array<string, true> The names of the extensions whose source stands for what they hold.
     */
    public array $sourced = [];

    /**
     * @var array<string, array<\MarkupCarve\Carve\Ast\Node>> The lists of nodes that the leaf stands for, by path.
     */
    public array $lists = [];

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
