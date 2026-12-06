<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Json\TypedSources;

/**
 * The facade's conversions between the public readonly tree and options and the engine's internal forms.
 *
 * @internal
 */
trait TypedBoundary
{
    /**
     * @param array<string> $stages
     */
    private static function internalOptions(?TypedOptions $options, array $stages): Options
    {
        return ($options ?? TypedOptions::defaults())->toInternalFor($stages);
    }

    private static function typedDocument(Node $doc, ?string $source): Document
    {
        return TypedSources::typed($doc, $source);
    }

    private static function rememberTyped(Document $doc, string $source): void
    {
        TypedSources::remember($doc, $source);
    }

    private static function typedSourceOf(Document $doc): ?string
    {
        return TypedSources::of($doc);
    }

    private static function internalTree(Document $doc): Node
    {
        return TypedSources::internal($doc);
    }

    /**
     * @return \MarkupCarve\Carve\Node|string
     */
    private static function internalInput(Document|string $input): Node|string
    {
        return is_string($input) ? $input : self::internalTree($input);
    }

    private static function publicDiagnostic(TypedDiagnostic $entry): Diagnostic
    {
        return new Diagnostic(
            $entry->code->value,
            $entry->severity->value,
            $entry->channel->value,
            $entry->message,
            $entry->path,
            $entry->range?->startOffset ?? -1,
            $entry->range?->endOffset ?? -1,
            $entry->file,
            $entry->foreignType,
            $entry->includedBy,
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }
}
