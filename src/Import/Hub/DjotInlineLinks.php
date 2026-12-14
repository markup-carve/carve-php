<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Span;
use Djot\Node\Node;
use MarkupCarve\Carve\Inline\Chars;

/**
 * Helpers moved from the owning parser or writer to keep that class focused.
 *
 * @internal
 */
trait DjotInlineLinks
{
    /**
     * @var string What the alt text read last adds to a reference key.
     */
    private string $altKey = '';

    private string $altSource = '';

    /**
     * The outer link temporarily built for each image label.
     *
     * @var array<array{int, \Djot\Node\Inline\Link|null}>
     */
    private array $imageLinks = [];

    protected function parseImage(string $text, int $pos): ?array
    {
        // djot.js reads `[^label]` as a footnote reference before an image can open on it, so `!` stays text.
        if (self::noteRefEnd($text, $pos + 1) !== null) {
            return null;
        }
        $previousSource = $this->altSource;
        $end = $this->findBalancedBracketEnd($text, $pos + 1);
        $this->altSource = $end === null ? $text : substr($text, $pos + 2, $end - $pos - 2);
        $this->imageDepth++;
        $this->imageLinks[] = [$pos + 1, null];
        try {
            $result = parent::parseImage($text, $pos);
            $imageLink = $this->imageLinks[array_key_last($this->imageLinks)][1];
            if ($result !== null && $imageLink !== null && $this->blockParser instanceof DjotBlockParser) {
                $this->blockParser->holdImageChildren($result['node'], $imageLink->getChildren());
            }
            if ($result !== null && $this->keyDepth > 0) {
                $this->referenceText->set($result['node'], $this->altKey);
            }
            if (
                $result !== null && $this->blockParser instanceof DjotBlockParser
                && $this->blockParser->referenceKey($result['node']) === ''
            ) {
                $end = $this->findBalancedBracketEnd($text, $pos + 1);
                $labelEnd = $this->bracketScanLabelEnds[$pos + 1] ?? null;
                if ($end !== null && $labelEnd !== null && $result['pos'] === $labelEnd + 1) {
                    $this->emptyReferenceSources[$result['node']] = substr($text, $end, $result['pos'] - $end);
                }
            }

            return $result;
        } finally {
            array_pop($this->imageLinks);
            $this->imageDepth--;
            $this->altSource = $previousSource;
        }
    }

    protected function parseFootnoteRef(string $text, int $pos): ?array
    {
        $result = self::noteRefEnd($text, $pos) === null ? null : parent::parseFootnoteRef($text, $pos);
        if ($result !== null) {
            // The library drops the attributes of a reference (carve#7561).
            $result['pos'] = $this->applyConsecutiveAttributes($result['node'], $text, $result['pos']);
        }

        return $result;
    }

    /**
     * Where the footnote reference at `$at` ends. An unescaped `[` before the first `]` makes the label invalid, so
     * the opener stays a plain bracket, as in djot.js (carve#7256).
     */
    private static function noteRefEnd(string $text, int $at): ?int
    {
        if (preg_match('/\G\[\^[^\]]+\]/', $text, $match, 0, $at) !== 1) {
            return null;
        }
        $slashes = 0;
        $end = $at + strlen($match[0]) - 1;
        for ($i = $at + 2; $i < $end; $i++) {
            if ($text[$i] === '\\') {
                $slashes++;

                continue;
            }
            if ($text[$i] === '[' && $slashes % 2 === 0) {
                return null;
            }
            $slashes = 0;
        }

        return $end + 1;
    }

    private bool $flattening = false;

    /**
     * Inside an image label only the alt reads the inlines, so past the library's depth guard, which keeps the rest as
     * literal source, the label loses its link and image brackets in one pass and its other inlines are read once more.
     */
    private function parseFlattened(Node $parent, string $text, int $origin): void
    {
        $depth = $this->inlineDepth;
        $this->flattening = true;
        $this->inlineDepth = 0;
        try {
            parent::parseInlines($parent, self::withoutLabelBrackets($text), $origin);
        } finally {
            $this->inlineDepth = $depth;
            $this->flattening = false;
        }
    }

    private static function withoutLabelBrackets(string $text): string
    {
        $out = [];
        $openers = [];
        $length = strlen($text);
        $at = 0;
        while ($at < $length) {
            $char = $text[$at];
            if ($char === '\\' && $at + 1 < $length) {
                $out[] = substr($text, $at, 2);
                $at += 2;
            } elseif ($char === '`') {
                $end = self::codeSpanEnd($text, $at);
                $out[] = substr($text, $at, $end - $at);
                $at = $end;
            } elseif ($char === '[' || ($char === '!' && ($text[$at + 1] ?? '') === '[')) {
                $openers[] = count($out);
                $out[] = $char === '!' ? '![' : '[';
                $at += strlen($out[array_key_last($out)]);
            } else {
                $end = $char === ']' && $openers !== [] ? self::labelCloserEnd($text, $at + 1) : null;
                if ($end !== null) {
                    $out[array_pop($openers)] = '';
                    $at = $end;
                } else {
                    $out[] = $char;
                    $at++;
                }
            }
        }

        return implode('', $out);
    }

    /**
     * Where the code span opened by the backtick run at `$at` ends, or the end of the run when no run of its length
     * closes it.
     */
    private static function codeSpanEnd(string $text, int $at): int
    {
        $run = strspn($text, '`', $at);
        $from = $at + $run;
        while (($next = strpos($text, '`', $from)) !== false) {
            $length = strspn($text, '`', $next);
            if ($length === $run) {
                return $next + $length;
            }
            $from = $next + $length;
        }

        return $at + $run;
    }

    /**
     * Where the destination, reference or attributes after a label's `]` end, or null when none follows.
     */
    private static function labelCloserEnd(string $text, int $at): ?int
    {
        $closers = ['(' => ')', '[' => ']', '{' => '}'];
        $close = $closers[$text[$at] ?? ''] ?? null;
        if ($close === null) {
            return null;
        }
        $end = strpos($text, $close, $at + 1);

        return $end === false ? null : $end + 1;
    }

    /**
     * The library link with the brackets of `findBalancedBracketEnd()`: a reference label ends where djot.js ends it,
     * and `]{` before a brace delimiter closes a span, as in djot.js. A brace that starts an attribute block the
     * library refuses leaves the brackets text (djot.js 00eb258).
     *
     * @return array{node: \Djot\Node\Inline\InlineNode, pos: int}|array{unclosed_link: true, link_text: string, continue_pos: int}|null
     */
    protected function parseLink(string $text, int $pos): ?array
    {
        $end = $this->findBalancedBracketEnd($text, $pos);
        $next = $end === null ? '' : ($text[$end + 1] ?? '');
        if ($end !== null && $next === '[') {
            $labelEnd = $this->bracketScanLabelEnds[$pos] ?? null;
            if ($labelEnd !== null) {
                return $this->captureImageLink($this->referenceLink($text, $pos, $end, $labelEnd), $pos);
            }
        }
        $result = parent::parseLink($text, $pos);
        if (isset($result['node']) && $result['node'] instanceof Link && $end !== null && $next === '(') {
            $this->restoreEscapedDestinationSpaces($result['node'], $text, $end + 1);
        }
        if ($result === null && $end !== null && $next === '{' && strpbrk($text[$end + 2] ?? ' ', '_*~^+=\'"-') !== false) {
            $span = new Span();
            $this->parseInlines($span, substr($text, $pos + 1, $end - $pos - 1), $this->textOrigin + $pos + 1);

            return ['node' => $span, 'pos' => $end + 1];
        }

        return $this->captureImageLink($result, $pos);
    }

    /**
     * @param array{node: \Djot\Node\Inline\InlineNode,pos:int}|array{unclosed_link:true,link_text:string,continue_pos:int}|null $result
     * @param int $pos
     *
     * @return array{node: \Djot\Node\Inline\InlineNode,pos:int}|array{unclosed_link:true,link_text:string,continue_pos:int}|null
     */
    private function captureImageLink(?array $result, int $pos): ?array
    {
        $at = array_key_last($this->imageLinks);
        if ($at !== null && $this->imageLinks[$at][0] === $pos && ($result['node'] ?? null) instanceof Link) {
            $this->imageLinks[$at][1] = $result['node'];
        }

        return $result;
    }

    /**
     * The Djot library retains an escaped space's backslash in a destination. Read the source spelling here, while
     * one escaped backslash followed by a space is still distinguishable from a backslash escaping that space.
     */
    private function restoreEscapedDestinationSpaces(Link $link, string $text, int $open): void
    {
        $end = $this->findLinkDestinationEnd($text, $open);
        if ($end === null) {
            return;
        }
        $raw = substr($text, $open + 1, $end - $open - 2);
        if (!str_contains($raw, '\\ ')) {
            return;
        }
        $raw = preg_replace('/(?:\r\n|\r|\n)[ \t]*/', '', $raw) ?? $raw;
        $raw = preg_replace_callback(
            '/(\\\\+) /',
            static fn (array $match): string => substr($match[1], 0, strlen($match[1]) - strlen($match[1]) % 2) . ' ',
            $raw,
        ) ?? $raw;
        $url = preg_replace('/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]\^_`{|}~])/', '$1', $raw) ?? $raw;
        $previous = $link->getDestination();
        if (
            $this->blockParser instanceof DjotBlockParser && $previous !== null
            && str_starts_with($previous, '#') && str_starts_with($url, '#')
        ) {
            $this->blockParser->correctLastAnchorLink(substr($previous, 1), substr($url, 1));
        }
        $link->setDestination($url);
    }

    /**
     * A reference link as djot.js reads it: the label ends at `$labelEnd`, and an empty label takes the text content
     * of the link (`getStringContent`). Both are trimmed with their white space runs collapsed.
     *
     * @return array{node: \Djot\Node\Inline\Link, pos: int}
     */
    private function referenceLink(string $text, int $pos, int $end, int $labelEnd): array
    {
        $linkText = substr($text, $pos + 1, $end - $pos - 1);
        $label = substr($text, $end + 2, $labelEnd - $end - 2);
        $link = new Link();
        $this->keyDepth += $label === '' ? 1 : 0;
        $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);
        $this->keyDepth -= $label === '' ? 1 : 0;
        $ref = $label === '' ? $this->referenceText->of($link, $linkText, !str_contains($linkText, '][')) : self::unescapeLabel($label);
        $ref = trim(preg_replace('/[ \t\r\n]+/', ' ', $ref) ?? '', " \t\r\n");
        $link->setReferenceLabel($label === '' ? '' : $ref);
        if ($label === '' && $this->blockParser instanceof DjotBlockParser && $this->hasNestedLink($link)) {
            $this->blockParser->setCollapsedKey($link, Chars::fold($linkText));
        }
        $location = $this->warningLocation($pos, substr($text, $pos, $labelEnd - $pos + 1));
        $endPos = $this->applyConsecutiveAttributes($link, $text, $labelEnd + 1);
        if ($ref === '' && $endPos === $labelEnd + 1 && !$this->hasNestedLink($link)) {
            $this->emptyReferenceSources[$link] = substr($text, $end, $endPos - $end);
        }
        if ($this->blockParser->defersReferences()) {
            $this->blockParser->deferReference($link, $ref, $location['line'], $location['column']);

            return ['node' => $link, 'pos' => $endPos];
        }
        $definition = $this->blockParser->getReference($ref);
        if ($definition === null) {
            $this->blockParser->addUndefinedReferenceWarning($ref, $location['line'], $location['column'], true);

            return ['node' => $link, 'pos' => $endPos];
        }
        $this->blockParser->markReferenceUsed($ref, $this->currentLine);
        $link->setDestination($definition->url);
        foreach ($definition->attributes as $key => $value) {
            if ($key === 'class') {
                $link->addClass((string)$value);
            } elseif ($link->getAttribute($key) === null) {
                $link->setAttribute($key, (string)$value);
            }
        }

        return ['node' => $link, 'pos' => $endPos];
    }

    private function hasNestedLink(Link $link): bool
    {
        $pending = $link->getChildren();
        while ($pending !== []) {
            $child = array_pop($pending);
            if ($child instanceof Link || $child instanceof Image) {
                return true;
            }
            foreach ($child->getChildren() as $nested) {
                $pending[] = $nested;
            }
        }

        return false;
    }

    /**
     * djot.js matches an explicit label by its text, so a backslash escape counts as the character it escapes.
     */
    private static function unescapeLabel(string $label): string
    {
        if (!str_contains($label, '\\')) {
            return $label;
        }

        return preg_replace('/\\\\([!-\/:-@\[-`{-~ ])/', '$1', $label) ?? $label;
    }
}
