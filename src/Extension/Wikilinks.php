<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Generated\Option\UrlPolicy as UrlPolicyOption;
use MarkupCarve\Carve\Html\UrlPolicy;
use function array_slice;
use function in_array;

/**
 * The standard `:wiki[Page#anchor|Display]` matcher (C2-X-057) with a link renderer.
 */
final class Wikilinks
{
    /**
     * C2-H-160: whether a destination passes the URL policy of the render.
     */
    private static function allowed(string $href, UrlPolicyOption $policy): bool
    {
        $scheme = UrlPolicy::schemeOf($href);
        if ($scheme === null) {
            return true;
        }
        $list = array_map(strtolower(...), $policy->allow ?? $policy->deny ?? []);

        return $policy->allow !== null ? in_array($scheme, $list, true) : !in_array($scheme, $list, true);
    }

    /**
     * @param (\Closure(string): string)|null $urlGenerator Maps a page name to a URL; the anchor is appended afterwards.
     *   Default: a lowercase hyphen slug.
     * @param string $cssClass Classes of the link.
     * @param bool $newWindow Open links in a new tab (`target="_blank" rel="noopener"`).
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(?Closure $urlGenerator = null, string $cssClass = 'wikilink', bool $newWindow = false): Bundle
    {
        $generate = $urlGenerator ?? self::slug(...);
        $classes = array_values(array_filter(explode(' ', $cssClass), static fn (string $c): bool => $c !== ''));
        $link = static function (Node $node, RenderHost $host) use ($generate, $classes, $newWindow): OutputNode {
            if (!$node instanceof InlineExtension) {
                return new Fragment();
            }
            $fallback = $node->fallback ?? [];
            $target = (new Props($node->props))->string('target') ?? $host->plainText($fallback);
            [$page, $anchor] = self::target($target);
            $href = $generate($page) . $anchor;
            // C2-X-057: the target becomes a link only through the URL policy (C2-H-159).
            if ($page === '' && $anchor === '' || !self::allowed($href, $host->urlPolicy)) {
                return $host->inlines($fallback);
            }
            // The generated href and pairs replace authored ones, so `{rel=opener}` cannot undo `noopener`.
            $generated = [['data-wikilink', $page], ...($newWindow ? [['target', '_blank'], ['rel', 'noopener']] : [])];
            $names = ['href' => true];
            foreach ($generated as [$name]) {
                $names[$name] = true;
            }
            $authored = $node->attrs;
            $kept = array_filter($authored->keyValues ?? [], static fn (array $p): bool => !isset($names[strtolower($p[0])]));
            $own = [...$classes, ...$authored->classes ?? []];
            $attrs = new Attributes(
                $authored?->id,
                $own === [] ? null : $own,
                [$generated[0], ...array_values($kept), ...array_slice($generated, 1)],
            );

            return new Element(
                'a',
                [new Attribute('href', $href), ...$host->attributes($node->withAttrs($attrs))],
                [new Text(self::linkText($node, $host, $page, $anchor))],
            );
        };
        $definition = Standard::definitions('carve.wiki')[0] ?? null;
        assert($definition instanceof ExtensionDefinition);

        return new Bundle([$definition->withRenderer(new ClosureRenderer($link))->withBuildTimeRenderer(new ClosureRenderer($link))]);
    }

    public static function slug(string $page): string
    {
        $slug = (string)preg_replace('/\s+/', '-', strtolower(trim($page)));
        $slug = (string)preg_replace('~[^a-z0-9\-_/]~', '', $slug);

        return (string)preg_replace('/-+/', '-', $slug);
    }

    /**
     * The display text, or the page (else the anchor) when the inline source has no `|`.
     */
    private static function linkText(InlineExtension $node, RenderHost $host, string $page, string $anchor): string
    {
        $body = $node->source?->form === InlineExtensionForm::Inline ? $node->source->body : null;
        if ($body !== null && !str_contains($body, '|')) {
            return $page === '' ? $anchor : $page;
        }

        return $host->plainText($node->fallback ?? []);
    }

    /**
     * `Page#anchor` (anything after a `|` ignored): the page and the anchor with its `#`, each possibly empty.
     *
     * @return array{0: string, 1: string}
     */
    private static function target(string $text): array
    {
        $bar = strpos($text, '|');
        $path = trim($bar === false ? $text : substr($text, 0, $bar));
        $hash = strpos($path, '#');

        return [
            $hash === false ? $path : trim(substr($path, 0, $hash)),
            $hash === false ? '' : '#' . substr($path, $hash + 1),
        ];
    }
}
