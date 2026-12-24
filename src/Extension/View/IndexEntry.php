<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Escape;
use function strlen;

/**
 * One index term: how it is shown (from its first use) and the ids of its uses.
 *
 * @internal
 */
final class IndexEntry
{
    /**
     * @var list<string>
     */
    public array $ids = [];

    /**
     * What the attributes of the display add to each index that shows it.
     */
    public readonly int $attributeBytes;

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    public function __construct(public readonly array $display)
    {
        $this->attributeBytes = $this->bytesOf($display);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    private function bytesOf(array $display): int
    {
        $bytes = 0;
        $policy = new AttrValuePolicy();
        $pending = $display;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            $attrs = $node instanceof Attributed ? $node->attributes() : null;
            foreach ($attrs->classes ?? [] as $class) {
                $bytes += strlen(Escape::attr($class)) + 1;
            }
            // C2-I-029: the shorthand `{:xx}` is a field of the node. A field replaces an authored pair of its name (C2-H-010).
            $fields = $this->written($node);
            foreach ($fields as $name => $value) {
                $bytes += $value === null ? 0 : strlen($name) + strlen(Escape::attr($value)) + 4;
            }
            foreach ($attrs->keyValues ?? [] as [$key, $value]) {
                $name = strtolower($key);
                if (!$policy->omitsName($name) && !array_key_exists($name, $fields)) {
                    $bytes += strlen($key) + strlen(Escape::attr($value)) + 4;
                }
            }
            array_push($pending, ...(new NodeWalker($node))->children($node));
        }

        return $bytes;
    }

    /**
     * The attributes that an element writes from the fields of its node. Only the language and the direction have a value
     * here: the others are not authored attributes.
     *
     * @return array<string, string|null>
     */
    private function written(Node $node): array
    {
        $fields = get_object_vars($node);
        $lang = $fields['lang'] ?? null;
        $dir = $fields['dir'] ?? null;
        $written = [];
        if (is_string($lang)) {
            $written['lang'] = $lang;
        }
        if ($dir instanceof Dir) {
            $written['dir'] = $dir->value;
        }
        foreach (['href', 'src', 'title', 'alt'] as $name) {
            if (isset($fields[$name])) {
                $written[$name] = null;
            }
        }
        if ($node instanceof Abbreviation) {
            $written['title'] = null;
        }

        return $written;
    }
}
