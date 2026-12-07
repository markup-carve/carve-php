<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\InputError;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;

/**
 * The plain-text, ANSI and Markdown exports of an unchanged `parse()` result, read from its readonly nodes. Null sends the
 * export to the engine path: another document, an option the readonly export does not read, or a node it does not
 * write without a loss.
 *
 * @internal
 */
final class TypedExports
{
    /**
     * The options the readonly text export reads; any other is checked, or refused, by the engine path.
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

    public function text(Document $tree, ?TypedOptions $options, bool $ansi, bool $colors = true): ?ExportResult
    {
        $read = $this->options($tree, $options, self::OPTIONS);
        $output = $read === null ? null : (new TypedTextExport($read, $ansi))->export($tree);
        if ($output === null) {
            return null;
        }

        return new ExportResult($colors ? $output : (string)preg_replace('/\e\[[0-9;]*m/', '', $output), [], 0);
    }

    /**
     * @throws \MarkupCarve\Carve\InputError A source longer than the profile admits (C2-H-163).
     */
    public function markdown(Document $tree, ?TypedOptions $options): ?ExportResult
    {
        $read = $this->options($tree, $options, [...self::OPTIONS, ...self::MARKDOWN_OPTIONS]);
        $source = TypedSources::origin($tree)?->source;
        $max = $read === null ? null : Profile::maxLength($read->profile);
        if ($source !== null && $max !== null && strlen($source) > $max) {
            throw new InputError('the source exceeds the profile byte limit');
        }

        return $read === null ? null : (new TypedMarkdownExport($read))->export($tree);
    }

    /**
     * The options of an unchanged `parse()` result the readonly exports read, or null for the engine path.
     */
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param array<string> $read The option names the readonly export reads.
     */
    private function options(Document $tree, ?TypedOptions $options, array $read): ?Options
    {
        $origin = TypedSources::origin($tree);
        $selected = $options?->toSelectedArray() ?? [];
        $other = array_diff(array_keys($selected), $read);
        if ($origin === null || $other !== []) {
            return null;
        }

        // Exporter::start(): a provider stands for its definitions.
        if (isset($selected['extensions']) && is_array($selected['extensions'])) {
            $definitions = [];
            foreach ($selected['extensions'] as $extension) {
                if ($extension instanceof ExtensionProvider) {
                    array_push($definitions, ...$extension->definitions());
                } else {
                    $definitions[] = $extension;
                }
            }
            $selected['extensions'] = $definitions;
        }

        return Options::from($selected);
    }
}
