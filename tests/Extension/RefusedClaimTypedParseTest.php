<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (C1b final): a transform that gives no valid extension node keeps the claimed core node and reports
 * `extension-fallback-rendered` on the typed parse (C2-X-050), as the engine parse did.
 */
final class RefusedClaimTypedParseTest extends TestCase
{
    /**
     * @var string
     */
    private const REFUSED = 'Invalid transform of test.box; the core source node was retained';

    /**
     * @var string
     */
    private const DUPLICATE = 'Duplicate authored id "a": the first node in document order wins id lookup. Change one id.';

    public function testTheCoreNodeStaysAndTheParseReportsIt(): void
    {
        $options = self::options();
        $source = "- ::: box\n  in\n  :::\n";
        $parse = new TypedParse(
            (new OptionsConverter($options))->toInternalFor(['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );
        $result = $parse->parse($source, true);

        $list = $result->tree->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        $item = $list->children[0];
        self::assertInstanceOf(ListItem::class, $item);
        self::assertInstanceOf(Div::class, $item->children[0]);
        self::assertSame(
            [['extension-fallback-rendered', '/children/0/children/0/children/0', 2, 20, self::REFUSED]],
            self::entries($result->diagnostics),
        );
    }

    public function testTheRefusalComesBeforeTheDuplicateIds(): void
    {
        $result = Carve::parseWithDiagnostics("{#a}\nx\n\n{#a}\n::: box\ninner\n:::\n", self::options());

        self::assertSame(
            [
                ['extension-fallback-rendered', '/children/1', 8, 30, self::REFUSED],
                ['duplicate-id', '/children/1', 9, 11, self::DUPLICATE],
            ],
            self::entries($result->diagnostics),
        );
    }

    private static function options(): Options
    {
        return new Options(extensions: [
            new ExtensionDefinition(
                'test.box',
                '1',
                matcher: new Matcher(ClaimForm::Div, 'box'),
                transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                    [],
                    'test.other',
                    [new Paragraph([new Text('f')])],
                    '1',
                ),
            ),
        ]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{0: string, 1: string|null, 2: int|null, 3: int|null, 4: string}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): array => [$d->code, $d->path, $d->range?->startOffset, $d->range?->endOffset, $d->message],
            $diagnostics,
        ));
    }
}
