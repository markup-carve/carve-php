<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Export\ExportOptionNames;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Json\TypedDepth;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;

/**
 * The plain-text, ANSI and Markdown exports of a readonly tree. Null sends the export to the engine path: a node the
 * readonly export does not write, or a tree without a parse that the readonly resolver does not resolve again.
 *
 * @internal
 */
final class TypedExports
{
    /**
     * The plain-text or ANSI export with its losses, or null for a node the readonly export does not write. A tree
     * without a parse is resolved again with the export's options.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An option the export does not read (C2-H-209).
     * @throws \MarkupCarve\Carve\CarveInputError A source longer than the profile admits (C2-H-163).
     * @throws \MarkupCarve\Carve\Export\CarveExportError Under `strictLosses` when the export lost something.
     */
    public function text(Document $tree, ?TypedOptions $options, TypedTextTarget $target, bool $colors = true): ?ExportResult
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        (new ExportOptionNames())->check($target->value, array_keys($selected));
        $origin = TypedSources::origin($tree);
        $o = Options::from($selected);
        $this->checkLength($origin?->source, $o);
        (new TypedDepth())->refuse($tree);
        try {
            $view = $origin === null ? new TypedResolvedView($tree, $o, TypedSources::resolvedHeadingIds($tree)) : null;
            $doc = $view->document ?? $tree;
            $run = new TypedTextExport($o, $target);
            $output = $run->export($doc, $view?->standIns, $origin?->headingIds);
            if ($run->abbreviations()) {
                // A definition's line depends on whether the occurrences after it wrote its expansion, so a document
                // with one runs twice, the first time only to learn that.
                $run = new TypedTextExport($o, $target, $run->expanded());
                $output = $run->export($doc, $view?->standIns, $origin?->headingIds);
            }
        } catch (UnsupportedNode) {
            return null;
        }
        $result = $run->losses()->finish($run->document(), $output, $o, $tree);

        return $colors
            ? $result
            : new ExportResult(AnsiText::stripAnsi($result->output), $result->diagnostics, $result->suppressedDiagnostics);
    }

    /**
     * The Markdown export with its losses, or null for a node the readonly export does not write. A tree without a
     * parse is resolved again with the export's options.
     */
    public function markdown(Document $tree, ?TypedOptions $options): ?ExportResult
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        (new ExportOptionNames())->check('markdown', array_values(array_diff(array_keys($selected), ['roundtrip'])));
        // The generated options hold the definitions of a provider in `extensions` already.
        $o = Options::from($selected);
        $origin = TypedSources::origin($tree);
        $this->checkLength($origin?->source, $o);
        (new TypedDepth())->refuse($tree);

        return (new TypedMarkdownExport($o))->export($tree, $origin);
    }

    /**
     * C2-H-163: a parse's source longer than the profile admits is refused.
     *
     * @throws \MarkupCarve\Carve\CarveInputError
     */
    private function checkLength(?string $source, Options $o): void
    {
        $max = Profile::maxLength($o->profile);
        if ($source !== null && $max !== null && strlen($source) > $max) {
            throw new CarveInputError($o->profile, $max);
        }
    }
}
