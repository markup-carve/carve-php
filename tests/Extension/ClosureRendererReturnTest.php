<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * A renderer closure that returns something other than an `Output\OutputNode` fails; the fallback is written and the
 * diagnostic names the returned type.
 */
final class ClosureRendererReturnTest extends TestCase
{
    public function testNonOutputReturnThrows(): void
    {
        $definition = new ExtensionDefinition(
            'x.bad',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'bad'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [],
                name: 'x.bad',
                fallback: [$claim->typedNode()],
                version: '1',
            ),
            renderer: static fn (): string => '<b>raw</b>',
        );

        $result = Carve::renderWithDiagnostics("::: bad\n:::\n", new Options(extensions: [$definition]));

        self::assertSame("<div class=\"bad\">\n\n</div>", $result->html);
        self::assertCount(1, $result->diagnostics);
        self::assertSame('extension-renderer-failed', $result->diagnostics[0]->code->value);
        self::assertSame(
            'the extension x.bad renderer failed: the renderer closure returned string, not an Output\\OutputNode;'
            . ' its fallback is written unresolved',
            $result->diagnostics[0]->message,
        );
    }
}
