<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use LogicException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\Layout\TreeSlots;
use stdClass;
use Throwable;

/**
 * Internal engine type.
 *
 * @internal
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class TreeMigration
{
    /**
     * @var array<string>
     */
    private const SLOTS = [
        'children', 'items', 'rows', 'cells', 'old', 'new', 'prefix', 'suffix', 'inline',
        'title', 'shortCaption', 'base', 'annotation', 'pairs', 'content', 'blocks',
    ];

    /**
     * C2-A-012: 0.1 read an absent vocabulary as this one, so dropping it loses nothing.
     *
     * @var string
     */
    private const CORE_VOCABULARY = 'https://markup-carve.org/ast/core';

    /**
     * C2-A-180: the `migration-loss` entries of the running migration, by input path.
     *
     * @var array<int, array<string, string>>
     */
    private array $losses = [];

    /**
     * The input path of the node whose shape is being migrated.
     */
    private string $at = '';

    /**
     * C2-A-229: the `migration-loss` entries of the contract 2 identity values, by input path.
     *
     * @var array<int, array<string, string>>
     */
    private array $identityLosses = [];

    /**
     * The typed result of `migrated()`: the tree and layout read back as records.
     *
     * @param string $json
     * @param array<string, mixed> $options
     */
    public function migrate(string $json, array $options = []): MigrationResult
    {
        $result = $this->arrays($json, $options);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $envelope = $result['envelope'];
        $read = $envelope ?? $result['document'];
        // The envelope's extension declarations admit the document's `data` (C2-A-013); a vocabulary the migration
        // kept with a loss is no part of the tree.
        unset($read['vocabulary']);
        $tree = TreeReader::document(json_encode($read, $flags));

        return new MigrationResult(
            $tree,
            (new LayoutReader(new TreeSlots($tree)))->json(json_encode($result['layout'], $flags)),
            $result['diagnostics'],
            $envelope === null ? null : json_encode($envelope, $flags),
        );
    }

    /**
     * The migrated tree, layout and envelope as decoded JSON, for the command line and the array API.
     *
     * @param array<string, mixed>|string $input
     * @param array<string, mixed> $options
     *
     * @return array{
     *     document: array<array-key, Json>,
     *     layout: array<array-key, Json>,
     *     diagnostics: array<\MarkupCarve\Carve\Diagnostics\Diagnostic>,
     *     envelope: array<array-key, Json>|null,
     * }
     */
    public function arrays(array|string $input, array $options = []): array
    {
        [$old, $envelope, $original, $current] = $this->input($input);
        [$document, $diagnostics] = $current ? [$old, []] : $this->migrated($old, $envelope, $original, $options);
        $diagnostics = [...$this->identityLosses, ...$diagnostics];
        $source = is_string($options['source'] ?? null) ? $options['source'] : '';
        $layout = $this->layout($old, $document);
        if (is_string($options['source'] ?? null)) {
            $parsed = Carve::parseWithLayout($source);
            $parsedDocument = json_decode(Carve::encodeTree($parsed->tree), true, 4096, JSON_THROW_ON_ERROR);
            if (TreeEquality::equal($document, $parsedDocument)) {
                $layout = $parsed->layout->toArray();
            }
        }
        $entries = [];
        foreach ($diagnostics as $entry) {
            $entries[] = new Diagnostic($entry['code'], Severity::Warning, Channel::RenderLoss, $entry['message'], $entry['path']);
        }
        $envelopeValue = null;
        if ($envelope) {
            $envelopeValue = ['astVersion' => $document['astVersion'] ?? AstVersion::CURRENT, 'document' => $document];
            if (isset($original['vocabulary'])) {
                $envelopeValue['vocabulary'] = $original['vocabulary'];
            }
            if (isset($original['extensions'])) {
                $envelopeValue['extensions'] = $original['extensions'];
            }
        }

        return [
            'document' => $this->jsonObject($document),
            'layout' => $this->jsonObject($layout),
            'diagnostics' => $entries,
            'envelope' => $envelopeValue === null ? null : $this->jsonObject($envelopeValue),
        ];
    }

    /**
     * @param array<mixed> $value A decoded JSON object.
     *
     * @return array<array-key, Json>
     */
    private function jsonObject(array $value): array
    {
        return array_map($this->json(...), $value);
    }

    /**
     * @throws \LogicException For a value no JSON decode gives.
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function json(mixed $value): stdClass|array|string|float|int|bool|null
    {
        if (is_array($value)) {
            return $this->jsonObject($value);
        }
        if ($value instanceof stdClass) {
            return get_object_vars($value) === [] ? $value : $this->decodedObject($value);
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new LogicException('A migrated tree holds a value that is not JSON');
    }

    /**
     * The document and envelope, and whether the document is a tree of this contract. A 3.0 tree is validated and
     * comes back as it is (C2-A-230); a 2.x tree first goes through C2-A-229.
     *
     * @param array<array-key, Json> $document
     * @param array<array-key, Json> $input The envelope, or the bare document.
     * @param bool $envelope
     *
     * @return array{0: array<string, Json>, 1: array<string, Json>, 2: bool}
     */
    private function contract(array $document, array $input, bool $envelope): array
    {
        $version = $document['astVersion'] ?? null;
        $this->identityLosses = [];
        if (!is_string($version) || preg_match('/^2\.(0|[1-9][0-9]*)$/D', $version) !== 1) {
            $current = AstVersion::isCurrent(is_string($version) ? $version : null);
            if ($current) {
                $this->check($this->keyed($input));
            }

            return [$this->keyed($document), $this->keyed($input), $current];
        }
        $identity = new IdentityMigration($document, $envelope ? $input : null, $envelope ? '/document' : '');
        $this->identityLosses = $identity->losses;
        $moved = $this->keyed($identity->document);
        $moved['astVersion'] = AstVersion::CURRENT;

        $result = $this->keyed($identity->envelope ?? $identity->document);
        if ($envelope) {
            $result['astVersion'] = AstVersion::CURRENT;
            $result['document'] = $moved;
        } else {
            $result = $moved;
        }

        return [$moved, $result, $this->validCurrent($result)];
    }

    /**
     * A decoded JSON object with the string keys it holds.
     *
     * @param array<array-key, Json> $value
     *
     * @return array<string, Json>
     */
    private function keyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string)$key] = $item;
        }

        return $out;
    }

    /**
     * C2-A-188: refuses a tree the schema or the reader checks refuse.
     *
     * @param array<string, Json> $tree
     */
    private function check(array $tree): void
    {
        $json = json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        TreeReader::check($json === false ? '' : $json);
    }

    /**
     * @param array<string, Json> $document
     */
    private function validCurrent(array $document): bool
    {
        try {
            $this->check($document);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array<mixed, mixed> $document
     * @param string|null $source
     * @param array<int, array<string, string>> $diagnostics
     * @param string $base
     */
    private function positions(array &$document, ?string $source, array &$diagnostics, string $base): ?string
    {
        if ($source === null) {
            $encoded = $this->encoded($document);
            if (!str_contains($encoded, '"pos"') || preg_match('/[^\x00-\x7f]/', $encoded) !== 1) {
                return $encoded;
            }
        }
        $offsets = null;
        if ($source !== null) {
            $offsets = [0];
            $bytes = 0;
            foreach (preg_split('//u', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                $bytes += strlen($character);
                $offsets[] = $bytes;
            }
        }
        $reported = false;
        $this->visitPositions($document, $base, $offsets, $diagnostics, $reported);

        return null;
    }

    /**
     * The current document of a 0.1 one and its `migration-loss` entries: those of the nodes by input path, then the
     * position loss.
     *
     * @param array<string, mixed> $old
     * @param bool $envelope
     * @param array<string, mixed> $original
     * @param array<string, mixed> $options
     *
     * @return array{0: array<string, mixed>, 1: array<int, array<string, string>>}
     */
    private function migrated(array $old, bool $envelope, array $original, array $options): array
    {
        $base = $envelope ? '/document' : '';
        $this->losses = [];
        $this->vocabulary($original, $envelope);
        $document = $this->node($old, $base)[0];
        $diagnostics = $this->losses;
        $this->losses = [];
        $document['astVersion'] = AstVersion::CURRENT;
        $source = is_string($options['source'] ?? null) ? $options['source'] : null;
        $json = $this->positions($document, $source, $diagnostics, $base);
        TreeReader::check($json ?? $this->encoded($document));

        return [$document, $diagnostics];
    }

    /**
     * C2-A-180: a stored fact migration could not preserve, at its input path.
     */
    private function lose(string $path, string $message): void
    {
        $this->losses[] = [
            'code' => 'migration-loss',
            'severity' => 'warning',
            'channel' => Channel::RenderLoss->value,
            'path' => $path,
            'message' => $message,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param bool $envelope
     */
    private function vocabulary(array $input, bool $envelope): void
    {
        $vocabulary = $envelope ? ($input['vocabulary'] ?? null) : null;
        if ($vocabulary !== null && self::object($vocabulary) === null && $vocabulary !== self::CORE_VOCABULARY) {
            $this->lose('/vocabulary', '0.2 has no vocabulary other than the core one in this form');
        }
    }

    /**
     * @param array<mixed, mixed> $document
     */
    private function encoded(array $document): string
    {
        return json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }

    /**
     * @param array<mixed, mixed> $node
     * @param string $path
     * @param array<int, int>|null $offsets
     * @param array<int, array<string, string>> $diagnostics
     * @param bool $reported Whether the one position loss is reported already.
     */
    private function visitPositions(array &$node, string $path, ?array $offsets, array &$diagnostics, bool &$reported): void
    {
        $this->convertPosition($node, $path, $offsets, $diagnostics, $reported);
        foreach ($node as $key => &$child) {
            if (in_array($key, ['pos', 'data', 'payload', 'props'], true) || !is_array($child)) {
                continue;
            }
            if (array_is_list($child)) {
                foreach ($child as $index => &$entry) {
                    if (is_array($entry)) {
                        $this->visitPositions($entry, $path . '/' . $key . '/' . $index, $offsets, $diagnostics, $reported);
                    }
                }
                unset($entry);
            } else {
                $this->visitPositions($child, $path . '/' . $key, $offsets, $diagnostics, $reported);
            }
        }
        unset($child);
    }

    /**
     * @param array<mixed, mixed> $node
     * @param string $path
     * @param array<int, int>|null $offsets
     * @param array<int, array<string, string>> $diagnostics
     * @param bool $reported
     */
    private function convertPosition(array &$node, string $path, ?array $offsets, array &$diagnostics, bool &$reported): void
    {
        if (!isset($node['type']) || !is_array($node['pos'] ?? null)) {
            return;
        }
        $position = $node['pos'];
        $startOffset = $position['startOffset'] ?? null;
        $endOffset = $position['endOffset'] ?? null;
        $start = is_int($startOffset) ? ($offsets[$startOffset] ?? null) : null;
        $end = is_int($endOffset) ? ($offsets[$endOffset] ?? null) : null;
        if ($start !== null && $end !== null) {
            $node['pos']['startOffset'] = $start;
            $node['pos']['endOffset'] = $end;

            return;
        }
        unset($node['pos']);
        if (!$reported) {
            $reported = true;
            $diagnostics[] = [
                'code' => 'migration-loss',
                'severity' => 'warning',
                'channel' => Channel::RenderLoss->value,
                'path' => $path . '/pos',
                'message' => $offsets === null
                    ? 'positions dropped: 0.1 offsets count code points and no source was given to count bytes'
                    : 'positions dropped: an offset lies past the end of the source',
            ];
        }
    }

    private function refusedJson(JsonException $e): CarveTreeError
    {
        $reason = $e->getCode() === JSON_ERROR_DEPTH ? TreeErrorReason::TooDeep : TreeErrorReason::JsonSyntax;

        return new CarveTreeError('', $reason, $e->getMessage(), $e);
    }

    /**
     * @param array<string, mixed>|string $input
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return array{0: array<string, mixed>, 1: bool, 2: array<string, mixed>, 3: bool} The last member says whether
     *   the document is a tree of this contract (C2-A-230), once a 2.x tree went through C2-A-229.
     */
    private function input(array|string $input): array
    {
        if (is_string($input)) {
            try {
                $decoded = json_decode($input, false, 4096, JSON_THROW_ON_ERROR);
                $input = $decoded instanceof stdClass ? $this->decodedObject($decoded) : $decoded;
            } catch (JsonException $e) {
                throw $this->refusedJson($e);
            }
        }
        if (!is_array($input)) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'not a tree');
        }
        $envelope = !isset($input['type']);
        $old = $envelope ? ($input['document'] ?? null) : $input;
        if (!is_array($old) || ($old['type'] ?? null) !== 'document') {
            throw new CarveTreeError($envelope ? '/document' : '', TreeErrorReason::NotATree, 'the root is no document');
        }
        $version = $old['astVersion'] ?? $input['astVersion'] ?? null;
        $known = in_array($version, ['0.2', '1.0', '1.1', '1.2'], true)
            || (is_string($version) && preg_match('/^2\.(0|[1-9][0-9]*)$/D', $version) === 1)
            || AstVersion::isCurrent(is_string($version) ? $version : null);
        if ($version !== null && !$known) {
            throw new CarveTreeError($envelope ? '/document/astVersion' : '/astVersion', TreeErrorReason::UnsupportedVersion, 'version');
        }
        [$old, $original, $current] = $this->contract($this->jsonObject($old), $this->jsonObject($input), $envelope);

        return [$old, $envelope, $original, $current];
    }

    /**
     * Keep empty JSON objects distinct from empty arrays while exposing record fields as arrays to migration.
     *
     * @return array<array-key, Json>
     */
    private function decodedObject(stdClass $value): array
    {
        $out = [];
        foreach (get_object_vars($value) as $key => $item) {
            $out[$key] = $this->json($item);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function layout(array $old, array $document): array
    {
        $nodes = [];
        $this->layoutNode($old, $document, '', $nodes);

        return [

            'version' => 2,
            'encoding' => 'utf-8',
            'source' => '',
            'lineEndings' => 'none',
            'bom' => false,
            'nodes' => $nodes,
        ];
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param string $path
     * @param array<int, array<string, mixed>> $nodes
     */
    private function layoutNode(array $old, array $new, string $path, array &$nodes): void
    {
        $facts = $this->layoutFacts($old);
        if ($facts !== []) {
            $nodes[] = ['path' => $path, 'startByte' => 0, 'endByte' => 0] + $facts;
        }
        if (($old['type'] ?? null) === 'table') {
            $this->tableWraps($old, $new, $path, $nodes);
        }
        $before = $this->nodeList($old['children'] ?? $old['items'] ?? null);
        $after = $this->nodeList($new['children'] ?? null);
        foreach ($after as $index => $child) {
            if (isset($before[$index])) {
                $this->layoutNode($before[$index], $child, $path . '/children/' . $index, $nodes);
            }
        }
    }

    /**
     * @param array<string, mixed> $old
     *
     * @return array<string, mixed>
     */
    private function layoutFacts(array $old): array
    {
        $facts = [];
        $type = $old['type'] ?? null;
        $marker = self::object($old['marker'] ?? null);
        if ($type === 'list' && isset($marker['bare'])) {
            $facts['bare'] = $marker['bare'];
        }
        if ($type === 'block_quote' && isset($old['fenced'])) {
            $facts['fenced'] = $old['fenced'];
        }
        if ($type === 'table') {
            $facts += $this->tableLayoutFacts($old);
        }
        if (in_array($type, ['link', 'image'], true) && is_string($old['rawRef'] ?? null)) {
            $facts['rawRef'] = $old['rawRef'];
        }
        if ($type === 'include' && is_array($old['options'] ?? null) && array_is_list($old['options'])) {
            $facts['optionSpelling'] = $this->optionSpelling($old['options']);
        }

        return $facts;
    }

    /**
     * @param array<string, mixed> $old
     *
     * @return array<string, mixed>
     */
    private function tableLayoutFacts(array $old): array
    {
        $facts = ['sourceFormat' => $old['sourceFormat'] ?? 'pipe'];
        $attrs = self::object($old['attrs'] ?? null);
        $pairs = $attrs['keyValues'] ?? null;
        if (is_array($pairs)) {
            foreach ($pairs as $pair) {
                if (
                    is_array($pair) && ($pair[0] ?? null) === 'header-rows'
                    && is_string($pair[1] ?? null) && ctype_digit($pair[1])
                ) {
                    $facts['headerRows'] = (int)$pair[1];
                }
            }
        }

        return $facts;
    }

    /**
     * @param array<mixed> $pairs
     *
     * @return array<string, string>
     */
    private function optionSpelling(array $pairs): array
    {
        $spelling = [];
        foreach ($pairs as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                $spelling[$pair[0]] = $pair[1];
            }
        }

        return $spelling;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param string $path
     * @param array<int, array<string, mixed>> $nodes
     */
    private function tableWraps(array $old, array $new, string $path, array &$nodes): void
    {
        $oldRows = $this->nodeList($old['rows'] ?? null);
        $at = 0;
        foreach ($this->nodeList($new['children'] ?? null) as $groupIndex => $group) {
            foreach ($this->nodeList($group['children'] ?? null) as $rowIndex => $row) {
                $oldCells = $this->nodeList($oldRows[$at]['cells'] ?? null);
                foreach ($this->nodeList($row['children'] ?? null) as $cellIndex => $cell) {
                    $wraps = $this->cellWraps(
                        $oldCells[$cellIndex] ?? [],
                        $path . '/children/' . $groupIndex . '/children/' . $rowIndex . '/children/' . $cellIndex,
                    );
                    if ($wraps !== []) {
                        $nodes[] = [

                            'path' => $path . '/children/' . $groupIndex . '/children/' . $rowIndex
                            . '/children/' . $cellIndex, 'startByte' => 0,
                            'endByte' => 0,
                            'wraps' => $wraps,
                        ];
                    }
                }
                $at++;
            }
        }
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function cellWraps(array $old, string $path): array
    {
        $wraps = [];
        $offset = 0;
        foreach ($this->nodeList($old['children'] ?? null) as $child) {
            if (($child['type'] ?? null) === 'cell_wrap') {
                if ($offset > 0) {
                    $offset++;
                }
                $wraps[] = [

                    'line' => is_int($child['line'] ?? null) ? $child['line'] : count($wraps) + 1,
                    'path' => $path . '/children/0/children/0',
                    'offset' => $offset,
                ];
            } else {
                $offset += strlen(is_string($child['value'] ?? null) ? $child['value'] : '');
            }
        }

        return $wraps;
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function node(array $old, string $path): array
    {
        $type = $old['type'] ?? null;
        $simple = $this->simpleNode($old, $path);
        if ($simple !== null) {
            return [$simple];
        }
        if ($type === 'critic_substitution' || $type === 'substitution') {
            return $this->substitution($old, $path);
        }
        if ($type === 'cell_wrap') {
            return [['type' => 'text', 'value' => ' '] + (isset($old['pos']) ? ['pos' => $old['pos']] : [])];
        }
        $node = $old;
        $node['type'] = match ($type) {
            'escaped_text' => 'text', 'rubyPair' => 'ruby_pair', 'heading_ref' => 'xref', default => $type,
        };
        $this->slots($node, $old, $path);
        $this->at = $path;
        $this->fields($node, is_string($type) ? $type : '');
        $this->attrs($node);
        $this->shape($node, $old, is_string($type) ? $type : '');
        $this->coalesce($node);

        return $type === 'figure' ? $this->figure($node) : [$node];
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<string, mixed>|null
     */
    private function simpleNode(array $old, string $path): ?array
    {
        $type = $old['type'] ?? null;
        if (
            $type === 'text' && isset($old['value']) && !isset($old['attrs'])
            && count($old) === (isset($old['pos']) ? 3 : 2)
        ) {
            return $old;
        }
        $only = is_array($old['children'] ?? null) && count($old['children']) === 1
            ? self::object($old['children'][0] ?? null) : null;
        if (
            $type === 'paragraph' && $only !== null
            && count($old) === (isset($old['pos']) ? 3 : 2)
            && ($only['type'] ?? null) === 'text'
        ) {
            $old['children'] = $this->node($only, $path . '/children/0');

            return $old;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $path
     */
    private function slots(array &$node, array $old, string $path): void
    {
        foreach (self::SLOTS as $slot) {
            if (isset($old[$slot]) && is_array($old[$slot]) && array_is_list($old[$slot])) {
                $node[$slot] = $this->nodes($old[$slot], $path . '/' . $slot);
            }
        }
        foreach (['items', 'cells', 'inline'] as $slot) {
            if (isset($node[$slot]) && !isset($old['children'])) {
                $node['children'] = $node[$slot];
            }
            unset($node[$slot]);
        }
        $caption = self::object($old['caption'] ?? null);
        if ($caption !== null) {
            $node['caption'] = $this->node($caption, $path . '/caption')[0];
        } elseif (is_array($old['caption'] ?? null) && array_is_list($old['caption'])) {
            $node['caption'] = [

                'type' => 'caption',
                'children' => [
                    ['type' => 'paragraph', 'children' => $this->nodes($old['caption'], $path . '/caption')],
                ],
            ];
        }
        $target = self::object($old['target'] ?? null);
        if (($old['type'] ?? null) === 'figure' && $target !== null) {
            $node['kind'] = $this->node($target, $path . '/target')[0];
        }
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function substitution(array $old, string $path): array
    {
        $previous = is_array($old['old'] ?? null) ? $this->nodes($old['old'], $path . '/old')
            : [['type' => 'text', 'value' => is_string($old['old'] ?? null) ? $old['old'] : '']];
        $next = is_array($old['new'] ?? null) ? $this->nodes($old['new'], $path . '/new')
            : [['type' => 'text', 'value' => is_string($old['new'] ?? null) ? $old['new'] : '']];
        // T-001: the split leaves no single node for the attributes.
        $attrs = self::object($old['attrs'] ?? null);
        if ($attrs !== null && $attrs !== []) {
            $this->lose($path . '/attrs', 'a substitution splits into delete and insert; its attributes are dropped');
        }
        $pos = isset($old['pos']) ? ['pos' => $old['pos']] : [];

        return [
            ['type' => 'delete', 'children' => $previous] + $pos,
            ['type' => 'insert', 'children' => $next] + $pos,
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $type
     */
    private function fields(array &$node, string $type): void
    {
        $map = match ($type) {
            'link', 'image' => ['form' => 'refForm', 'title' => 'tooltip'],
            'xref', 'heading_ref' => ['form' => 'display'],
            'link_reference_definition' => ['title' => 'tooltip', 'label' => 'key'],
            'code_block' => ['content' => 'value', 'lang' => 'syntax', 'header' => 'title', 'label' => 'groupLabel'],
            'div', 'directive', 'admonition' => ['label' => 'groupLabel'],
            'raw_block', 'raw_inline', 'literal_inline', 'frontmatter', 'math' => ['content' => 'value'],
            'critic_comment' => ['text' => 'value'],
            'footnote', 'footnote_ref', 'citation_definition' => ['label' => 'key'],
            'abbreviation', 'abbreviation_def' => ['abbr' => 'key'],
            'mention' => ['user' => 'target'],
            'inline_extension' => ['content' => 'children'],
            default => [],
        };
        foreach ($map as $from => $to) {
            if (isset($node[$from]) && !isset($node[$to])) {
                $node[$to] = $node[$from];
            }
            unset($node[$from]);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function shape(array &$node, array $old, string $type): void
    {
        if ($type === 'document') {
            $node['astVersion'] = AstVersion::CURRENT;
            if (is_array($node['stages'] ?? null)) {
                $node['stages'] = array_values(array_filter($node['stages'], static fn ($stage): bool => $stage !== 'blockImagePromotion'));
            }
            if (is_array($node['children'] ?? null) && $node['children'] !== [] && $this->allPositioned($node['children'])) {
                usort($node['children'], fn ($a, $b): int => $this->nodeStart($a) <=> $this->nodeStart($b));
            }
        }
        $this->containerShape($node, $old, $type);
        $this->promoteImages($node);
        $this->referenceShape($node, $old, $type);
        $this->inlineShape($node, $old, $type);
        $this->blockShape($node, $old, $type);
        $this->admonition($node, $old, $type);
        $this->dropOldFields($node, $type);
    }

    /**
     * @param array<mixed> $children
     */
    private function allPositioned(array $children): bool
    {
        foreach ($children as $child) {
            if (!is_array($child) || !is_array($child['pos'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function nodeStart(mixed $node): int
    {
        $position = is_array($node) ? ($node['pos'] ?? null) : null;

        return is_array($position) && is_int($position['startOffset'] ?? null) ? $position['startOffset'] : 0;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function containerShape(array &$node, array $old, string $type): void
    {
        if ($type === 'list') {
            $this->listShape($node, $old);
        }
        if ($type === 'list_item') {
            $this->itemShape($node, $old);
        }
        if ($type === 'line_block') {
            $this->lineBlock($node);
        }
        if ($type === 'table') {
            $this->table($node, $old);
        }
        if ($type === 'table_cell') {
            $this->cell($node, $old);
        }
        if ($type === 'smart_punctuation') {
            $this->punctuation($node, $old);
        }
        if ($type === 'figure') {
            $this->figureShape($node);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function punctuation(array &$node, array $old): void
    {
        $kind = $node['kind'] ?? null;
        $node['source'] = is_string($old['value'] ?? null) ? $old['value'] : '';
        if (is_string($kind) && isset(Tables::SMART_SOURCES[$kind])) {
            $node['source'] = Tables::SMART_SOURCES[$kind];
        }
        if (is_string($kind) && isset(Tables::SMART_GLYPHS[$kind])) {
            $node['glyph'] = Tables::SMART_GLYPHS[$kind];
        } else {
            foreach (Tables::SMART_RUNS as [$name, $glyph]) {
                if ($name === $kind) {
                    $node['glyph'] = $glyph;

                    break;
                }
            }
        }
        unset($node['value']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function admonition(array &$node, array $old, string $type): void
    {
        if (
            $type === 'admonition' && is_string($old['kind'] ?? null) && !in_array(
                $old['kind'],
                ['note', 'tip', 'warning', 'danger', 'info', 'success', 'example', 'quote'],
                true,
            )
        ) {
            $node['type'] = 'div';
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
            $classes = is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];
            $node['attrs'] = $attrs + ['classes' => [$old['kind'], ...$classes]];
            $node['attrs']['classes'] = [$old['kind'], ...$classes];
            unset($node['kind']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param string $type
     */
    private function dropOldFields(array &$node, string $type): void
    {
        foreach (['cellWraps', 'continuationLines', 'sourceContent', 'boldItalic', 'rawRef', 'status'] as $field) {
            unset($node[$field]);
        }
        if ($type === 'block_quote') {
            unset($node['fenced']);
        }
        if ($type === 'table') {
            unset($node['sourceFormat'], $node['separatorWidths']);
        }
        if ($type === 'definition_list') {
            unset($node['spacing'], $node['loose']);
        }
        if ($type === 'table_body') {
            unset($node['headRows']);
        }
        if ($type === 'citation_group') {
            unset($node['mode']);
        }
        if ($type === 'thematic_break') {
            unset($node['marker']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function referenceShape(array &$node, array $old, string $type): void
    {
        if ($type === 'xref' || $type === 'heading_ref') {
            if (is_string($old['target'] ?? null)) {
                $node['key'] = Chars::fold($old['target']);
                unset($node['target']);
            }
            $node['namespace'] = 'heading';
        }
        if ($type === 'link' || $type === 'image') {
            $this->linkReference($node, $old);
        }
        if ($type === 'autolink' && ($node['text'] ?? null) === ($node['href'] ?? null)) {
            unset($node['text']);
        }
        $namespace = match ($type) {
            'footnote', 'footnote_ref' => 'footnote',
            'citation', 'citation_definition' => 'citation',
            'abbreviation', 'abbreviation_def' => 'abbr',
            'link_reference_definition' => 'link',
            default => null,
        };
        if ($namespace !== null && is_string($node['key'] ?? null)) {
            $node['key'] = Chars::fold($node['key']);
            $node['namespace'] = $namespace;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function linkReference(array &$node, array $old): void
    {
        $raw = is_string($old['rawRef'] ?? null) ? $old['rawRef'] : null;
        if (($old['type'] ?? null) === 'image' && $raw !== null && str_starts_with($raw, '!')) {
            $raw = substr($raw, 1);
        }
        $collapsed = $this->collapsedKey($raw);
        if ($collapsed !== null) {
            $node['refForm'] ??= 'collapsed';
        }
        $key = $collapsed ?? (is_string($node['key'] ?? null) ? $node['key'] : ($old['ref'] ?? null));
        if (is_string($key)) {
            $node['key'] = Chars::fold($key);
            $node['namespace'] = 'link';
            $node['refForm'] ??= 'full';
            unset($node['tooltip']);
            $this->emptyDestination($node, $old);
        }
        unset($node['ref'], $node['resolved']);
    }

    private function collapsedKey(?string $raw): ?string
    {
        if ($raw === null || !str_ends_with($raw, '][]')) {
            return null;
        }
        $at = strrpos($raw, '][]');

        return $at !== false && $at > 0 ? substr($raw, 1, $at - 1) : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function emptyDestination(array &$node, array $old): void
    {
        if (($old['resolved'] ?? null) === true) {
            return;
        }
        if (($node['href'] ?? null) === '') {
            unset($node['href']);
        }
        if (($node['src'] ?? null) === '') {
            unset($node['src']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function inlineShape(array &$node, array $old, string $type): void
    {
        if ($type === 'mention') {
            $node['kind'] ??= 'user';
        }
        if ($type === 'citation') {
            $this->citation($node, $old);
        }
        if ($type === 'math') {
            $node['display'] = ($old['display'] ?? null) === true;
            if (is_string($old['label'] ?? null) && $node['display']) {
                $node['numberPrefix'] = $old['label'];
            } elseif (is_string($old['label'] ?? null)) {
                $this->lose($this->at . '/label', 'inline math has no number prefix');
            }
            unset($node['label']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function citation(array &$node, array $old): void
    {
        if (($old['suppressAuthor'] ?? null) === true) {
            $node['mode'] = 'suppress-author';
        }
        $locator = $old['locatorValue'] ?? null;
        if (isset($old['locatorLabel']) || $locator !== null) {
            $node['locator'] = [
                ...(is_string($old['locatorLabel'] ?? null) ? ['label' => $old['locatorLabel']] : []),
                'children' => is_array($locator) ? $this->nodes($locator, $this->at . '/locator/children')
                    : (is_string($locator) ? [['type' => 'text', 'value' => $locator]] : []),
            ];
        }
        unset($node['suppressAuthor'], $node['locatorLabel'], $node['locatorValue']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function blockShape(array &$node, array $old, string $type): void
    {
        if ($type === 'paragraph') {
            $this->paragraph($node, $old);
        }
        if ($type === 'comment') {
            $this->comment($node, $old);
        }
        if (in_array($type, ['code_block', 'div', 'admonition', 'directive'], true) && is_string($node['title'] ?? null)) {
            $node['title'] = [['type' => 'text', 'value' => $node['title']]];
        }
        if ($type === 'code_block' && is_array($node['title'] ?? null)) {
            $this->codeTitle($node);
        }
        if ($type === 'include' && is_array($old['options'] ?? null) && array_is_list($old['options'])) {
            $this->includeOptions($node, $old['options']);
        }
        if (
            $type === 'frontmatter' && is_string($node['value'] ?? null) && $node['value'] !== ''
            && !str_ends_with($node['value'], "\n")
        ) {
            $node['value'] .= "\n";
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function codeTitle(array &$node): void
    {
        $attrs = self::object($node['attrs'] ?? null);
        if ($attrs === null || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        if (array_is_list($attrs['keyValues'])) {
            $attrs['keyValues'] = array_values(array_filter(
                $attrs['keyValues'],
                static fn ($pair): bool => !is_array($pair) || ($pair[0] ?? null) !== 'title',
            ));
        } else {
            unset($attrs['keyValues']['title']);
        }
        if ($attrs['keyValues'] === []) {
            unset($attrs['keyValues']);
        }
        if ($attrs === [] || (array_keys($attrs) === ['order'])) {
            unset($node['attrs']);
        } else {
            $node['attrs'] = $attrs;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function paragraph(array &$node, array $old): void
    {
        if (($old['blockImage'] ?? null) === true) {
            $node['role'] = 'image';
        }
        if (($old['blockMath'] ?? null) === true) {
            $node['role'] = 'math';
        }
        $children = $this->nodeList($node['children'] ?? null);
        if (count($children) === 1 && !isset($node['role'])) {
            $role = $this->singleChildRole($children[0]);
            if ($role !== null) {
                $node['role'] = $role;
            }
        }
        unset($node['blockImage'], $node['blockMath']);
    }

    /**
     * @param array<string, mixed> $child
     */
    private function singleChildRole(array $child): ?string
    {
        if (($child['type'] ?? null) === 'math' && ($child['display'] ?? false) === true && ($child['value'] ?? '') !== '') {
            return 'math';
        }
        if (($child['type'] ?? null) !== 'image') {
            return null;
        }
        $pos = self::object($child['pos'] ?? null);

        return $pos === null || ($pos['startLine'] ?? null) === ($pos['endLine'] ?? null) ? 'image' : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function comment(array &$node, array $old): void
    {
        $node['value'] = $old['content'] ?? $old['value'] ?? '';
        $node['form'] = $old['form'] ?? (($old['block'] ?? false) === true
            ? 'block' : ((($old['delimited'] ?? false) === true) ? 'braced' : 'line'));
        unset($node['content'], $node['block'], $node['delimited']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<mixed> $pairs
     */
    private function includeOptions(array &$node, array $pairs): void
    {
        $options = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                continue;
            }
            [$name, $value] = $pair;
            $value = trim($value, "\"'");
            $options[$name] = match ($name) {
                'shift' => $value === 'auto' ? 'auto' : (int)$value,
                'code' => $value === '' ? true : $value,
                'cols' => str_contains($value, ',') ? array_map(trim(...), explode(',', $value)) : $value,
                default => $value,
            };
        }
        $node['options'] = $options;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function promoteImages(array &$node): void
    {
        if (
            !in_array($node['type'] ?? null, [
                'document', 'block_quote', 'div', 'admonition', 'directive',
                'section', 'figure', 'figure_group', 'list_item', 'definition_description', 'caption',
            ], true)
            || !is_array($node['children'] ?? null)
        ) {
            return;
        }
        foreach ($node['children'] as $at => $child) {
            if (is_array($child) && ($child['type'] ?? null) === 'image') {
                $node['children'][$at] = ['type' => 'paragraph', 'role' => 'image', 'children' => [$child]]
                    + (isset($child['pos']) ? ['pos' => $child['pos']] : []);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function lineBlock(array &$node): void
    {
        unset($node['lines']);
        $children = $this->nodeList($node['children'] ?? null);
        if (
            $children !== [] && array_reduce(
                $children,
                static fn (bool $all, array $child): bool => $all && ($child['type'] ?? null) === 'line',
                true,
            )
        ) {
            return;
        }
        $lines = [];
        foreach ($children as $index => $block) {
            if (($block['type'] ?? null) === 'comment') {
                $lines[] = $this->line([$block]);

                continue;
            }
            if (($block['type'] ?? null) !== 'paragraph') {
                $this->lose($this->at . '/children/' . $index, 'a line block holds only lines');

                continue;
            }
            if ($lines !== []) {
                $lines[] = ['type' => 'line', 'children' => []];
            }
            $content = [];
            $inline = $this->nodeList($block['children'] ?? null);
            foreach ($inline as $at => $child) {
                if (in_array($child['type'] ?? null, ['hard_break', 'soft_break'], true) && $at < count($inline) - 1) {
                    $lines[] = $this->line($content);
                    $content = [];
                } else {
                    $content[] = $child;
                }
            }
            $lines[] = $this->line($content);
        }
        $node['children'] = $lines;
    }

    /**
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private function line(array $children): array
    {
        $line = ['type' => 'line', 'children' => $this->lineContents($children)];
        $first = self::object($children[0]['pos'] ?? null);
        $last = self::object($children[count($children) - 1]['pos'] ?? null);
        if ($first !== null && $last !== null) {
            $line['pos'] = [...$first, 'endLine' => $last['endLine'], 'endColumn' => $last['endColumn'], 'endOffset' => $last['endOffset']];
        }

        return $line;
    }

    /**
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<int, array<string, mixed>>
     */
    private function lineContents(array $children): array
    {
        $count = 0;
        while (($children[$count]['type'] ?? null) === 'non_breaking_space') {
            $count++;
        }
        if ($count === 0) {
            return $children;
        }
        $next = $children[$count] ?? null;
        $hasText = ($next['type'] ?? null) === 'text';
        $end = $count + ($hasText ? 1 : 0);
        $text = [

            'type' => 'text',
            'value' => str_repeat(' ', $count)
            . ($hasText && is_string($next['value'] ?? null) ? $next['value'] : ''),
        ];
        $beginPos = self::object($children[0]['pos'] ?? null);
        $endPos = self::object($children[$end - 1]['pos'] ?? null);
        if ($beginPos !== null && $endPos !== null) {
            $text['pos'] = [
                ...$beginPos,
                'endLine' => $endPos['endLine'],
                'endColumn' => $endPos['endColumn'],
                'endOffset' => $endPos['endOffset'],
            ];
        }

        return [$text, ...array_slice($children, $end)];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function cell(array &$node, array $old): void
    {
        $content = $this->nodeList($node['children'] ?? null);
        $leading = $this->leadingWraps($old);
        if ($leading > 0) {
            $content = array_slice($content, $leading);
        }
        $holder = ['children' => $content];
        $this->coalesce($holder);
        $content = $this->nodeList($holder['children'] ?? null);
        $node['children'] = $content;
        if ($content !== [] && isset($node['span'])) {
            unset($node['span']);
        }
        $first = $content[0] ?? null;
        if (isset($node['span']) && $content === []) {
            return;
        }
        if (is_array($first) && in_array($first['type'] ?? null, ['paragraph', 'cell_paragraph'], true)) {
            return;
        }
        $wrapped = ['type' => 'cell_paragraph', 'children' => $content];
        $begin = self::object($content[0]['pos'] ?? null);
        $end = self::object($content[count($content) - 1]['pos'] ?? null);
        if ($begin !== null && $end !== null) {
            $wrapped['pos'] = [...$begin, 'endLine' => $end['endLine'], 'endColumn' => $end['endColumn'], 'endOffset' => $end['endOffset']];
        }
        $node['children'] = [$wrapped];
        $this->coalesce($node['children'][0]);
    }

    /**
     * @param array<string, mixed> $old
     */
    private function leadingWraps(array $old): int
    {
        $count = 0;
        foreach ($this->nodeList($old['children'] ?? null) as $child) {
            if (($child['type'] ?? null) !== 'cell_wrap') {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function table(array &$node, array $old): void
    {
        if (!is_array($node['rows'] ?? null)) {
            return;
        }
        $rows = $this->nodeList($node['rows']);
        $this->tableColumns($node, $rows);
        $head = 0;
        foreach ($rows as $row) {
            $cells = $this->nodeList($row['children'] ?? null);
            $visible = array_values(array_filter($cells, static fn (array $cell): bool => !isset($cell['span'])));
            if (
                $visible === [] || !array_reduce(
                    $visible,
                    static fn (bool $all, array $cell): bool => $all && ($cell['header'] ?? false) === true,
                    true,
                )
            ) {
                break;
            }
            $head++;
        }
        $groups = [];
        if ($head > 0) {
            $groups[] = $this->tableGroup('table_head', array_slice($rows, 0, $head));
        }
        if ($head < count($rows)) {
            $groups[] = $this->tableGroup('table_body', array_slice($rows, $head));
        }
        $explicit = $this->explicitTableGroups($rows, $old);
        $node['children'] = $explicit ?? $groups;
        $this->normalizeSpans($node['children']);
        unset($node['rows'], $node['rowGroups']);
        $this->tableAttrs($node);
    }

    /**
     * @param array<int, array<string, mixed>> $groups
     */
    private function normalizeSpans(array &$groups): void
    {
        foreach ($groups as $groupAt => $group) {
            $rows = $this->nodeList($group['children'] ?? null);
            foreach ($rows as $rowAt => $row) {
                $cells = $this->nodeList($row['children'] ?? null);
                foreach ($cells as $columnAt => $cell) {
                    $above = $this->nodeList($rows[$rowAt - 1]['children'] ?? null)[$columnAt] ?? null;
                    $footRow = $rowAt === 0 && ($group['type'] ?? null) === 'table_foot';
                    if (!$this->spanJoinsNothing($cell, $cells[$columnAt - 1] ?? null, $above, $footRow)) {
                        continue;
                    }
                    $mark = $footRow && ($cell['span'] ?? null) === 'rowspan'
                        ? [['type' => 'text', 'value' => '^']] : [];
                    unset($cell['span']);
                    $cell['children'] = [['type' => 'cell_paragraph', 'children' => $mark]];
                    $cells[$columnAt] = $cell;
                }
                $rows[$rowAt]['children'] = $cells;
            }
            $this->recountRowspans($rows);
            $groups[$groupAt]['children'] = $rows;
        }
    }

    /**
     * @param array<string, mixed> $cell
     * @param array<string, mixed>|null $left
     * @param array<string, mixed>|null $above
     * @param bool $footRow
     */
    private function spanJoinsNothing(array $cell, ?array $left, ?array $above, bool $footRow): bool
    {
        $span = $cell['span'] ?? null;
        if ($footRow && $span === 'rowspan') {
            return true;
        }
        if ($span === 'colspan') {
            return $left === null || ($left['span'] ?? null) === 'rowspan';
        }

        return $span === 'rowspan' && ($above === null || ($above['span'] ?? null) === 'colspan'
            || ($above['colspan'] ?? 1) > 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function recountRowspans(array &$rows): void
    {
        foreach ($rows as $rowAt => $row) {
            $cells = $this->nodeList($row['children'] ?? null);
            foreach ($cells as $columnAt => $cell) {
                if (!is_int($cell['rowspan'] ?? null)) {
                    continue;
                }
                $count = 1;
                while (($this->nodeList($rows[$rowAt + $count]['children'] ?? null)[$columnAt]['span'] ?? null) === 'rowspan') {
                    $count++;
                }
                if ($count > 1) {
                    $cell['rowspan'] = $count;
                } else {
                    unset($cell['rowspan']);
                }
                $cells[$columnAt] = $cell;
            }
            $rows[$rowAt]['children'] = $cells;
        }
    }

    /**
     * @param string $type
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function tableGroup(string $type, array $rows): array
    {
        return ['type' => $type, 'children' => $rows] + (isset($rows[0]['pos']) ? ['pos' => $rows[0]['pos']] : []);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $old
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function explicitTableGroups(array $rows, array $old): ?array
    {
        $declared = self::object($old['rowGroups'] ?? null);
        if ($declared === null) {
            return null;
        }
        $groups = [];
        $at = 0;
        $add = function (string $type, int $count, array $fields = []) use (&$groups, &$at, $rows): void {
            $taken = array_slice($rows, $at, $count);
            $at += $count;
            if ($taken !== []) {
                $group = $this->tableGroup($type, $taken);
                if (isset($fields['attrs'])) {
                    $group['attrs'] = $fields['attrs'];
                    $this->attrs($group);
                    unset($fields['attrs']);
                }
                $groups[] = $group + $fields;
            }
        };
        $add(
            'table_head',
            $this->groupCount($declared['headRows'] ?? null),
            isset($declared['headAttrs']) ? ['attrs' => $declared['headAttrs']] : [],
        );
        foreach (is_array($declared['bodies'] ?? null) ? $declared['bodies'] : [] as $body) {
            if (!is_array($body) || array_is_list($body)) {
                continue;
            }
            $add(
                'table_body',
                $this->groupCount($body['headRows'] ?? null) + $this->groupCount($body['bodyRows'] ?? null),
                array_intersect_key($body, array_flip(['rowHeadColumns', 'attrs'])),
            );
        }
        $add(
            'table_foot',
            $this->groupCount($declared['footRows'] ?? null),
            isset($declared['footAttrs']) ? ['attrs' => $declared['footAttrs']] : [],
        );
        $add('table_body', count($rows) - $at);

        return $groups;
    }

    private function groupCount(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<mixed> $rows
     */
    private function tableColumns(array &$node, array $rows): void
    {
        $width = 0;
        foreach ($rows as $row) {
            if (is_array($row) && is_array($row['children'] ?? null)) {
                $width = max($width, count($row['children']));
            }
        }
        $oldColumns = is_array($node['columns'] ?? null) ? $node['columns'] : [];
        $columns = [];
        $columnCount = max(count($oldColumns), $width);
        for ($at = 0; $at < $columnCount; $at++) {
            $column = ['type' => 'table_column'];
            $old = self::object($oldColumns[$at] ?? null);
            if ($old !== null) {
                $column += array_intersect_key($old, array_flip(['align', 'valign', 'width']));
            }
            $columns[] = $column;
        }
        $node['columns'] = $columns;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function tableAttrs(array &$node): void
    {
        $attrs = $node['attrs'] ?? null;
        if (!is_array($attrs) || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        $names = ['header-rows', 'footer-rows', 'row-head-columns', 'aligns', 'widths', 'table'];
        $attrs['keyValues'] = array_values(array_filter(
            $attrs['keyValues'],
            static fn ($pair): bool => !is_array($pair) || !in_array($pair[0] ?? null, $names, true),
        ));
        if ($attrs['keyValues'] === []) {
            unset($attrs['keyValues']);
        }
        if ($attrs === []) {
            unset($node['attrs']);
        } else {
            $node['attrs'] = $attrs;
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function figureShape(array &$node): void
    {
        if (is_array($node['shortCaption'] ?? null) && is_array($node['caption'] ?? null)) {
            $node['caption']['short'] = $node['shortCaption'];
        }
        unset($node['shortCaption']);
        $kind = self::object($node['kind'] ?? null);
        if ($kind !== null && isset($kind['type'])) {
            $node['children'] = [$this->node($kind, $this->at . '/target')[0]];
        }
        unset($node['kind'], $node['target']);
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<int, array<string, mixed>>
     */
    private function figure(array $node): array
    {
        $children = $this->nodeList($node['children'] ?? null);
        $first = $children[0] ?? null;
        $rest = array_slice($children, 1);
        $captionable = is_array($first) && (in_array($first['type'] ?? null, ['code_block', 'block_quote'], true)
            || (($first['type'] ?? null) === 'paragraph' && in_array($first['role'] ?? null, ['image', 'math'], true)));
        if (!$captionable || array_filter($rest, static fn ($child): bool => ($child['type'] ?? null) !== 'comment') !== []) {
            $node['type'] = 'figure_group';

            return [$node];
        }
        foreach (['caption', 'attrs', 'lang', 'dir', 'pos'] as $field) {
            if (isset($node[$field])) {
                $first[$field] = $node[$field];
            }
        }
        if (($first['type'] ?? null) === 'code_block') {
            return [$first, ...$rest];
        }
        $this->figureComments($first, $rest);

        return [$first];
    }

    /**
     * @param array<string, mixed> $first
     * @param array<int, array<string, mixed>> $rest
     */
    private function figureComments(array &$first, array $rest): void
    {
        $inner = $this->nodeList($first['children'] ?? null);
        if (($first['type'] ?? null) === 'paragraph') {
            foreach ($rest as $comment) {
                $inner[] = ['type' => 'soft_break'];
                $inner[] = $comment;
            }
        } else {
            array_push($inner, ...$rest);
        }
        $first['children'] = $inner;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function listShape(array &$node, array $old): void
    {
        $marker = is_array($node['marker'] ?? null) ? $node['marker'] : null;
        if ($marker === null) {
            $marker = ($old['ordered'] ?? false) === true
                ? ['kind' => 'ordered', 'style' => $old['olType'] ?? '1', 'delimiter' => $old['delim'] ?? '.']
                : ['kind' => 'bullet', 'char' => $old['bulletChar'] ?? '-'];
            $node['spacing'] = ($old['tight'] ?? true) === false ? 'loose' : 'tight';
        }
        self::listStart($node, $marker, $old);
        unset($marker['bare']);
        $node['marker'] = $marker;
        unset(
            $node['ordered'],
            $node['tight'],
            $node['olType'],
            $node['delim'],
            $node['bulletChar'],
            $node['start'],
            $node['bareMarker'],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $marker
     * @param array<string, mixed> $old
     */
    private static function listStart(array &$node, array &$marker, array $old): void
    {
        if (($marker['kind'] ?? null) !== 'ordered') {
            return;
        }
        if (is_int($old['start'] ?? null) && $old['start'] >= 0 && $old['start'] <= 999999999 && $old['start'] !== 1) {
            $marker['start'] = $old['start'];
        }
        $attrs = self::object($node['attrs'] ?? null);
        if ($attrs === null || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        $pairs = $attrs['keyValues'];
        foreach ($pairs as $at => $pair) {
            if (!is_array($pair) || ($pair[0] ?? null) !== 'start') {
                continue;
            }
            $value = $pair[1] ?? null;
            if (is_string($value) && ctype_digit($value) && (int)$value <= 999999999 && (int)$value !== 1) {
                $marker['start'] = (int)$value;
            }
            array_splice($pairs, $at, 1);
            if ($pairs === []) {
                unset($attrs['keyValues']);
            } else {
                $attrs['keyValues'] = $pairs;
            }
            if ($attrs === []) {
                unset($node['attrs']);
            } else {
                $node['attrs'] = $attrs;
            }

            return;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function itemShape(array &$node, array $old): void
    {
        $task = is_array($node['task'] ?? null) ? $node['task'] : null;
        if ($task === null && array_key_exists('checked', $old)) {
            $task = ['mark' => $old['checked'] ? 'x' : ' '];
        }
        if (isset($old['taskState'])) {
            $task = ['mark' => $old['taskState']];
        }
        if ($task !== null) {
            unset($task['status']);
            $node['task'] = $task;
        }
        unset($node['checked'], $node['taskState']);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function attrs(array &$node): void
    {
        $attrs = $node['attrs'] ?? null;
        if (!is_array($attrs)) {
            return;
        }
        if (is_array($attrs['keyValues'] ?? null) && array_is_list($attrs['keyValues'])) {
            unset($attrs['order']);
            $node['attrs'] = $attrs;

            return;
        }
        if (!is_array($attrs['keyValues'] ?? null)) {
            unset($attrs['order']);
            if ($attrs === []) {
                unset($node['attrs']);
            } else {
                $node['attrs'] = $attrs;
            }

            return;
        }
        $values = $attrs['keyValues'];
        $order = is_array($attrs['order'] ?? null) ? $attrs['order'] : [];
        $names = [];
        foreach ([...$order, ...array_keys($values)] as $name) {
            if (is_string($name) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $pairs = self::attributePairs($attrs, $values, $names);
        if ($pairs === []) {
            unset($attrs['keyValues']);
        } else {
            $attrs['keyValues'] = $pairs;
        }
        unset($attrs['order']);
        $node['attrs'] = $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<mixed, mixed> $values
     * @param array<int, string> $names
     *
     * @return array<int, array<int, string>>
     */
    private static function attributePairs(array &$attrs, array $values, array $names): array
    {
        $pairs = [];
        $indices = [];
        foreach ($names as $name) {
            $value = $values[$name] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $folded = strtolower($name);
            if ($folded === 'id') {
                $attrs['id'] = $value;
            } elseif ($folded === 'class') {
                $attrs['classes'] = [$value];
            } elseif (isset($indices[$folded])) {
                $pairs[$indices[$folded]][1] = $value;
            } else {
                $indices[$folded] = count($pairs);
                $pairs[] = [$name, $value];
            }
        }

        return $pairs;
    }

    /**
     * @param array<mixed> $items
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function nodes(array $items, string $path): array
    {
        $out = [];
        foreach ($items as $index => $item) {
            $node = self::object($item);
            if ($node === null) {
                continue;
            }
            if (!is_string($node['type'] ?? null)) {
                $this->lose($path . '/' . $index, 'a node has no type');

                continue;
            }
            array_push($out, ...$this->node($node, $path . '/' . $index));
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                return null;
            }
            $out[$key] = $item;
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function nodeList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $node = self::object($item);
            if ($node !== null) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function coalesce(array &$node): void
    {
        if (!isset($node['children']) || !is_array($node['children'])) {
            return;
        }
        $out = [];
        foreach ($node['children'] as $child) {
            $last = count($out) - 1;
            $previous = $out[$last] ?? null;
            if (
                is_array($child) && is_array($previous) && ($child['type'] ?? null) === 'text'
                && ($previous['type'] ?? null) === 'text' && is_string($child['value'] ?? null)
                && is_string($previous['value'] ?? null)
            ) {
                $out[$last] = [...$previous, 'value' => $previous['value'] . $child['value']];
                if (is_array($previous['pos'] ?? null) && is_array($child['pos'] ?? null)) {
                    $out[$last]['pos'] = [
                        ...$previous['pos'],
                        'endLine' => $child['pos']['endLine'],
                        'endColumn' => $child['pos']['endColumn'],
                        'endOffset' => $child['pos']['endOffset'],
                    ];
                }
            } else {
                $out[] = $child;
            }
        }
        $node['children'] = $out;
    }
}
