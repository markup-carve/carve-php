<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * The tree reader's checks (C2-A-188) with the `extensions` and annotation ranges of a typed call.
 *
 * @internal
 */
final readonly class TypedTreeCheck
{
    /**
     * @var array{
     *     extensions?: array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>,
     *     annotations?: \MarkupCarve\Carve\Json\AnnotationRanges,
     * }
     */
    private array $reader;

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     * @param \MarkupCarve\Carve\Json\AnnotationRanges|null $annotations
     */
    public function __construct(array $extensions = [], ?AnnotationRanges $annotations = null)
    {
        $reader = [];
        if ($extensions !== []) {
            // `Options::from()` refuses an invalid registration list as every other call does.
            $reader['extensions'] = $this->versions(Options::from(['extensions' => $extensions], ['tree'])->extensions);
        }
        if ($annotations !== null) {
            $reader['annotations'] = $annotations;
        }
        $this->reader = $reader;
    }

    /**
     * The options `TreeReader` takes.
     *
     * @return array{
     *     extensions?: array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>,
     *     annotations?: \MarkupCarve\Carve\Json\AnnotationRanges,
     * }
     */
    public function reader(): array
    {
        return $this->reader;
    }

    /**
     * Throws the refusal of the first check a readonly tree fails.
     */
    public function document(Document $tree): void
    {
        // The JSON the engine read the same tree from, so every refusal names the same pointer.
        $json = (new TreeNumbers())->shortest(json_encode(
            (new ReadonlyInput(jsonObjects: true))->tree($tree),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            DeepJson::DEPTH,
        ));
        TreeReader::check($json === false ? '' : $json, $this->reader);
    }

    /**
     * Throws the refusal of the first check the JSON of a tree or envelope fails.
     */
    public function json(string $json): void
    {
        TreeReader::check($json, $this->reader);
    }

    /**
     * The reader takes the definitions (for the standard tabs) and their versions by name (C2-X-003) in one list.
     *
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $definitions
     *
     * @return array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>
     */
    private function versions(array $definitions): array
    {
        $list = $definitions;
        foreach ($definitions as $definition) {
            $list[$definition->name] = $definition->version;
        }

        return $list;
    }
}
