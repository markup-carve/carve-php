<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\View\Autolinks;
use MarkupCarve\Carve\Extension\View\CrossReferenceForm;
use MarkupCarve\Carve\Extension\View\ExternalLinks;
use MarkupCarve\Carve\Extension\View\HeadingNumbers;
use MarkupCarve\Carve\Extension\View\HeadingPermalinks;
use MarkupCarve\Carve\Extension\View\HeadingReference;
use MarkupCarve\Carve\Extension\View\LinkPolicyTransform;
use function in_array;

/**
 * The navigation extensions: each factory returns a `Bundle` of one definition with a document transform (C2-X-053)
 * that `render()` runs. The table of contents also writes through its renderer (C2-X-052).
 */
final class Navigation
{
    /**
     * @var string
     */
    public const PERMALINKS = 'carve.headingPermalinks';

    /**
     * @var string
     */
    public const NUMBERS = 'carve.headingNumbers';

    /**
     * Adds a link to its own id to each heading that has one. The anchor is a core link, so no renderer is needed.
     *
     * @param string $symbol Anchor text.
     * @param string $cssClass Class of the anchor.
     * @param string $ariaLabel `aria-label` of the anchor.
     * @param array<int> $levels Heading levels that get an anchor.
     * @param bool $prepend Puts the anchor before the heading text.
     * @param bool $showOnHover Wraps the anchor in `<span class="permalink-wrapper permalink-hover">`.
     * @param bool $copyToClipboard Adds a `data-permalink-copy` hook for host script.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function headingPermalinks(
        string $symbol = '¶',
        string $cssClass = 'permalink',
        string $ariaLabel = 'Permalink',
        array $levels = [1, 2, 3, 4, 5, 6],
        bool $prepend = false,
        bool $showOnHover = false,
        bool $copyToClipboard = false,
    ): Bundle {
        return new Bundle([
            new ExtensionDefinition(self::PERMALINKS, '1', documentTransform: new HeadingPermalinks(
                self::PERMALINKS,
                $symbol,
                $cssClass,
                $ariaLabel,
                $levels,
                $prepend,
                $showOnHover,
                $copyToClipboard,
            )),
        ]);
    }

    /**
     * Numbers the sections, `1`, `1.1` and so on, in a `<span class="section-number">` before the heading text, and
     * writes a cross-reference `</#id>` to a numbered heading as "Section 1.2 - Title". A number follows nesting depth,
     * not the level, so a skipped level repeats no number. Only the headings a section wraps are numbered: headings in a
     * quote, note, footnote or list item, with the class `unnumbered` or above `$minLevel` take no number.
     *
     * @param int $minLevel Top numbered heading level.
     * @param string $label Word before the number in a cross-reference.
     * @param \MarkupCarve\Carve\Extension\CrossReference $crossref
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function headingNumbers(
        int $minLevel = 1,
        string $label = 'Section',
        CrossReference $crossref = CrossReference::NumberTitle,
    ): Bundle {
        $form = CrossReferenceForm::from($crossref->value);
        $transform = new HeadingNumbers(self::NUMBERS, $minLevel, $label, $form, $crossref === CrossReference::NumberTitle);

        return new Bundle([new ExtensionDefinition(self::NUMBERS, '1', documentTransform: $transform)]);
    }

    /**
     * Gives the class `heading-ref` to each reference link a heading resolves (`[Heading][]`, `[text][Heading]`,
     * C2-H-083). The 0.1 `[[Heading]]` spelling is gone: 0.2 adds no delimiter for it (C2-X-013, C2-X-057).
     */
    public static function headingReference(string $cssClass = 'heading-ref'): Bundle
    {
        $classes = array_values(array_filter(explode(' ', $cssClass), static fn (string $c): bool => $c !== ''));

        $transform = new HeadingReference('carve.headingReference', $classes);

        return new Bundle([new ExtensionDefinition('carve.headingReference', '1', documentTransform: $transform)]);
    }

    /**
     * Sets `target` and `rel` on each link and autolink to an `http` or `https` URL.
     *
     * @param string $target `''` removes it.
     * @param string $rel
     * @param bool $nofollow Adds `nofollow` to `rel`.
     * @param array<string> $internalHosts Host names whose links stay as written, compared without case.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An internal host that is no string.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function externalLinks(
        string $target = '_blank',
        string $rel = 'noopener noreferrer',
        bool $nofollow = false,
        array $internalHosts = [],
    ): Bundle {
        if (!array_is_list($internalHosts) || array_filter($internalHosts, 'is_string') !== $internalHosts) {
            throw new CarveOptionError(
                'external_links',
                'External link internal_hosts must be a list of host names.',
                below: '/internal_hosts',
            );
        }
        $hosts = array_fill_keys(array_map('strtolower', $internalHosts), true);
        $rels = array_values(array_filter(preg_split('/\s+/u', $rel) ?: [], static fn (string $p): bool => $p !== ''));
        if ($nofollow && !in_array('nofollow', $rels, true)) {
            $rels[] = 'nofollow';
        }

        $transform = new ExternalLinks($target, $rels, $hosts);

        return new Bundle([new ExtensionDefinition('carve.externalLinks', '1', documentTransform: $transform)]);
    }

    /**
     * Applies a link policy to the render view: a link, autolink or image whose URL the policy refuses is written as
     * its text, and each link that stays gets the `$rel` values. It narrows the core URL policy (C2-H-159), never widens
     * it. A host is read as a browser reads it, and a bare relative path is internal.
     *
     * @param array<string>|null $allowedSchemes Schemes a link may use; null allows every scheme that is not denied.
     * @param array<string> $deniedSchemes
     * @param array<string>|null $allowedDomains Hosts an `http` or `https` link may point to, with their subdomains.
     * @param array<string> $deniedDomains Hosts, with their subdomains, a link may not point to.
     * @param bool $allowExternal Allows links to other hosts than `$baseHost`.
     * @param bool $allowInternal Allows fragments and relative URLs.
     * @param array<string> $rel Values added to the `rel` of each link that stays.
     * @param string|null $baseHost The host of the document, which decides what is internal.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function linkPolicy(
        ?array $allowedSchemes = null,
        array $deniedSchemes = ['javascript', 'vbscript', 'data', 'file'],
        ?array $allowedDomains = null,
        array $deniedDomains = [],
        bool $allowExternal = true,
        bool $allowInternal = true,
        array $rel = [],
        ?string $baseHost = null,
    ): Bundle {
        $policy = new LinkPolicy(
            $allowedSchemes,
            $deniedSchemes,
            $allowedDomains,
            $deniedDomains,
            $allowExternal,
            $allowInternal,
            $baseHost,
        );

        $transform = new LinkPolicyTransform($policy, array_values($rel));

        return new Bundle([new ExtensionDefinition('carve.linkPolicy', '1', documentTransform: $transform)]);
    }

    /**
     * Links bare URLs and email addresses in the text of the render view; angle autolinks `<url>` are core, and this
     * adds no delimiter (C2-X-013). Trailing sentence punctuation and a parenthesis without its partner stay outside the link.
     *
     * @param array<string> $allowedSchemes Schemes linked in bare text; `mailto` also links bare email addresses.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function autolink(array $allowedSchemes = ['https', 'http', 'mailto']): Bundle
    {
        $transform = new Autolinks(LinkPolicy::autolinkPattern($allowedSchemes));

        return new Bundle([new ExtensionDefinition('carve.autolink', '1', documentTransform: $transform)]);
    }

    /**
     * A table of contents of the top-level headings, inserted at the top or bottom of the render view, as `carve.toc`
     * with the list of links as its fallback. Its renderer, which writes it inside a named `<nav>`, is registered
     * through `renderers` (`'carve.toc' => 'standard'`); without that entry the fallback is written and reported
     * (C2-X-052).
     *
     * @param int $minLevel Lowest heading level listed (1-6).
     * @param int $maxLevel Highest heading level listed (1-6).
     * @param \MarkupCarve\Carve\Extension\TocListType $listType
     * @param string $cssClass Class of the `<nav>`.
     * @param \MarkupCarve\Carve\Extension\TocPosition $position
     * @param bool $collapsible Writes a `<details>` disclosure instead of the `<nav>`.
     * @param string $summary Summary of the disclosure.
     * @param bool $open Opens the disclosure.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function tableOfContents(
        int $minLevel = 1,
        int $maxLevel = 6,
        TocListType $listType = TocListType::Ul,
        string $cssClass = 'toc',
        TocPosition $position = TocPosition::Top,
        bool $collapsible = false,
        string $summary = 'Table of Contents',
        bool $open = false,
    ): Bundle {
        return new Bundle([
            Toc::tableOfContents(
                Toc::clamp($minLevel),
                Toc::clamp($maxLevel),
                $listType === TocListType::Ol,
                $cssClass,
                $position === TocPosition::Bottom,
                $collapsible ? ['collapsible' => true, 'summary' => $summary] + ($open ? ['open' => true] : []) : [],
            )->withoutRenderers(),
        ]);
    }

    /**
     * Writes a table of contents at each `toc` directive, claimed as `carve.tocPlacement`; its headings window comes from
     * `{depth=N}` or `{from=X to=Y}`, and like `tableOfContents()` it lists only the headings a section wraps. Without
     * this extension the directive stays the core `<div class="toc">`. Its renderer is registered through `renderers`
     * (`'carve.tocPlacement' => 'standard'`); without that entry the fallback is written and reported (C2-X-052).
     */
    public static function tocPlacement(): Bundle
    {
        return new Bundle([Toc::placement()->withoutRenderers()]);
    }
}
