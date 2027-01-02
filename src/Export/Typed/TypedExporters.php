<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use WeakMap;

/**
 * Exporter::extensionOutput() for the readonly exports: a registered extension's exporter for the target gets the
 * readonly node and a host whose fallback is the core output (C2-X-036).
 *
 * @internal
 */
final class TypedExporters
{
    /**
     * @var array<string, \MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private array $definitions = [];

    /**
     * Whether the exporter of a node returned the fallback unchanged.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension, bool>
     */
    private WeakMap $kept;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Export\ExportTarget $target
     */
    public function __construct(private Options $o, private ExportTarget $target)
    {
        $this->kept = new WeakMap();
        foreach ($o->extensions as $definition) {
            $this->definitions[$definition->name] = $definition;
        }
    }

    /**
     * The output of the exporter registered for the node, or the fallback where none is.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param \Closure(): string $fallback
     */
    public function output(BlockExtension|InlineExtension $node, Closure $fallback): string
    {
        if (!$this->has($node)) {
            return $fallback();
        }

        $written = null;
        $host = new ExportHost($this->target, static function () use ($fallback, &$written): string {
            return $written = $fallback();
        });
        $output = $this->definitions[$node->name]->exporters[$this->target->value]->export($node, $host);
        $this->kept[$node] = $output === $written;

        return $output;
    }

    /**
     * Whether the last output of the node is its fallback: no exporter is registered for it, or the exporter returned it.
     */
    public function keepsFallback(BlockExtension|InlineExtension $node): bool
    {
        return !$this->has($node) || ($this->kept[$node] ?? false);
    }

    /**
     * The renderers of the extensions that have an exporter for the target.
     *
     * @return array<string, \MarkupCarve\Carve\Extension\NodeRenderer>
     */
    public function rendered(): array
    {
        return array_filter(
            $this->o->rendered,
            fn (string $key): bool => isset($this->definitions[strstr($key, "\0", true)]->exporters[$this->target->value]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Whether any extension has an exporter for the target.
     */
    public function any(): bool
    {
        foreach ($this->definitions as $definition) {
            if (isset($definition->exporters[$this->target->value])) {
                return true;
            }
        }

        return false;
    }

    public function has(BlockExtension|InlineExtension $node): bool
    {
        $definition = $this->definitions[$node->name] ?? null;

        return $definition !== null && $definition->version === $node->version && isset($definition->exporters[$this->target->value]);
    }
}
