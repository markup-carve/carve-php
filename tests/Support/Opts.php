<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Extension\StandardChoice;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Import\PublishedHeadingIds;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Include\ResolverBridge;
use MarkupCarve\Carve\Json\AnnotationRanges;
use MarkupCarve\Carve\Json\AnnotationRangesReader;
use MarkupCarve\Carve\Json\PatchOperationReader;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SocialRequest;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Preservation\TablePreservationOptions;
use MarkupCarve\Carve\Preservation\TableTarget;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;

/**
 * The typed options of an option map as the spec fixtures spell it (`options` of a clause case, corpus row or
 * readiness row). A value the map spells wrong is refused with the engine's own `CarveOptionError`.
 */
final class Opts
{
    /**
     * @var array
     */
    private const RENDER_HOST = ['xhtml', 'stripAuthoredStyle'];

    /**
     * @var array
     */
    private const IMPORT_HOST = [
        'from', 'preserveHeadingIds', 'math', 'highlight', 'superscript', 'fencedDivs',
        'attributes', 'inlineFootnotes', 'abbreviations',
    ];

    /**
     * @param \MarkupCarve\Carve\Options|array<string, mixed>|null $map
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function of(Options|array|null $map): ?Options
    {
        if ($map === null || $map instanceof Options) {
            return $map;
        }
        if ($map === []) {
            return null;
        }
        foreach (['maxNodes', 'maxDepth'] as $budget) {
            if (array_key_exists($budget, $map) && (!is_int($map[$budget]) || $map[$budget] < 0)) {
                throw new CarveOptionError($budget, 'not a count');
            }
        }
        $map = self::expandProviders($map);
        EngineOptions::from(array_diff_key(self::engineIncludes($map), ['maxNodes' => true, 'maxDepth' => true]));
        $map = self::typedExtensions($map);
        $args = [];
        foreach ($map as $name => $value) {
            $args[$name] = self::value((string)$name, $value);
        }

        return new Options(...$args);
    }

    /**
     * The typed `extensions` entries of standard extension names as the engine's array form spells them.
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\Name>
     */
    public static function standard(string ...$names): array
    {
        /** @var list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\Name> $list */
        $list = self::typedExtensions(['extensions' => $names])['extensions'];

        return $list;
    }

    /**
     * The options and the PHP render switches of one map, for `...` into a render call.
     *
     * @param \MarkupCarve\Carve\Options|array<string, mixed>|null $map
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{0: \MarkupCarve\Carve\Options|null, 1: \MarkupCarve\Carve\Option\PhpRender|null}
     */
    public static function render(Options|array|null $map): array
    {
        if (!is_array($map)) {
            return [$map, null];
        }
        $host = array_intersect_key($map, array_flip(self::RENDER_HOST));
        foreach ($host as $name => $value) {
            if (!is_bool($value)) {
                throw new CarveOptionError($name, 'not a boolean');
            }
        }

        return [
            self::of(array_diff_key($map, $host)),
            $host === [] ? null : new PhpRender(...$host),
        ];
    }

    /**
     * The options and the import companion of one map, for `...` into `importDocument()`.
     *
     * @param \MarkupCarve\Carve\Options|array<string, mixed>|null $map
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{0: \MarkupCarve\Carve\Options|null, 1: \MarkupCarve\Carve\Option\PhpImport|null}
     */
    public static function import(Options|array|null $map): array
    {
        if (!is_array($map)) {
            return [$map, null];
        }
        $host = array_intersect_key($map, array_flip(self::IMPORT_HOST));
        if (array_key_exists('preserveHeadingIds', $host) && !is_array($host['preserveHeadingIds'])) {
            PublishedHeadingIds::read($host['preserveHeadingIds']);
        }
        foreach (['math', 'highlight', 'superscript', 'fencedDivs', 'attributes', 'inlineFootnotes', 'abbreviations'] as $name) {
            if (array_key_exists($name, $host) && !is_bool($host[$name])) {
                throw new CarveOptionError($name, 'not a boolean');
            }
        }
        if (isset($host['from'])) {
            $from = ImportFormat::tryFrom(is_string($host['from']) ? $host['from'] : '');
            if ($from === null) {
                throw new CarveOptionError(
                    'from',
                    'unknown input format ' . (is_string($host['from']) ? $host['from'] : get_debug_type($host['from'])),
                );
            }
            $host['from'] = $from;
        }

        return [
            self::of(array_diff_key($map, $host)),
            $host === [] ? null : new PhpImport(...$host),
        ];
    }

    /**
     * The tree-reader options and the annotation sidecar of one map, for `...` into `decodeTree()` or
     * `validateTree()`.
     *
     * @param array<string, mixed>|null $map
     *
     * @return array{0: \MarkupCarve\Carve\Options|null, 1: \MarkupCarve\Carve\Json\AnnotationRanges|null}
     */
    public static function tree(?array $map): array
    {
        $map ??= [];
        $annotations = $map['annotations'] ?? null;
        unset($map['annotations']);
        if (is_array($annotations)) {
            $annotations = (new AnnotationRangesReader())->fromJson(json_encode($annotations, JSON_THROW_ON_ERROR));
        }

        return [self::of($map), $annotations instanceof AnnotationRanges ? $annotations : null];
    }

    /**
     * Operations written as PHP arrays, read as a stored patch is.
     *
     * @param array<mixed> $operations
     *
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    public static function operations(array $operations): array
    {
        return (new PatchOperationReader())->fromJson(json_encode($operations, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param array<string, mixed>|null $map `fingerprint` and the tree-reader options.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{0: string|null, 1: \MarkupCarve\Carve\Options|null}
     */
    public static function patch(?array $map): array
    {
        $map ??= [];
        $fingerprint = $map['fingerprint'] ?? null;
        unset($map['fingerprint']);
        if ($fingerprint !== null && !is_string($fingerprint)) {
            throw new CarveOptionError('fingerprint', 'not a string');
        }

        return [$fingerprint, self::of($map)];
    }

    /**
     * @param array<string, mixed> $map `headingIds`.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<\MarkupCarve\Carve\Option\HeadingIds>
     */
    public static function headingId(array $map): array
    {
        foreach (array_keys($map) as $name) {
            if ($name !== 'headingIds') {
                throw new CarveOptionError($name, 'not an option of headingId', OptionErrorReason::UnreadOption);
            }
        }
        EngineOptions::from($map);

        return isset($map['headingIds']) && is_string($map['headingIds']) ? [HeadingIds::from($map['headingIds'])] : [];
    }

    /**
     * A tree argument as the facade takes it: a decoded AST JSON array is read with `decodeTree()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document|array<string, mixed>|string $tree
     */
    public static function doc(Document|array|string $tree): Document|string
    {
        return is_array($tree) ? Carve::decodeTree(self::json($tree)) : $tree;
    }

    /**
     * A tree for an API that takes only a document: a decoded AST JSON array is read with `decodeTree()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document|array<string, mixed> $tree
     */
    public static function document(Document|array $tree): Document
    {
        return is_array($tree) ? Carve::decodeTree(self::json($tree)) : $tree;
    }

    /**
     * A tree argument for `validateTree()`: a decoded AST JSON array is passed as its JSON text.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document|array<string, mixed>|string $tree
     */
    public static function treeInput(Document|array|string $tree): Document|string
    {
        return is_array($tree) ? self::json($tree) : $tree;
    }

    /**
     * A table target as the fixtures spell it; an unknown name is refused as the engine refuses it.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function tableTarget(TableTarget|string $target): TableTarget
    {
        return $target instanceof TableTarget ? $target : TableTarget::tryFrom($target)
            ?? throw new CarveOptionError('target', 'unsupported table target');
    }

    /**
     * The render options and the run switches of a table preservation map, for `...` into the call.
     *
     * @param array<string, mixed> $map
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{0: \MarkupCarve\Carve\Options|null, 1: \MarkupCarve\Carve\Preservation\TablePreservationOptions|null}
     */
    public static function preservation(array $map): array
    {
        $run = array_intersect_key($map, ['maxDiagnostics' => true, 'strictPreservation' => true, 'useColors' => true]);
        if (array_key_exists('maxDiagnostics', $run) && !is_int($run['maxDiagnostics'])) {
            throw new CarveOptionError('maxDiagnostics', 'not a count');
        }
        foreach (['strictPreservation', 'useColors'] as $name) {
            if (array_key_exists($name, $run) && !is_bool($run[$name])) {
                throw new CarveOptionError($name, 'not a boolean');
            }
        }

        [$options, $render] = self::render(array_diff_key($map, $run));
        if ($render !== null) {
            $run['render'] = $render;
        }

        return [$options, $run === [] ? null : new TablePreservationOptions(...$run)];
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function direction(PatchDirection|string $direction): PatchDirection
    {
        return $direction instanceof PatchDirection ? $direction : PatchDirection::tryFrom($direction)
            ?? throw new CarveOptionError('direction', 'forward or inverse required');
    }

    /**
     * @param array<string, mixed> $map `source`.
     *
     * @return array<string|null>
     */
    public static function migrate(array $map): array
    {
        return isset($map['source']) && is_string($map['source']) ? [$map['source']] : [];
    }

    /**
     * @param array<mixed>|string $tree
     */
    public static function json(array|string $tree): string
    {
        return is_string($tree)
            ? $tree
            : (string)json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The map as the engine validator reads it: an include resolver object becomes its closure.
     *
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function engineIncludes(array $map): array
    {
        $includes = $map['includes'] ?? null;
        if ($includes instanceof IncludeResolver) {
            $map['includes'] = (new ResolverBridge())->arrayClosure($includes);
        } elseif (is_array($includes) && ($includes['resolver'] ?? null) instanceof IncludeResolver) {
            $includes['resolver'] = (new ResolverBridge())->arrayClosure($includes['resolver']);
            $map['includes'] = $includes;
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function expandProviders(array $map): array
    {
        if (!is_array($map['extensions'] ?? null)) {
            return $map;
        }
        $list = [];
        foreach ($map['extensions'] as $item) {
            if ($item instanceof ExtensionProvider) {
                array_push($list, ...$item->definitions());
            } else {
                $list[] = $item;
            }
        }
        $map['extensions'] = $list;

        return $map;
    }

    /**
     * The engine's standard extension names as typed entries: the definitions the name enables, once each;
     * `carve.cite` with a standard renderer as `Name::Citations`, and a name with a standard renderer option
     * (`mode`, `locale`) as its configured bundle, as a typed host writes it (C2-T-010).
     *
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function typedExtensions(array $map): array
    {
        if (!is_array($map['extensions'] ?? null)) {
            return $map;
        }
        $renderers = is_array($map['renderers'] ?? null) ? $map['renderers'] : [];
        $list = [];
        $fromCatalog = [];
        foreach ($map['extensions'] as $item) {
            $setting = is_string($item) ? self::rendererSetting($item, $renderers[$item] ?? null) : null;
            if ($item === Citations::CITE && ($renderers[$item] ?? null) === 'standard') {
                $list[] = Name::Citations;
            } elseif ($setting !== null) {
                array_push($list, ...$setting);
            } elseif (is_string($item)) {
                foreach (Standard::definitions($item) ?? [] as $definition) {
                    if (!isset($fromCatalog[$definition->name])) {
                        $fromCatalog[$definition->name] = true;
                        $list[] = $definition;
                    }
                }
            } else {
                $list[] = $item;
            }
        }
        $map['extensions'] = $list;

        return $map;
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>|null
     */
    private static function rendererSetting(string $name, mixed $renderer): ?array
    {
        if (!is_array($renderer) || !is_array($renderer['standard'] ?? null)) {
            return null;
        }
        $mode = $renderer['standard']['mode'] ?? null;
        $locale = $renderer['standard']['locale'] ?? null;
        $choice = count($renderer['standard']) === 1 && is_string($mode ?? $locale)
            ? new StandardChoice(is_string($mode) ? $mode : null, is_string($locale) ? $locale : null) : null;

        return $choice?->definitions($name) ?? throw new CarveOptionError('renderers', 'invalid renderer ' . $name);
    }

    private static function value(string $name, mixed $value): mixed
    {
        return match ($name) {
            'adapter' => Adapter::from((string)$value),
            'headingIds' => HeadingIds::from((string)$value),
            'mode' => RenderMode::from((string)$value),
            'profile' => RenderProfile::from((string)$value),
            'softBreak' => SoftBreak::from((string)$value),
            'platforms' => array_map(static fn ($p): Platform => Platform::from((string)$p), (array)$value),
            'rules' => array_map(
                static fn ($state): mixed => is_string($state) ? RuleState::from($state) : $state,
                (array)$value,
            ),
            default => self::objectValue($name, $value),
        };
    }

    private static function objectValue(string $name, mixed $value): mixed
    {
        return match ($name) {
            'allowLosses' => self::lossCodes($value),
            'labels' => (new OptionArrays())->labelsOf((array)$value),
            'includes' => self::includes($value),
            'renderers' => self::renderers((array)$value),
            'social' => self::social((array)$value),
            'urlPolicy' => new UrlPolicy(...(array)$value),
            default => $value,
        };
    }

    /**
     * The codes as `DiagnosticCode` cases; a string that names none stays, so `Options` refuses it.
     */
    private static function lossCodes(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return array_map(static fn ($code): mixed => is_string($code) ? DiagnosticCode::tryFrom($code) ?? $code : $code, $value);
    }

    private static function includes(mixed $value): ?Includes
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof IncludeResolver) {
            return new Includes($value);
        }
        if ($value instanceof Closure) {
            return new Includes(self::typedResolver($value));
        }
        $value = (array)$value;
        if (($value['resolver'] ?? null) instanceof Closure) {
            $value['resolver'] = self::typedResolver($value['resolver']);
        }

        return new Includes(...$value);
    }

    /**
     * A resolver written against the request and answer arrays, as most tests spell one, as a typed resolver.
     */
    public static function typedResolver(Closure $arrayResolver): Closure
    {
        $bridge = new ResolverBridge();

        return static fn (IncludeRequest $request): IncludeResponse => $bridge->response($arrayResolver($bridge->requestArray($request)));
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function renderers(array $value): Renderers
    {
        $byName = [];
        foreach ($value as $name => $renderer) {
            if ($renderer === 'standard') {
                $byName[$name] = new StandardRenderer();
            } elseif (self::rendererSetting((string)$name, $renderer) === null) {
                $byName[$name] = $renderer;
            }
        }

        return new Renderers($byName);
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function social(array $value): Social
    {
        if (array_key_exists('context', $value)) {
            $value['context'] = new JsonValue(json_encode($value['context'], JSON_THROW_ON_ERROR));
        }
        foreach (['resolveMention', 'resolveTag'] as $key) {
            if (($value[$key] ?? null) instanceof Closure) {
                $value[$key] = self::arrayResolver($value[$key]);
            }
        }

        return new Social(...$value);
    }

    /**
     * A social resolver written against the request array, as most tests spell one, as a typed resolver.
     */
    private static function arrayResolver(Closure $resolver): Closure
    {
        return static function (SocialRequest $request) use ($resolver): mixed {
            $array = ['kind' => $request->kind->value, 'name' => $request->name];
            if ($request->context !== null) {
                $array['context'] = json_decode($request->context->json, true, 512, JSON_THROW_ON_ERROR);
            }

            return $resolver($array);
        };
    }
}
