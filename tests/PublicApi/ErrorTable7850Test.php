<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use BackedEnum;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportLimitOption;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\PatchErrorReason;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Layout\LayoutErrorReason;
use MarkupCarve\Carve\Merge\MergeErrorReason;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use MarkupCarve\Carve\ReversiblePatch\ReversiblePatchReason;
use MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatchReader;
use MarkupCarve\Carve\SourcePatch\CarveSourcePatchError;
use MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason;
use MarkupCarve\Carve\SourcePatch\SourcePatchReader;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fields and reason codes of the spec error table (carve#7850, `data/errors.json`, C2-T-080).
 */
final class ErrorTable7850Test extends TestCase
{
    /**
     * @return array<string, array{class-string<\BackedEnum>, string}>
     */
    public static function reasonRows(): array
    {
        return [
            'CarveLayoutError' => [
                LayoutErrorReason::class, 'entry-order invalid-encoding invalid-range invalid-record '
                . 'invalid-wraps tree-mismatch unpaired-raw unsupported-version',
            ],
            'CarveMergeError' => [MergeErrorReason::class, 'inconsistent-state'],
            'CarveOptionError' => [OptionErrorReason::class, 'invalid-value unknown-option unread-option unsupported-option'],
            'CarvePatchError' => [
                PatchErrorReason::class, 'invalid-operation invalid-patch missing-member result-invalid '
                . 'stale-tree test-failed',
            ],
            'CarveReversiblePatchError' => [
                ReversiblePatchReason::class, 'invalid-patch replay-refused result-fingerprint-mismatch stale-input '
                . 'unsupported-version',
            ],
            'CarveSourcePatchError' => [
                SourcePatchErrorReason::class, 'ambiguous-insertion invalid-fingerprint invalid-patch '
                . 'invalid-utf8-boundary out-of-bounds out-of-order-or-overlap '
                . 'stale-source unsupported-version',
            ],
            'CarveTreeError' => [
                TreeErrorReason::class, 'invalid-annotations invalid-envelope invalid-extension invalid-value '
                . 'json-number json-syntax misplaced-node not-a-tree reader-check '
                . 'too-deep unknown-field unknown-node-type unknown-required-extension '
                . 'unsupported-version',
            ],
            'ImportInputError' => [ImportInputReason::class, 'input-too-long invalid-encoding invalid-input too-deep'],
        ];
    }

    /**
     * @param class-string<\BackedEnum> $enum
     * @param string $codes The codes of the row, sorted, separated by spaces.
     */
    #[DataProvider('reasonRows')]
    public function testReasonEnumHoldsExactlyTheCodesOfItsRow(string $enum, string $codes): void
    {
        $values = array_map(static fn (BackedEnum $case): string|int => $case->value, $enum::cases());
        sort($values);

        $this->assertSame(explode(' ', $codes), $values);
    }

    public function testInputErrorNamesProfileAndLimit(): void
    {
        try {
            Carve::render(str_repeat('a', 10001), new Options(profile: RenderProfile::Minimal));
            $this->fail('no CarveInputError');
        } catch (CarveInputError $e) {
            $this->assertSame([RenderProfile::Minimal, 10000], [$e->profile, $e->limit]);
        }
    }

    public function testOptionErrorNamesOptionPathAndReason(): void
    {
        try {
            Carve::render('a', new Options(alignTables: true));
            $this->fail('no CarveOptionError');
        } catch (CarveOptionError $e) {
            $this->assertSame(['alignTables', '/alignTables', OptionErrorReason::UnreadOption], [$e->option, $e->path, $e->reason]);
        }
    }

    public function testUnknownDirectionIsAnOptionError(): void
    {
        $this->assertSame(PatchDirection::Inverse, (new ReversibleTreePatchReader())->direction('inverse'));
        try {
            (new ReversibleTreePatchReader())->direction('sideways');
            $this->fail('no CarveOptionError');
        } catch (CarveOptionError $e) {
            $this->assertSame(['direction', '/direction', OptionErrorReason::InvalidValue], [$e->option, $e->path, $e->reason]);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string, \MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason}>
     */
    public static function sourcePatches(): array
    {
        $fingerprint = 'sha256:' . str_repeat('0', 64);
        $patch = ['version' => 2, 'sourceFingerprint' => $fingerprint, 'sourceBytes' => 1, 'targetTreeFingerprint' => $fingerprint];

        return [
            'unknown field' => [$patch + ['edits' => [], 'extra' => 1], '/extra', SourcePatchErrorReason::InvalidPatch],
            'version no count' => [['version' => 'two'] + $patch + ['edits' => []], '/version', SourcePatchErrorReason::UnsupportedVersion],
            'start no count' => [
                $patch + ['edits' => [['startOffset' => -1.5, 'endOffset' => 0, 'replacement' => '']]],
                '/edits/0/startOffset', SourcePatchErrorReason::OutOfBounds,
            ],
            'replacement no text' => [
                $patch + ['edits' => [['startOffset' => 0, 'endOffset' => 0, 'replacement' => 1]]],
                '/edits/0/replacement', SourcePatchErrorReason::InvalidPatch,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason $reason
     * @param string $path
     */
    #[DataProvider('sourcePatches')]
    public function testSourcePatchReaderRefusesWithPathAndReason(array $data, string $path, SourcePatchErrorReason $reason): void
    {
        try {
            (new SourcePatchReader())->fromJson((string)json_encode($data));
            $this->fail('no CarveSourcePatchError');
        } catch (CarveSourcePatchError $e) {
            $this->assertSame([$path, $reason], [$e->path, $e->reason]);
        }
    }

    public function testSourcePatchReaderRefusesTextThatIsNoObject(): void
    {
        foreach (['{', '[]', '"patch"'] as $json) {
            try {
                (new SourcePatchReader())->fromJson($json);
                $this->fail('no CarveSourcePatchError for ' . $json);
            } catch (CarveSourcePatchError $e) {
                $this->assertSame(['', SourcePatchErrorReason::InvalidPatch], [$e->path, $e->reason]);
            }
        }
    }

    /**
     * @return array<string, array{string, string, \MarkupCarve\Carve\Json\TreeErrorReason}>
     */
    public static function refusedTrees(): array
    {
        return [
            'no object' => ['[]', '', TreeErrorReason::NotATree],
            'envelope of a text node' => ['{"astVersion":"3.0","document":{"type":"text","value":"x"}}', '', TreeErrorReason::NotATree],
            'unknown core type' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"widget"}]}', '/children/0',
                TreeErrorReason::UnknownNodeType,
            ],
            'field the schema does not name' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[],'
                . '"color":"red"}]}', '/children/0/color', TreeErrorReason::UnknownField,
            ],
            'block among inlines' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":'
                . '[{"type":"paragraph","children":[]}]}]}', '/children/0/children/0', TreeErrorReason::MisplacedNode,
            ],
            'not JSON' => ['{', '', TreeErrorReason::JsonSyntax],
            'unknown core type in an envelope' => [
                '{"astVersion":"3.0","document":{"type":"document","astVersion":"3.0","children":[{"type":"widget"}]}}',
                '/document/children/0', TreeErrorReason::UnknownNodeType,
            ],
            'extension name without a dot' => [
                '{"type":"document","astVersion":"3.0","children":[],'
                . '"extensions":[{"name":"bad","required":false,"version":"1","slots":[]}]}',
                '/extensions/0/name', TreeErrorReason::InvalidExtension,
            ],
            'extra member of an envelope declaration' => [
                '{"astVersion":"3.0","document":{"type":"document","astVersion":"3.0","children":[]},'
                . '"extensions":[{"name":"a.b","required":false,"version":"1","slots":[],"x":1}]}',
                '/extensions/0/x', TreeErrorReason::InvalidExtension,
            ],
            'unknown envelope member' => [
                '{"astVersion":"3.0","document":{"type":"document","astVersion":"3.0","children":[]},"x":1}', '/x',
                TreeErrorReason::InvalidEnvelope,
            ],
        ];
    }

    #[DataProvider('refusedTrees')]
    public function testTreeErrorCarriesTheCodeOfItsFailure(string $json, string $path, TreeErrorReason $reason): void
    {
        try {
            Carve::decodeTree($json);
            $this->fail('no CarveTreeError');
        } catch (CarveTreeError $e) {
            $this->assertSame([$path, $reason], [$e->path, $e->reason]);
        }
    }

    public function testMigrationJsonBeyondTheDecoderDepthIsTooDeep(): void
    {
        $lists = str_repeat('[', DeepJson::DEPTH) . str_repeat(']', DeepJson::DEPTH);
        $json = '{"type":"document","astVersion":"3.0","children":' . $lists . '}';
        try {
            Carve::migrateTree($json);
            $this->fail('no CarveTreeError');
        } catch (CarveTreeError $e) {
            $this->assertSame(['', TreeErrorReason::TooDeep], [$e->path, $e->reason]);
        }
    }

    public function testImportErrorsNameTheirFormat(): void
    {
        try {
            Carve::importDocument(str_repeat('a', 262145), ...Opts::import(['from' => 'bbcode']));
            $this->fail('no ImportInputError');
        } catch (ImportInputError $e) {
            $this->assertSame([ImportFormat::Bbcode, ImportInputReason::InputTooLong], [$e->from, $e->reason]);
        }
        try {
            Carve::importDocument('<p>a</p><p>b</p>', ...Opts::import(['from' => 'html', 'maxNodes' => 1]));
            $this->fail('no ImportLimitError');
        } catch (ImportLimitError $e) {
            $this->assertSame([ImportFormat::Html, ImportLimitOption::MaxNodes, 1], [$e->from, $e->option, $e->limit]);
        }
    }
}
