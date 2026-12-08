<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text as TextOut;
use MarkupCarve\Carve\Lint\Support;

/**
 * Provisional. `:color[value]` (`carve.colorSwatch`) with a swatch chip for a safe CSS color, and the fallback for any
 * other value. Both channels write the same HTML.
 */
final class ColorSwatch
{
    /**
     * @var array<string, true>
     */
    private const NAMED_COLORS = [
        'transparent' => true,
        'currentcolor' => true,
        'aliceblue' => true,
        'antiquewhite' => true,
        'aqua' => true,
        'aquamarine' => true,
        'azure' => true,
        'beige' => true,
        'bisque' => true,
        'black' => true,
        'blanchedalmond' => true,
        'blue' => true,
        'blueviolet' => true,
        'brown' => true,
        'burlywood' => true,
        'cadetblue' => true,
        'chartreuse' => true,
        'chocolate' => true,
        'coral' => true,
        'cornflowerblue' => true,
        'cornsilk' => true,
        'crimson' => true,
        'cyan' => true,
        'darkblue' => true,
        'darkcyan' => true,
        'darkgoldenrod' => true,
        'darkgray' => true,
        'darkgreen' => true,
        'darkgrey' => true,
        'darkkhaki' => true,
        'darkmagenta' => true,
        'darkolivegreen' => true,
        'darkorange' => true,
        'darkorchid' => true,
        'darkred' => true,
        'darksalmon' => true,
        'darkseagreen' => true,
        'darkslateblue' => true,
        'darkslategray' => true,
        'darkslategrey' => true,
        'darkturquoise' => true,
        'darkvioletred' => true,
        'deeppink' => true,
        'deepskyblue' => true,
        'dimgray' => true,
        'dimgrey' => true,
        'dodgerblue' => true,
        'firebrick' => true,
        'floralwhite' => true,
        'forestgreen' => true,
        'fuchsia' => true,
        'gainsboro' => true,
        'ghostwhite' => true,
        'gold' => true,
        'goldenrod' => true,
        'gray' => true,
        'green' => true,
        'greenyellow' => true,
        'grey' => true,
        'honeydew' => true,
        'hotpink' => true,
        'indianred' => true,
        'indigo' => true,
        'ivory' => true,
        'khaki' => true,
        'lavender' => true,
        'lavenderblush' => true,
        'lawngreen' => true,
        'lemonchiffon' => true,
        'lightblue' => true,
        'lightcoral' => true,
        'lightcyan' => true,
        'lightgoldenrodyellow' => true,
        'lightgray' => true,
        'lightgreen' => true,
        'lightgrey' => true,
        'lightpink' => true,
        'lightsalmon' => true,
        'lightseagreen' => true,
        'lightskyblue' => true,
        'lightslategray' => true,
        'lightslategrey' => true,
        'lightsteelblue' => true,
        'lightyellow' => true,
        'lime' => true,
        'limegreen' => true,
        'linen' => true,
        'magenta' => true,
        'maroon' => true,
        'mediumaquamarine' => true,
        'mediumblue' => true,
        'mediumorchid' => true,
        'mediumpurple' => true,
        'mediumseagreen' => true,
        'mediumslateblue' => true,
        'mediumspringgreen' => true,
        'mediumturquoise' => true,
        'mediumvioletred' => true,
        'midnightblue' => true,
        'mintcream' => true,
        'mistyrose' => true,
        'moccasin' => true,
        'navajowhite' => true,
        'navy' => true,
        'oldlace' => true,
        'olive' => true,
        'olivedrab' => true,
        'orange' => true,
        'orangered' => true,
        'orchid' => true,
        'palegoldenrod' => true,
        'palegreen' => true,
        'paleturquoise' => true,
        'palevioletred' => true,
        'papayawhip' => true,
        'peachpuff' => true,
        'peru' => true,
        'pink' => true,
        'plum' => true,
        'powderblue' => true,
        'purple' => true,
        'rebeccapurple' => true,
        'red' => true,
        'rosybrown' => true,
        'royalblue' => true,
        'saddlebrown' => true,
        'salmon' => true,
        'sandybrown' => true,
        'seagreen' => true,
        'seashell' => true,
        'sienna' => true,
        'silver' => true,
        'skyblue' => true,
        'slateblue' => true,
        'slategray' => true,
        'slategrey' => true,
        'snow' => true,
        'springgreen' => true,
        'steelblue' => true,
        'tan' => true,
        'teal' => true,
        'thistle' => true,
        'tomato' => true,
        'turquoise' => true,
        'violet' => true,
        'wheat' => true,
        'white' => true,
        'whitesmoke' => true,
        'yellow' => true,
        'yellowgreen' => true,
    ];

    /**
     * @param string $position `before`, `after` or `none`.
     * @param string $shape `square`, `round` or `ring`.
     * @param bool $tint
     * @param bool $reveal
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(string $position = 'before', string $shape = 'square', bool $tint = false, bool $reveal = false): Bundle
    {
        if (!in_array($position, ['before', 'after', 'none'], true)) {
            throw new InvalidArgumentException('Invalid swatch position');
        }
        if (!in_array($shape, ['square', 'round', 'ring'], true)) {
            throw new InvalidArgumentException('Invalid swatch shape');
        }
        $render = static function (TypedNode $node, RenderHost $host) use ($position, $shape, $tint, $reveal): OutputNode {
            if (!$node instanceof InlineExtension) {
                return new Fragment();
            }
            $value = (new Props($node->props))->string('value') ?? '';
            $attrs = $node->attrs;
            if (self::safeColor($value) === null) {
                // C2-X-035: the fallback of a node with attributes stands in a span that carries them.
                $fallback = $host->inlines($node->fallback ?? []);

                return $attrs === null ? $fallback : new Element('span', $host->attributes($node), [$fallback]);
            }
            $contrast = AuthorAttrs::value($attrs, 'contrast') !== null ? self::contrastText($value) : null;
            if ($contrast !== null) {
                $style = 'background:' . $value . ';color:' . $contrast;
                $label = AuthorAttrs::withDefault(AuthorAttrs::withClass($attrs, 'swatch-label'), 'style', $style);

                return new Element('span', self::written($node, $label, $host), [new TextOut($value)]);
            }

            return self::swatch($node, $value, $position, $shape, $tint, $reveal, $host);
        };

        return new Bundle([
            new ExtensionDefinition(
                'carve.colorSwatch',
                '1',
                ['value'],
                matcher: ['form' => 'inline', 'name' => 'color'],
                transform: new ClosureTransform(self::transform(...)),
                renderer: new ClosureRenderer($render),
                buildTimeRenderer: new ClosureRenderer($render),
            ),
        ]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?InlineExtension
    {
        $core = $claim->typedNode();
        if ($claim->form !== 'inline' || !$core instanceof InlineExtension) {
            return null;
        }
        $children = $core->children;
        // C2-X-074: every `:color[value]` is claimed; a value that is no color writes the fallback.
        $value = self::safeColor(self::textOf($children)) ?? Support::trim(self::textOf($children));
        $props = json_encode(['value' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $slot = array_values(array_filter($children, static fn (object $n): bool => $n instanceof TypedNode));

        return new InlineExtension(
            [],
            'carve.colorSwatch',
            '1',
            new JsonValue($props),
            new NodeSlots(['value' => $slot]),
            $claim->fallbackInlines(),
        );
    }

    /**
     * @param array<object> $nodes
     */
    private static function textOf(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof Text || $node instanceof Code || $node instanceof LiteralInline) {
                $out .= $node->value;
            } elseif ($node instanceof Tag) {
                $out .= '#' . $node->name;
            } elseif (
                $node instanceof Emphasis || $node instanceof Strong || $node instanceof Link || $node instanceof Span
                || $node instanceof Delete || $node instanceof Insert || $node instanceof Highlight || $node instanceof Strike
                || $node instanceof Subscript || $node instanceof Superscript || $node instanceof Underline
                || $node instanceof SmallCaps || $node instanceof InlineFootnote || $node instanceof InlineExtension
            ) {
                $out .= self::textOf($node->children);
            }
        }

        return $out;
    }

    private static function safeColor(string $input): ?string
    {
        $value = Support::trim($input);
        if (strlen($value) > 256) {
            return null;
        }
        if (
            preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) === 1
            || preg_match('~^(?:rgb|rgba|hsl|hsla)\([0-9.,%\s/]*[0-9][0-9.,%\s/]*\)$~', $value) === 1
            || preg_match('/^[a-z]+$/i', $value) === 1 && isset(self::NAMED_COLORS[strtolower($value)])
        ) {
            return $value;
        }

        return null;
    }

    private static function contrastText(string $value): ?string
    {
        $hex = preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value, $m) === 1 ? $m[1] : null;
        $length = $hex === null ? 0 : strlen($hex);
        if ($hex !== null && ($length === 4 || $length === 8) && preg_match('/^0+$/', substr($hex, $length === 4 ? 3 : 6)) === 1) {
            return null;
        }
        $channels = self::channels($value, $hex);
        if ($channels === null) {
            return null;
        }
        $brightness = ($channels[0] * 299 + $channels[1] * 587 + $channels[2] * 114) / 1000;

        return $brightness >= 128 ? '#000' : '#fff';
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function channels(string $value, ?string $hex): ?array
    {
        if ($hex !== null) {
            $digits = strlen($hex) < 5
                ? [str_repeat($hex[0], 2), str_repeat($hex[1], 2), str_repeat($hex[2], 2)]
                : [substr($hex, 0, 2), substr($hex, 2, 2), substr($hex, 4, 2)];

            return [(int)hexdec($digits[0]), (int)hexdec($digits[1]), (int)hexdec($digits[2])];
        }
        if (preg_match('/^rgba?\((.*)\)$/', $value, $m) !== 1) {
            return null;
        }
        $parts = array_slice(preg_split('~[\s,/]+~', trim($m[1])) ?: [], 0, 3);
        if (count($parts) !== 3 || preg_grep('/^\d+$/', $parts) !== $parts) {
            return null;
        }

        return [(int)$parts[0], (int)$parts[1], (int)$parts[2]];
    }

    /**
     * The authored attributes as edited, without the `contrast` flag.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private static function written(InlineExtension $node, ?Attributes $attrs, RenderHost $host): array
    {
        return $host->attributes($node->withAttrs(AuthorAttrs::without($attrs, ['contrast'])));
    }

    private static function swatch(
        InlineExtension $node,
        string $value,
        string $position,
        string $shape,
        bool $tint,
        bool $reveal,
        RenderHost $host,
    ): OutputNode {
        $attrs = $node->attrs;
        $reveal = $reveal && $position !== 'none';
        $chipClass = $shape === 'square' ? 'swatch-chip' : 'swatch-chip swatch-chip-' . $shape;
        $style = $shape === 'ring' ? 'border-color:' . $value : 'background-color:' . $value;
        $chip = new Element('span', [new Attribute('class', $chipClass), new Attribute('style', $style)]);
        $flags = array_filter(['swatch-tint' => $tint, 'swatch-chip-only' => $position === 'none', 'swatch-reveal' => $reveal]);
        $outer = new Attributes($attrs?->id, ['swatch', ...$attrs->classes ?? [], ...array_keys($flags)], $attrs?->keyValues);
        if ($tint) {
            $outer = AuthorAttrs::withDefault($outer, 'style', 'background-color:color-mix(in srgb, ' . $value . ' 12%, transparent)');
        }
        if ($position === 'none') {
            $outer = AuthorAttrs::withDefault($outer, 'title', $value);
        }
        if ($reveal) {
            $outer = AuthorAttrs::withDefault($outer, 'tabindex', '0');
        }
        $visible = $reveal ? new Element('span', [new Attribute('class', 'swatch-val')], [new TextOut($value)]) : new TextOut($value);
        $inner = match ($position) {
            'none' => [$chip],
            'after' => [$visible, new TextOut(' '), $chip],
            default => [$chip, new TextOut(' '), $visible],
        };

        return new Element('span', self::written($node, $outer, $host), $inner);
    }
}
