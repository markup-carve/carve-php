<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\View\CodeCalloutsTransform;
use MarkupCarve\Carve\Extension\View\GlossaryTransform;
use MarkupCarve\Carve\Extension\View\IndexTransform;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Option\RenderMode;

/**
 * The named standard matchers in the 0.2 extension catalog.
 *
 * @internal
 */
final class Standard
{
    /**
     * @var string
     */
    private const FENCED = 'carve.fencedRender.';

    /**
     * @var array<string, string>
     */
    private const DEFINITION_METHODS = [
        'carve.tabs' => 'tabsDefinitions',
        'carve.tab' => 'tabDefinitions',
        'carve.wiki' => 'wikiDefinitions',
        'carve.cite' => 'citeDefinitions',
        'carve.codeGroup' => 'codeGroupDefinitions',
        'carve.details' => 'detailsDefinitions',
        'carve.mathBlock' => 'mathBlockDefinitions',
        // C2-X-064: either name registers both spoiler halves.
        'carve.spoiler' => 'spoilerDefinitions',
        'carve.spoilerBlock' => 'spoilerDefinitions',
        'carve.imgFence.img' => 'imgDefinitions',
        'carve.imgFence.image' => 'imageDefinitions',
        'carve.colorSwatch' => 'colorSwatchDefinitions',
        'carve.listTable' => 'listTableDefinitions',
        'carve.term' => 'termDefinitions',
        // C2-X-072: the glossary and the index register their inline matcher with them.
        'carve.glossary' => 'glossaryDefinitions',
        'carve.indexTerm' => 'indexTermDefinitions',
        'carve.index' => 'indexDefinitions',
        'carve.codeCallouts' => 'codeCalloutsDefinitions',
        'carve.tabNormalize' => 'tabNormalizeDefinitions',
        'carve.autolink' => 'autolinkDefinitions',
        'carve.externalLinks' => 'externalLinksDefinitions',
        'carve.headingNumbers' => 'headingNumbersDefinitions',
        'carve.headingPermalinks' => 'headingPermalinksDefinitions',
        'carve.headingReference' => 'headingReferenceDefinitions',
        'carve.semanticSpan' => 'semanticSpanDefinitions',
        'carve.smartQuotes' => 'smartQuotesDefinitions',
        'carve.toc' => 'tocDefinitions',
        'carve.tocPlacement' => 'tocPlacementDefinitions',
    ];

    /**
     * @var array<string, string>
     */
    private const RENDERER_BUNDLES = [
        'carve.imgFence.img' => 'imgFenceBundle',
        'carve.imgFence.image' => 'imgFenceBundle',
        'carve.codeGroup' => 'codeGroupBundle',
        'carve.details' => 'detailsBundle',
        'carve.spoiler' => 'spoilerBundle',
        'carve.spoilerBlock' => 'spoilerBundle',
        'carve.codeCallouts.code' => 'codeCalloutsBundle',
        'carve.codeCallouts.list' => 'codeCalloutsBundle',
        'carve.colorSwatch' => 'colorSwatchBundle',
        'carve.listTable' => 'listTableBundle',
        'carve.term' => 'glossaryBundle',
        'carve.glossary' => 'glossaryBundle',
        'carve.indexTerm' => 'indexTermsBundle',
        'carve.index' => 'indexTermsBundle',
        'carve.toc' => 'tocBundle',
        'carve.tocPlacement' => 'tocPlacementBundle',
        'carve.mathBlock' => 'mathBlockBundle',
        'carve.wiki' => 'wikiBundle',
    ];

    /**
     * Definitions and renderer bundles hold readonly objects only, so one built list serves every call: options
     * conversion asks for them several times per extension (carve-php#7242).
     *
     * @var array{definitions: array<string, array<\MarkupCarve\Carve\Extension\ExtensionDefinition>>,
     *     bundles: array<string, \MarkupCarve\Carve\Extension\Bundle>}
     */
    private static array $built = ['definitions' => [], 'bundles' => []];

    /**
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>|null
     */
    public static function definitions(string $name): ?array
    {
        if (isset(self::$built['definitions'][$name])) {
            return self::$built['definitions'][$name];
        }
        $method = self::DEFINITION_METHODS[$name] ?? null;

        /** @var array<\MarkupCarve\Carve\Extension\ExtensionDefinition>|null $definitions */
        $definitions = match (true) {
            $method !== null => self::{$method}($name),
            $name === TableChart::NAME, str_starts_with($name, self::FENCED) => self::bundled($name),
            default => null,
        };
        if ($definitions !== null) {
            self::$built['definitions'][$name] = $definitions;
        }

        return $definitions;
    }

    /**
     * @phpstan-return array<mixed>
     */
    private static function tabsDefinitions(string $name): array
    {
        return Tabs::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function tabDefinitions(string $name): array
    {
        return [Tabs::bundle()->withoutRenderers()->definitions()[0]];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function wikiDefinitions(string $name): array
    {
        return [
            new ExtensionDefinition(
                'carve.wiki',
                '1',
                matcher: new Matcher(InlineExtensionForm::Inline, 'wiki'),
                transform: new ClosureTransform(self::inline(...)),
            ),
        ];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function citeDefinitions(string $name): array
    {
        return [Citations::citeDefinition()];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function codeGroupDefinitions(string $name): array
    {
        return CodeGroup::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function detailsDefinitions(string $name): array
    {
        return Details::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function mathBlockDefinitions(string $name): array
    {
        return MathBlock::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function spoilerDefinitions(string $name): array
    {
        return Spoiler::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function imgDefinitions(string $name): array
    {
        return [ImgFence::definition('img')];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function imageDefinitions(string $name): array
    {
        return [ImgFence::definition('image')];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function colorSwatchDefinitions(string $name): array
    {
        return ColorSwatch::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function listTableDefinitions(string $name): array
    {
        return ListTable::bundle()->withoutRenderers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function termDefinitions(string $name): array
    {
        return [Glossary::termDefinition()->withoutRenderers()];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function glossaryDefinitions(string $name): array
    {
        return [
            Glossary::termDefinition()->withoutRenderers(),
            new ExtensionDefinition(
                Glossary::GLOSSARY,
                '1',
                ['body'],
                documentTransform: new GlossaryTransform(),
            ),
        ];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function indexTermDefinitions(string $name): array
    {
        return [IndexTerms::markerDefinition()->withoutRenderers()];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function indexDefinitions(string $name): array
    {
        return [
            IndexTerms::markerDefinition()->withoutRenderers(),
            new ExtensionDefinition(
                IndexTerms::INDEX,
                '1',
                ['body'],
                documentTransform: new IndexTransform('Back to'),
            ),
        ];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function codeCalloutsDefinitions(string $name): array
    {
        return [
            ...CodeCallouts::bundle()->withoutRenderers()->definitions(),
            new ExtensionDefinition($name, '1', documentTransform: new CodeCalloutsTransform()),
        ];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function tabNormalizeDefinitions(string $name): array
    {
        return [
            new ExtensionDefinition($name, '1', documentTransform: Transforms::tabNormalize()->transforms()[0]->transform),
        ];
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function autolinkDefinitions(string $name): array
    {
        return Navigation::autolink()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function externalLinksDefinitions(string $name): array
    {
        return Navigation::externalLinks()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function headingNumbersDefinitions(string $name): array
    {
        return Navigation::headingNumbers()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function headingPermalinksDefinitions(string $name): array
    {
        return Navigation::headingPermalinks()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function headingReferenceDefinitions(string $name): array
    {
        return Navigation::headingReference()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function semanticSpanDefinitions(string $name): array
    {
        return SemanticSpan::bundle()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function smartQuotesDefinitions(string $name): array
    {
        return SmartQuotes::bundle()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function tocDefinitions(string $name): array
    {
        return Navigation::tableOfContents()->definitions();
    }

    /**
     * @phpstan-return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private static function tocPlacementDefinitions(string $name): array
    {
        return Navigation::tocPlacement()->definitions();
    }

    /**
     * The one row of a bundle, as each diagram fence language is one (C2-X-071).
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>|null
     */
    private static function bundled(string $name): ?array
    {
        foreach (self::rendererBundle($name, '')?->definitions() ?? [] as $definition) {
            if ($definition->name === $name) {
                return [$definition->withoutRenderers()];
            }
        }

        return null;
    }

    public static function renderer(string $name, RenderMode $mode, string $tabsMode = 'css'): ?NodeRenderer
    {
        if ($name === 'carve.tabs') {
            return new TabsRenderer($mode === RenderMode::Static ? TabsView::Static
                : ($tabsMode === TabsMode::Aria->value ? TabsView::Aria : TabsView::Css));
        }
        foreach (self::rendererBundle($name, $tabsMode)?->definitions() ?? [] as $definition) {
            if ($definition->name === $name) {
                return $mode === RenderMode::Static ? $definition->buildTimeRenderer : $definition->renderer;
            }
        }

        return null;
    }

    /**
     * The row whose renderer choice a node without a row of its own follows, as `carve.codeCallouts` for
     * `carve.codeCallouts.code` (C2-X-072).
     */
    public static function row(string $name): ?string
    {
        $dot = strrpos($name, '.');
        if (self::definitions($name) !== null || $dot === false) {
            return null;
        }
        $row = substr($name, 0, $dot);

        return self::definitions($row) !== null ? $row : null;
    }

    /**
     * Whether `'standard'` names a renderer for the row: its own, or that of a node it registers.
     */
    public static function rendered(string $name): bool
    {
        if (self::renderer($name, RenderMode::Interactive) !== null) {
            return true;
        }
        foreach (self::definitions($name) ?? [] as $definition) {
            if (self::renderer($definition->name, RenderMode::Interactive) !== null) {
                return true;
            }
        }

        return false;
    }

    private static function rendererBundle(string $name, string $standardMode): ?Bundle
    {
        $method = self::RENDERER_BUNDLES[$name] ?? null;
        if ($method !== null) {
            return self::$built['bundles'][$method . "\0" . $standardMode] ??= self::{$method}($standardMode);
        }

        if ($name === TableChart::NAME) {
            return self::$built['bundles'][$name] ??= TableChart::bundle();
        }

        return str_starts_with($name, self::FENCED) ? self::$built['bundles'][self::FENCED] ??= FencedRender::presets() : null;
    }

    private static function imgFenceBundle(string $mode): Bundle
    {
        return ImgFence::bundle();
    }

    private static function codeGroupBundle(string $mode): Bundle
    {
        return CodeGroup::bundle(TabsMode::tryFrom($mode) ?? TabsMode::Css);
    }

    private static function detailsBundle(string $mode): Bundle
    {
        return Details::bundle();
    }

    private static function spoilerBundle(string $mode): Bundle
    {
        return Spoiler::bundle();
    }

    private static function codeCalloutsBundle(string $mode): Bundle
    {
        return CodeCallouts::bundle();
    }

    private static function colorSwatchBundle(string $mode): Bundle
    {
        return ColorSwatch::bundle();
    }

    private static function listTableBundle(string $mode): Bundle
    {
        return ListTable::bundle();
    }

    private static function glossaryBundle(string $mode): Bundle
    {
        return Glossary::bundle();
    }

    private static function indexTermsBundle(string $mode): Bundle
    {
        return IndexTerms::bundle();
    }

    private static function tocBundle(string $mode): Bundle
    {
        return new Bundle([
            Toc::tableOfContents(minLevel: 1, maxLevel: 6, ordered: false, cssClass: 'toc', bottom: false, props: []),
        ]);
    }

    private static function tocPlacementBundle(string $mode): Bundle
    {
        return new Bundle([Toc::placement()]);
    }

    private static function mathBlockBundle(string $mode): Bundle
    {
        return MathBlock::bundle();
    }

    private static function wikiBundle(string $mode): Bundle
    {
        return Wikilinks::bundle();
    }

    /**
     * C2-X-057: the plain text of the parsed content is the inline fallback.
     */
    public static function inline(Claim $claim): ?InlineExtension
    {
        $core = $claim->typedNode();
        if (!$core instanceof InlineExtension) {
            return null;
        }
        $quotes = $claim->quotes;
        $glyphs = $quotes === null ? null : [
            $quotes->openDouble,
            $quotes->closeDouble,
            $quotes->openSingle,
            $quotes->closeSingle,
            $claim->apostrophe ?? Tables::SMART_GLYPHS['apostrophe'],
        ];
        $plain = (new TypedPlainText(false, $glyphs))->of($core->children);
        $bar = $claim->name === 'wiki' ? strpos($plain, '|') : false;
        $target = $bar === false ? $plain : substr($plain, 0, $bar);

        return new InlineExtension(
            children: [],
            name: 'carve.' . $claim->name,
            version: '1',
            props: new JsonValue(json_encode(['target' => $target], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            fallback: [new Text($bar === false ? $plain : substr($plain, $bar + 1))],
        );
    }
}
