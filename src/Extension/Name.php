<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\OptionErrorReason;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * The configuration names of the extensions a host can switch on, as the framework adapters accept them.
 *
 * Options use snake_case and bind by name to the factory's camelCase parameter: `css_class` is `$cssClass`.
 *
 * @phpstan-type OptionValue scalar|null|array<array-key, OptionValue>
 */
enum Name: string
{
    /**
     * The factory behind each name that takes its options by parameter name.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const FACTORIES = [
        'abc' => [FencedRender::class, 'abc'],
        'autolink' => [Navigation::class, 'autolink'],
        'chart' => [FencedRender::class, 'chart'],
        'citations' => [Citations::class, 'bundle'],
        'code_callouts' => [CodeCallouts::class, 'bundle'],
        'code_group' => [CodeGroup::class, 'bundle'],
        'color_swatch' => [ColorSwatch::class, 'bundle'],
        'd2' => [FencedRender::class, 'd2'],
        'details' => [Details::class, 'bundle'],
        'external_links' => [Navigation::class, 'externalLinks'],
        'fenced_render' => [FencedRender::class, 'bundle'],
        'glossary' => [Glossary::class, 'bundle'],
        'graphviz' => [FencedRender::class, 'graphviz'],
        'heading_numbers' => [Navigation::class, 'headingNumbers'],
        'heading_permalinks' => [Navigation::class, 'headingPermalinks'],
        'heading_reference' => [Navigation::class, 'headingReference'],
        'index' => [IndexTerms::class, 'bundle'],
        'index_terms' => [IndexTerms::class, 'bundle'],
        'inline_footnotes' => [Transforms::class, 'inlineFootnotesToParentheses'],
        'link_policy' => [Navigation::class, 'linkPolicy'],
        'list_table' => [ListTable::class, 'bundle'],
        'math_block' => [MathBlock::class, 'bundle'],
        'mermaid' => [FencedRender::class, 'mermaid'],
        'semantic_span' => [SemanticSpan::class, 'bundle'],
        'smart_quotes' => [SmartQuotes::class, 'bundle'],
        'spoiler' => [Spoiler::class, 'bundle'],
        'tab_normalize' => [Transforms::class, 'tabNormalize'],
        'table_chart' => [TableChart::class, 'bundle'],
        'table_of_contents' => [Navigation::class, 'tableOfContents'],
        'toc_placement' => [Navigation::class, 'tocPlacement'],
        'vega_lite' => [FencedRender::class, 'vegaLite'],
        'wavedrom' => [FencedRender::class, 'wavedrom'],
    ];

    case Abc = 'abc';
    case Autolink = 'autolink';
    case Chart = 'chart';
    case Citations = 'citations';
    case CodeCallouts = 'code_callouts';
    case CodeGroup = 'code_group';
    case ColorSwatch = 'color_swatch';
    case D2 = 'd2';
    case DefaultAttributes = 'default_attributes';
    case Details = 'details';
    case ExternalLinks = 'external_links';
    case FencedRender = 'fenced_render';
    case Glossary = 'glossary';
    case Graphviz = 'graphviz';
    case HeadingNumbers = 'heading_numbers';
    case HeadingPermalinks = 'heading_permalinks';
    case HeadingReference = 'heading_reference';
    case ImgFence = 'img_fence';
    case Index = 'index';
    case IndexTerms = 'index_terms';
    case InlineFootnotes = 'inline_footnotes';
    case LinkPolicy = 'link_policy';
    case ListTable = 'list_table';
    case MathBlock = 'math_block';
    case Mermaid = 'mermaid';
    case Plantuml = 'plantuml';
    case SemanticSpan = 'semantic_span';
    case SmartQuotes = 'smart_quotes';
    case Spoiler = 'spoiler';
    case TabNormalize = 'tab_normalize';
    case TableChart = 'table_chart';
    case TableOfContents = 'table_of_contents';
    case Tabs = 'tabs';
    case TocPlacement = 'toc_placement';
    case VegaLite = 'vega_lite';
    case Wavedrom = 'wavedrom';
    case Wikilinks = 'wikilinks';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $name): string => $name->value, self::cases());
    }

    /**
     * Builds the extensions this name stands for.
     *
     * @param array<string, OptionValue> $options Configuration options without the `type` key, as a configuration
     *   file decodes them.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public function create(array $options = []): Bundle
    {
        return match ($this) {
            self::Tabs => $this->tabs($options),
            self::Plantuml => $this->plantuml($options),
            self::ImgFence => $this->imgFence($options),
            self::Wikilinks => $this->wikilinks($options),
            self::DefaultAttributes => $this->defaultAttributes($options),
            default => $this->bind($options),
        };
    }

    /**
     * @param array<mixed, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function bind(array $options): Bundle
    {
        [$class, $method] = self::FACTORIES[$this->value] ?? throw $this->refused(
            sprintf('Carve extension "%s" has no single factory.', $this->value),
        );
        $factory = $class::$method(...);
        $parameters = [];
        foreach ((new ReflectionFunction($factory))->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }
        $arguments = [];
        foreach ($options as $key => $value) {
            $name = is_string($key) ? lcfirst(str_replace('_', '', ucwords($key, '_'))) : '';
            $this->checkOption($key, $value, $parameters[$name] ?? null);
            // The lists of a configuration hold strings, `levels` numbers, and the bibliography checks its own items.
            $type = $name === 'levels' ? 'int' : 'string';
            $isWrong = static fn ($element): bool => !self::matches($element, $type);
            if (is_array($value) && $name !== 'bibliography' && array_filter($value, $isWrong) !== []) {
                throw $this->refused(
                    sprintf('Carve extension option "%s" for "%s" must be a list of type %s.', $key, $this->value, $type),
                    (string)$key,
                );
            }
            $arguments[$name] = (is_string($value) ? self::enumOf($value, $parameters[$name] ?? null) : null) ?? $value;
        }
        foreach ($parameters as $name => $parameter) {
            if (!$parameter->isOptional() && !array_key_exists($name, $arguments)) {
                $key = strtolower((string)preg_replace('/[A-Z]/', '_$0', $name));

                throw $this->refused(sprintf('Carve extension "%s" needs the option "%s".', $this->value, $key), $key);
            }
        }
        $extension = $factory(...$arguments);
        if (!$extension instanceof Bundle) {
            throw $this->refused(sprintf('Carve extension "%s" returned no bundle.', $this->value));
        }

        return $extension;
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function checkOption(string|int $key, mixed $value, ?ReflectionParameter $parameter): void
    {
        $kind = $parameter?->getType();
        $typeNames = match (true) {
            $kind instanceof ReflectionNamedType => [$kind->getName()],
            $kind instanceof ReflectionUnionType => array_map(
                static fn (ReflectionType $member): string => $member instanceof ReflectionNamedType
                    ? $member->getName() : 'mixed',
                $kind->getTypes(),
            ),
            default => ['mixed'],
        };
        // A closure option is code, which a configuration file cannot hold.
        if ($parameter === null || in_array(Closure::class, $typeNames, true)) {
            throw $this->refused(
                sprintf('Unknown Carve extension option "%s" for "%s".', (string)$key, $this->value),
                (string)$key,
                OptionErrorReason::UnknownOption,
            );
        }
        if ($value === null && $kind !== null && !$kind->allowsNull()) {
            throw $this->refused(sprintf('Carve extension option "%s" must not be null.', $key), (string)$key);
        }
        $matching = array_filter($typeNames, static fn (string $typeName): bool => self::matches($value, $typeName));
        if ($value !== null && $matching === []) {
            throw $this->refused(
                sprintf('Carve extension option "%s" for "%s" must be %s.', $key, $this->value, (string)$kind),
                (string)$key,
            );
        }
    }

    private static function matches(mixed $value, string $type): bool
    {
        return match ($type) {
            'array' => is_array($value),
            'bool' => is_bool($value),
            'int' => is_int($value),
            'string' => is_string($value),
            'null' => $value === null,
            'mixed' => true,
            default => is_string($value) && self::enumOf($value, $type) !== null,
        };
    }

    /**
     * A backed enum option takes its case value in a configuration file, as `list_type: ol`.
     */
    private static function enumOf(string $value, ReflectionParameter|string|null $type): ?BackedEnum
    {
        if ($type instanceof ReflectionParameter) {
            $kind = $type->getType();
            $type = $kind instanceof ReflectionNamedType ? $kind->getName() : null;
        }
        if ($type === null || !is_subclass_of($type, BackedEnum::class)) {
            return null;
        }

        return $type::tryFrom($value);
    }

    /**
     * @param array<mixed, mixed> $options
     * @param list<string> $accepted
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function acceptKeys(array $options, array $accepted): void
    {
        foreach (array_keys($options) as $key) {
            if (!is_string($key) || !in_array($key, $accepted, true)) {
                throw $this->refused(
                    sprintf('Unknown Carve extension option "%s".', (string)$key),
                    (string)$key,
                    OptionErrorReason::UnknownOption,
                );
            }
        }
    }

    /**
     * C2-T-080: a refused option is a `CarveOptionError` named after the extension, pointing at the key below it.
     */
    private function refused(
        string $detail,
        ?string $key = null,
        OptionErrorReason $reason = OptionErrorReason::InvalidValue,
    ): CarveOptionError {
        $below = $key === null ? '' : '/' . str_replace(['~', '/'], ['~0', '~1'], $key);

        return new CarveOptionError($this->value, $detail, $reason, $below);
    }

    /**
     * @param array<mixed, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    private function tabs(array $options): Bundle
    {
        $this->acceptKeys($options, ['mode']);
        $mode = is_string($options['mode'] ?? null) ? TabsMode::tryFrom($options['mode']) : null;
        if ($mode === null && ($options['mode'] ?? null) !== null) {
            throw $this->refused('Carve tabs mode must be css or aria.', 'mode');
        }

        return Tabs::bundle($mode ?? TabsMode::Css);
    }

    /**
     * `defaults` maps a node type to its attributes, `class` to space-separated classes:
     * `{defaults: {table: {class: table}}}`.
     *
     * @param array<string, OptionValue> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    private function defaultAttributes(array $options): Bundle
    {
        $this->acceptKeys($options, ['defaults']);
        $defaults = $options['defaults']
            ?? throw $this->refused('Carve extension "default_attributes" needs the option "defaults".', 'defaults');
        if (!is_array($defaults)) {
            throw $this->refused('default_attributes defaults must map node types to attributes.', 'defaults');
        }
        $entries = [];
        foreach ($defaults as $type => $attrs) {
            if (!is_array($attrs) || $attrs === [] || array_filter($attrs, 'is_string') !== $attrs) {
                throw $this->refused(sprintf('default_attributes "%s" must map to string attributes.', $type), 'defaults');
            }
            $entries[] = $this->defaultEntry((string)$type, $attrs);
        }

        return Transforms::defaultAttributes(...$entries);
    }

    /**
     * @param string $type
     * @param array<array-key, string> $attrs
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function defaultEntry(string $type, array $attrs): DefaultAttributes
    {
        $nodeType = NodeType::tryFrom($type)
            ?? throw $this->refused(sprintf('default_attributes "%s" is no node type.', $type), 'defaults');
        $classes = [];
        $pairs = [];
        foreach ($attrs as $name => $value) {
            if ($name === 'class') {
                $split = array_filter(explode(' ', $value), static fn (string $class): bool => $class !== '');
                array_push($classes, ...array_values($split));
            } elseif ($name !== 'id') {
                $pairs[] = [(string)$name, $value];
            }
        }
        $id = $attrs['id'] ?? null;
        try {
            return new DefaultAttributes(
                $nodeType,
                new Attributes(is_string($id) ? $id : null, $classes === [] ? null : $classes, $pairs === [] ? null : $pairs),
            );
        } catch (InvalidArgumentException $e) {
            throw $this->refused(sprintf('default_attributes "%s": %s.', $type, $e->getMessage()), 'defaults');
        }
    }

    /**
     * @param array<mixed, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    private function imgFence(array $options): Bundle
    {
        $this->acceptKeys($options, ['language']);
        $languages = $options['language'] ?? ['img', 'image'];
        if (is_string($languages)) {
            $languages = [$languages];
        }
        if (!is_array($languages) || $languages === [] || array_filter($languages, 'is_string') !== $languages) {
            throw $this->refused('img_fence language must be a fence name or a list of them.', 'language');
        }

        return ImgFence::bundle(...array_values($languages));
    }

    /**
     * @param array<mixed, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    private function wikilinks(array $options): Bundle
    {
        $this->acceptKeys($options, ['url_template', 'css_class', 'new_window']);
        $template = $options['url_template'] ?? null;
        if ($template !== null && !is_string($template)) {
            throw $this->refused('Wikilinks url_template must be a string.', 'url_template');
        }
        $class = $options['css_class'] ?? 'wikilink';
        $newWindow = $options['new_window'] ?? false;
        if (!is_string($class) || !is_bool($newWindow)) {
            throw $this->refused(
                'Wikilinks css_class must be a string and new_window a boolean.',
                is_string($class) ? 'new_window' : 'css_class',
            );
        }
        $url = $template === null ? null : static fn (string $page): string => str_replace(
            '{page}',
            Wikilinks::slug($page),
            $template,
        );

        return Wikilinks::bundle($url, $class, $newWindow);
    }

    /**
     * @param array<mixed, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    private function plantuml(array $options): Bundle
    {
        $this->acceptKeys($options, ['css_class']);
        $class = $options['css_class'] ?? 'plantuml';
        if (!is_string($class) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/', $class)) {
            throw $this->refused('Carve plantuml css_class must be one CSS class name.', 'css_class');
        }

        return new Bundle([self::plantumlFence('plantuml', $class), self::plantumlFence('puml', $class)]);
    }

    private static function plantumlFence(string $language, string $class): ExtensionDefinition
    {
        $name = 'carve.plantuml.' . $language;

        return new ExtensionDefinition(
            $name,
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, $language),
            transform: new ClosureTransform(static function (Claim $claim) use ($name): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock ? new BlockExtension(
                    children: [],
                    name: $name,
                    fallback: [$fence->withAttrs(null)->withLang(null)],
                    version: '1',
                    props: new JsonValue(json_encode(
                        ['body' => $claim->source->body],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                    )),
                ) : null;
            }),
            renderer: new ClosureRenderer(static function (TypedNode $node, RenderHost $host) use ($class): OutputNode {
                $body = $node instanceof BlockExtension ? (new Props($node->props))->string('body') : null;

                return new Element('pre', FenceAttributes::of($node, $host, $class, $class), [new Text($body ?? '')]);
            }),
        );
    }
}
