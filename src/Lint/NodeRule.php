<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The node rules; the case order is that of carve-js `NODE_RULES`, which decides the order of findings at one offset.
 *
 * @internal
 */
enum NodeRule: string
{
    case SubstitutionArrow = 'deprecated-substitution-arrow';
    case BidiControl = 'bidi-control-in-source';
    case PlatformIssue = 'platform-issue-reference';
    case PlatformMention = 'platform-mention-token';
    case CommentInLabel = 'comment-in-reference-label';
    case BracedSpanAsText = 'braced-span-opener-as-text';
    case NonDescriptiveLink = 'non-descriptive-link-text';
    case DeprecatedSemanticName = 'deprecated-semantic-name-form';

    /**
     * The rules over a node type, in rule order.
     *
     * @param string $type
     *
     * @return array<self>
     */
    public static function forType(string $type): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $rule): bool => in_array($type, $rule->types(), true),
        ));
    }

    /**
     * @return array<string>
     */
    public function types(): array
    {
        return match ($this) {
            self::SubstitutionArrow => ['strike'],
            self::BidiControl => ['text', 'code', 'code_block', 'math'],
            self::PlatformIssue, self::PlatformMention => PlatformRules::NODES,
            self::CommentInLabel => LabelComments::NODES,
            self::BracedSpanAsText => ['text'],
            self::NonDescriptiveLink => ['link'],
            self::DeprecatedSemanticName => [NodeType::InlineExtension->value],
        };
    }

    /**
     * Whether the rule runs on the source of a lint: its options turn it on and the source could hold a finding.
     */
    public function runs(Context $c): bool
    {
        return $c->active($this->value) && ($this !== self::CommentInLabel || $c->labelComments()->possible());
    }

    public function check(Node $node, string $path, Context $c): void
    {
        match ($this) {
            self::SubstitutionArrow => NodeRulesA::substitutionArrow($node, $path, $c),
            self::BidiControl => NodeRulesA::bidiControl($node, $path, $c),
            self::PlatformIssue => PlatformRules::issue($node, $path, $c),
            self::PlatformMention => PlatformRules::mention($node, $path, $c),
            self::CommentInLabel => $this->commentInLabel($node, $path, $c),
            self::BracedSpanAsText => NodeRulesB::bracedSpanAsText($node, $path, $c),
            self::NonDescriptiveLink => NodeRulesB::nonDescriptiveLink($node, $path, $c),
            self::DeprecatedSemanticName => (new SemanticNameForm())->check($node, $path, $c),
        };
    }

    private function commentInLabel(Node $node, string $path, Context $c): void
    {
        $pos = $c->labelComments()->interrupting($node);
        if ($pos !== null) {
            $c->report($this->value, $pos->startOffset, $pos->endOffset, $path);
        }
    }
}
