<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The text of a block with its code spans as written and its other markup as stand-ins (`BacktickKind`).
 *
 * @internal
 */
final class BareText
{
    public string $text = '';

    /**
     * @var list<bool> Whether each byte of `text` is a byte of a text node.
     */
    public array $fromText = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $leaves = [];

    /**
     * @var list<string> The code spans of the tree, as `start:end`.
     */
    public array $spans = [];

    public bool $glued = false;

    public function add(string $spelled, bool $fromText): void
    {
        $this->text .= $spelled;
        $length = strlen($spelled);
        for ($at = 0; $at < $length; $at++) {
            $this->fromText[] = $fromText;
        }
    }
}
