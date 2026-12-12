<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * Heading targets for the plain GFM tree, without an HTML render or a second resolve.
 *
 * @internal
 */
final class PlainHeadingTargets
{
    /**
     * @var array<string, true>
     */
    private array $ids = [];

    /**
     * @var array<string, string|null>
     */
    private array $aliases = [];

    /**
     * @var list<string>
     */
    private array $generated = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * @return array{array<string, true>, array<string, string|null>, list<string>}|null
     */
    public function of(Document $document): ?array
    {
        foreach ($document->children as $block) {
            if ($block instanceof Heading) {
                if (!$this->heading($block)) {
                    return null;
                }
            } elseif ($block instanceof Paragraph) {
                if (!$this->paragraph($block)) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return [$this->ids, $this->aliases, $this->generated];
    }

    private function heading(Heading $heading): bool
    {
        if ($heading->attrs !== null || $heading->generatedId !== null) {
            return false;
        }
        $plain = '';
        foreach ($heading->children as $child) {
            if (!$child instanceof Text || $child->attrs !== null) {
                return false;
            }
            $plain .= $child->value;
        }
        $slug = Slug::of($plain, HeadingIds::KeepCase);
        $id = $slug;
        $suffix = $this->suffix[$slug] ?? 2;
        while (isset($this->ids[$id])) {
            $id = $slug . '-' . $suffix;
            $suffix++;
        }
        $this->suffix[$slug] = $suffix;
        $this->ids[$id] = true;
        $this->generated[] = $id;
        if ($id === $slug) {
            $key = function_exists('mb_strtolower') ? mb_strtolower($id, 'UTF-8') : strtolower($id);
            $this->aliases[$key] = array_key_exists($key, $this->aliases) && $this->aliases[$key] !== $id
                ? null : $id;
        }

        return true;
    }

    private function paragraph(Paragraph $paragraph): bool
    {
        if ($paragraph->attrs !== null) {
            return false;
        }
        foreach ($paragraph->children as $child) {
            if ($child instanceof Text && $child->attrs === null) {
                continue;
            }
            if (!$child instanceof Link || $child->attrs !== null) {
                return false;
            }
            foreach ($child->children as $text) {
                if (!$text instanceof Text || $text->attrs !== null) {
                    return false;
                }
            }
        }

        return true;
    }
}
