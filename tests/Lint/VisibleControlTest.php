<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class VisibleControlTest extends TestCase
{
    public function testVisibleTitleAndQuotedCode(): void
    {
        $this->assertSame([[11, 14]], $this->ranges("::: note \"x\u{2066}\"\nbody\n:::\n"));
        $this->assertSame([[9, 12]], $this->ranges("> ```\n> x\u{2066}\n> ```\n"));
    }

    public function testCodeTitleIsExcludedAndBodyUsesSourceOffsets(): void
    {
        $source = "> ```js \"a\u{202E}b\"\r\n> é\u{2066}\r\n> x\u{2069}\r\n> ```\r\n";
        $this->assertSame([[21, 24], [29, 32]], $this->ranges($source));
    }

    public function testOnlyBodyAndVisibleCaptionTextAreReported(): void
    {
        $source = "{#id}\n```js \"a\u{2066}\"\nx\u{2067}\n```\n%% y\u{2068}\n^ cap\u{2069}\n";
        $this->assertSame([[20, 23], [41, 44]], $this->ranges($source));
    }

    public function testMalformedBytesDoNotHideControlsOrShiftOffsets(): void
    {
        $source = "> ```\n> x\u{2066}\n> y\n> z\xFF\u{202E}\n> ```\n";
        $this->assertSame([[9, 12], [21, 24]], $this->ranges($source));
    }

    public function testCodeTitleInsideAnExtensionTitleSlot(): void
    {
        $extension = new ExtensionDefinition(
            'example.card',
            '1',
            ['title'],
            matcher: new Matcher(BlockExtensionForm::Div, 'card'),
            transform: function (Claim $claim): BlockExtension {
                $div = $claim->typedNode();
                $this->assertInstanceOf(Div::class, $div);
                $code = $div->children[0];
                $this->assertInstanceOf(CodeBlock::class, $code);

                $code = $code->withValue("\u{2068}" . ltrim($code->value));

                return new BlockExtension(
                    [],
                    'example.card',
                    [$code],
                    '1',
                    slots: new NodeSlots(['title' => [$code]]),
                );
            },
        );
        $source = "::: card\n```js \"x\u{2066}\"\n\ny\u{2067}\n```\n:::\n";
        $this->assertSame([[24, 27]], $this->ranges($source, new Options(extensions: [$extension])));
    }

    public function testInlineAttributesInVisibleTitlesAreExcluded(): void
    {
        $source = "::: note \"`x\u{2067}`{title='a\u{2066}'}\"\nbody\n:::\n";
        $this->assertSame([[12, 15]], $this->ranges($source));
    }

    public function testAttributedQuoteWithInterveningComment(): void
    {
        $source = "{#a}\n%% comment\n> ```\n> x\n> ```\n> %% \u{2066}\n> ^ cap\n";
        $this->assertSame([], $this->ranges($source));
    }

    public function testInlineCloserIgnoresShorterRunsAndTicksInAttributes(): void
    {
        $source = "``x`a\u{2067}``{title='a`\u{2066}'}\n";
        $this->assertSame([[5, 8]], $this->ranges($source));
    }

    public function testTaskMarkerIsNotAQuotePrefix(): void
    {
        $source = "- [>] ```\n  > ```\n  x\u{2066}more text\n  ```\n";
        $this->assertSame([[21, 24]], $this->ranges($source));
        $this->assertSame([], $this->ranges("- [>] ```\n  ```\n  %% \u{2066}\n  ^ cap\n"));
    }

    /**
     * @return list<array{int, int}>
     */
    private function ranges(string $source, ?Options $options = null): array
    {
        $ranges = [];
        foreach (Carve::lint($source, $options) as $finding) {
            if ($finding->code->value === 'bidi-control-in-source') {
                $this->assertNotNull($finding->range);
                $ranges[] = [$finding->range->startOffset, $finding->range->endOffset];
            }
        }

        return $ranges;
    }
}
