<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Block\LayoutEntries;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Include\Selection;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\LintResult;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-N-085 to C2-N-087: every Carve include the expansion accepted is linted over the source it parsed; each finding names
 * its file, a range in that file and a tree path through the includes that reached it.
 *
 * @internal
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class Includes
{
    /**
     * @var array<string, true>
     */
    private const PARSE_OPTIONS = ['extensions' => true, 'headingIds' => true];

    /**
     * @var list<string>
     */
    private const DEFINITIONS = ['link_reference_definition', 'footnote', 'abbreviation_def', 'citation_definition', 'snippet_definition'];

    /**
     * @var array<string, string> The text the resolver returned for each id.
     */
    private array $texts = [];

    /**
     * @var array<string, true>
     */
    private array $seen = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $out = [];

    /**
     * The file text, the linted part and the position in the document of each expanded Carve include, by its sites.
     *
     * @var array<string, array{
     *     string,
     *     array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null},
     *     int,
     * }>
     */
    private array $parts = [];

    private References $references;

    /**
     * @param array<string, mixed> $options The lint options without `includes`.
     */
    private function __construct(private array $options)
    {
        $this->references = new References();
    }

    /**
     * @param string $source
     * @param mixed $includes
     * @param array<string, mixed> $options
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $own The findings of the source itself, reconciled with the expansion.
     */
    public static function lint(string $source, mixed $includes, array $options, array $own = []): LintResult
    {
        $visit = new self($options);
        $parsed = $visit->parse($source, $includes);
        $snippets = new SnippetTree($parsed->tree);
        $losing = self::losingSnippets($snippets, $parsed->diagnostics);
        $used = $snippets->usedNames();
        if ($used !== []) {
            $visit->references->useFootnotes(SnippetFootnotes::used($parsed->tree));
        }
        $tree = self::encoded(DeepJson::decode($visit->json($parsed->tree), true));
        $visit->walkReferences($tree, '', '', '', [self::scope(self::kids($tree), '')]);
        $visit->walk($tree, '');
        // C2-N-086: an entry of the expanded parse counts only inside the part of its file that was linted.
        $visit->out = $visit->once([...$visit->parseFindings($parsed), ...$visit->out]);
        $own = array_filter($own, $visit->references->kept(...));
        // C2-N-096: a definition one file of the expansion uses is used, and one that loses to an earlier one takes no hint.
        $kept = static function (Diagnostic $entry) use ($losing, $used): bool {
            if ($entry->code->value !== 'unused-snippet') {
                return true;
            }
            preg_match('/"\$([^"]+)"/', $entry->message, $name);

            return !isset($losing[($entry->file ?? '') . "\0" . ($entry->range->startOffset ?? -1)]) && !isset($used[$name[1] ?? '']);
        };

        return new LintResult(
            [...array_filter($own, $kept), ...array_filter($visit->out, $kept)],
            $parsed->suppressedDiagnostics,
        );
    }

    /**
     * The typed parse with includes, its resolver recording each text it returns; a source the typed parse cannot read
     * yet takes the engine parse, as in `Carve::parseWithDiagnostics()`.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function parse(string $source, mixed $includes): ParseResult
    {
        $config = $includes instanceof Closure ? ['resolver' => $includes] : $includes;
        if (!is_array($config) || !($config['resolver'] ?? null) instanceof Closure) {
            throw new CarveOptionError('includes', 'not a resolver or an object with a resolver');
        }
        $resolver = $config['resolver'];
        $config['resolver'] = function (array $request) use ($resolver): mixed {
            $answer = $resolver($request);
            if (is_array($answer) && is_string($answer['text'] ?? null) && is_string($answer['id'] ?? null)) {
                $this->texts[$answer['id']] = $answer['text'];
            }

            return $answer;
        };
        $engineOptions = ['includes' => $config] + array_intersect_key($this->options, self::PARSE_OPTIONS);
        $opts = Options::from($engineOptions, ['parse', 'resolve']);
        $parse = new TypedParse($opts);

        return $parse->parse($source, true);
    }

    /**
     * The JSON of a readonly tree, which the include walks read decoded.
     */
    private function json(Document $tree): string
    {
        return TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($tree));
    }

    /**
     * The link and footnote definitions among the direct children of a document or an include; the first one of a key wins.
     *
     * @param array<int, array<string, mixed>> $children
     * @param string $file
     *
     * @return array{links: array<string, string>, notes: array<string, string>}
     */
    private static function scope(array $children, string $file): array
    {
        $scope = ['links' => [], 'notes' => []];
        foreach ($children as $child) {
            $kind = match ($child['type'] ?? null) {
                'link_reference_definition' => 'links',
                'footnote' => 'notes',
                default => null,
            };
            $pos = is_array($child['pos'] ?? null) ? $child['pos'] : [];
            $start = $pos['startOffset'] ?? null;
            if ($kind !== null && is_string($child['key'] ?? null) && is_int($start)) {
                $scope[$kind][$child['key']] ??= $file . "\0" . $start;
            }
        }

        return $scope;
    }

    /**
     * C2-N-054, C2-N-055: the expanded tree decides which file's definition a reference uses, so the reference findings of
     * the per-file lint are checked against it.
     *
     * @param array<string, mixed> $node
     * @param string $path
     * @param string $file
     * @param string $inclusion The path of the include whose file holds the node; empty for the top-level document.
     * @param array<array{links: array<string, string>, notes: array<string, string>}> $scopes Innermost last.
     * @param bool $inSnippet
     *
     * @return void
     */
    private function walkReferences(
        array $node,
        string $path,
        string $file,
        string $inclusion,
        array $scopes,
        bool $inSnippet = false,
    ): void {
        $this->references->record($node, $file, $inclusion, $scopes, $inSnippet);
        $belowSnippet = $inSnippet || ($node['type'] ?? null) === 'snippet_definition';
        $inner = [$file, $inclusion, $scopes];
        if (($node['type'] ?? null) === 'include' && is_array($node['children'] ?? null)) {
            $innerFile = is_string($node['file'] ?? null) ? $node['file'] : $file;
            $inner = [$innerFile, $path, [...$scopes, self::scope(self::kids($node), $innerFile)]];
        }
        foreach ($node as $key => $value) {
            if ($key === 'pos' || $key === 'attrs' || !is_array($value)) {
                continue;
            }
            [$underFile, $underInclusion, $underScopes] = $key === 'children' ? $inner : [$file, $inclusion, $scopes];
            if (is_string($value['type'] ?? null)) {
                $this->walkReferences(self::encoded($value), $path . '/' . $key, $underFile, $underInclusion, $underScopes, $belowSnippet);

                continue;
            }
            foreach ($value as $i => $child) {
                if (is_int($i) && is_array($child) && is_string($child['type'] ?? null)) {
                    $this->walkReferences(
                        self::encoded($child),
                        $path . '/' . $key . '/' . $i,
                        $underFile,
                        $underInclusion,
                        $underScopes,
                        $belowSnippet,
                    );
                }
            }
        }
    }

    /**
     * C2-N-090: the file and offset of the `$` of each definition of the expanded tree that loses to an earlier one of
     * its name. A file included twice repeats its definitions at one offset; the winning one stays out.
     *
     * @param \MarkupCarve\Carve\Lint\SnippetTree $snippets
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string, true>
     */
    private static function losingSnippets(SnippetTree $snippets, array $diagnostics): array
    {
        $losing = [];
        foreach ($diagnostics as $entry) {
            if ($entry->code->value === 'duplicate-snippet') {
                $losing[($entry->file ?? '') . "\0" . ($entry->range->startOffset ?? -1)] = true;
            }
        }
        $registry = $snippets->registry();
        $scopes = $snippets->scopes();
        foreach ($registry as $name => $definition) {
            $include = $scopes[$name] === [] ? null : $scopes[$name][count($scopes[$name]) - 1];
            $start = $definition->pos->startOffset ?? -2;
            unset($losing[($include->file ?? '') . "\0" . ($start + 1)]);
        }

        return $losing;
    }

    /**
     * Validate the resolver and its limits without parsing a document that has
     * no include opener.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function validate(mixed $includes): void
    {
        $config = $includes instanceof Closure ? ['resolver' => $includes] : $includes;
        if (!is_array($config) || !($config['resolver'] ?? null) instanceof Closure) {
            throw new CarveOptionError('includes', 'not a resolver or an object with a resolver');
        }
        Options::from(['includes' => $config], ['parse', 'resolve']);
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $chain The include sites that
     *   reached the node (C2-T-020).
     * @param string|null $in The file the node is in; null for the top-level document.
     *
     * @return void
     */
    private function walk(array $node, string $path, array $chain = [], ?string $in = null): void
    {
        $inner = $chain;
        $innerFile = $in;
        if (($node['type'] ?? null) === 'include' && is_array($node['children'] ?? null)) {
            $inner[] = self::site($node, $in);
            $innerFile = is_string($node['file'] ?? null) ? $node['file'] : $in;
            $this->include($node, $path, $inner);
        }
        foreach ($node as $key => $value) {
            if ($key === 'pos' || $key === 'attrs' || !is_array($value)) {
                continue;
            }
            [$under, $underFile] = $key === 'children' ? [$inner, $innerFile] : [$chain, $in];
            if (is_string($value['type'] ?? null)) {
                $this->walk(self::encoded($value), $path . '/' . $key, $under, $underFile);

                continue;
            }
            foreach ($value as $i => $child) {
                if (is_int($i) && is_array($child) && is_string($child['type'] ?? null)) {
                    $this->walk(self::encoded($child), $path . '/' . $key . '/' . $i, $under, $underFile);
                }
            }
        }
    }

    /**
     * The `includedBy` site of an include node of the encoded tree.
     *
     * @param array<string, mixed> $node
     * @param string|null $in
     */
    private static function site(array $node, ?string $in): IncludeSite
    {
        $pos = is_array($node['pos'] ?? null) ? $node['pos'] : [];

        return Findings::site(
            $in,
            is_int($pos['startOffset'] ?? null) ? $pos['startOffset'] : -1,
            is_int($pos['endOffset'] ?? null) ? $pos['endOffset'] : -1,
        );
    }

    /**
     * C2-N-086, C2-N-087: lints the source of one expanded Carve include and keeps each distinct finding once.
     *
     * @param array<string, mixed> $node
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $chain
     *
     * @return void
     */
    private function include(array $node, string $path, array $chain): void
    {
        $file = is_string($node['file'] ?? null) ? $node['file'] : null;
        $text = $file === null ? null : ($this->texts[$file] ?? null);
        if ($text === null) {
            return;
        }
        $options = is_array($node['options'] ?? null) ? $node['options'] : [];
        if (isset($options['code'])) {
            $this->codeInclude($node, $text, $path, $chain);

            return;
        }
        $part = $this->part($options, $text);
        [$part, $parsed] = $this->placed($node, $path, $part);
        $this->parts[$this->chainKey($chain)] ??= [$text, $part, count($this->parts)];
        $entries = Linter::lintSource($part[0], $this->options, $parse, $parsed);
        if (isset($node['section'])) {
            array_push($entries, ...$this->duplicates($parse->diagnostics ?? []));
        }
        $fallback = $entries === [] ? null : $this->fallbackPaths($node, $path, $parsed, $part[1]);
        unset($parsed);
        foreach ($entries as $entry) {
            $this->keep($node, $text, $part, $entry, $path, $chain, $fallback);
        }
    }

    /**
     * @param array<string, DecodedValue> $node
     * @param string $text
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $chain
     */
    private function codeInclude(array $node, string $text, string $path, array $chain): void
    {
        foreach (self::kids($node) as $i => $child) {
            foreach (Linter::lintPayload($text, TypedTree::fromEncoded($child), '/children/' . $i, $this->options) as $entry) {
                $this->keep($node, $text, [$text, 0, null, null], $entry, $path, $chain);
            }
        }
    }

    /**
     * C2-N-086: a section is linted in its whole file, where a definition or an id in it may repeat one outside it. The
     * expanded tree does not hold that first one.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $parsed The findings in the parse of the file.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function duplicates(array $parsed): array
    {
        return array_values(array_filter(
            $parsed,
            static fn (Diagnostic $entry): bool => str_starts_with($entry->code->value, 'duplicate-'),
        ));
    }

    /**
     * C2-N-087: a repeated definition that the expanded parse and the parse of its file both report is one finding, at
     * the first include that holds it. At one include the entry of the expanded parse has the closer path, if
     * it has one.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function once(array $entries): array
    {
        $out = [];
        $kept = [];
        foreach ($entries as $entry) {
            if ($entry->file === null || $entry->range === null || !str_starts_with($entry->code->value, 'duplicate-')) {
                $out[] = $entry;

                continue;
            }
            $key = $entry->file . "\0" . $entry->range->startOffset . "\0" . $entry->code->value;
            $visit = $this->parts[$this->chainKey($entry->includedBy ?? [])][2] ?? PHP_INT_MAX;
            if (!isset($kept[$key])) {
                $kept[$key] = [count($out), $visit];
                $out[] = $entry;
            } elseif ($visit < $kept[$key][1] || ($visit === $kept[$key][1] && $out[$kept[$key][0]]->path === null)) {
                $out[$kept[$key][0]] = $entry;
                $kept[$key][1] = $visit;
            }
        }

        return array_values($out);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $chain
     */
    private function chainKey(array $chain): string
    {
        $key = '';
        foreach ($chain as $site) {
            $key .= $site->file . "\0" . ($site->range->startOffset ?? -1) . "\0";
        }

        return $key;
    }

    /**
     * C2-N-087 keeps the first selected visit to each file position and rule.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function parseFindings(ParseResult $parsed): array
    {
        $out = [];
        $seen = [];
        foreach ($parsed->diagnostics as $entry) {
            if (!$this->inLintedPart($entry)) {
                continue;
            }
            if ($entry->file !== null && $entry->range !== null) {
                $key = $entry->file . "\0" . $entry->range->startOffset . "\0" . $entry->code->value;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Whether an entry of the expanded parse stands in the linted part of the include that reached it; a selection
     * appends definitions of its file that it did not select (C2-N-020, C2-N-031). What the expansion itself reports
     * counts there too (C2-N-048). The path of an entry below an extension differs from the one of the walk, its include
     * sites do not.
     */
    private function inLintedPart(Diagnostic $entry): bool
    {
        if ($entry->file === null || $entry->range === null || str_starts_with($entry->code->value, 'include-')) {
            return true;
        }
        $at = $this->parts[$this->chainKey($entry->includedBy ?? [])] ?? null;

        return $at === null || $this->inPart($entry->range->startOffset, $at[0], $at[1]);
    }

    /**
     * @param int $start
     * @param string $text
     * @param array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null} $part
     */
    private function inPart(int $start, string $text, array $part): bool
    {
        if ($part[2] !== null) {
            $line = substr_count($text, "\n", 0, min($start, strlen($text))) + 1;

            return $line > $part[2][0] && $line <= $part[2][1];
        }

        return $part[0] === $text || ($start >= $part[1] && $start < $part[1] + strlen($part[0]));
    }

    /**
     * The part of the file that is linted and the bytes before it; `placed()` adds the lines whose findings are kept
     * and the paths of the blocks of a section.
     *
     * @param array<string, mixed> $options
     * @param string $text
     *
     * @return array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null}
     */
    private function part(array $options, string $text): array
    {
        if (!isset($options['lines']) && !isset($options['region'])) {
            return [$text, 0, null, null];
        }
        [$selected, $offset, $error] = Selection::source($text, $options);

        return $error === 'include-region-invalid' ? [$text, 0, null, null] : [$selected, $offset, null, null];
    }

    /**
     * C2-N-086, C2-N-087: for a section, the lines from the first selected block through the last one, and the path
     * under the include of each selected block, by its path in the file. A selected block keeps its place in the file,
     * so its path in the file's own tree is found by that place.
     *
     * @param array<string, mixed> $node
     * @param array<string, DecodedValue> $tree The tree of the file.
     *
     * @return array{array{0: int, 1: int}|null, array<string, string>}
     */
    private function section(array $node, array $tree): array
    {
        $places = [];
        $ends = [];
        self::places($tree, '', $places, $ends);
        $paths = [];
        $first = null;
        $end = 0;
        $last = null;
        $heading = false;
        foreach (self::kids($node) as $i => $child) {
            $key = self::placeKey($child) ?? '';
            $path = $places[$key] ?? null;
            if ($path !== null) {
                $paths[$path] = '/children/' . $i;
            }
            $pos = self::pos($child);
            if ($pos === null || in_array($child['type'] ?? '', self::DEFINITIONS, true)) {
                continue;
            }
            $heading = $first === null ? ($child['type'] ?? '') === 'heading' : $heading;
            $first ??= $pos['startLine'] - 1;
            $end = $pos['endLine'];
            $last = $path ?? $places['claimed' . strstr($key, "\0")] ?? null;
        }
        if ($heading && $last !== null) {
            $end = self::behind($last, $ends) ?? $end;
        }

        return [$first === null ? null : [$first, $end], $paths];
    }

    /**
     * The part with the lines and paths of a section, and the parse where a path or a section needs its tree.
     *
     * @param array<string, DecodedValue> $node
     * @param string $path
     * @param array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null} $part
     *
     * @return array{
     *     array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null},
     *     \MarkupCarve\Carve\Block\LayoutEntries|null,
     * }
     */
    private function placed(array $node, string $path, array $part): array
    {
        if (!isset($node['section']) && !str_contains($path, '/fallback/')) {
            return [$part, null];
        }
        $parsed = Linter::typedParse($this->options)->withLayoutEntries($part[0]);
        if (isset($node['section'])) {
            [$part[2], $part[3]] = $this->section($node, self::encoded(DeepJson::decode($this->json($parsed->tree), true)));
        }

        return [$part, $parsed];
    }

    /**
     * Built behind the lint run, whose memory peak the two trees would raise.
     *
     * @param array<string, DecodedValue> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Block\LayoutEntries|null $parsed
     * @param int $shift
     */
    private function fallbackPaths(array $node, string $path, ?LayoutEntries $parsed, int $shift): ?FallbackPaths
    {
        return $parsed === null || !str_contains($path, '/fallback/')
            ? null
            : new FallbackPaths($node, self::encoded(DeepJson::decode($this->json($parsed->tree), true)), $shift);
    }

    /**
     * C2-N-028: the last line of the definitions right behind a block, which its section holds too.
     *
     * @param string $path
     * @param array<string, int> $ends
     */
    private static function behind(string $path, array $ends): ?int
    {
        $cut = (int)strrpos($path, '/') + 1;
        $end = null;
        for ($i = (int)substr($path, $cut) + 1; isset($ends[substr($path, 0, $cut) . $i]); $i++) {
            $end = $ends[substr($path, 0, $cut) . $i];
        }

        return $end;
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param array<string, string> $places
     * @param array<string, int> $ends The last line of each definition, by its path.
     *
     * @return void
     */
    private static function places(array $node, string $path, array &$places, array &$ends): void
    {
        if (in_array($node['type'] ?? '', self::DEFINITIONS, true)) {
            $ends[$path] = self::pos($node)['endLine'] ?? 0;
        }
        $key = self::placeKey($node);
        if ($key !== null && !isset($places[$key])) {
            $places[$key] = $path;
            // The children of a claimed block are expanded without the extensions.
            if (isset($node['fallback'])) {
                $places['claimed' . strstr($key, "\0")] = $path;
            }
        }
        foreach ($node as $slot => $value) {
            if ($slot === 'pos' || $slot === 'attrs' || !is_array($value)) {
                continue;
            }
            if (is_string($value['type'] ?? null)) {
                self::places(self::encoded($value), $path . '/' . $slot, $places, $ends);

                continue;
            }
            foreach ($value as $i => $child) {
                if (is_int($i) && is_array($child) && is_string($child['type'] ?? null)) {
                    self::places(self::encoded($child), $path . '/' . $slot . '/' . $i, $places, $ends);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return string|null
     */
    private static function placeKey(array $node): ?string
    {
        $pos = self::pos($node);
        $type = $node['type'] ?? null;

        return $pos === null || !is_string($type) ? null : $type . "\0" . $pos['startOffset'] . "\0" . $pos['endOffset'];
    }

    /**
     * The path under the include of a finding at `$path` in the file's own tree, by the longest selected block around it.
     *
     * @param array<string, string> $paths
     * @param string $path
     *
     * @return string|null
     */
    private static function pathUnder(array $paths, string $path): ?string
    {
        for ($end = strlen($path); $end > 0; $end = (int)strrpos($path, '/', $end - strlen($path) - 1)) {
            $under = $paths[substr($path, 0, $end)] ?? null;
            if ($under !== null) {
                return $under . substr($path, $end);
            }
        }

        return null;
    }

    /**
     * C2-N-087: one finding of an included file, unless it is outside a section or reported already.
     *
     * @param array<string, mixed> $node
     * @param string $text
     * @param array{0: string, 1: int, 2: array{0: int, 1: int}|null, 3: array<string, string>|null} $part
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param string $path
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $chain
     * @param \MarkupCarve\Carve\Lint\FallbackPaths|null $fallback
     *
     * @return void
     */
    private function keep(
        array $node,
        string $text,
        array $part,
        Diagnostic $entry,
        string $path,
        array $chain,
        ?FallbackPaths $fallback = null,
    ): void {
        $start = ($entry->range->startOffset ?? 0) + $part[1];
        $kept = $part[2];
        if ($kept !== null) {
            $line = substr_count($text, "\n", 0, min($start, strlen($text))) + 1;
            if ($line <= $kept[0] || $line > $kept[1]) {
                return;
            }
        }
        $file = is_string($node['file'] ?? null) ? $node['file'] : '';
        $end = ($entry->range->endOffset ?? 0) + $part[1];
        // A file included twice repeats a finding with only another path; per-column findings share a range.
        $key = implode("\0", [$file, $entry->code->value, $entry->severity->value, $entry->channel->value, $entry->message, $start, $end]);
        if (isset($this->seen[$key])) {
            return;
        }
        if (!$this->references->keeps($entry->code->value, $file, $start, $path)) {
            return;
        }
        $this->seen[$key] = true;
        // A finding of a section outside every selected block, such as one on the file as a whole, points at the include.
        $own = (string)$entry->path;
        $inner = $fallback?->under($own) ?? ($part[3] === null ? $own : (self::pathUnder($part[3], $own) ?? ''));
        $this->out[] = new Diagnostic(
            new RecordCode(
                $entry->code->value,
            ),
            $entry->severity,
            $entry->channel,
            $entry->message,
            $path . $inner,
            (new OffsetRange())($start, $end),
            $file,
            includedBy: $chain,
        );
    }

    /**
     * The child nodes of an encoded node.
     *
     * @param array<string, mixed> $node
     *
     * @return array<int, array<string, mixed>>
     */
    private static function kids(array $node): array
    {
        $out = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $i => $kid) {
            if (is_int($i) && is_array($kid)) {
                $out[$i] = self::encoded($kid);
            }
        }

        return $out;
    }

    /**
     * The lines and offsets of an encoded node.
     *
     * @param array<string, mixed> $node
     *
     * @return array{startLine: int, endLine: int, startOffset: int, endOffset: int}|null
     */
    private static function pos(array $node): ?array
    {
        $pos = $node['pos'] ?? null;
        if (!is_array($pos) || !is_int($pos['startLine'] ?? null) || !is_int($pos['endLine'] ?? null)) {
            return null;
        }

        /** @var array{startLine: int, endLine: int, startOffset: int, endOffset: int} $pos */
        return $pos;
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(mixed $value): array
    {
        // A numeric string key is an int key in PHP, so a key-by-key copy would return the same array.

        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
