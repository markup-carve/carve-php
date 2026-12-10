<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Node;

/**
 * The engine nodes of scanned inline builders, for the engine parse and its remaining callers until the engine tree
 * goes (#6658, stage C2). Fields keep the order the engine wire writes them in.
 *
 * @internal
 */
final class EngineInlines
{
    /**
     * One blank node per kind, cloned: cheaper than a constructor call that derives the kind.
     *
     * @var array<string, \MarkupCarve\Carve\Node>
     */
    private array $blanks = [];

    /**
     * One field array per smart punctuation spelling, shared by its nodes (carve-php#5663).
     *
     * @var array<string, array<string, string|int|bool|\MarkupCarve\Carve\Attrs>>
     */
    private array $smart = [];

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $builders
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    public function of(array $builders): array
    {
        $out = [];
        foreach ($builders as $builder) {
            $out[] = $this->node($builder);
        }

        return $out;
    }

    /**
     * @throws \LogicException
     */
    private function node(InlineBuilder|InlineContent $builder): Node
    {
        if (!$builder instanceof InlineBuilder) {
            throw new LogicException('An engine inline pass builds no readonly node');
        }
        $node = clone ($this->blanks[$builder->type] ??= new Node($builder->type));
        $node->start = $builder->start;
        $node->end = $builder->end;
        if ($builder->children !== null) {
            $node->children = $this->of($builder->children);
        }
        $plain = $builder->attrs === null && $builder->lang === null;
        if ($builder->type === 'text' && $plain) {
            $node->f = ['value' => $builder->value];

            return $node;
        }
        if ($builder->type === 'smart_punctuation' && $plain) {
            $node->f = $this->smart[$builder->variant . "\0" . $builder->value] ??= $this->fields($builder);

            return $node;
        }
        $node->f = $this->fields($builder);
        if ($builder->refEnd >= 0) {
            $node->layout['refEnd'] = $builder->refEnd;
        }

        return $node;
    }

    /**
     * @return array<string, string|int|bool|\MarkupCarve\Carve\Attrs>
     */
    private function fields(InlineBuilder $b): array
    {
        $f = match ($b->type) {
            'text', 'code', 'literal_inline', 'critic_comment' => ['value' => $b->value],
            'raw_inline' => ['format' => $b->variant, 'value' => $b->value],
            'math' => ['display' => $b->display, 'value' => $b->value],
            'comment' => ['form' => $b->variant, 'value' => $b->value],
            'autolink' => ['href' => $b->href, 'text' => $b->text],
            'snippet_use' => ['name' => $b->name, 'mode' => $b->variant],
            'symbol', 'tag', 'inline_extension' => ['name' => $b->name],
            'mention' => ['target' => $b->name, 'kind' => $b->variant],
            'smart_punctuation' => ['kind' => $b->variant, 'glyph' => $b->text, 'source' => $b->value],
            default => $this->referenceFields($b),
        };
        if ($b->number !== null) {
            $f[$b->type === 'caption_number' ? 'n' : 'number'] = $b->number;
        }

        return $this->withAttributes($b, array_filter($f, static fn (string|int|bool|null $value): bool => $value !== null));
    }

    /**
     * @return array<string, string|null>
     */
    private function referenceFields(InlineBuilder $b): array
    {
        return match ($b->type) {
            'xref', 'footnote_ref' => ['key' => $b->key, 'namespace' => $b->namespace],
            'abbreviation' => ['key' => $b->key, 'namespace' => $b->namespace, 'expansion' => $b->text],
            'link' => $b->key === null
                ? ['href' => $b->href, 'tooltip' => $b->tooltip]
                : ['key' => $b->key, 'namespace' => $b->namespace, 'refForm' => $b->refForm],
            'image' => $b->key === null
                ? ['src' => $b->href, 'tooltip' => $b->tooltip, 'alt' => $b->alt]
                : ['key' => $b->key, 'namespace' => $b->namespace, 'refForm' => $b->refForm, 'alt' => $b->alt],
            default => [],
        };
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $b
     * @param array<string, string|int|bool> $f
     *
     * @return array<string, string|int|bool|\MarkupCarve\Carve\Attrs>
     */
    private function withAttributes(InlineBuilder $b, array $f): array
    {
        if ($b->langFirst && $b->lang !== null) {
            $f['lang'] = $b->lang;
        }
        if ($b->attrs !== null) {
            $f['attrs'] = $b->attrs;
        }
        if (!$b->langFirst && $b->lang !== null) {
            $f['lang'] = $b->lang;
        }

        return $f;
    }
}
