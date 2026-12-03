<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Normalizer\TextNormalizer;
use League\CommonMark\Reference\ReferenceInterface;
use League\CommonMark\Util\UrlEncoder;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Import\ReferenceForms;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Options;

/**
 * carve#7070: GFM reference links keep their authored form, and every definition the document holds is written, used
 * or not, as the 0.1 importer wrote them. A reference carries its key and form to the HTML importer (C2-H-186); the
 * hub replaces the rebuilt definitions with these, in source order.
 */
final class GfmReferences
{
    /**
     * @var string
     */
    public const FORM = 'carveRefForm';

    /**
     * @var string
     */
    private const ALERT = '/^!(?:NOTE|TIP|IMPORTANT|WARNING|CAUTION)$/';

    /**
     * The link definitions, before the footnote numbering adds its own references to the map.
     *
     * @var array<\League\CommonMark\Reference\ReferenceInterface>
     */
    private array $references = [];

    /**
     * The source offsets behind the `]:` of each definition-shaped line, by normalized label.
     *
     * @var array<string, array<int>>|null
     */
    private ?array $sources = null;

    private TextNormalizer $normalizer;

    /**
     * The first and last line of each code and HTML block, whose definition-shaped lines are text.
     *
     * @var array<array{int, int}>
     */
    private array $blocks = [];

    private int $block = 0;

    /**
     * The references written inline whose definition has an explicit `""` title.
     *
     * @var array<int, true>
     */
    private array $emptyTitles = [];

    private string $source;

    /**
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     * @param string $source
     */
    public function __construct(private Sink $sink, string $source)
    {
        $this->normalizer = new TextNormalizer();
        // One line ending, so the scan's lines are the parser's.
        $this->source = str_contains($source, "\r") ? (string)preg_replace('/\r\n?/', "\n", $source) : $source;
    }

    public function onDocumentParsedEarly(DocumentParsedEvent $event): void
    {
        $this->references = array_values(iterator_to_array($event->getDocument()->getReferenceMap()));
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $document = $event->getDocument();
        foreach ($document->iterator() as $node) {
            if ($node instanceof FencedCode || $node instanceof IndentedCode || $node instanceof HtmlBlock) {
                $this->blocks[] = [(int)$node->getStartLine(), (int)$node->getEndLine()];
            }
        }
        sort($this->blocks);
        $keys = [];
        $definitions = [];
        $policy = Options::from([]);
        foreach ($this->references as $reference) {
            $definition = $this->definition($reference);
            if (!self::spellable($definition['key'], $definition['href'], $definition['tooltip'] ?? '')) {
                if (($definition['tooltip'] ?? null) === '') {
                    $this->emptyTitles[spl_object_id($reference)] = true;
                }

                continue;
            }
            // A denied destination is no link; its reference is read as its content.
            if (UrlPolicy::passes($definition['href'], $policy)) {
                $keys[spl_object_id($reference)] = $definition['key'];
                $definitions[] = $definition;
            }
        }
        $this->sink->definitions = $definitions;
        if ($keys !== [] || $this->emptyTitles !== []) {
            $this->mark($document, $keys);
        }
    }

    /**
     * @param \League\CommonMark\Node\Block\Document $document
     * @param array<int, string> $keys
     */
    private function mark(Document $document, array $keys): void
    {
        // A cell reference whose key holds a pipe is written inline, as 0.1 wrote it (carve#7422).
        $inCell = false;
        foreach ($document->iterator() as $node) {
            if ($node instanceof AbstractBlock) {
                $inCell = $node instanceof TableCell;
            }
            if (!$node instanceof Link && !$node instanceof Image) {
                continue;
            }
            $reference = $node->data->get('reference', null);
            $id = $reference instanceof ReferenceInterface ? spl_object_id($reference) : 0;
            if (isset($this->emptyTitles[$id])) {
                $node->data->set('attributes/title', '');
            }
            $key = $keys[$id] ?? null;
            if ($key === null || ($inCell && str_contains($key, '|'))) {
                continue;
            }
            $form = $node->data->get(self::FORM, 'full');
            $node->data->set('attributes/data-carve-ref', $key);
            if ($form === 'collapsed' || $form === 'shortcut') {
                $node->data->set('attributes/data-carve-ref-' . $form, '');
            }
        }
    }

    /**
     * Nested dialect content shares the document's definitions, but has no definition lines of its own. Preserve the
     * reference carriers in that content without replacing the outer document's definition list.
     */
    public static function markNested(DocumentParsedEvent $event): void
    {
        $policy = Options::from([]);
        $inCell = false;
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof AbstractBlock) {
                $inCell = $node instanceof TableCell;
            }
            if (!$node instanceof Link && !$node instanceof Image) {
                continue;
            }
            $reference = $node->data->get('reference', null);
            if (!$reference instanceof ReferenceInterface || !UrlPolicy::passes($reference->getDestination(), $policy)) {
                continue;
            }
            $key = self::spellableKey(Chars::fold(self::decoded($reference->getLabel())));
            if (!self::spellable($key, $reference->getDestination(), $reference->getTitle()) || ($inCell && str_contains($key, '|'))) {
                continue;
            }
            $form = $node->data->get(self::FORM, 'full');
            $node->data->set('attributes/data-carve-ref', $key);
            if ($form === 'collapsed' || $form === 'shortcut') {
                $node->data->set('attributes/data-carve-ref-' . $form, '');
            }
        }
    }

    /**
     * C2-W-056, C2-B-083, C2-I-078: a definition needs a destination, a title on one line and a label that starts with
     * neither `^` nor `@`. A reference to another one stays inline (carve#7153, carve-js#5899, carve#7445).
     */
    private static function spellable(string $key, string $href, string $title): bool
    {
        return $href !== '' && !in_array($key[0] ?? '', ['^', '@'], true) && strpbrk($title, "\r\n") === false;
    }

    /**
     * @return array{type: string, key: string, namespace: string, href: string, tooltip?: string}
     */
    private function definition(ReferenceInterface $reference): array
    {
        [$authored, $emptyTitle] = $this->authored($reference);
        $href = str_replace([' ', "\t"], ['%20', '%09'], $authored ?? $reference->getDestination());
        $title = $reference->getTitle();
        $definition = [
            'type' => 'link_reference_definition',
            'key' => self::spellableKey(Chars::fold(self::decoded($reference->getLabel()))),
            'namespace' => 'link',
            'href' => $href,
        ];
        if ($title !== '' || $emptyTitle) {
            $definition['tooltip'] = $title;
        }

        return $definition;
    }

    /**
     * The destination as the definition writes it, where the library encoded it, and whether its title is an explicit
     * `""` (carve#7071), which the library reads as no title.
     *
     * @return array{string|null, bool}
     */
    private function authored(ReferenceInterface $reference): array
    {
        foreach ($this->sources()[$this->normalizer->normalize($reference->getLabel())] ?? [] as $at) {
            $found = $this->authoredAt($at, $reference->getDestination());
            if ($found !== null) {
                return $found;
            }
        }

        return [null, false];
    }

    /**
     * @return array{string, bool}|null
     */
    private function authoredAt(int $at, string $url): ?array
    {
        $at += strspn($this->source, " \t", $at);
        if (preg_match('/\G\r?\n[ \t>]*+/', $this->source, $next, 0, $at) === 1) {
            $at += strlen($next[0]);
        }
        $raw = in_array($this->source[$at] ?? "\n", ["\n", "\r"], true) ? null : AuthoredDestinations::readDestination($this->source, $at);
        if ($raw === null) {
            return null;
        }
        $value = Entities::unescape($raw);
        if ($raw !== $url && UrlEncoder::unescapeAndEncode($value) !== $url && UrlEncoder::unescapeAndEncode($raw) !== $url) {
            return null;
        }
        $end = $at + strlen($raw) + ($this->source[$at] === '<' ? 2 : 0);

        $emptyTitle = '/\G(?:[ \t]++|[ \t]*+\r?\n[ \t>]*+)(?:""|\'\'|\(\))[ \t]*+(?:\r?\n|\z)/';

        return [$value, preg_match($emptyTitle, $this->source, $m, 0, $end) === 1];
    }

    /**
     * Whether a definition-shaped line stays in the block of the line before it: no list item opens and no deeper quote.
     */
    private function sameBlock(string $text, int $offset): bool
    {
        $prefix = substr($text, 0, (int)strpos($text, '['));
        if (preg_match('/(?:[-+*]|[0-9]{1,9}[.)])[ \t]/', $prefix . ' ') === 1) {
            return false;
        }
        $start = $offset >= 2 ? strrpos($this->source, "\n", $offset - 2 - strlen($this->source)) : false;
        $from = $start === false ? 0 : $start + 1;
        $quotes = preg_match('/\A(?:[ \t]*>)*/', substr($this->source, $from, max(0, $offset - 1 - $from)), $m) === 1
            ? substr_count($m[0], '>') : 0;

        return substr_count($prefix, '>') <= $quotes;
    }

    /**
     * Lines are asked in increasing order, so the scan only moves forward.
     */
    private function inBlock(int $line): bool
    {
        $count = count($this->blocks);
        while ($this->block < $count && $this->blocks[$this->block][1] < $line) {
            $this->block++;
        }

        return $this->block < $count && $this->blocks[$this->block][0] <= $line;
    }

    /**
     * @return array<string, array<int>>
     */
    private function sources(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }
        $this->sources = [];
        preg_match_all(
            '/^[ \t]*+(?:(?:>|[-+*]|[0-9]{1,9}[.)])[ \t]*+)*+\[((?:[^\]\\\\\r\n]|\\\\.|\r?\n(?![ \t>]*+\r?\n))++)\]:/m',
            $this->source,
            $matches,
            PREG_OFFSET_CAPTURE,
        );
        $line = 1;
        $from = 0;
        foreach ($matches[0] as $i => [$text, $offset]) {
            $line += substr_count($this->source, "\n", $from, $offset - $from);
            $from = $offset;
            $continues = $this->sameBlock($text, $offset) && AuthoredDestinations::continuesParagraphIn($this->source, $offset);
            if ($continues || $this->inBlock($line)) {
                continue;
            }
            $label = $this->normalizer->normalize($matches[1][$i][0]);
            $this->sources[$label][] = $offset + strlen($text);
        }

        return $this->sources;
    }

    /**
     * A label's escapes and character references, read once; an escaped backslash stays, as the key spells it.
     */
    private static function decoded(string $label): string
    {
        $escaped = preg_replace_callback(
            '/\\\\([!-\/:-@\[-`{-~])/',
            static fn (array $m): string => match ($m[1]) {
                '\\' => '\\\\',
                '&' => '&amp;',
                default => $m[1],
            },
            $label,
        ) ?? $label;

        return Entities::decode($escaped);
    }

    private static function spellableKey(string $key): string
    {
        return (string)preg_replace('/[\\\\\[\]]/', '\\\\$0', $key);
    }

    private static function plainKey(string $key): string
    {
        return (string)preg_replace('/\\\\([\\\\\[\]])/', '$1', $key);
    }

    /**
     * The imported references: a shortcut that reads as an alert marker is collapsed, and a collapsed or shortcut
     * reference whose written text no longer folds to its key is written in full (carve-js#5894, carve#7150,
     * carve#7458). The definitions are the source's, in source order.
     *
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     *
     * @return array<mixed>
     */
    public static function restore(array $children, Sink $sink): array
    {
        if ($sink->definitions === null) {
            return $children;
        }
        $children = array_values(array_filter(
            $children,
            static fn ($node): bool => !is_array($node) || ($node['type'] ?? null) !== 'link_reference_definition',
        ));

        $tested = [];
        $children = self::forms($children, $tested);
        $full = ReferenceForms::unspelled($tested);

        return array_merge($full === [] ? $children : self::writeInFull($children, $full), $sink->definitions);
    }

    /**
     * What the written form of a collapsed or shortcut reference depends on.
     *
     * @param array<mixed> $node
     */
    private static function spelling(array $node): string
    {
        return json_encode([$node['type'] ?? null, $node['refForm'] ?? null, $node['key'] ?? null, self::text($node)], JSON_THROW_ON_ERROR);
    }

    /**
     * Written without an escape, as `PR #12` and `v1.0.0`, so this text needs no read-back.
     */
    private static function bareText(string $text): bool
    {
        return preg_match('/^(?:[\p{L}\p{N}_]|[ .-](?![ .-])|#\d++(?![\p{L}\p{N}_.-]))++$/uD', $text) === 1;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, true> $full By {@see self::spelling()}.
     *
     * @return array<mixed>
     */
    private static function writeInFull(array $nodes, array $full): array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['refForm'], $full[self::spelling($node)])) {
                $node['refForm'] = 'full';
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::writeInFull($node['children'], $full);
            }
            $nodes[$i] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, array<mixed>> $tested The references whose spelling has to be read back.
     *
     * @return array<mixed>
     */
    private static function forms(array $nodes, array &$tested): array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (in_array($node['type'] ?? null, ['link', 'image'], true) && is_string($node['key'] ?? null)) {
                $node['refForm'] = self::form($node);
                if ($node['refForm'] !== 'full' && !self::bareText(self::text($node) ?? '')) {
                    $tested[self::spelling($node)] = $node;
                }
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = self::forms($node['children'], $tested);
            }
            $nodes[$i] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed> $node
     */
    private static function form(array $node): string
    {
        $form = is_string($node['refForm'] ?? null) ? $node['refForm'] : 'full';
        if ($form === 'full') {
            return $form;
        }
        $text = self::text($node);
        if ($text === null) {
            return ($node['children'] ?? []) === [] ? $form : 'full';
        }
        if ($form === 'shortcut' && preg_match(self::ALERT, $text) === 1) {
            $form = 'collapsed';
        }

        return is_string($node['key'] ?? null) && Chars::fold($text) === self::plainKey($node['key']) ? $form : 'full';
    }

    /**
     * @param array<mixed> $node
     */
    private static function text(array $node): ?string
    {
        if ($node['type'] === 'image') {
            return is_string($node['alt'] ?? null) ? $node['alt'] : '';
        }
        $children = $node['children'] ?? [];
        $only = is_array($children) && count($children) === 1 ? $children[0] : null;

        return is_array($only) && ($only['type'] ?? null) === 'text' && is_string($only['value'] ?? null) ? $only['value'] : null;
    }
}
