<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use DOMDocument;
use DOMElement;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Node;
use RuntimeException;

/**
 * C2-X-059 and C2-X-060: claim an image fence and sanitize its SVG when rendering.
 */
final class ImgFence
{
    public static function bundle(): Bundle
    {
        return new Bundle(array_map(
            static fn (string $language): ExtensionDefinition => self::definition($language)
                ->withRenderer(new ClosureRenderer(self::render(...)))->withBuildTimeRenderer(new ClosureRenderer(self::render(...))),
            ['img', 'image'],
        ));
    }

    /**
     * @var string
     */
    private const SVG_NS = 'http://www.w3.org/2000/svg';

    /**
     * @var int
     */
    private const MAX_URL_BYTES = 8388608;

    /**
     * @var array<string, true>
     */
    private const ELEMENTS = [
        'svg' => true,
        'g' => true,
        'rect' => true,
        'circle' => true,
        'ellipse' => true,
        'line' => true,
        'polyline' => true,
        'polygon' => true,
        'path' => true,
        'text' => true,
        'tspan' => true,
        'title' => true,
        'desc' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const ATTRIBUTES = [
        'width' => true,
        'height' => true,
        'viewBox' => true,
        'x' => true,
        'y' => true,
        'x1' => true,
        'y1' => true,
        'x2' => true,
        'y2' => true,
        'cx' => true,
        'cy' => true,
        'r' => true,
        'rx' => true,
        'ry' => true,
        'd' => true,
        'points' => true,
        'fill' => true,
        'stroke' => true,
        'stroke-width' => true,
        'opacity' => true,
        'transform' => true,
    ];

    public static function definition(string $language): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'carve.imgFence.' . $language,
            '1',
            matcher: ['form' => 'fence', 'name' => $language],
            transform: new EngineTransform(self::transform(...)),
        );
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?Node
    {
        $source = $claim->engineNode->f['value'] ?? null;
        if (!is_string($source)) {
            return null;
        }
        $node = new Node('block_extension', []);
        $node->f['name'] = 'carve.imgFence.' . $claim->name;
        $node->f['version'] = '1';
        $node->f['props'] = ['language' => $claim->name];
        $node->f['payload'] = [['format' => 'image/svg+xml', 'value' => $source]];
        $node->f['fallback'] = [FencedRender::bareFallback($claim->engineNode)];

        return $node;
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @throws \RuntimeException
     */
    public static function render(TypedNode $node, RenderHost $host): string
    {
        $first = $node instanceof BlockExtension ? $node->payload[0] ?? null : null;
        $payload = $first === null ? null : json_decode($first->value->json, false, 512, JSON_THROW_ON_ERROR);
        $svg = is_string($payload) ? self::sanitize($payload) : null;
        if (!$node instanceof BlockExtension || $svg === null) {
            throw new RuntimeException('the SVG is not a single well-formed safe image');
        }

        // C2-X-059, C2-H-010, C2-H-013: the authored `alt` is the alt; `src` and `alt` replace authored keys.
        $alt = '';
        $kept = [];
        foreach ($node->attrs->keyValues ?? [] as $pair) {
            $key = strtolower($pair[0]);
            if ($key === 'alt') {
                $alt = $pair[1];
            } elseif ($key !== 'src') {
                $kept[] = $pair;
            }
        }
        $copy = $node->withAttrs(AuthorAttrs::withPairs($node->attrs, $kept));

        return '<img src="data:image/svg+xml,' . rawurlencode($svg) . '" alt="' . RenderHost::escapeAttribute($alt) . '"'
            . $host->attributes($copy, element: 'img') . '>';
    }

    /**
     * Return only a small SVG tree made of inert, explicitly allowed elements and attributes.
     */
    private static function sanitize(string $source): ?string
    {
        if (strlen($source) > self::MAX_URL_BYTES || str_contains(strtoupper($source), '<!DOCTYPE')) {
            return null;
        }
        if (!class_exists(DOMDocument::class)) {
            return null;
        }
        $prior = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            if (!$document->loadXML($source, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prior);
        }
        $root = $document->documentElement;
        if ($root === null || $root->localName !== 'svg' || !in_array($root->namespaceURI, [null, '', self::SVG_NS], true)) {
            return null;
        }
        self::clean($root);
        $root->setAttribute('xmlns', self::SVG_NS);
        $svg = $document->saveXML($root);
        if (!is_string($svg)) {
            return null;
        }
        // libxml's DOM API exposes namespace declarations inconsistently across PHP versions. The tokenizer applies
        // the namespace value rule to the serialized, already reduced tree on every supported runtime.
        $sanitized = SvgSanitizer::sanitize($svg);

        return $sanitized['ok'] && strlen(rawurlencode($sanitized['svg'])) <= self::MAX_URL_BYTES
            ? $sanitized['svg'] : null;
    }

    private static function clean(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if ($attribute->name === 'xmlns' && $element->localName === 'svg') {
                continue;
            }
            if (
                (!isset(self::ATTRIBUTES[$attribute->name])
                    && !str_starts_with($attribute->name, 'aria-')
                    && !str_starts_with($attribute->name, 'data-')) || $attribute->namespaceURI !== null
                || preg_match('/(?:url\s*\(|(?:https?|data|javascript):)/i', $attribute->value) === 1
            ) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if (!isset(self::ELEMENTS[$child->localName]) || !in_array($child->namespaceURI, [null, '', self::SVG_NS], true)) {
                    $element->removeChild($child);

                    continue;
                }
                self::clean($child);

                continue;
            }
            if ($child->nodeType !== XML_TEXT_NODE || trim($child->textContent ?? '') === '') {
                $element->removeChild($child);
            }
        }
    }
}
