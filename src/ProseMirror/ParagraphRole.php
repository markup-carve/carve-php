<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class ParagraphRole
{
    public function __construct(private InlineEdits $edits)
    {
    }

    /**
     * @param array<string, mixed> $node
     * @param bool $inline
     * @param bool $anyForm Comments that are no lines too: beside a loaded role, or above a caption, which needs the role.
     * @param bool $captioned
     * @param string $original
     *
     * @return array<string, mixed>
     */
    public function apply(array $node, bool $inline, bool $anyForm = false, bool $captioned = false, string $original = ''): array
    {
        $loaded = $node['role'] ?? null;
        unset($node['role']);
        $kept = [];
        foreach (Kit::nodes($node['children'] ?? null) as $child) {
            if (
                ($child['type'] ?? null) === NodeType::Text->value && $this->edits->plain($child)
                && trim(Kit::str($child['value']), " \t") === ''
            ) {
                continue;
            }
            $kept[] = $child;
        }
        $only = $kept[0] ?? [];
        $type = $only['type'] ?? null;
        if ($type !== NodeType::Image->value && !($type === NodeType::Math->value && ($only['display'] ?? false) === true)) {
            return $node;
        }
        if (!$this->commentLines(array_slice($kept, 1), $anyForm)) {
            return $node;
        }
        if ($loaded !== $type && ($inline || ($only['refForm'] ?? null) === 'shortcut')) {
            return $node;
        }
        $node['children'] = $kept;

        if (!$this->singleLine($only) && !$this->retainWrapped($only, $captioned, $original)) {
            return $node;
        }

        return $node + ['role' => $type];
    }

    /**
     * @phpstan-param EditorNode $atom
     *
     * @param array<string, scalar|EditorNode|null> $atom
     * @param bool $captioned
     * @param string $original
     */
    private function retainWrapped(array $atom, bool $captioned, string $original): bool
    {
        if (($atom['type'] ?? null) === NodeType::Math->value) {
            return $captioned || $original === ($atom['value'] ?? null);
        }

        return $original === ($atom['alt'] ?? null);
    }

    /**
     * Whether a loaded paragraph has a role that no source spells: a comment that is no comment line stands in it. Only
     * its tree tells it from a comment added in the editor.
     */
    public function anyForm(Paragraph $node): bool
    {
        if ($node->role === null) {
            return false;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Comment && $child->form !== CommentForm::Line) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$nodes` are only comment lines, each behind a soft break.
     *
     * @param array<int, EditorNode> $nodes
     * @param bool $anyForm
     */
    private function commentLines(array $nodes, bool $anyForm): bool
    {
        foreach (array_chunk($nodes, 2) as $pair) {
            $comment = $pair[1] ?? [];
            if (
                ($pair[0]['type'] ?? null) !== NodeType::SoftBreak->value
                || ($comment['type'] ?? null) !== NodeType::Comment->value || (!$anyForm && ($comment['form'] ?? null) !== 'line')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function singleLine(array $node): bool
    {
        if (($node['type'] ?? null) === NodeType::Math->value) {
            return !str_contains(Kit::str($node['value'] ?? null), "\n");
        }

        return !str_contains(Kit::str($node['alt'] ?? null), "\n");
    }
}
