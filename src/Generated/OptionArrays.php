<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SocialEngineResolver;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Include\ResolverBridge;

/**
 * The internal option array of each option value object, as `MarkupCarve\Carve\EngineOptions::from()` reads it. The array
 * shape is not API, so the value objects do not expose it.
 *
 * @internal
 */
final class OptionArrays
{
    /** @return array{resolver: Closure, file?: string, depth?: int, bytes?: int, maxDiagnostics?: int} */
    public function includes(Includes $includes): array
    {
        $out = ['resolver' => (new ResolverBridge())->arrayClosure($includes->resolver)];
        if ($includes->file !== null) {
            $out['file'] = $includes->file;
        }
        if ($includes->depth !== null) {
            $out['depth'] = $includes->depth;
        }
        if ($includes->bytes !== null) {
            $out['bytes'] = $includes->bytes;
        }
        if ($includes->maxDiagnostics !== null) {
            $out['maxDiagnostics'] = $includes->maxDiagnostics;
        }

        return $out;
    }

    /** @return array{allow: list<string>}|array{deny: list<string>}|array{} */
    public function urlPolicy(UrlPolicy $policy): array
    {
        if ($policy->allow !== null) {
            return ['allow' => $policy->allow];
        }

        return $policy->deny === null ? [] : ['deny' => $policy->deny];
    }

    /**
     * @return array{from: string, preserveHeadingIds?: list<string>, math?: bool,
     *     highlight?: bool, fencedDivs?: bool, attributes?: bool, inlineFootnotes?: bool, abbreviations?: bool,
     *     alignmentClasses?: array<string, string>}
     */
    public function phpImport(PhpImport $import): array
    {
        $out = ['from' => $import->from->value];
        if ($import->preserveHeadingIds !== null) {
            $out['preserveHeadingIds'] = $import->preserveHeadingIds;
        }
        $switches = [
            'math' => $import->math,
            'highlight' => $import->highlight,
            'fencedDivs' => $import->fencedDivs,
            'attributes' => $import->attributes,
            'inlineFootnotes' => $import->inlineFootnotes,
            'abbreviations' => $import->abbreviations,
        ];
        foreach ($switches as $name => $value) {
            if ($value !== null) {
                $out[$name] = $value;
            }
        }
        if ($import->alignmentClasses !== null) {
            $out['alignmentClasses'] = $import->alignmentClasses;
        }

        return $out;
    }

    /** @return array{xhtml: bool, stripAuthoredStyle: bool} */
    public function phpRender(PhpRender $render): array
    {
        return ['xhtml' => $render->xhtml, 'stripAuthoredStyle' => $render->stripAuthoredStyle];
    }

    /**
     * The engine's resolvers take the request array, whose `kind` picks the resolver.
     *
     * @return array{mentionUrl?: string, tagUrl?: string, resolveMention?: Closure, resolveTag?: Closure,
     *     context?: \MarkupCarve\Carve\Ast\Value\JsonValue}
     */
    public function social(Social $social): array
    {
        $out = [];
        if ($social->mentionUrl !== null) {
            $out['mentionUrl'] = $social->mentionUrl;
        }
        if ($social->tagUrl !== null) {
            $out['tagUrl'] = $social->tagUrl;
        }
        $resolve = (new SocialEngineResolver($social))->resolve(...);
        if ($social->resolveMention !== null) {
            $out['resolveMention'] = $resolve;
        }
        if ($social->resolveTag !== null) {
            $out['resolveTag'] = $resolve;
        }
        if ($social->context !== null) {
            $out['context'] = $social->context;
        }

        return $out;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Extension\NodeRenderer|Closure|string|array{standard: array{mode: string}|array{locale: string}}>
     */
    public function renderers(Renderers $renderers): array
    {
        $out = [];
        foreach ($renderers->byName as $name => $renderer) {
            $out[$name] = $renderer instanceof StandardRenderer ? $this->standardRenderer($renderer) : $renderer;
        }

        return $out;
    }

    /** @return string|array{standard: array{mode: string}|array{locale: string}} */
    private function standardRenderer(StandardRenderer $renderer): string|array
    {
        if ($renderer->mode !== null) {
            return ['standard' => ['mode' => $renderer->mode]];
        }
        if ($renderer->locale !== null) {
            return ['standard' => ['locale' => $renderer->locale]];
        }

        return 'standard';
    }
}
