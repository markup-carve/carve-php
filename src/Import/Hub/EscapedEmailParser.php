<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * The 0.1 GFM importer read an escaped plus as `+` inside a GFM email literal, so `foo\+@bar.example.com` kept its
 * email link. The literal is read the way micromark reads it; inside a link or image the escape is text.
 *
 * @internal
 */
final class EscapedEmailParser implements InlineParserInterface
{
    /**
     * @var string
     */
    private const ATEXT = '/[A-Za-z0-9._+-]/';

    /**
     * @var array<\MarkupCarve\Carve\Import\Hub\EscapedEmail>
     */
    private array $markers = [];

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string('\\+');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $line = $cursor->getLine();
        $at = $cursor->getBytePosition();
        $literal = self::literal($line, $at);
        // A later escaped plus of the same literal is plain text inside the link the first one makes.
        if ($literal === null || str_contains(substr($line, $literal[0], $at - $literal[0]), '\\+')) {
            return false;
        }
        [$start, $end] = $literal;
        $cursor->advanceBy(2);
        $marker = new EscapedEmail(
            str_replace('\\+', '+', substr($line, $start, $at - $start)),
            str_replace('\\+', '+', substr($line, $at + 2, $end - $at - 2)),
        );
        $context->getContainer()->appendChild($marker);
        $this->markers[] = $marker;

        return true;
    }

    /**
     * Link each marked literal whose text survived the parse unbroken; any other marker is the plain `+`.
     */
    public function resolve(): void
    {
        $parents = [];
        foreach ($this->markers as $marker) {
            $parent = $marker->parent();
            $link = self::nested($marker) ? null : self::link($marker);
            $marker->replaceWith($link ?? new Text('+'));
            if ($parent !== null) {
                $parents[spl_object_id($parent)] = $parent;
            }
        }
        foreach ($parents as $parent) {
            AdjacentTextMerger::mergeChildNodes($parent);
        }
    }

    private static function nested(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof AbstractWebResource) {
                return true;
            }
        }

        return false;
    }

    private static function link(EscapedEmail $marker): ?Link
    {
        $previous = $marker->previous();
        $next = $marker->next();
        $before = $marker->before;
        $after = $marker->after;
        if ($before !== '' && (!$previous instanceof Text || !str_ends_with($previous->getLiteral(), $before))) {
            return null;
        }
        if (!$next instanceof Text || !str_starts_with($next->getLiteral(), $after)) {
            return null;
        }
        if ($previous instanceof Text && $before !== '') {
            $previous->setLiteral(substr($previous->getLiteral(), 0, -strlen($before)));
        }
        $next->setLiteral(substr($next->getLiteral(), strlen($after)));
        $address = $before . '+' . $after;

        return new Link('mailto:' . $address, $address);
    }

    /**
     * @return array{int, int}|null Start and end of the email literal around the escaped plus at `$at`.
     */
    private static function literal(string $input, int $at): ?array
    {
        $start = self::localStart($input, $at);
        $previous = $start > 0 ? $input[$start - 1] : '';
        if ($previous === '/' || ($previous !== '' && preg_match(self::ATEXT, $previous) === 1)) {
            return null;
        }
        $at = self::localEnd($input, $at);
        if (($input[$at] ?? '') !== '@') {
            return null;
        }
        $end = self::domainEnd($input, $at + 1);
        // GFM links `domain@other.tld` on its own, which breaks the literal's text apart.
        $other = self::localEnd($input, $at + 1);
        if ($end === null || (($input[$other] ?? '') === '@' && self::domainEnd($input, $other + 1) !== null)) {
            return null;
        }

        return [$start, $end];
    }

    private static function escapedPlus(string $input, int $at): bool
    {
        return $at >= 0 && ($input[$at] ?? '') === '\\' && ($input[$at + 1] ?? '') === '+';
    }

    private static function localStart(string $input, int $at): int
    {
        $start = $at;
        for (;;) {
            if ($start >= 2 && self::escapedPlus($input, $start - 2)) {
                $start -= 2;

                continue;
            }
            $char = $start > 0 ? $input[$start - 1] : '';
            // An escaped `.`, `-` or `_` still precedes the literal, so micromark refuses it.
            if (
                $char === '' || preg_match(self::ATEXT, $char) !== 1
                || ($start >= 2 && $input[$start - 2] === '\\' && str_contains('._-', $char))
            ) {
                return $start;
            }
            $start--;
        }
    }

    private static function localEnd(string $input, int $at): int
    {
        $end = $at;
        for (;;) {
            if (self::escapedPlus($input, $end)) {
                $end += 2;

                continue;
            }
            $char = $input[$end] ?? '';
            if ($char === '' || preg_match(self::ATEXT, $char) !== 1) {
                return $end;
            }
            $end++;
        }
    }

    /**
     * Micromark's email domain: labels of alphanumerics, `-` and `_`, at least one inner dot, ending in a letter.
     */
    private static function domainEnd(string $input, int $at): ?int
    {
        $length = strspn($input, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.', $at);
        $end = $at;
        $dot = false;
        while ($end < $at + $length) {
            if ($input[$end] === '.') {
                if (!ctype_alnum($input[$end + 1] ?? '')) {
                    break;
                }
                $dot = true;
            }
            $end++;
        }

        return $dot && ctype_alpha($input[$end - 1]) ? $end : null;
    }
}
