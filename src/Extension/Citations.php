<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text as OutputText;
use MarkupCarve\Carve\Extension\View\CitationEntry;
use MarkupCarve\Carve\Extension\View\CitationsTransform;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use function in_array;

/**
 * `:cite[key]` (`carve.cite`, C2-X-058) resolved against the entries of a `bibliography` or `references`
 * directive and an optional CSL-JSON pool, with a generated list of the cited entries (`carve.references`).
 *
 * @phpstan-type CslValue scalar|null|array<array-key, CslValue>
 * @phpstan-type CslItem array<string, CslValue>
 */
final class Citations
{
    /**
     * @var string
     */
    public const CITE = 'carve.cite';

    /**
     * @var string
     */
    public const REFERENCES = 'carve.references';

    /**
     * @var string
     */
    private const AUTHOR_DATE = CitationEntry::AUTHOR_DATE;

    /**
     * The attributes the citation reads as its own options; they are not written on the element.
     *
     * @var array<string>
     */
    private const OWN = ['locator', 'prefix', 'suffix', 'mode'];

    /**
     * @param \MarkupCarve\Carve\Extension\CitationMode $mode
     * @param array<CslItem>|null $bibliography An external CSL-JSON pool, decoded: one item per entry, keyed by its
     *   CSL-JSON field names (`id`, `author`, `issued`, `title`). Keys resolve against the document's
     *   entries first, then this pool. When it is given, even empty, each use gets an id and each listed entry
     *   back-links to its uses. The extension reads no file.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(CitationMode $mode = CitationMode::Numbered, ?array $bibliography = null): Bundle
    {
        $mode = $mode->value;
        $render = new ClosureRenderer(static fn (TypedNode $node, RenderHost $host): OutputNode => self::render($node, $host, $mode));

        return new Bundle(
            [
                self::citeDefinition()->withRenderer($render)->withBuildTimeRenderer($render),
                Apparatus::directiveDefinition(self::REFERENCES, Apparatus::body(...)),
            ],
            [
                new DocumentTransform('citations', new CitationsTransform($mode, $bibliography)),
            ],
        );
    }

    /**
     * C2-X-058: the standard renderer as `renderers` names it, with the transform on the cite definition so a render
     * without `renderWithDocumentTransforms()` runs it.
     *
     * @internal
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public static function standardDefinitions(CitationMode $mode): array
    {
        $mode = $mode->value;
        $render = new ClosureRenderer(static fn (TypedNode $node, RenderHost $host): OutputNode => self::render($node, $host, $mode));
        $cite = self::citeDefinition();

        return [
            new ExtensionDefinition(
                $cite->name,
                $cite->version,
                matcher: $cite->matcher,
                transform: $cite->transform,
                renderer: $render,
                buildTimeRenderer: $render,
                documentTransform: new CitationsTransform($mode, null),
            ),
            Apparatus::directiveDefinition(self::REFERENCES, Apparatus::body(...)),
        ];
    }

    /**
     * C2-X-058: the registered `cite` matcher. Without the transform each citation keeps its core-text fallback.
     */
    public static function citeDefinition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            self::CITE,
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'cite'),
            transform: new ClosureTransform(self::claim(...)),
        );
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function claim(Claim $claim): ?InlineExtension
    {
        $core = $claim->typedNode();
        if ($claim->form !== InlineExtensionForm::Inline || !$core instanceof InlineExtension) {
            return null;
        }
        $text = (new TypedPlainText(false, null))->of($core->children);
        $keys = self::keys($text);
        if ($keys === []) {
            return null;
        }

        return new InlineExtension(
            children: [],
            name: self::CITE,
            version: '1',
            props: new JsonValue(json_encode(['keys' => $keys], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            fallback: [new Text($text)],
        );
    }

    /**
     * @return array<string>
     */
    private static function keys(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $text)), static fn (string $key): bool => $key !== ''));
    }

    private static function render(TypedNode $node, RenderHost $host, string $mode): OutputNode
    {
        if (!$node instanceof InlineExtension) {
            return $host->inlines((new ContentKinds(self::fallbackOf($node)))->inlines());
        }
        $refs = (new Props($node->props))->citationRefs();
        if ($refs === null) {
            return $host->inlines($node->fallback ?? []);
        }
        $attrs = $node->attrs;
        $text = self::citationText($attrs, $refs, $mode);
        $integral = Apparatus::attributeOf($attrs, 'mode') === 'author-in-text';
        $own = $attrs !== null && ($attrs->id !== null || $attrs->classes !== null
            || array_filter($attrs->keyValues ?? [], static fn (array $p): bool => !in_array($p[0], self::OWN, true)) !== []);
        // As in 0.1 the citation stands bare unless it is integral or carries attributes of its own.
        if (!$integral && !$own) {
            return $text;
        }

        $drop = static fn (string $key): bool => in_array($key, self::OWN, true);
        $attributes = Apparatus::inlineAttributes($node, $host, 'citation', $drop);
        if ($integral) {
            $attributes[] = new Attribute('data-cite-mode', 'integral');
        }

        return new Element('span', $attributes, [$text]);
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent>
     */
    private static function fallbackOf(TypedNode $node): array
    {
        return $node instanceof InlineExtension || $node instanceof BlockExtension ? $node->fallback ?? [] : [];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<\MarkupCarve\Carve\Extension\CitationRef> $refs
     * @param string $mode
     *
     * @return \MarkupCarve\Carve\Extension\Output\Fragment
     */
    private static function citationText(?Attributes $attrs, array $refs, string $mode): Fragment
    {
        $prefix = Apparatus::attributeOf($attrs, 'prefix');
        $locator = Apparatus::attributeOf($attrs, 'locator');
        $suffix = Apparatus::attributeOf($attrs, 'suffix');
        $authorDate = $mode === self::AUTHOR_DATE;
        $children = [new OutputText(($authorDate ? '(' : '[') . ($prefix === null ? '' : $prefix . ' '))];
        foreach (array_values($refs) as $at => $ref) {
            if ($at > 0) {
                $children[] = new OutputText($authorDate ? '; ' : ', ');
            }
            $link = $ref->id !== null ? [new Attribute('id', $ref->id)] : [];
            $link[] = new Attribute('href', $ref->href);
            $link[] = new Attribute('data-cite-key', $ref->key);
            $children[] = new Element('a', $link, [new OutputText($ref->label)]);
        }
        $children[] = new OutputText(($locator === null ? '' : ', ' . $locator) . ($suffix === null ? '' : ' ' . $suffix)
            . ($authorDate ? ')' : ']'));

        return new Fragment($children);
    }
}
