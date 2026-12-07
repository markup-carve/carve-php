<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Options;

/**
 * Link, image and reference carrier assembly for one HTML import.
 *
 * @internal
 */
final class LinkCarriers
{
    /**
     * @var array<string>
     */
    private const LINK_FORMS = ['data-carve-ref', 'data-carve-autolink', 'data-carve-xref'];

    private ?Options $policy = null;

    public function __construct(private ImportContext $context)
    {
    }

    /**
     * C2-H-185: a reference, an autolink and a cross-reference exclude each other.
     *
     * @return array<string>
     */
    public static function linkForms(HtmlNode $node): array
    {
        return array_values(array_filter(self::LINK_FORMS, static fn (string $name): bool => $node->has($name)));
    }

    /**
     * C2-M-051: a destination is tested with the default deny list.
     */
    private function safe(HtmlNode $node, ?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $this->policy ??= Options::from([]);
        if (UrlPolicy::passes($url, $this->policy)) {
            return Destinations::spelled($url);
        }
        $this->context->report($node, 'import-destination-denied', 'Denied URL scheme in ' . $node->name);

        return null;
    }

    /**
     * C2-H-186: the key and form of a reference; a malformed or contradicted carrier is not read.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>>|string|null $label
     *
     * @return \MarkupCarve\Carve\Import\ReferenceCarrier|null
     */
    private function reference(HtmlNode $node, array|string|null $label): ?ReferenceCarrier
    {
        $key = $node->attr('data-carve-ref');
        $collapsed = $node->has('data-carve-ref-collapsed');
        $shortcut = $node->has('data-carve-ref-shortcut');
        if ($key === null && !$collapsed && !$shortcut) {
            return null;
        }
        $fault = $this->referenceFault($node, $key, $collapsed);
        if ($fault !== null || $key === null) {
            if ($fault !== null) {
                $this->context->ignoredCarrier($node, $fault[0], $fault[1]);
            }

            return null;
        }
        if ($collapsed && $shortcut) {
            $this->context->ignoredCarrier($node, 'data-carve-ref-collapsed', 'a reference has one form');
            $this->context->ignoredCarrier($node, 'data-carve-ref-shortcut', 'a reference has one form');
        }
        $form = match (true) {
            $collapsed && !$shortcut => ReferenceForm::Collapsed,
            $shortcut && !$collapsed => ReferenceForm::Shortcut,
            default => ReferenceForm::Full,
        };

        return new ReferenceCarrier($key, $this->spelledForm($node, $form, $label));
    }

    /**
     * Why the reference carriers of an element are not read; null when they are well formed.
     *
     * @return array{string, string}|null
     */
    private function referenceFault(HtmlNode $node, ?string $key, bool $collapsed): ?array
    {
        return match (true) {
            $key === null => [$collapsed ? 'data-carve-ref-collapsed' : 'data-carve-ref-shortcut', 'there is no reference key'],
            $key === '' || Chars::fold($key) !== $key => ['data-carve-ref', 'the key is not folded'],
            count(self::linkForms($node)) > 1 => ['data-carve-ref', 'the link has one form'],
            ReferenceKeys::unspelled($node, $key) => ['data-carve-ref', ReferenceKeys::UNSPELLABLE],
            $this->definesNothing($node, $key) => ['data-carve-ref', 'a definition needs a destination'],
            default => null,
        };
    }

    /**
     * C2-B-083: the first element of a key gives its definition (C2-H-191), and no definition has an empty destination.
     */
    private function definesNothing(HtmlNode $node, string $key): bool
    {
        $url = $node->attr($node->name === 'img' ? 'src' : 'href');

        return $url !== null && !isset($this->context->definitions[$key]) && Destinations::spelled($url) === '';
    }

    /**
     * C2-H-186: the form carrier of a reference whose text has no spelling as its label is ignored.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ReferenceForm $form
     * @param array<array<string, mixed>>|string|null $label
     */
    private function spelledForm(HtmlNode $node, ReferenceForm $form, array|string|null $label): ReferenceForm
    {
        if ($form === ReferenceForm::Full || !self::blankLabel($label)) {
            return $form;
        }
        $this->context->ignoredCarrier($node, 'data-carve-ref-' . $form->value, 'an empty text spells no ' . $form->value . ' reference');

        return ReferenceForm::Full;
    }

    /**
     * C2-I-072, C2-I-079: a text that folds to an empty key spells no collapsed or shortcut label.
     *
     * @param array<array<string, mixed>>|string|null $label
     */
    private static function blankLabel(array|string|null $label): bool
    {
        if (!is_array($label)) {
            return strspn($label ?? '', " \t\n") === strlen($label ?? '');
        }
        foreach ($label as $child) {
            $type = $child['type'] ?? null;
            if ($type === 'soft_break') {
                continue;
            }
            $value = $child['value'] ?? null;
            if ($type !== 'text' || !is_string($value) || strspn($value, " \t\n") !== strlen($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-H-191, C2-H-192: the first reference of each key gives its definition back.
     */
    private function define(string $key, ?string $href, HtmlNode $node): void
    {
        if ($href === null || isset($this->context->definitions[$key])) {
            return;
        }
        if ($node->name === 'a' && str_starts_with($href, '#')) {
            $this->context->anchorKeys[$key] = true;
        }
        $definition = ['type' => 'link_reference_definition', 'key' => $key, 'namespace' => 'link', 'href' => $href];
        $tooltip = Destinations::title($node, $this->context);
        if ($tooltip !== null) {
            $definition['tooltip'] = $tooltip;
        }
        $this->context->definitions[$key] = $definition + $this->context->referenceAttrs->definition($key);
    }

    /**
     * C2-H-192: a later element of a key resolves through the definition, so its own destination is not read.
     *
     * @param array<string, mixed> $out
     * @param string $key
     * @param string $field
     *
     * @return array<string, mixed>
     */
    private function resolved(array $out, string $key, string $field): array
    {
        if (isset($out[$field])) {
            $definition = $this->context->definitions[$key];
            $out[$field] = J::str($definition, 'href');
            if ($this->context->referenceTooltips && isset($definition['tooltip'])) {
                $out['tooltip'] = $definition['tooltip'];
            }
        }

        return $out;
    }

    /**
     * C2-M-050: `<a>` with an `href` is a link; without one, or with a denied one, it is its content (C2-W-011).
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    public function link(HtmlNode $node, array $children): array
    {
        $href = $this->safe($node, $node->attr('href'));
        $ref = $this->reference($node, $children);
        // C2-M-051: a link that falls back to a span keeps its `title` as an attribute of the span.
        $span = $href === null && $ref === null;
        [$own, $given] = $this->context->referenceAttrs->split($node, $ref->key ?? null, $span ? ['href'] : ['href', 'title']);
        if ($span) {
            return self::spanOf($own, $children);
        }
        $out = ['type' => 'link', 'children' => $children];
        if ($href !== null) {
            // C2-H-198: a heading id can hold whitespace, so `#ID` stays as written until the lookup of its key.
            $out['href'] = $ref !== null && str_starts_with((string)$node->attr('href'), '#') ? (string)$node->attr('href') : $href;
        }
        if ($ref !== null) {
            $this->define($ref->key, $out['href'] ?? null, $node);
            $out = $this->resolved($out, $ref->key, 'href') + ['key' => $ref->key, 'namespace' => 'link', 'refForm' => $ref->form->value];
        } elseif ($node->attr('title') !== null) {
            $out['tooltip'] = Destinations::title($node, $this->context);
        }

        return [$this->formed($out + $own + $this->context->referenceAttrs->tag($given), $node)];
    }

    /**
     * C2-M-050: `<img>` is an image; one whose `src` fails is its alternative text.
     *
     * @return array<array<string, mixed>>
     */
    public function image(HtmlNode $node): array
    {
        $src = $this->safe($node, $node->attr('src'));
        $long = $this->safe($node, $node->attr('longdesc'));
        $ref = $this->reference($node, $node->attr('alt'));
        [$own, $given] = $this->context->referenceAttrs->split($node, $ref->key ?? null, ['src', 'alt', 'title', 'longdesc']);
        // C2-M-050: an absent `src` keeps the image; only a denied one falls back to its alt text (C2-M-051).
        if ($node->attr('src') !== null && $src === null && $ref === null) {
            return self::deniedImage($node, $long !== null, $this->context);
        }
        $out = ['type' => 'image'];
        if ($src !== null) {
            $out['src'] = $src;
        }
        // C2-A-115: an empty alt is decorative, a missing one leaves the alt text unknown.
        $alt = $node->attr('alt');
        if ($alt === '') {
            $out['decorative'] = true;
        } elseif ($alt !== null) {
            $out['alt'] = Whitespace::altLines($alt, $node, $this->context);
        }
        if ($ref !== null) {
            $this->define($ref->key, $src, $node);
            $out = $this->resolved($out, $ref->key, 'src') + ['key' => $ref->key, 'namespace' => 'link', 'refForm' => $ref->form->value];
        } elseif ($node->attr('title') !== null) {
            $out['tooltip'] = Destinations::title($node, $this->context);
        }
        if ($long !== null) {
            $link = ['type' => 'link', 'href' => $long, 'children' => [['type' => 'text', 'value' => $long]]];
            $out['longDescription'] = [['type' => 'paragraph', 'children' => [$link]]];
        }

        return [$this->formed($out + $own + $this->context->referenceAttrs->tag($given), $node)];
    }

    /**
     * C2-M-051: the alternative text of a denied image; its span keeps the `title` and an allowed `longdesc`.
     *
     * @return array<array<string, mixed>>
     */
    public static function deniedImage(HtmlNode $node, bool $longAllowed, ImportContext $context): array
    {
        $alt = $node->attr('alt');
        // C2-M-015: fallback alt text is inline text, so its line feeds are soft breaks.
        $children = $alt === null || $alt === '' ? [] : Whitespace::soft($alt, $node);
        $carried = Attrs::of($node, $context, $longAllowed ? ['src', 'alt'] : ['src', 'alt', 'longdesc']);
        if ($carried !== []) {
            $children = Whitespace::breaks($children, $node, $context);
            $carried[Breaks::FALLBACK] = true;
            $context->breakSources = true;
        } else {
            $node->deniedImage = true;
        }

        return self::spanOf($carried, $children);
    }

    /**
     * The temporary id survives array copies until the completed tree is checked; it is removed before tree reading.
     *
     * @param array<string, mixed> $out
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<string, mixed>
     */
    private function formed(array $out, HtmlNode $node): array
    {
        $form = $out['refForm'] ?? null;
        if ($form === null || ($form === 'full' && !ReferenceKeys::undefinable(J::str($out, 'key')))) {
            return $out;
        }
        $id = count($this->context->referenceForms);
        $this->context->referenceForms[$id] = $node;
        $out['_referenceFormCarrier'] = $id;

        return $out;
    }

    /**
     * The span keeps the attributes, the language and the direction of the link or image it stands for.
     *
     * @param array<string, mixed> $carried
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    public static function spanOf(array $carried, array $children): array
    {
        return $carried === [] ? $children : [['type' => 'span', 'children' => $children] + $carried];
    }
}
