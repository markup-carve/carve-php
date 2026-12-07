<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait BlocksRules6
{
    /**
     * C2-I-002: the spaces and tabs behind a heading or term marker are no part of the content, so text that starts
     * with them loses them, unless it holds nothing else and ends the line (C2-W-151).
     *
     * @param array<mixed> $children
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\State $w
     *
     * @return void
     */
    private static function loseLeadingBlank(array $children, string $path, State $w): void
    {
        $first = $children[0] ?? null;
        $value = is_array($first) && ($first['type'] ?? null) === NodeType::Text
            && is_string($first['value'] ?? null) ? $first['value'] : '';
        if (strspn($value, " \t") === 0) {
            return;
        }
        $after = $children[1] ?? null;
        $endsLine = $after === null || (is_array($after) && ($after['type'] ?? null) === NodeType::SoftBreak);
        if (trim($value, " \t") !== '' || !$endsLine) {
            $w->lose($path . '/children/0', 'text', 'value');
        }
    }

    private static function blankText(mixed $node): bool
    {
        return is_array($node) && ($node['type'] ?? null) === NodeType::Text
            && array_diff(array_keys($node), ['type', 'value', 'pos']) === []
            && is_string($node['value'] ?? null) && trim($node['value'], " \t") === '';
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function table(array $node, string $path, string $prefix): void
    {
        $this->checkAttrs($node, $path);
        if ($this->w->prewritten === $path) {
            $this->w->prewritten = null;
            $this->tables()->write($node, $path, $prefix, true);
        } else {
            $this->tables()->write($node, $path, $prefix, false);
        }
        $this->caption($node['caption'] ?? null, $path . '/caption', $prefix);
    }

    /**
     * C2-X-023: an extension node is written in its source form; without it, its fallback is written and reported.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param bool $withCaption
     *
     * @return bool Whether the extension source was written.
     */
    private function blockExtension(array $node, string $path, string $prefix, bool $withCaption = true): bool
    {
        $source = is_array($node['source'] ?? null) ? $node['source'] : [];
        $name = Inline::str($source, 'name');
        $form = Inline::str($source, 'form');
        // C2-X-023, C2-X-025: a source record named like a raw format is no spelling of the extension.
        if ($form === '' || $form === 'inline' || str_starts_with($name, '=') || !is_string($source['body'] ?? null)) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        if ($form === 'leaf') {
            $this->leafSource($node, $path, $prefix, '::' . $name . '[' . $source['body'] . ']' . BraceBlock::of($node));

            return true;
        }
        $title = ExtensionSource::titlePart($form, $source['title'] ?? null);
        if ($title === null) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        $lines = self::sourceLines($form, $source['body']);
        $run = self::sourceRun($form, $lines);
        $label = is_string($source['groupLabel'] ?? null) ? ' [' . $source['groupLabel'] . ']' : '';
        $opener = $run . ($form === 'div' ? ' ' : '') . $name . $title . $label;
        $text = implode("\n", array_merge([$opener], $lines, [$run])) . "\n";
        // C2-X-023, C2-X-049
        if (!ExtensionSource::readsBack($node, $text, $this->w->extensions, $this->w, $path)) {
            $this->childrenOnly($node, $path, $prefix);

            return false;
        }
        $this->attributeLine($node, $path, $prefix);
        $this->w->emit($prefix, $opener);
        $this->verbatim($lines, $prefix);
        $this->w->emit($prefix, $run);
        if ($withCaption) {
            $this->caption(self::writtenCaption($node), $path . '/caption', $prefix);
        }

        return true;
    }

    /**
     * The lines between the opener and the closer of a source form. The writer gives an empty div a blank line.
     *
     * @param string $form
     * @param string $body
     *
     * @return array<string>
     */
    private static function sourceLines(string $form, string $body): array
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
    private static function sourceRun(string $form, array $lines): string
    {
        $mark = $form === 'div' ? ':' : '`';

        return str_repeat($mark, max(3, self::longestBareRun($lines, $mark) + 1));
    }

    /**
     * C2-B-238: the source form of a claimed leaf extension, one line with its glued attribute blocks.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param string $line
     *
     * @return void
     */
    private function leafSource(array $node, string $path, string $prefix, string $line): void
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
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function childrenOnly(array $node, string $path, string $prefix): void
    {
        $this->w->lose($path, Kinds::name($node), null);
        if (is_array($node['fallback'] ?? null)) {
            $this->blocks($node['fallback'], $path . '/fallback', $prefix);

            return;
        }
        $this->blocks(is_array($node['children'] ?? null) ? $node['children'] : [], $path . '/children', $prefix);
    }
}
