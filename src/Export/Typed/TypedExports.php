<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Export\ExportAllowList;
use MarkupCarve\Carve\Export\ExportOptionNames;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as TypedOptions;

/**
 * The plain-text, ANSI and Markdown exports of a readonly tree.
 *
 * @internal
 */
final class TypedExports
{
    /**
     * The plain-text or ANSI export with its losses. A tree without a parse is resolved again with the export's
     * options.
     */
    public function text(Document $tree, ?TypedOptions $options, ExportTarget $target, bool $colors = true): ExportResult
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        (new ExportOptionNames())->check($target->value, array_keys($selected));
        $origin = TypedSources::origin($tree);
        $o = $this->engineOptions($selected);
        $this->checkLength($origin?->source, $o);
        $direct = $origin === null && $target === ExportTarget::Plain && (new TypedPlainView())->canRead($tree);
        $view = $origin === null && !$direct ? new TypedResolvedView($tree, $o, TypedSources::resolvedHeadingIds($tree)) : null;
        $doc = $view->document ?? $tree;
        $run = new TypedTextExport($o, $target);
        $output = $run->export($doc, $view?->standIns, $origin?->headingIds);
        if ($run->abbreviations()) {
            // A definition's line depends on whether the occurrences after it wrote its expansion, so a document with
            // one runs twice, the first time only to learn that.
            $run = new TypedTextExport($o, $target, $run->expanded());
            $output = $run->export($doc, $view?->standIns, $origin?->headingIds);
        }
        $result = $run->losses()->finish($run->document(), $output, $o, $tree);

        return $colors
            ? $result
            : new ExportResult(AnsiText::stripAnsi($result->output), $result->diagnostics, $result->suppressedDiagnostics);
    }

    /**
     * The Markdown export with its losses. A tree without a parse is resolved again with the export's options.
     */
    public function markdown(Document $tree, ?TypedOptions $options): ExportResult
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        (new ExportOptionNames())->check('markdown', array_values(array_diff(array_keys($selected), ['roundtrip'])));
        // The generated options hold the definitions of a provider in `extensions` already.
        $o = $this->engineOptions($selected);
        $origin = TypedSources::origin($tree);
        $this->checkLength($origin?->source, $o);

        return (new TypedMarkdownExport($o))->export($tree, $origin);
    }

    /**
     * The engine options of an export, whose `allowLosses` also takes the export's own loss codes (carve-php#7425).
     *
     * @param array<string, mixed> $selected
     */
    private function engineOptions(array $selected): Options
    {
        $allow = isset($selected['allowLosses']) ? (new ExportAllowList())->of($selected['allowLosses']) : [];
        unset($selected['allowLosses']);
        $o = Options::from($selected);
        $o->allowLosses = $allow;

        return $o;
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
