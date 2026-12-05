<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The node rules in the order of carve-js `NODE_RULES`, which decides the order of findings at one offset.
 *
 * @internal
 */
final class NodeRules
{
    /**
     * @var array<array{0: string, 1: array<string>, 2: \Closure}>|null
     */
    private static ?array $all = null;

    /**
     * @return array<array{0: string, 1: array<string>, 2: \Closure}>
     */
    public static function all(): array
    {
        return self::$all ??= [
            ['deprecated-substitution-arrow', ['strike'], NodeRulesA::substitutionArrow(...)],
            ['bidi-control-in-source', ['text', 'code', 'code_block', 'math'], NodeRulesA::bidiControl(...)],
            ['platform-issue-reference', PlatformRules::NODES, PlatformRules::issue(...)],
            ['platform-mention-token', PlatformRules::NODES, PlatformRules::mention(...)],
            ['comment-in-reference-label', ['comment'], NodeRulesB::commentInLabel(...)],
            ['braced-span-opener-as-text', ['text'], NodeRulesB::bracedSpanAsText(...)],
            ['non-descriptive-link-text', ['link'], NodeRulesB::nonDescriptiveLink(...)],
        ];
    }
}
