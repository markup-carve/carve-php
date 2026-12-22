<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * @internal
 */
trait BlocksRules6
{
    /**
     * C2-I-002: the spaces and tabs behind a heading or term marker are no part of the content, so text that starts
     * with them loses them, unless it holds nothing else and ends the line (C2-W-151).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private function loseLeadingBlank(array $children, string $path, State $w): void
    {
        $read = $this->w->read;
        $first = $children[0] ?? null;
        $value = ($first instanceof Node) && $first instanceof ReadonlyText ? $read->value($first) : '';
        if (strspn($value, " \t") === 0) {
            return;
        }
        $after = $children[1] ?? null;
        $endsLine = $after === null || ($after instanceof SoftBreak);
        if (trim($value, " \t") !== '' || !$endsLine) {
            $w->lose($path . '/children/0', 'text', 'value');
        }
    }

    private function blankText(mixed $node): bool
    {
        // A text of its value (and position) alone.
        return $node instanceof ReadonlyText && trim($node->value, " \t") === '' && $node->id === null && $node->attrs === null
            && $node->data === null && $node->segments === null && $node->metadata === null && $node->dir === null
            && $node->lang === null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function table(Node $node, string $path, string $prefix): void
    {
        $this->checkAttrs($node, $path);
        if ($this->w->prewritten === $path) {
            $this->w->prewritten = null;
            $this->tables()->write($node, $path, $prefix, true);
        } else {
            $this->tables()->write($node, $path, $prefix, false);
        }
        $this->caption($this->w->read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-X-023: an extension node is written in its source form; without it, its fallback is written and reported.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param bool $withCaption
     *
     * @return bool Whether the extension source was written.
     */
    private function blockExtension(Node $node, string $path, string $prefix, bool $withCaption = true): bool
    {
        $read = $this->w->read;
        $name = $read->sourceName($node) ?? '';
        $form = $read->sourceForm($node) ?? '';
        $body = $read->sourceBody($node);
        // C2-X-023, C2-X-025: a source record named like a raw format is no spelling of the extension.
        if ($form === '' || $form === 'inline' || str_starts_with($name, Shape::RAW_FORMAT) || $body === null) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        if ($form === 'leaf') {
            $this->leafSource($node, $path, $prefix, Shape::TERM . $name . Atom::OPEN . $body . Atom::CLOSE . BraceBlock::of($node));

            return true;
        }
        $title = ExtensionSource::titlePart($form, $read->sourceTitle($node));
        if ($title === null) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        $lines = $this->sourceLines($form, $body);
        $run = $this->sourceRun($form, $lines);
        $groupLabel = $read->sourceGroupLabel($node);
        $label = $groupLabel !== null ? ' [' . $groupLabel . Atom::CLOSE : '';
        $opener = $run . ($form === 'div' ? ' ' : '') . $name . $title . $label;
        $text = implode("\n", array_merge([$opener], $lines, [$run])) . "\n";
        // C2-X-023, C2-X-049
        if (!ExtensionSource::readsBack($node, $text, $this->w->extensions, $this->w, $path)) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        if ($form === 'fence' && $title !== '' && $this->w->repairTrace !== null) {
            $fallback = $read->nodes($node, 'fallback')[0] ?? null;
            if ($fallback instanceof CodeBlock) {
                $spelled = $this->fenceTitle($read->sourceTitle($node) ?? '', $path . '/fallback/0', $fallback);
                $opener = $run . $name . ' "' . $spelled . '"' . $label;
            }
        }
        $this->attributeLine($node, $path, $prefix);
        $this->w->emit($prefix, $opener);
        $this->verbatim($lines, $prefix);
        $this->w->emit($prefix, $run);
        if ($withCaption) {
            $this->extensionCaption($node, $path, $prefix);
        }

        return true;
    }

    /**
     * A claimed fence keeps the caption on its fallback code block. Lint repairs use that node's path.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     */
    private function extensionCaption(Node $node, string $path, string $prefix): void
    {
        if ($this->w->read->sourceForm($node) === 'fence' && $this->w->read->node($node, 'caption') === null) {
            $path .= '/fallback/0';
        }
        $this->caption($this->writtenCaption($node), $path . '/caption', $prefix);
    }

    /**
     * The lines between the opener and the closer of a source form. The writer gives an empty div a blank line.
     *
     * @param string $form
     * @param string $body
     *
     * @return array<string>
     */
    private function sourceLines(string $form, string $body): array
    {
        $lines = explode("\n", $body);
        if (end($lines) === '') {
            array_pop($lines);
        }

        return $form === 'div' && $lines === [] ? [''] : $lines;
    }

    /**
     * @param string $form
     * @param array<string> $lines
     *
     * @return string
     */
    private function sourceRun(string $form, array $lines): string
    {
        $mark = $form === 'div' ? Shape::COLON : Shape::TICK;
        $minimum = $form === 'div' ? Shape::DIV_MIN : Shape::CODE_MIN;

        return str_repeat($mark, max($minimum, $this->longestBareRun($lines, $mark) + 1));
    }

    /**
     * C2-B-238: the source form of a claimed leaf extension, one line with its glued attribute blocks.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param string $line
     *
     * @return void
     */
    private function leafSource(Node $node, string $path, string $prefix, string $line): void
    {
        if (str_contains($line, "\n") || !ExtensionSource::readsBack($node, $line . "\n", $this->w->extensions, $this->w, $path)) {
            $this->childrenOnly($node, $path, $prefix);

            return;
        }
        $this->checkAttrs($node, $path);
        $this->w->emit($prefix, $line);
    }

    /**
     * Lines of a verbatim value behind the prefix; an empty line keeps no trailing space of it (C2-W-021).
     *
     * @param array<string> $lines
     * @param string $prefix
     *
     * @return void
     */
    private function verbatim(array $lines, string $prefix): void
    {
        foreach ($lines as $line) {
            $this->w->lines[] = $line === '' ? rtrim($prefix, ' ') : $prefix . $line;
        }
    }

    /**
     * C2-A-175: a node with no spelling of its own is its children, or its fallback.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function childrenOnly(Node $node, string $path, string $prefix): void
    {
        $this->w->lose($path, Kinds::name($node), null);
        $fallback = $this->w->read->nodes($node, 'fallback');
        if ($fallback !== null) {
            $this->blocks($fallback, $path . '/fallback', $prefix);

            return;
        }
        $this->blocks($this->w->read->childList($node), $path . '/children', $prefix);
    }
}
