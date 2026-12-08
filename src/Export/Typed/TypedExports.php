<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Export\Text as Sgr;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;

/**
 * The plain-text, ANSI and Markdown exports of a `parse()` result, read from its readonly nodes. Null sends the export
 * to the engine path: a tree without a parse, which the engine resolves again, or for Markdown an option or a node
 * its readonly export does not write.
 *
 * @internal
 */
final class TypedExports
{
    /**
     * The options both readonly exports read.
     *
     * @var array<string>
     */
    private const OPTIONS = ['smartTypography', 'strictLosses', 'maxLosses', 'urlPolicy'];

    /**
     * The options the readonly Markdown export reads beside those of the text export (C2-H-209, C2-H-126).
     *
     * @var array<string>
     */
    private const MARKDOWN_OPTIONS = ['headingShift', 'social', 'profile', 'roundtrip', 'extensions'];

    /**
     * The options every export reads (Exporter::OPTIONS); the text export refuses any other.
     *
     * @var array<string>
     */
    private const TEXT_OPTIONS = [...self::OPTIONS, 'extensions', 'profile'];

    /**
     * The plain-text or ANSI export with its losses, or null for a tree without a parse or a cross-reference to a
     * caption the readonly target text does not read.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An option the export does not read (C2-H-209).
     * @throws \MarkupCarve\Carve\CarveInputError A source longer than the profile admits (C2-H-163).
     * @throws \MarkupCarve\Carve\Export\CarveExportError Under `strictLosses` when the export lost something.
     */
    public function text(Document $tree, ?TypedOptions $options, TypedTextTarget $target, bool $colors = true): ?ExportResult
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        foreach (array_keys($selected) as $name) {
            if ($name === 'headingShift') {
                throw new CarveOptionError(
                    'headingShift',
                    'not read by the ' . $target->value . ' export',
                    OptionErrorReason::UnreadOption,
                );
            }
            if (!in_array($name, self::TEXT_OPTIONS, true)) {
                throw new CarveOptionError($name, 'unknown option', OptionErrorReason::UnknownOption);
            }
        }
        $origin = TypedSources::origin($tree);
        if ($origin === null) {
            return null;
        }
        $o = Options::from((new OptionsConverter($options))->toSelectedArray());
        $this->checkLength($origin->source, $o);
        try {
            $run = new TypedTextExport($o, $target);
            $output = $run->export($tree);
            if ($run->abbreviations()) {
                // A definition's line depends on whether the occurrences after it wrote its expansion, so a document
                // with one runs twice, the first time only to learn that.
                $run = new TypedTextExport($o, $target, $run->expanded());
                $output = $run->export($tree);
            }
        } catch (UnsupportedNode) {
            return null;
        }
        $result = $run->losses()->finish($run->document(), $output, $o, $tree);

        return $colors ? $result : new ExportResult(Sgr::stripAnsi($result->output), $result->diagnostics, $result->suppressedDiagnostics);
    }

    public function markdown(Document $tree, ?TypedOptions $options): ?ExportResult
    {
        $read = $this->options($tree, $options, [...self::OPTIONS, ...self::MARKDOWN_OPTIONS]);
        if ($read !== null) {
            $this->checkLength(TypedSources::origin($tree)?->source, $read);
        }

        return $read === null ? null : (new TypedMarkdownExport($read))->export($tree);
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

    /**
     * The options of an unchanged `parse()` result the readonly Markdown export reads, or null for the engine path.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<string> $read The option names the readonly export reads.
     */
    private function options(Document $tree, ?TypedOptions $options, array $read): ?Options
    {
        $selected = (new OptionsConverter($options))->toSelectedArray();
        if (TypedSources::origin($tree) === null || array_diff(array_keys($selected), $read) !== []) {
            return null;
        }

        // The generated options hold the definitions of a provider in `extensions` already.
        return Options::from($selected);
    }
}
