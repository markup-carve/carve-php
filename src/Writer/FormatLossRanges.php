<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\EditorTreeMap;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-W-138: on source, a writer loss also names the span of its node in the original parse.
 *
 * @internal
 */
final class FormatLossRanges
{
    private string $offsets = '';

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange|null>
     */
    private array $wanted = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private array $definitions = [];

    /**
     * @var array<string, string>
     */
    private array $references = [];

    private bool $lookupDefinitions = false;

    public function __construct(private readonly NodeRead $read, private readonly string $source)
    {
    }

    /**
     * Equal subtrees share objects but keep their slot order. Save eight bytes per occurrence, without keeping
     * the original tree alive through the write or calling an extension a second time to recover its positions.
     */
    public function remember(Node $tree): void
    {
        EditorTreeMap::visit($tree, function (Node $node): void {
            $pos = $this->read->pos($node);
            $this->offsets .= pack('NN', $pos->startOffset ?? 1, $pos->endOffset ?? 0);
        });
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param \MarkupCarve\Carve\Ast\Node|null $tree
     * @param \Closure(): \MarkupCarve\Carve\Ast\Node $positioned
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function locate(array $losses, ?Node $tree, Closure $positioned): array
    {
        foreach ($losses as $entry) {
            if ($entry->path === null || ($entry->range !== null && $entry->code->value !== 'field-unspellable')) {
                continue;
            }
            $path = $entry->path;
            if (str_ends_with($path, '/href') || str_ends_with($path, '/src')) {
                $this->lookupDefinitions = true;
            }
            while (!array_key_exists($path, $this->wanted)) {
                $this->wanted[$path] = null;
                if ($path === '') {
                    break;
                }
                $path = substr($path, 0, (int)strrpos($path, '/'));
            }
        }
        if ($this->wanted === []) {
            return $losses;
        }
        $tree ??= $positioned();
        $at = 0;
        $fields = new FormatLossFields($this->source);
        EditorTreeMap::visit($tree, function (Node $node, string $path) use (&$at, $fields): void {
            if (($this->lookupDefinitions && $node instanceof LinkReferenceDefinition) || array_key_exists($path, $this->wanted)) {
                $range = $this->range($node, $at);
                if ($range !== null) {
                    $this->record($node, $path, $range, $fields);
                }
            }
            $at += 8;
        });
        foreach ($this->references as $path => $key) {
            $this->wanted[$path] = $this->definitions[$key] ?? null;
        }

        return array_map($this->located(...), $losses);
    }

    private function range(Node $node, int $at): ?ByteRange
    {
        if ($this->offsets === '') {
            $pos = $this->read->pos($node);

            return $pos === null ? null : new ByteRange($pos->startOffset, $pos->endOffset);
        }
        $pair = unpack('Nstart/Nend', $this->offsets, $at);
        assert(is_array($pair) && is_int($pair['start']) && is_int($pair['end']));

        return $pair['start'] > $pair['end'] ? null : new ByteRange($pair['start'], $pair['end']);
    }

    private function record(Node $node, string $path, ByteRange $range, FormatLossFields $fields): void
    {
        if ($node instanceof LinkReferenceDefinition) {
            $destination = $fields->destination($range);
            $this->definitions[Chars::fold($node->key)] ??= $destination ?? $range;
            if (array_key_exists($path . '/href', $this->wanted)) {
                $this->wanted[$path . '/href'] = $destination;
            }
        }
        if (!array_key_exists($path, $this->wanted)) {
            return;
        }
        $this->wanted[$path] = $range;
        if ($node instanceof ListItem && array_key_exists($path . '/task', $this->wanted)) {
            $this->wanted[$path . '/task'] = $fields->task($range);
        }
        if (($node instanceof Link || $node instanceof Image) && $node->key !== null) {
            $this->references[$path . ($node instanceof Link ? '/href' : '/src')] = Chars::fold($node->key);
        }
        foreach (['/value', '/expansion'] as $field) {
            if (array_key_exists($path . $field, $this->wanted)) {
                $this->wanted[$path . $field] = $fields->content($node, $range);
            }
        }
    }

    private function located(Diagnostic $entry): Diagnostic
    {
        if ($entry->path === null || ($entry->range !== null && $entry->code->value !== 'field-unspellable')) {
            return $entry;
        }
        $path = $entry->path;
        if ($entry->range !== null && !isset($this->wanted[$path])) {
            return $entry;
        }
        // A loss may name the node itself or a field below it. Keep the full field path on the entry.
        while (!isset($this->wanted[$path])) {
            $slash = strrpos($path, '/');
            if ($slash === false) {
                return $entry;
            }
            $path = substr($path, 0, $slash);
        }

        return new Diagnostic(
            $entry->code,
            $entry->severity,
            $entry->channel,
            $entry->message,
            $entry->path,
            $this->wanted[$path],
            $entry->file,
            $entry->foreignType,
            $entry->includedBy,
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }
}
