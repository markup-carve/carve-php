<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait InlineRules9
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK = [NodeType::SoftBreak];

    /**
     * C2-I-104, C2-I-105: a straight quote takes its direction from the character before it, and a single quote before
     * an ASCII digit or between two word characters is the apostrophe. A node beside it is no word character. A quote
     * node of the other kind reads back as that kind.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function smart(array $node, string $path): string
    {
        $source = self::str($node, 'source');
        if ($source !== '"' && $source !== "'") {
            // C2-W-078: a run character beside the node can lengthen or change its run.
            $afterRun = isset(self::SMART_RUN[$this->visibleLast]) && is_array($this->before)
                && ($this->before['type'] ?? null) === NodeType::Text;
            if ($afterRun || isset(self::SMART_RUN[$this->visibleNext])) {
                $this->w->smartRun = true;
            }

            return $source;
        }
        $prev = $this->before;
        $prevType = is_array($prev) ? $prev['type'] ?? null : null;
        // C2-I-104: the content of a node starts with nothing before it; behind another node the reader sees a quote
        // glyph, a no-break space, a line break, or what closes a quote as a letter does (`Finisher::NODE_END`).
        $before = match ($prevType) {
            null, NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace => -1,
            NodeType::Text => $this->visibleLast,
            NodeType::SmartPunctuation => in_array(self::str($prev, 'kind'), ['left_single_quote', 'left_double_quote'], true)
                ? 0x201C : 0x110000,
            default => 0x110000,
        };
        if ($this->quoteKind($source, $before) !== self::str($node, 'kind')) {
            $this->w->lose($path, 'smart_punctuation', 'kind');
        }

        return $source;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function mention(array $node, string $path): string
    {
        if (isset($node['label'])) {
            $this->w->lose($path, 'mention', 'label');
        } elseif (($node['kind'] ?? 'user') !== 'user') {
            $this->w->lose($path, 'mention', 'kind');
        }

        return '@' . self::str($node, 'target');
    }

    /**
     * C2-W-116, C2-A-216: the target in angle brackets; the email form is its text.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function autolink(array $node, string $path): string
    {
        $href = self::str($node, 'href');
        if (!isset($node['text'])) {
            return '<' . $href . '>';
        }
        $text = self::str($node, 'text');
        if ($href !== 'mailto:' . $text) {
            $this->w->lose($path, 'autolink', 'text');
        }

        return str_starts_with($href, 'mailto:') ? '<' . substr($href, 7) . '>' : '<' . $href . '>';
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function xref(array $node, string $path): string
    {
        if (isset($node['display'])) {
            $this->w->lose($path, 'xref', 'display');
        }

        return '</#' . self::str($node, 'key') . '>';
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function abbreviation(array $node, string $path): string
    {
        $key = self::str($node, 'key');
        // C2-W-117: without a definition of its key the word reads back as text.
        if (!isset($this->w->abbreviations[$key])) {
            $this->w->lose($path, 'abbreviation', null);
        }

        return $key;
    }

    /**
     * C2-W-059: a braced comment, or a line comment at the end of its line.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function comment(array $node, string $path, Context $c): string
    {
        $braced = ($node['form'] ?? '') === 'braced';
        // A line comment outside a cell writes its line feeds as spaces below, so it reads back as a comment.
        $value = $braced || $c->inCell ? $this->cellValue($node, $path, $c, self::str($node, 'value')) : self::str($node, 'value');
        if ($braced) {
            if ($value === '') {
                return '{%%}';
            }
            // C2-W-005, C2-A-074: where a padded line reads as a block opener, the value stands glued to the marks.
            if ($this->laterLineOpens($value, ' %}', $c)) {
                $glued = !str_starts_with($value, ' ') && !str_ends_with($value, ' ');
                if (!$glued || $this->laterLineOpens($value, '%}', $c)) {
                    $this->w->lose($path, 'comment', 'value');
                }
                if ($glued) {
                    return '{%' . $value . '%}';
                }
            }

            return '{% ' . $value . ' %}';
        }
        $kept = rtrim($value, " \t");
        if ($kept !== $value || str_contains($kept, "\n")) {
            $this->w->lose($path, 'comment', 'value');
        }
        // C2-I-023: a line comment starts at the start of a line or after whitespace, which it takes with it, so a
        // space a node spells before it (the `\ ` of a non-breaking space) does not count.
        $lead = $c->last === -1 || $c->last === 10 ? '' : ' ';

        return $lead . ($kept === '' ? '%%' : '%% ' . str_replace("\n", ' ', $kept));
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function criticComment(array $node, string $path, Context $c): string
    {
        $value = $this->cellValue($node, $path, $c, self::str($node, 'value'));
        if ($value === '') {
            // C2-W-116, C2-I-063: `{##}` reads back as text.
            $this->w->lose($path, 'critic_comment', null);
        } elseif ($this->laterLineOpens($value, '#}', $c)) {
            $this->w->lose($path, 'critic_comment', 'value');
        }

        return '{#' . $value . '#}';
    }

    /**
     * C2-B-014: a later line of a comment value, its last line with the closing marks, can interrupt the paragraph.
     */
    private function laterLineOpens(string $value, string $close, Context $c): bool
    {
        if ($c->inCell || $c->inLineBlock || !str_contains($value, "\n")) {
            return false;
        }
        $lines = array_slice(explode("\n", $value), 1);
        $last = count($lines) - 1;
        foreach ($lines as $at => $line) {
            if ($this->w->text->opensBlock($at === $last ? $line . $close : $line, $c)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string|null
     */
    private function extension(array $node, string $path, Context $c, int $next): ?string
    {
        $name = self::str($node, 'name');
        if (!str_contains($name, '.')) {
            $c->last = 0x5B;
            $this->loseCommentBeforeCloser($node, $path, $c->bareBreaks);

            return ':' . $name . $this->bracketed('[', $node + ['children' => []], $path, $c);
        }
        $source = is_array($node['source'] ?? null) ? $node['source'] : [];
        if (($source['form'] ?? '') === 'inline' && is_string($source['name'] ?? null) && is_string($source['body'] ?? null)) {
            $text = ':' . $source['name'] . '[' . $source['body'] . ']';
            // C2-X-023, C2-X-049
            if (ExtensionSource::readsBack($node, $text, $this->w->extensions, $this->w, $path)) {
                return $text;
            }
        }

        return null;
    }

    /**
     * C2-I-024, C2-W-117: a line comment takes the closing bracket and a hard-break backslash on its line, so one that
     * no bare line end follows in the content has no spelling. A tree with an extension is not compared on read-back,
     * so the loss is reported here.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param bool $bareBreaks
     *
     * @return void
     */
    private function loseCommentBeforeCloser(array $node, string $path, bool $bareBreaks): void
    {
        $ends = $bareBreaks ? self::KINDS_SOFT_BREAK_HARD_BREAK : self::KINDS_SOFT_BREAK;
        $children = is_array($node['children'] ?? null) ? array_values($node['children']) : [];
        foreach ($children as $at => $child) {
            if (!is_array($child) || ($child['type'] ?? null) !== NodeType::Comment || ($child['form'] ?? null) !== 'line') {
                continue;
            }
            $after = $children[$at + 1] ?? null;
            if (!is_array($after) || !in_array($after['type'] ?? null, $ends, true)) {
                $this->w->lose($path . '/children/' . $at, 'comment', null);
            }
        }
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function citations(array $node, string $path): string
    {
        $this->w->lose($path, 'citation_group', null);

        return self::str($node, 'raw');
    }
}
