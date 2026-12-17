<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Import\Alignments;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Json\TreeEquality;
use Normalizer;

/**
 * The round trip of C2-H-188: render with `roundtrip`, import with `rawHtml` on (C2-M-090), compare with the parsed tree
 * under the equality of C2-A-162. The parsed tree first loses what the clauses say does not survive, each loss under the
 * name of its clause: the rows of C2-H-195, the definitions of C2-H-193 and C2-H-194, and the facts a render does not
 * write (C2-H-188). A difference that remains is a defect of the importer, of the renderer or of the list.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class RoundTrip
{
    /**
     * Facts the render does not write in a form HTML can give back (C2-H-188); a document that holds one is counted
     * under its class and not compared.
     *
     * @var array<string, string>
     */
    private const UNWRITTEN = [
        'include' => 'C2-H-188 include',
        'symbol' => 'C2-H-188 symbol',
        'citation' => 'C2-H-188 citation',
        'citation_group' => 'C2-H-188 citation',
        'block_extension' => 'C2-H-188 extension',
        'inline_extension' => 'C2-H-188 extension',
        'directive' => 'C2-H-188 directive',
    ];

    /**
     * C2-H-195 row 8: the directive kinds a plain div can name with its first class.
     *
     * @var array<string>
     */
    private const DIRECTIVE_KINDS = ['bibliography', 'footnotes', 'glossary', 'index', 'references', 'toc'];

    /**
     * The blocks whose children are inline content, with edges HTML does not keep.
     *
     * @var array<string>
     */
    private const INLINE_BLOCKS = ['paragraph', 'heading', 'cell_paragraph', 'definition_term'];

    /**
     * @var array<string>
     */
    public array $losses = [];

    private bool $rawHtml = false;

    /**
     * @param array<string, mixed> $options
     */
    private static function byOptions(array $options): ?string
    {
        if (($options['profile'] ?? 'full') !== 'full') {
            return 'C2-H-188 profile output';
        }

        return isset($options['social']) ? 'C2-H-188 social URLs' : null;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options Render options of the source.
     *
     * @return array{0: string, 1: array<mixed>, 2: array<mixed>, 3: array<string>} The verdict (`equal`, `excluded: X`
     *   or `differs`), the projected parsed children, the imported children and the losses applied.
     */
    public static function check(string $source, array $options = []): array
    {
        $json = Carve::encodeTree(Carve::parse($source, Opts::of(Corpus::parseOptions($options))));
        $parsed = json_decode($json, true, 4096, JSON_THROW_ON_ERROR);
        $html = Carve::render($source, ...Opts::render(['roundtrip' => true] + $options));
        $imported = ImportTree::array(HtmlImporter::import($html, ['rawHtml' => true]));
        $trip = new self();
        $trip->rawHtml = ($options['rawHtml'] ?? false) === true;
        $excluded = self::byOptions($options) ?? $trip->excluded($parsed, $html);
        if ($excluded !== null) {
            return ['excluded: ' . $excluded, [], [], []];
        }
        $expected = TreeEquality::normalize($trip->project($parsed));
        $got = TreeEquality::normalize($imported['children']);

        return [$expected === $got ? 'equal' : 'differs', $expected, $got, array_values(array_unique($trip->losses))];
    }

    /**
     * @param array<mixed> $doc
     * @param string $html
     *
     * @return string|null
     */
    private function excluded(array $doc, string $html): ?string
    {
        $found = null;
        $notes = [];
        self::walk($doc, static function (array $node) use (&$notes): void {
            if (($node['type'] ?? '') === 'footnote') {
                $notes[$node['key']] = true;
            }
        });
        self::walk($doc, static function (array $node) use (&$found, $notes): void {
            $found ??= self::UNWRITTEN[$node['type'] ?? ''] ?? self::unresolved($node, $notes) ?? self::restructured($node);
        });
        if ($found === null && (str_contains($html, ' rel="') || preg_match('/\s[a-z-]+=""/', $html) === 1)) {
            $found = 'C2-H-188 URL policy or profile output';
        }

        return $found;
    }

    /**
     * @param array<mixed> $node
     * @param array<string, true> $notes The keys of the footnotes of the document.
     */
    private static function unresolved(array $node, array $notes): ?string
    {
        $type = $node['type'] ?? '';
        if ($type === 'footnote_ref') {
            return isset($notes[$node['key']]) ? null : 'C2-H-188 unresolved reference';
        }
        if ($type === 'xref') {
            return isset($node['href']) ? null : 'C2-H-188 unresolved reference';
        }
        if (!in_array($type, ['link', 'image'], true) || !isset($node['key'])) {
            return null;
        }

        return isset($node[$type === 'link' ? 'href' : 'src']) ? null : 'C2-H-188 unresolved reference';
    }

    /**
     * @param array<mixed> $node
     */
    private static function restructured(array $node): ?string
    {
        $type = $node['type'] ?? '';
        if ($type === 'link' && self::interactive($node['children'] ?? [])) {
            return 'gap: interactive content in a link';
        }
        $keys = array_map(static fn (array $pair): string => strtolower($pair[0]), $node['attrs']['keyValues'] ?? []);
        if (in_array('style', $keys, true) && in_array('align', $keys, true)) {
            return 'gap: align key folded into style';
        }
        if (($type === 'raw_block' || $type === 'raw_inline') && ($node['format'] ?? '') !== 'html') {
            return 'C2-H-054 raw content of another format';
        }

        return null;
    }

    /**
     * @param array<mixed> $nodes
     */
    private static function interactive(array $nodes): bool
    {
        $found = false;
        self::walk($nodes, static function (array $node) use (&$found): void {
            $found = $found || in_array($node['type'] ?? '', ['link', 'autolink', 'xref', 'footnote_ref', 'inline_footnote'], true);
        });

        return $found;
    }

    /**
     * @param array<mixed> $value
     * @param \Closure(array<mixed>): void $visit
     */
    private static function walk(array $value, Closure $visit): void
    {
        if (isset($value['type'])) {
            $visit($value);
        }
        foreach ($value as $item) {
            if (is_array($item)) {
                self::walk($item, $visit);
            }
        }
    }

    /**
     * @param array<mixed> $doc
     *
     * @return array<mixed>
     */
    private function project(array $doc): array
    {
        $children = $this->definitions($doc['children']);

        return $this->nodes($children, false, false);
    }

    /**
     * C2-H-193, C2-H-194, C2-H-195 rows 13 and 14: the used definitions after the blocks, links first in the order of
     * first use, then the footnotes in the order of their numbers; the attributes of a link definition on its uses.
     *
     * @param array<mixed> $children
     *
     * @return array<mixed>
     */
    private function definitions(array $children): array
    {
        [$uses, $notes, $headings] = self::firstUses($children);
        [$blocks, $defs, $footnotes] = $this->partition($children, $uses, $notes);
        [$merged, $shared] = [[], []];
        foreach ($defs as $key => $def) {
            if (isset($def['dir'])) {
                unset($defs[$key]['dir'], $def['dir']);
                $this->losses[] = 'gap: dir of a link definition';
            }
            [$def, $movedLang] = $this->definitionLanguage($def, $blocks, (string)$key);
            $defs[$key] = $def;
            if ($movedLang !== null) {
                $merged[$key] = ['lang' => $movedLang];
            }
            $given = array_intersect_key($def, ['attrs' => true, 'lang' => true]);
            if (self::toHeading((string)$key, $def, $headings)) {
                // C2-H-225: no definition is rebuilt, so the carrier attributes stay on each use.
                if ($given !== []) {
                    $merged[$key] = $given;
                }
                unset($defs[$key]);
                $this->losses[] = 'C2-H-195 row 13 definition to the heading its key finds';
            } elseif ($given !== []) {
                $shared[$key] = $given;
            }
        }
        uksort($defs, static fn ($a, $b): int => $uses[$a] <=> $uses[$b]);
        uksort($footnotes, static fn ($a, $b): int => $notes[$a] <=> $notes[$b]);
        $out = array_merge($blocks, array_values($defs), array_values($footnotes));
        if (array_keys($defs) !== array_keys(array_filter($defs)) || $children !== $out) {
            $this->losses[] = 'C2-H-193 C2-H-194 place of a definition';
        }

        $out = $merged === [] ? $out : self::mergeAttrs($out, $merged);

        return $shared === [] ? $out : $this->withoutShared($out, $shared);
    }

    /**
     * C2-H-225: a definition key hidden by the first use's own language is not rebuilt from its carrier.
     * Later uses still show that key's value as their HTML language.
     *
     * @param array<array-key, Json> $def
     * @param array<array-key, Json> $blocks
     * @param string $key
     *
     * @return array{array<array-key, Json>, string|null}
     */
    private function definitionLanguage(array $def, array $blocks, string $key): array
    {
        $keyLang = $this->languageKey($def['attrs'] ?? []);
        if ($keyLang === null) {
            return [$def, null];
        }
        if (isset($def['lang'])) {
            $def['attrs']['keyValues'] = array_values(array_filter(
                $def['attrs']['keyValues'],
                static fn (array $pair): bool => strtolower($pair[0]) !== 'lang',
            ));
            $this->losses[] = 'C2-H-225 definition key shadowed by language field';

            return [self::tidy($def), null];
        }
        $firstLang = null;
        $seen = false;
        self::walk($blocks, static function (array $node) use (&$firstLang, &$seen, $key): void {
            if (!$seen && in_array($node['type'] ?? '', ['link', 'image'], true) && ($node['key'] ?? null) === $key) {
                $firstLang = $node['lang'] ?? null;
                $seen = true;
            }
        });
        if ($firstLang === null || $firstLang === $keyLang) {
            return [$def, null];
        }
        $def['attrs']['keyValues'] = array_values(array_filter(
            $def['attrs']['keyValues'],
            static fn (array $pair): bool => strtolower($pair[0]) !== 'lang',
        ));
        $this->losses[] = 'C2-H-225 definition key hidden by first reference';

        return [self::tidy($def), $keyLang];
    }

    /**
     * @param array<array-key, Json> $attrs
     */
    private function languageKey(array $attrs): ?string
    {
        foreach ($attrs['keyValues'] ?? [] as [$name, $value]) {
            if (strtolower($name) === 'lang') {
                return $value;
            }
        }

        return null;
    }

    /**
     * C2-H-195 row 14: an id, a language, a class or a key of a use that its definition also gives comes back on the
     * definition alone (C2-H-225).
     *
     * @param array<mixed> $value
     * @param array<string, array<string, mixed>> $shared
     *
     * @return array<mixed>
     */
    private function withoutShared(array $value, array $shared): array
    {
        $type = $value['type'] ?? '';
        if (in_array($type, ['link', 'image'], true) && isset($value['key'], $shared[$value['key']])) {
            $kept = $this->ownOf($value, $shared[$value['key']]);
            if ($kept !== $value) {
                $this->losses[] = 'C2-H-195 row 14 attribute a use and its definition both give';
            }
            $value = $kept;
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->withoutShared($item, $shared);
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, Json> $use
     * @param array<string, Json> $given
     *
     * @return array<array-key, Json>
     */
    private function ownOf(array $use, array $given): array
    {
        $use = $this->withoutSharedLanguage($use, $given);
        $attrs = $use['attrs'] ?? [];
        $defined = $given['attrs'] ?? [];
        if (isset($attrs['id'], $defined['id']) && $attrs['id'] === $defined['id']) {
            unset($attrs['id']);
        }
        $classes = array_values(array_diff($attrs['classes'] ?? [], $defined['classes'] ?? []));
        unset($attrs['classes']);
        if ($classes !== []) {
            $attrs['classes'] = $classes;
        }
        $keys = array_values(array_filter($attrs['keyValues'] ?? [], static function (array $pair) use ($defined): bool {
            foreach ($defined['keyValues'] ?? [] as [$name, $value]) {
                if (strtolower($name) === strtolower($pair[0]) && $value === $pair[1]) {
                    return false;
                }
            }

            return true;
        }));
        unset($attrs['keyValues'], $use['attrs']);
        if ($keys !== []) {
            $attrs['keyValues'] = $keys;
        }
        if ($attrs !== []) {
            $use['attrs'] = $attrs;
        }

        return $use;
    }

    /**
     * @param array<mixed> $use
     * @param array<string, mixed> $given
     *
     * @return array<mixed>
     */
    private function withoutSharedLanguage(array $use, array $given): array
    {
        $language = $given['lang'] ?? $this->languageKey($given['attrs'] ?? []);
        if ($language !== null && ($use['lang'] ?? null) === $language) {
            unset($use['lang']);
        }

        return $use;
    }

    /**
     * The order of first use of every link key and the lowest number of every footnote key, outside the later
     * definitions of a key, and the folded text and id of every heading.
     *
     * @param array<mixed> $children
     *
     * @return array{0: array<string, int>, 1: array<string, int>, 2: array<array{0: string, 1: string|null}>}
     */
    private static function firstUses(array $children): array
    {
        $uses = [];
        $notes = [];
        $headings = [];
        $first = [];
        $live = [];
        foreach ($children as $child) {
            $name = $child['type'] . ':' . ($child['key'] ?? '');
            if (in_array($child['type'], ['footnote', 'link_reference_definition'], true)) {
                if (isset($first[$name])) {
                    continue;
                }
                $first[$name] = true;
            }
            $live[] = $child;
        }
        self::walk($live, static function (array $node) use (&$uses, &$notes, &$headings): void {
            $type = $node['type'] ?? '';
            if (in_array($type, ['link', 'image'], true) && isset($node['key'])) {
                $uses[$node['key']] ??= count($uses);
            }
            if ($type === 'footnote_ref') {
                $notes[$node['key']] = min($notes[$node['key']] ?? PHP_INT_MAX, $node['number'] ?? PHP_INT_MAX);
            }
            if ($type === 'heading') {
                $id = $node['attrs']['id'] ?? $node['generatedId'] ?? null;
                $headings[] = [Chars::fold(self::plain($node['children'] ?? [])), $id];
            }
        });

        return [$uses, $notes, $headings];
    }

    /**
     * The blocks, and the first used definition of every key.
     *
     * @param array<mixed> $children
     * @param array<string, int> $uses
     * @param array<string, int> $notes
     *
     * @return array{0: array<mixed>, 1: array<string, array<mixed>>, 2: array<string, array<mixed>>}
     */
    private function partition(array $children, array $uses, array $notes): array
    {
        $blocks = [];
        $defs = [];
        $footnotes = [];
        foreach ($children as $child) {
            $type = $child['type'];
            if ($type !== 'link_reference_definition' && $type !== 'footnote') {
                $blocks[] = $child;

                continue;
            }
            $link = $type === 'link_reference_definition';
            $kept = $link ? $defs : $footnotes;
            if (!isset(($link ? $uses : $notes)[$child['key']]) || isset($kept[$child['key']])) {
                $this->losses[] = $link ? 'C2-H-193 unused or later definition' : 'C2-H-194 unused or later footnote';

                continue;
            }
            if ($link) {
                $defs[$child['key']] = $child;
            } else {
                $footnotes[$child['key']] = $child;
            }
        }

        return [$blocks, $defs, $footnotes];
    }

    /**
     * C2-H-198: the first heading whose text the key finds is the one the definition links to.
     *
     * @param string $key
     * @param array<mixed> $def
     * @param array<array{0: string, 1: string|null}> $headings
     */
    private static function toHeading(string $key, array $def, array $headings): bool
    {
        foreach ($headings as [$text, $id]) {
            if ($text === Chars::fold($key)) {
                return $id !== null && ($def['href'] ?? null) === '#' . $id;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $value
     * @param array<string, array<string, mixed>> $merged
     *
     * @return array<mixed>
     */
    private static function mergeAttrs(array $value, array $merged): array
    {
        $type = $value['type'] ?? '';
        if (in_array($type, ['link', 'image'], true) && isset($value['key'], $merged[$value['key']])) {
            $given = $merged[$value['key']];
            $attrs = self::mergedAttrs($given['attrs'] ?? [], $value['attrs'] ?? []);
            unset($value['attrs']);
            if ($attrs !== []) {
                $value['attrs'] = $attrs;
            }
            if (!isset($value['lang']) && isset($given['lang'])) {
                $value['lang'] = $given['lang'];
            }
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::mergeAttrs($item, $merged);
            }
        }

        return $value;
    }

    /**
     * C2-H-141: the definition's attributes first, the use's id and keys win, a class both give once (C2-H-009).
     *
     * @param array<string, mixed> $defined
     * @param array<string, mixed> $own
     *
     * @return array<string, mixed>
     */
    private static function mergedAttrs(array $defined, array $own): array
    {
        $names = array_map(static fn (array $pair): string => strtolower($pair[0]), $own['keyValues'] ?? []);
        $keys = [
            ...array_filter($defined['keyValues'] ?? [], static fn (array $pair): bool => !in_array(strtolower($pair[0]), $names, true)),
            ...$own['keyValues'] ?? [],
        ];
        $classes = array_values(array_unique([...$defined['classes'] ?? [], ...$own['classes'] ?? []]));
        $id = $own['id'] ?? $defined['id'] ?? null;

        $attrs = ['id' => $id, 'classes' => $classes, 'keyValues' => array_values($keys)];

        return array_filter($attrs, static fn ($v): bool => $v !== null && $v !== []);
    }

    /**
     * @param array<mixed> $nodes
     */
    private static function plain(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= match ($node['type'] ?? '') {
                'text', 'code', 'math', 'smart_punctuation' => $node['value'] ?? $node['glyph'] ?? '',
                'soft_break', 'hard_break' => ' ',
                'non_breaking_space' => "\u{00A0}",
                default => self::plain($node['children'] ?? []),
            };
        }

        return $out;
    }

    /**
     * The losses that change a node list.
     *
     * @param array<mixed> $nodes
     * @param bool $cell The list is the inline content of a table cell (C2-H-195 rows 6 and 15).
     * @param bool $edge
     *
     * @return array<mixed>
     */
    private function nodes(array $nodes, bool $cell, bool $edge): array
    {
        $out = [];
        foreach ($nodes as $node) {
            array_push($out, ...$this->node($node, $cell));
        }

        return $this->edges($out, $cell, $edge);
    }

    /**
     * What a comment that renders nothing (C2-H-069) leaves: breaks in a row, a break at the edge of inline content
     * (C2-M-018), an empty paragraph or term (C2-M-069); and the text edges of a cell (C2-H-195 rows 6 and 15).
     *
     * @param array<mixed> $nodes
     * @param bool $cell
     * @param bool $edge
     *
     * @return array<mixed>
     */
    private function edges(array $nodes, bool $cell, bool $edge): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $type = $node['type'] ?? '';
            $previous = $out[count($out) - 1]['type'] ?? null;
            if ($type === 'hard_break' && $previous === 'soft_break') {
                $this->losses[] = 'C2-H-195 row 5 soft break before a hard break';
                $out[count($out) - 1] = $node;

                continue;
            }
            if ($type === 'soft_break' && $previous === 'soft_break') {
                $this->losses[] = 'C2-H-069 breaks around a comment';

                continue;
            }
            if (in_array($type, ['paragraph', 'definition_term'], true) && ($node['children'] ?? null) === [] && !isset($node['attrs'])) {
                $this->losses[] = 'C2-M-069 empty paragraph or term';

                continue;
            }
            $out[] = $node;
        }
        while ($edge && $out !== [] && in_array(end($out)['type'] ?? '', ['soft_break', 'hard_break'], true)) {
            array_pop($out);
            $this->losses[] = 'C2-M-018 break at the end of inline content';
        }
        if ($edge && ($out[0]['type'] ?? '') === 'soft_break') {
            array_shift($out);
            $this->losses[] = 'C2-M-018 break at the start of inline content';
        }

        return $cell ? $this->cellText($out) : $out;
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return array<mixed>
     */
    private function cellText(array $nodes): array
    {
        $out = self::joinText($nodes);
        foreach ($out as $i => $node) {
            if (($node['type'] ?? '') === 'text' && str_contains($node['value'], "\n")) {
                $out[$i]['value'] = str_replace("\n", ' ', $node['value']);
                $this->losses[] = 'C2-H-195 row 6 line break in a cell';
            }
        }
        $last = count($out) - 1;
        foreach ([0 => 'ltrim', $last => 'rtrim'] as $i => $trim) {
            if ($i >= 0 && ($out[$i]['type'] ?? '') === 'text' && $trim($out[$i]['value'], ' ') !== $out[$i]['value']) {
                $out[$i]['value'] = $trim($out[$i]['value'], ' ');
                $this->losses[] = 'C2-H-195 row 15 whitespace at the edge of a cell';
            }
        }

        return array_values(array_filter($out, static fn ($n): bool => ($n['type'] ?? '') !== 'text' || $n['value'] !== ''));
    }

    /**
     * @param array<mixed> $node
     * @param bool $cell
     *
     * @return array<mixed>
     */
    private function node(array $node, bool $cell): array
    {
        $type = $node['type'];
        $replaced = $this->replace($node, $cell);
        if ($replaced !== null) {
            return $replaced;
        }
        foreach ($node as $key => $value) {
            if (is_array($value) && isset($value['type'])) {
                $node[$key] = $this->node($value, false)[0] ?? $value;
            } elseif (is_array($value) && $value !== [] && array_is_list($value) && is_array($value[0]) && isset($value[0]['type'])) {
                $node[$key] = $this->nodes(
                    $value,
                    $type === 'cell_paragraph' || ($cell && $key === 'children'),
                    $key === 'children' && in_array($type, self::INLINE_BLOCKS, true),
                );
            }
        }
        // syntax-blocks-148: C2-M-069 drops an empty term, so the remaining first description is orphaned.
        if ($type === 'definition_list' && ($node['children'][0]['type'] ?? null) === 'definition_description') {
            return $this->orphanDescriptions($node);
        }
        // C2-M-116 (carve#7157): an item or description left with no block holds an empty line comment.
        if (($type === 'list_item' || $type === 'definition_description') && ($node['children'] ?? null) === []) {
            $node['children'] = [['type' => 'comment', 'form' => 'line', 'value' => '']];
        }

        return [$this->fields($node)];
    }

    /**
     * Project a list whose first term vanished by the same C2-M-036 repair as HTML import.
     *
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function orphanDescriptions(array $list): array
    {
        $list = $this->fields($list);
        $entries = $list['children'];
        $firstTerm = 0;
        $length = count($entries);
        while ($firstTerm < $length && $entries[$firstTerm]['type'] === 'definition_description') {
            $firstTerm++;
        }
        $blocks = [];
        for ($index = 0; $index < $firstTerm; $index++) {
            $entry = $entries[$index];
            $mapped = array_intersect_key($entry, array_flip(['attrs', 'lang', 'dir']));
            if ($mapped === []) {
                array_push($blocks, ...$entry['children']);
            } else {
                $blocks[] = ['type' => 'div', 'children' => $entry['children']] + $mapped;
            }
        }
        if ($firstTerm < $length) {
            $blocks[] = ['type' => 'definition_list', 'children' => array_slice($entries, $firstTerm)];
        }
        $mapped = array_intersect_key($list, array_flip(['attrs', 'lang', 'dir']));

        return $mapped === [] ? $blocks : [['type' => 'div', 'children' => $blocks] + $mapped];
    }

    /**
     * Nodes that come back as other nodes, or not at all.
     *
     * @param array<mixed> $node
     * @param bool $cell
     *
     * @return array<mixed>|null
     */
    private function replace(array $node, bool $cell): ?array
    {
        $type = $node['type'];
        if ($type === 'frontmatter') {
            return [$node];
        }
        if ($type === 'comment') {
            $this->losses[] = 'C2-H-069 comments render nothing';

            return [];
        }
        if ($type === 'smart_punctuation') {
            $this->losses[] = 'C2-M-091 smart punctuation as glyphs';

            return [['type' => 'text', 'value' => $node['glyph']]];
        }
        if ($type === 'non_breaking_space') {
            $this->losses[] = 'C2-H-195 row 3 non-breaking space';

            return [['type' => 'text', 'value' => "\u{00A0}"]];
        }
        if ($type === 'table_cell' && isset($node['span'])) {
            $this->losses[] = 'C2-H-056 cell covered by a span';

            return [];
        }
        if ($type === 'literal_inline') {
            $this->losses[] = 'gap: literal inline as a span';
            $text = ['type' => 'text', 'value' => $node['value']];

            return [isset($node['attrs']) ? ['type' => 'span', 'attrs' => $node['attrs'], 'children' => [$text]] : $text];
        }
        if ($type === 'raw_block' && ($node['format'] ?? '') === 'html' && !$this->rawHtml) {
            $this->losses[] = 'C2-H-195 row 2 raw block with rawHtml off';

            return [['type' => 'code_block', 'value' => $node['value'], 'syntax' => 'html']];
        }
        if ($cell && ($type === 'soft_break' || $type === 'hard_break')) {
            $this->losses[] = 'C2-H-195 row 6 line break in a cell';

            return [['type' => 'text', 'value' => ' ']];
        }

        return null;
    }

    /**
     * Field losses of one node.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function fields(array $node): array
    {
        $type = $node['type'];
        $node = $this->unwrittenFields($node);
        if ($type === 'list' && $node['spacing'] === 'loose' && count($node['children']) < 2) {
            $node['spacing'] = 'tight';
            $this->losses[] = 'C2-H-195 row 23 loose spacing of a list with one item';
        }
        if ($type === 'list' && $node['spacing'] === 'tight') {
            $node = $this->bareImages($node);
        }
        if (isset($node['attrs']['keyValues'])) {
            $node = $this->keys($node);
        }
        if ($type === 'table' && ($node['children'][0]['type'] ?? '') === 'table_head') {
            $node = $this->headAligns($node);
        }
        $node = $type === 'table' ? $this->rowHeaders($node) : $node;
        if ($type === 'table' && !str_contains((string)json_encode($node), 'span"')) {
            $node = $this->resolvedAligns($node);
        }
        $node = $type === 'xref' ? $this->xrefKey($node) : $node;
        if ($type === 'div' && in_array($node['attrs']['classes'][0] ?? '', self::DIRECTIVE_KINDS, true)) {
            $this->losses[] = 'C2-H-195 row 8 div with a directive class';
            $node['type'] = 'directive';
            $node['kind'] = array_shift($node['attrs']['classes']);
            $node = self::tidy($node);
        }
        $first = $node['attrs']['classes'][0] ?? '';
        if ($type === 'span' && str_starts_with($first, 'ext-') && strlen($first) > 4) {
            $this->losses[] = 'C2-H-195 row 9 span with an ext- class';
            $node['type'] = 'inline_extension';
            $node['name'] = substr(array_shift($node['attrs']['classes']), 4);
            $node = self::tidy($node);
        }
        if (
            $type === 'paragraph' && ($node['children'][0]['type'] ?? '') === 'math' && count($node['children']) === 1
            && $node['children'][0]['display'] && !isset($node['role'])
        ) {
            $node['role'] = 'math';
            $this->losses[] = 'C2-H-195 row 11 display math paragraph without a role';
        }

        return $node;
    }

    /**
     * The table's row-header column count becomes the HTML cell kind.
     *
     * @param array<array-key, Json> $table
     *
     * @return array<array-key, Json>
     */
    private function rowHeaders(array $table): array
    {
        foreach ($table['children'] as $g => $group) {
            if ($group['type'] !== 'table_body') {
                continue;
            }
            $freeAt = [];
            foreach ($group['children'] as $r => $row) {
                $column = 0;
                foreach ($row['children'] as $c => $cell) {
                    while (($freeAt[$column] ?? 0) > $r) {
                        $column++;
                    }
                    if ($column < ($group['rowHeadColumns'] ?? 0)) {
                        $table['children'][$g]['children'][$r]['children'][$c]['header'] = true;
                    }
                    $span = $cell['colspan'] ?? 1;
                    $end = $r + ($cell['rowspan'] ?? 1);
                    for ($covered = 0; $covered < $span; $covered++) {
                        $freeAt[$column + $covered] = max($freeAt[$column + $covered] ?? 0, $end);
                    }
                    $column += $span;
                }
            }
            if (isset($table['children'][$g]['rowHeadColumns'])) {
                unset($table['children'][$g]['rowHeadColumns']);
                $this->losses[] = 'C2-H-188 table row-header option encoded as cell kind';
            }
        }

        return $table;
    }

    /**
     * @param array<array-key, Json> $node
     *
     * @return array<array-key, Json>
     */
    private function xrefKey(array $node): array
    {
        $normalized = Normalizer::normalize($node['key'], Normalizer::FORM_C);
        if ($normalized !== false && $normalized !== $node['key']) {
            $node['key'] = $normalized;
            $this->losses[] = 'C2-H-195 row 19 normalized cross-reference key';
        }

        return $node;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function unwrittenFields(array $node): array
    {
        if ($node['type'] === 'text') {
            return $this->cleanText($node);
        }
        if ($node['type'] === 'paragraph' && ($node['role'] ?? null) === 'image' && !isset($node['caption'])) {
            return $this->blockImageOwnership($node);
        }

        return $node['type'] === 'line_block' ? $this->optionalVerseBreaks($node) : $node;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function cleanText(array $node): array
    {
        $clean = Escape::clean($node['value']);
        if ($clean !== $node['value']) {
            $node['value'] = $clean;
            $this->losses[] = 'C2-H-176 rejected HTML text character';
        }

        return $node;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function optionalVerseBreaks(array $node): array
    {
        foreach ($node['children'] as $index => $line) {
            $last = count($line['children']) - 1;
            if (
                $index === count($node['children']) - 1 || ($node['children'][$index + 1]['children'] ?? null) === []
                || ($line['children'][$last]['type'] ?? null) !== 'hard_break'
            ) {
                continue;
            }
            $before = $line['children'][$last - 1] ?? null;
            if ($before !== null && ($before['type'] !== 'text' || !preg_match('/[ \t]$/', $before['value']))) {
                array_pop($node['children'][$index]['children']);
                $this->losses[] = 'C2-H-195 row 17 optional line ending break';
            }
        }

        return $node;
    }

    /**
     * C2-H-020 and C2-H-188: a bare image carries the paragraph's attributes and language in HTML, so their original
     * owner cannot be recovered. Keep the merged values on the imported image, as ruled in carve-php#7168.
     *
     * @param array<mixed> $paragraph
     *
     * @return array<mixed>
     */
    private function blockImageOwnership(array $paragraph): array
    {
        foreach ($paragraph['children'] as $index => $child) {
            if (($child['type'] ?? null) !== 'image') {
                continue;
            }
            $attrs = self::mergedAttrs($paragraph['attrs'] ?? [], $child['attrs'] ?? []);
            if ($attrs !== []) {
                $paragraph['children'][$index]['attrs'] = $attrs;
                if (isset($attrs['keyValues'])) {
                    $paragraph['children'][$index] = $this->keys($paragraph['children'][$index]);
                }
            }
            foreach (['lang', 'dir'] as $field) {
                if (isset($paragraph[$field]) && !isset($child[$field])) {
                    $paragraph['children'][$index][$field] = $paragraph[$field];
                }
                unset($paragraph[$field]);
            }
            unset($paragraph['attrs']);
            $this->losses[] = 'C2-H-188 bare image attribute ownership';

            break;
        }

        return $paragraph;
    }

    /**
     * C2-H-195 rows 7, 10, 12 and 16, and the table options a render reads (C2-H-152).
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function keys(array $node): array
    {
        $pairs = [];
        foreach ($node['attrs']['keyValues'] as [$key, $value]) {
            $lower = strtolower($key);
            if ($node['type'] === 'span' && in_array($lower, ['abbr', 'time'], true) && isset($pairs[$lower])) {
                // C2-M-047 keeps an authored key alongside the semantic key derived from <abbr> or <time>.
                $pairs[strtoupper($lower)] = [strtoupper($lower), $value];

                continue;
            }
            if (str_starts_with($lower, 'data-carve-')) {
                $this->losses[] = 'C2-H-186 authored reserved name';

                continue;
            }
            if (isset($pairs[$lower])) {
                $this->losses[] = 'gap: repeated attribute key';
                unset($pairs[$lower]);
            }
            if ($lower !== $key) {
                $this->losses[] = 'C2-H-195 row 12 case of an attribute name';
            }
            if ($lower === 'lang' && $node['type'] !== 'link_reference_definition' && !isset($node['lang'])) {
                $node['lang'] = $value;
                $this->losses[] = 'C2-H-195 row 10 authored key lang';

                continue;
            }
            if ($node['type'] === 'table' && in_array($lower, ['aligns', 'widths', 'header-rows', 'footer-rows'], true)) {
                $this->losses[] = 'gap: table option key the render reads';

                continue;
            }
            if ($node['type'] === 'table_cell' && in_array($lower, ['rowspan', 'colspan', 'scope'], true)) {
                $this->losses[] = 'C2-H-188 authored cell key shadowed by HTML structure';

                continue;
            }
            if ($node['type'] === 'link' && $lower === 'title' && !isset($node['tooltip'])) {
                $node['tooltip'] = $value;
                $this->losses[] = 'C2-H-195 row 16 structural attribute key';

                continue;
            }
            $pairs[$lower] = [$lower, $value];
        }
        $node['attrs']['keyValues'] = array_values($pairs);

        return self::tidy($node);
    }

    /**
     * C2-H-195 row 7: with a head row, the alignment of a column comes back as a mark on the header cell of the first
     * head row, which has no span in the inputs this gate reads.
     *
     * @param array<mixed> $table
     *
     * @return array<mixed>
     */
    private function headAligns(array $table): array
    {
        foreach ($table['columns'] as $c => $column) {
            foreach (['align', 'valign'] as $axis) {
                if (!isset($column[$axis])) {
                    continue;
                }
                $this->losses[] = 'C2-H-195 row 7 column alignment with a head row';
                unset($table['columns'][$c][$axis]);
                $table['children'][0]['children'][0]['children'][$c][$axis] ??= $column[$axis];
            }
        }

        return $table;
    }

    /**
     * A render writes on every cell the alignment C2-B-213 resolves (C2-H-057), and the import resolves it backward by
     * C2-M-040, so a mark equal to the one its column resolves does not survive. C2-H-195 does not list this loss.
     *
     * @param array<mixed> $table
     *
     * @return array<mixed>
     */
    private function resolvedAligns(array $table): array
    {
        $original = $table;
        $head = self::headMarks($table);
        foreach ($table['children'] as $g => $group) {
            $inHead = $group['type'] === 'table_head';
            foreach ($group['children'] as $r => $row) {
                foreach ($row['children'] as $c => $cell) {
                    foreach (['align', 'valign'] as $axis) {
                        $align = $cell[$axis] ?? ($inHead ? null : $head[$axis][$c] ?? null)
                            ?? $table['columns'][$c][$axis] ?? null;
                        if ($align !== null) {
                            $table['children'][$g]['children'][$r]['children'][$c][$axis] = $align;
                        }
                    }
                    $table['children'][$g]['children'][$r]['children'][$c] =
                        $this->styledCell($table['children'][$g]['children'][$r]['children'][$c], $cell);
                }
            }
        }
        foreach ($table['columns'] as $c => $column) {
            unset($table['columns'][$c]['align'], $table['columns'][$c]['valign']);
        }
        $resolved = Alignments::resolve($table);
        if ($resolved !== $original) {
            $this->losses[] = 'gap: cell alignment equal to the one its column resolves';
        }

        return $resolved;
    }

    /**
     * @var array<string, array{string, array<string>}>
     */
    private const CELL_AXES = [
        'align' => ['text-align', ['left', 'right', 'center']],
        'valign' => ['vertical-align', ['top', 'middle', 'bottom', 'baseline']],
    ];

    /**
     * The renderer joins structural alignment declarations to an authored style value; the import reads the style back
     * as declarations (C2-M-040, carve#8195), so an authored alignment declaration becomes the cell's alignment too.
     *
     * @param array<array-key, Json> $projected
     * @param array<array-key, Json> $source
     *
     * @return array<array-key, Json>
     */
    private function styledCell(array $projected, array $source): array
    {
        foreach ($projected['attrs']['keyValues'] ?? [] as $k => [$name, $value]) {
            if ($name !== 'style') {
                continue;
            }
            if (rtrim($value) === '' && !isset($source['align']) && !isset($source['valign'])) {
                continue;
            }
            $pieces = array_values(array_filter(array_map(
                static fn (string $piece): string => trim($piece, " \t\n\f\r"),
                explode(';', $value),
            ), static fn (string $piece): bool => $piece !== ''));
            foreach (self::CELL_AXES as $axis => [$property]) {
                if (isset($projected[$axis])) {
                    $pieces[] = $property . ': ' . $projected[$axis];
                }
            }
            $given = self::givenAxes($pieces);
            if ($given === []) {
                continue;
            }
            $projected = array_merge($projected, $given);
            $taken = array_map(static fn (string $axis): string => self::CELL_AXES[$axis][0], array_keys($given));
            $kept = array_filter($pieces, static fn (string $piece): bool => !in_array(self::property($piece), $taken, true));
            if ($kept !== []) {
                $projected['attrs']['keyValues'][$k][1] = implode('; ', $kept);

                continue;
            }
            unset($projected['attrs']['keyValues'][$k]);
            $projected['attrs']['keyValues'] = array_values($projected['attrs']['keyValues']);
            if ($projected['attrs']['keyValues'] === []) {
                unset($projected['attrs']['keyValues']);
            }
            if ($projected['attrs'] === []) {
                unset($projected['attrs']);
            }
        }

        return $projected;
    }

    /**
     * C2-M-040: each axis whose last important declaration, or else last declaration, holds a value of its set.
     *
     * @param array<string> $pieces
     *
     * @return array<string, string>
     */
    private static function givenAxes(array $pieces): array
    {
        $given = [];
        foreach (self::CELL_AXES as $axis => [$property, $set]) {
            $last = null;
            $important = null;
            foreach ($pieces as $piece) {
                if (self::property($piece) !== $property) {
                    continue;
                }
                $value = trim(substr($piece, (int)strpos($piece, ':') + 1), " \t\n\f\r");
                if (preg_match('/\A(.*?)[ \t\n\f\r]*![ \t\n\f\r]*important\z/is', $value, $m) === 1) {
                    $important = $m[1];
                } else {
                    $last = $value;
                }
            }
            $value = strtolower($important ?? $last ?? '');
            if (in_array($value, $set, true)) {
                $given[$axis] = $value;
            }
        }

        return $given;
    }

    private static function property(string $piece): string
    {
        $colon = strpos($piece, ':');

        return $colon === false ? '' : strtolower(trim(substr($piece, 0, $colon), " \t\n\f\r"));
    }

    /**
     * The first mark of the head in every column.
     *
     * @param array<mixed> $table
     *
     * @return array<int, string|null>
     */
    private static function headMarks(array $table): array
    {
        $head = [];
        foreach ($table['children'] as $group) {
            foreach ($group['type'] === 'table_head' ? $group['children'] : [] as $row) {
                foreach ($row['children'] as $c => $cell) {
                    foreach (['align', 'valign'] as $axis) {
                        $head[$axis][$c] ??= $cell[$axis] ?? null;
                    }
                }
            }
        }

        return $head;
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function tidy(array $node): array
    {
        foreach (['keyValues', 'classes'] as $field) {
            if (($node['attrs'][$field] ?? null) === []) {
                unset($node['attrs'][$field]);
            }
        }
        if (($node['attrs'] ?? null) === []) {
            unset($node['attrs']);
        }

        return $node;
    }

    /**
     * A paragraph a tight list writes without `<p>` when it opens an item (C2-H-034, C2-H-018).
     *
     * @param array<mixed> $block
     */
    private static function bare(array $block): bool
    {
        $marked = isset($block['role']) || isset($block['attrs']) || isset($block['lang']) || isset($block['dir']);

        return ($block['type'] ?? '') === 'paragraph' && !$marked;
    }

    /**
     * C2-H-034 and C2-M-013: the bare first paragraph of a tight item that holds only images and whitespace comes back
     * as one image paragraph per image. C2-H-195 does not list this loss.
     *
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function bareImages(array $list): array
    {
        foreach ($list['children'] as $i => $item) {
            $first = $item['children'][0] ?? [];
            if (!self::bare($first)) {
                continue;
            }
            $images = [];
            foreach ($first['children'] as $child) {
                $blank = $child['type'] === 'soft_break' || ($child['type'] === 'text' && trim($child['value']) === '');
                if ($child['type'] !== 'image' && !$blank) {
                    continue 2;
                }
                if ($child['type'] === 'image') {
                    $images[] = ['type' => 'paragraph', 'role' => 'image', 'children' => [$child]];
                }
            }
            if ($images !== []) {
                $this->losses[] = 'gap: bare paragraph of images in a tight item';
                array_splice($list['children'][$i]['children'], 0, 1, $images);
            }
        }

        return $list;
    }

    /**
     * C2-A-040: the cell text is trimmed as one value.
     *
     * @param array<mixed> $nodes
     *
     * @return array<mixed>
     */
    private static function joinText(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $last = count($out) - 1;
            if (is_array($node) && ($node['type'] ?? '') === 'text' && $last >= 0 && ($out[$last]['type'] ?? '') === 'text') {
                $out[$last]['value'] .= $node['value'];

                continue;
            }
            $out[] = $node;
        }

        return $out;
    }
}
