<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-X-092: at most 256 renderer calls run inside each other. The next one fails, so its node writes its fallback.
 */
final class NestedRendererCallsTest extends TestCase
{
    private int $calls = 0;

    /**
     * @param string $form
     * @param int $quotes
     */
    #[TestWith(['bare', 0])]
    #[TestWith(['quote', 256])]
    #[TestWith(['inline', 256])]
    public function testARendererThatReturnsItsNodeEndsAtTheLimit(string $form, int $quotes): void
    {
        $options = $this->options(static fn (Node $node, RenderHost $host): OutputNode => match (true) {
            $node instanceof InlineExtension => $host->inlines([new Strong([$node])]),
            $node instanceof BlockExtension => $host->blocks([$form === 'bare' ? $node : new BlockQuote([$node])]),
            default => $host->blocks([]),
        });
        $source = $form === 'inline' ? ":loop[f]\n" : "::: loop\nf\n:::\n";

        $result = Carve::renderWithDiagnostics($source, $options);

        self::assertSame(256, $this->calls);
        self::assertSame($quotes, substr_count($result->html, $form === 'inline' ? '<strong>' : '<blockquote>'));
        self::assertSame(1, substr_count($result->html, 'f'));
        self::assertCount(1, $result->diagnostics);
        self::assertSame('extension-renderer-failed', $result->diagnostics[0]->code->value);
        self::assertStringContainsString('renderer calls nested deeper than 256', $result->diagnostics[0]->message);

        $this->calls = 0;
        self::assertSame($result->html, Engine::render($source, $options));
        self::assertSame(256, $this->calls);
    }

    /**
     * The use that reached the limit is not called again inside its own call, so the calls do not double at every level.
     */
    #[TestWith([2, 257])]
    #[TestWith([3, 513])]
    public function testARendererThatReturnsItsNodeSeveralTimesEnds(int $times, int $fallbacks): void
    {
        $options = $this->options(function (Node $node, RenderHost $host) use ($times): OutputNode {
            assert($node instanceof BlockExtension);

            // Ends a render without the rule, which would take 2 ** 256 calls.
            return $this->calls > 1000 ? new Element('hr') : $host->blocks(array_fill(0, $times, $node));
        });

        $result = Carve::renderWithDiagnostics("::: loop\nf\n:::\n", $options);

        self::assertSame(256, $this->calls);
        self::assertSame($fallbacks, substr_count($result->html, 'f'));

        $this->calls = 0;
        self::assertSame($result->html, Engine::render("::: loop\nf\n:::\n", $options));
        self::assertSame(256, $this->calls);
    }

    /**
     * A node that a renderer keeps from its first call, or builds once, is the same node in every later call.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAKeptNodeIsTheSameNode(bool $built): void
    {
        $kept = null;
        $options = $this->options(function (Node $node, RenderHost $host) use (&$kept, $built): OutputNode {
            assert($node instanceof BlockExtension);
            $kept ??= $built ? self::block('x.loop') : $node;

            return $this->calls > 1000 ? new Element('hr') : $host->blocks([new BlockQuote([$kept]), $kept]);
        });
        $source = "::: loop\nf\n:::\n";

        $html = Carve::renderWithDiagnostics($source, $options)->html;
        $calls = $this->calls;
        self::assertLessThanOrEqual(257, $calls);

        $kept = null;
        $this->calls = 0;
        self::assertSame($html, Engine::render($source, $options));
        self::assertSame($calls, $this->calls);
    }

    public function testAnotherUseOfTheNodeOutsideItsOwnCallIsCalledAgain(): void
    {
        $inner = null;
        $options = $this->options(
            static function (Node $node, RenderHost $host) use (&$inner): OutputNode {
                $inner ??= self::block('x.other');

                return $host->blocks([$inner, $inner]);
            },
            static function (Node $node, RenderHost $host): OutputNode {
                assert($node instanceof BlockExtension);

                return $host->blocks([$node]);
            },
        );

        $result = Carve::renderWithDiagnostics("::: loop\nf\n:::\n", $options);

        // The first use runs into the limit. The second is called once, and its own call then stops.
        self::assertSame(1 + 255 + 1, $this->calls);
        self::assertSame(2, substr_count($result->html, 'f'));
    }

    public function testTwoRenderersThatLeadToEachOther(): void
    {
        $other = self::block('x.other');
        $first = null;
        $options = $this->options(
            static function (Node $node, RenderHost $host) use ($other, &$first): OutputNode {
                assert($node instanceof BlockExtension);
                $first ??= $node;

                return $host->blocks([$other]);
            },
            static function (Node $node, RenderHost $host) use (&$first): OutputNode {
                assert($first instanceof BlockExtension);

                return $host->blocks([$first]);
            },
        );

        $result = Carve::renderWithDiagnostics("::: loop\nf\n:::\n", $options);

        self::assertSame(256, $this->calls);
        self::assertCount(1, $result->diagnostics);
        self::assertSame('extension-renderer-failed', $result->diagnostics[0]->code->value);
    }

    public function testTheLimitItselfIsNoFailure(): void
    {
        $depth = 0;
        $options = $this->options(static function (Node $node, RenderHost $host) use (&$depth): OutputNode {
            assert($node instanceof BlockExtension);

            return ++$depth < 256 ? $host->blocks([$node]) : new Element('hr');
        });

        $result = Carve::renderWithDiagnostics("::: loop\nf\n:::\n", $options);

        self::assertSame(['<hr>', []], [$result->html, $result->diagnostics]);
    }

    public function testSiblingsAndFailedCallsDoNotCount(): void
    {
        $options = $this->options(static function (Node $node, RenderHost $host): OutputNode {
            static $call = 0;
            assert($node instanceof BlockExtension);

            return ++$call % 2 === 0 ? throw new RuntimeException('x') : $host->blocks($node->fallback);
        });

        $result = Carve::renderWithDiagnostics(str_repeat("::: loop\nf\n:::\n\n", 600), $options);

        self::assertSame(600, $this->calls);
        foreach ($result->diagnostics as $diagnostic) {
            self::assertStringContainsString('renderer failed: x', $diagnostic->message);
        }
    }

    /**
     * @param \Closure $note A renderer of both forms of `loop`, in the shape of `NodeRenderer::render()`.
     * @param \Closure|null $other The renderer of `x.other`.
     */
    private function options(Closure $note, ?Closure $other = null): Options
    {
        $counted = fn (Closure $call): Closure => function (Node $node, RenderHost $host) use ($call): OutputNode {
            $this->calls++;

            return $call($node, $host);
        };
        $definitions = [
            new ExtensionDefinition(
                'x.loop',
                '1',
                matcher: new Matcher(BlockExtensionForm::Div, 'loop'),
                transform: static fn (Claim $claim): BlockExtension => self::block('x.loop'),
                renderer: $counted($note),
            ),
            new ExtensionDefinition(
                'x.inline',
                '1',
                matcher: new Matcher(InlineExtensionForm::Inline, 'loop'),
                transform: static fn (Claim $claim): InlineExtension => new InlineExtension([], 'x.inline', '1', fallback: [new Text('f')]),
                renderer: $counted($note),
            ),
        ];
        if ($other !== null) {
            $definitions[] = new ExtensionDefinition('x.other', '1', renderer: $counted($other));
        }

        return new Options(extensions: $definitions);
    }

    private static function block(string $name): BlockExtension
    {
        return new BlockExtension([], $name, [new Paragraph([new Text('f')])], '1');
    }
}
