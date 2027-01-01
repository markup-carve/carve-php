<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\Html5EntityDecoder;
use League\CommonMark\Util\RegexHelper;

/**
 * GFM 6.9: links an email in any text node of the parsed tree, as cmark-gfm does, so escapes belong to an address and
 * an emphasis marker bounds it. A character reference is never part of one.
 *
 * @internal
 */
final class GfmTextEmails implements InlineParserInterface
{
    /**
     * @var string
     */
    private const ALNUM = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * @var string
     */
    private const LOCAL = self::ALNUM . '.+_-';

    /**
     * @var string
     */
    private const SCHEME = 'mailto:';

    /**
     * @var string
     */
    private const XMPP = 'xmpp:';

    /**
     * @var array<\MarkupCarve\Carve\Import\Hub\ReferencedText>
     */
    private array $references = [];

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex(RegexHelper::PARTIAL_ENTITY);
    }

    /**
     * Keeps a reference apart when its text could be read as part of an address.
     */
    public function parse(InlineParserContext $context): bool
    {
        $text = Html5EntityDecoder::decode($context->getFullMatch());
        if (strspn($text, self::LOCAL . '@:/') === 0) {
            return false;
        }
        $context->getCursor()->advanceBy($context->getFullMatchLength());
        $reference = new ReferencedText($text);
        $context->getContainer()->appendChild($reference);
        $this->references[] = $reference;

        return true;
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $slots = [$event->getDocument()->firstChild()];
        while (($node = array_pop($slots)) !== null) {
            for (; $node !== null; $node = $next) {
                $next = $node->next();
                if ($node instanceof Text) {
                    if (str_contains($node->getLiteral(), '@')) {
                        $this->link($node);
                    }
                } elseif (!$node instanceof AbstractWebResource && $node->firstChild() !== null) {
                    $slots[] = $node->firstChild();
                }
            }
        }
        $this->joinReferences();
    }

    public function holdsAddress(string $text): bool
    {
        $floor = 0;
        for ($at = strpos($text, '@'); $at !== false; $at = strpos($text, '@', $floor)) {
            if ($this->address($text, $at, $floor) !== null) {
                return true;
            }
            $floor = $at + 1;
        }

        return false;
    }

    private function joinReferences(): void
    {
        $parents = [];
        foreach ($this->references as $reference) {
            $parent = $reference->parent();
            $reference->replaceWith(new Text($reference->text));
            if ($parent !== null) {
                $parents[spl_object_id($parent)] = $parent;
            }
        }
        $this->references = [];
        foreach ($parents as $parent) {
            AdjacentTextMerger::mergeChildNodes($parent);
        }
    }

    private function link(Text $node): void
    {
        $text = $node->getLiteral();
        $from = 0;
        $floor = 0;
        $last = $node;
        for ($at = strpos($text, '@'); $at !== false; $at = strpos($text, '@', max($at + 1, $from))) {
            $address = $this->address($text, $at, max($floor, $from));
            $floor = $at + 1;
            if ($address === null) {
                continue;
            }
            [$start, $end, $scheme] = $address;
            $email = substr($text, $start, $end - $start);
            $before = substr($text, $from, $start - strlen($scheme) - $from);
            $last = $this->after($last, new Text($before));
            $last = $this->after($last, new Link(($scheme ?: self::SCHEME) . $email, $scheme . $email));
            $from = $end;
        }
        if ($from > 0) {
            $this->after($last, new Text(substr($text, $from)));
            $node->detach();
        }
    }

    private function after(Node $node, Node $new): Node
    {
        if ($new instanceof Text && $new->getLiteral() === '') {
            return $node;
        }
        $node->insertAfter($new);

        return $new;
    }

    /**
     * @return array{int, int, string}|null Start and end of the address around the `@` at `$at`, and the scheme before it.
     */
    private function address(string $text, int $at, int $from): ?array
    {
        $start = $at - strspn(strrev(substr($text, $from, $at - $from)), self::LOCAL);
        $end = $at + 1;
        $dot = false;
        for (;;) {
            $end += strspn($text, self::ALNUM . '-_', $end);
            if (($text[$end] ?? '') !== '.' || strspn($text, self::ALNUM, $end + 1, 1) === 0) {
                break;
            }
            $dot = true;
            $end++;
        }
        if ($start === $at || !$dot || ($text[$end] ?? '') === '@') {
            return null;
        }
        $scheme = $this->schemeBefore($text, $start, $from);
        if ($scheme === self::XMPP && ($text[$end] ?? '') === '/') {
            $resource = rtrim(substr($text, $end + 1, strspn($text, self::ALNUM . '@.-_', $end + 1)), '.-_');
            if ($resource !== '') {
                return [$start, $end + 1 + strlen($resource), $scheme];
            }
        }

        return ctype_alpha($text[$end - 1]) ? [$start, $end, $scheme] : null;
    }

    /**
     * The authored scheme right before the address that is no tail of a longer word, or an empty string.
     */
    private function schemeBefore(string $text, int $start, int $from): string
    {
        foreach ([self::SCHEME => self::LOCAL, self::XMPP => self::ALNUM] as $scheme => $word) {
            $at = $start - strlen($scheme);
            if ($at >= $from && substr_compare($text, $scheme, $at, strlen($scheme)) === 0) {
                return $at === 0 || strspn($text, $word, $at - 1, 1) === 0 ? $scheme : '';
            }
        }

        return '';
    }
}
