<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Extension\TypedCallbacks;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Options;
use ReflectionFunction;
use TypeError;

/**
 * Exporter::extensionOutput() for the readonly Markdown export: a registered extension's Markdown exporter gets the
 * readonly node and a host whose fallback is the core output (C2-X-036).
 *
 * @internal
 */
final class TypedMarkdownExporters
{
    /**
     * @var string
     */
    private const TARGET = 'markdown';

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private array $definitions = [];

    public function __construct(Options $o)
    {
        foreach ($o->extensions as $definition) {
            $this->definitions[$definition->name] = $definition;
        }
    }

    /**
     * The output of the exporter registered for the node, or the fallback where none is.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\BlockExtension|\MarkupCarve\Carve\Ast\Generated\InlineExtension $node
     * @param \Closure(): string $fallback
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode An exporter that takes the engine node.
     */
    public function output(BlockExtension|InlineExtension $node, Closure $fallback): string
    {
        if (!$this->has($node)) {
            return $fallback();
        }
        $exporter = $this->typedSource($this->definitions[$node->name]->exporters[self::TARGET]) ?? throw new UnsupportedNode();

        return $this->call($exporter, $node, new ExportHost(self::TARGET, $fallback));
    }

    /**
     * The exporter a host registered that takes readonly nodes, from the wrapper TypedCallbacks::exporter() made of it;
     * null for one that takes the internal engine node, which TypedCallbacks keeps as it is.
     */
    private function typedSource(Closure $exporter): ?Closure
    {
        $function = new ReflectionFunction($exporter);
        if ($function->getClosureScopeClass()?->getName() !== TypedCallbacks::class) {
            return null;
        }
        $callback = $function->getClosureUsedVariables()['callback'] ?? null;

        return $callback instanceof Closure ? $callback : null;
    }

    /**
     * The exporter's text, held to a string as Exporter::extensionOutput() holds it.
     *
     * @throws \TypeError
     */
    private function call(Closure $exporter, BlockExtension|InlineExtension $node, ExportHost $host): string
    {
        $out = $exporter($node, $host);

        return is_string($out) ? $out : throw new TypeError('An extension exporter returned no string');
    }

    public function has(BlockExtension|InlineExtension $node): bool
    {
        $definition = $this->definitions[$node->name] ?? null;

        return $definition !== null && $definition->version === $node->version && isset($definition->exporters[self::TARGET]);
    }
}
