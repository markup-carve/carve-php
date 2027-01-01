<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Resolve\GfmAnchors;

/**
 * What a link fragment may name in one imported file, and which of them it means (carve#8832).
 *
 * @internal
 */
final class FragmentTargets
{
    /**
     * The ids the author wrote, read when a link first needs them.
     *
     * @var array<string, true>|null
     */
    private ?array $authored = null;

    /**
     * @param array<string, true> $ids
     * @param array<string, string|null> $aliases The one id by its lower case; null where several differ in case only,
     *     which stay as written (carve#3323).
     * @param array<string, string> $anchors The heading ids by GitHub anchor (carve#8811).
     * @param (\Closure(): \MarkupCarve\Carve\Ast\Node\Document)|null $document Gives the file, or null where it has no authored id.
     */
    public function __construct(
        private readonly array $ids,
        private readonly array $aliases,
        private readonly array $anchors,
        private readonly ?Closure $document = null,
    ) {
    }

    /**
     * The id a decoded fragment means, the fragment itself where it stays, or null where it names nothing.
     */
    public function resolve(string $fragment): ?string
    {
        $anchored = $this->anchors[$fragment] ?? $this->anchors[(new GfmAnchors())->normal($fragment)] ?? null;
        $isId = isset($this->ids[$fragment]);
        if ($isId && $anchored === $fragment) {
            return $fragment;
        }
        if ($anchored !== null && isset($this->ids[$anchored]) && !($isId && $this->isAuthored($fragment))) {
            return $anchored;
        }

        return $isId ? $fragment : $this->alias($fragment);
    }

    /**
     * The id a decoded fragment names as it is or in another case, without the anchors of GitHub.
     */
    public function resolveId(string $fragment): ?string
    {
        return isset($this->ids[$fragment]) ? $fragment : $this->alias($fragment);
    }

    public function alias(string $fragment): ?string
    {
        $key = function_exists('mb_strtolower') ? mb_strtolower($fragment, 'UTF-8') : strtolower($fragment);

        return $this->aliases[$key] ?? null;
    }

    private function isAuthored(string $id): bool
    {
        if ($this->authored === null) {
            $authored = [];
            foreach ($this->document === null ? [] : (new NodeWalker(($this->document)()))->walk() as $node) {
                $attrs = $node->attrs ?? null;
                if ($attrs instanceof Attributes && $attrs->id !== null) {
                    $authored[$attrs->id] = true;
                }
                $isRaw = ($node instanceof RawBlock || $node instanceof RawInline) && $node->format === 'html';
                if ($isRaw && preg_match('/(?:id|name)\s*=/i', $node->value) === 1) {
                    $authored += HeadingTargets::fromHtml($node->value)[0];
                }
            }
            $this->authored = $authored;
        }

        return isset($this->authored[$id]);
    }
}
