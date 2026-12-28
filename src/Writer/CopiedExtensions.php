<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\InlineExtension;

/**
 * The inline extensions of a source that stand as the writer copied them. A backslash in one would change what the tree
 * holds as its source.
 *
 * @internal
 */
final class CopiedExtensions
{
    /**
     * @var array<string, int> How often the copied sources hold each extension, by its spelling.
     */
    private array $copies = [];

    /**
     * @var array<string, int> How often the tree holds a core extension with the same constructs.
     */
    private array $core = [];

    private readonly ExtensionSpelling $spelling;

    public function __construct()
    {
        $this->spelling = new ExtensionSpelling();
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What the tree holds beside the copied sources.
     */
    public function addCore(array $constructs): void
    {
        foreach ($this->contents($constructs) as [$extension, $content]) {
            $name = $extension->name . ' ' . $content;
            $this->core[$name] = ($this->core[$name] ?? 0) + 1;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What the copied `$source` reads as.
     * @param string $source
     */
    public function addCopied(array $constructs, string $source): void
    {
        foreach ($this->contents($constructs) as [$extension]) {
            $spelling = $this->spelling->in($source, $extension);
            $this->copies[$spelling] = ($this->copies[$spelling] ?? 0) + 1;
        }
    }

    /**
     * Those of `$live` that stand in no copied extension. Where `$source` holds more extensions of a spelling than the
     * tree gives, a text can have given one, and all of them stay.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $live
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs All that `$source` reads as.
     * @param string $source
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveConstruct>
     */
    public function without(array $live, array $constructs, string $source): array
    {
        if ($this->copies === [] || $live === []) {
            return $live;
        }
        $found = [];
        $names = [];
        foreach ($this->contents($constructs) as $id => [$extension, $content]) {
            $spelling = $this->spelling->in($source, $extension);
            if (isset($this->copies[$spelling])) {
                $found[$spelling][$id] = true;
                $names[$spelling] = $extension->name . ' ' . $content;
            }
        }
        $copied = [];
        foreach ($found as $spelling => $ids) {
            if (count($ids) <= $this->copies[$spelling] + ($this->core[$names[$spelling]] ?? 0)) {
                $copied += $ids;
            }
        }

        return array_values(array_filter($live, function (LiveConstruct $construct) use ($copied): bool {
            for ($place = $construct->place; $place !== null; $place = $place->above) {
                if (isset($copied[spl_object_id($place->node)])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs
     *
     * @return array<int, array{\MarkupCarve\Carve\Ast\Node\InlineExtension, int}> The extensions that hold them, by id, with
     *     the sum of the numbers of what each one holds.
     */
    private function contents(array $constructs): array
    {
        $found = [];
        foreach ($constructs as $construct) {
            for ($place = $construct->place; $place !== null; $place = $place->above) {
                if ($place->node instanceof InlineExtension) {
                    $id = spl_object_id($place->node);
                    $found[$id] = [$place->node, ($found[$id][1] ?? 0) + crc32($construct->key)];
                }
            }
        }

        return $found;
    }
}
