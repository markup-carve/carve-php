<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use LogicException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Layout\SidecarReader;
use MarkupCarve\Carve\Layout\TreeSlots;
use stdClass;
use Throwable;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * Internal engine type.
 *
 * @internal
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class TreeMigration
{
    use TreeMigrationNodes;
    use TreeMigrationTables;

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
        $tree = TreeReader::document((new TreeNumbers())->shortest(json_encode($read, $flags, DeepJson::DEPTH)));

        return new MigrationResult(
            $tree,
            (new SidecarReader(new TreeSlots($tree)))->json(json_encode($result['layout'], $flags)),
            $result['diagnostics'],
            $envelope === null ? null : (new TreeNumbers())->shortest(json_encode($envelope, $flags, DeepJson::DEPTH)),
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
            $parsedDocument = DeepJson::decode(Carve::encodeTree($parsed->tree), true);
            if (TreeEquality::equal($document, $parsedDocument)) {
                $layout = $parsed->layout->jsonSerialize();
            }
        }
        $entries = [];
        foreach ($diagnostics as $entry) {
            $entries[] = new Diagnostic(
                new RecordCode($entry['code']),
                Severity::Warning,
                Channel::RenderLoss,
                $entry['message'],
                $entry['path'],
            );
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
        $json = (new TreeNumbers())->shortest(json_encode(
            $tree,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            DeepJson::DEPTH,
        ));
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
        return (new TreeNumbers())->shortest(json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE, DeepJson::DEPTH)) ?: '';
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
                $decoded = DeepJson::decode($input);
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
            $nodes[] = ['path' => $path, 'startOffset' => 0, 'endOffset' => 0] + $facts;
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
                            . '/children/' . $cellIndex, 'startOffset' => 0,
                            'endOffset' => 0,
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
}
