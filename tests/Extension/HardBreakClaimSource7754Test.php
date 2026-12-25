<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-026, C2-W-081: the recorded source of a claimed hard-break div (carve-php#7754, carve#8629).
 */
final class HardBreakClaimSource7754Test extends TestCase
{
    /**
     * @param string $source
     * @param list<string> $bodies The recorded bodies in document order.
     */
    #[DataProvider('claims')]
    public function testRecordsTheBody(string $source, array $bodies): void
    {
        $options = new Options(extensions: array_map(self::definition(...), ['details', 'spoiler', 'box', 'hardbreaks']));
        $found = [];
        foreach ((new NodeWalker(Carve::parse($source, $options)))->walk() as $node) {
            if ($node instanceof BlockExtension) {
                $found[] = $node->source?->body;
            }
        }

        $this->assertSame($bodies, $found);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function claims(): iterable
    {
        yield 'authored backslash' => ["{.hardbreaks}\n::: details\na\\\nb\n:::\n", ["a\\\nb\n"]];
        yield 'bare line end' => ["{.hardbreaks}\n::: details\na\nb\n:::\n", ["a\\\nb\n"]];
        yield 'another class before' => ["{.k .hardbreaks}\n::: details\na\nb\n:::\n", ["a\\\nb\n"]];
        yield 'another class behind, so the class form' => ["{.hardbreaks .k}\n::: details\na\nb\n:::\n", ["a\\\nb\n"]];
        yield 'a title, so the class form' => [
            "{.hardbreaks}\n::: spoiler \"a *b* c\"\nterm\n: |= A |= B |\n:::\n",
            ["term\\\n: |= A |= B |\n"],
        ];

        yield 'a label, so the class form' => ["{.hardbreaks}\n::: details [L]\na\nb\n:::\n", ["a\\\nb\n"]];
        yield 'claimed by the class' => ["::: hardbreaks\na\nb\n:::\n", ["a\nb\n"]];

        yield 'inside another claimed div' => [
            ":::: spoiler\n{.hardbreaks}\n::: box\nterm\n: para\n:::\n::::\n",
            ["{.hardbreaks}\n::: box\nterm\\\n: para\n:::\n", "term\\\n: para\n"],
        ];

        yield 'reference to a heading of the outer div' => [
            ":::: details\n= Hello\n\n::: details\n[see][Hello]\n:::\n::::\n",
            ["= Hello\n\n::: details\n[see][Hello]\n:::\n", "[see][Hello]\n"],
        ];
    }

    /**
     * The writer checks a recorded source against the same spelling, so the claimed div keeps its form.
     */
    #[DataProvider('claimedByTheClass')]
    public function testADivClaimedByTheClassKeepsItsForm(string $source): void
    {
        $options = new Options(extensions: [self::definition('hardbreaks')]);
        $written = Carve::writeWithDiagnostics(Carve::parse($source, $options), $options);

        $this->assertSame($source, Carve::format($source, $options));
        $this->assertSame([$source, []], [$written->source, $written->diagnostics]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function claimedByTheClass(): iterable
    {
        yield 'own opener' => ["::: hardbreaks\na\nb\n:::\n"];
        yield 'a title' => ["::: hardbreaks \"T\"\na\\\nb\n:::\n"];
        yield 'a label' => ["::: hardbreaks [L]\na\\\nb\n:::\n"];
    }

    /**
     * A mention resolver takes the claim through the engine tree.
     */
    public function testATransformReadsTheSameBodyWithAMentionResolver(): void
    {
        $bodies = [];
        $definition = new ExtensionDefinition(
            'x.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim) use (&$bodies): BlockExtension {
                $bodies[] = $claim->source->body;

                return new BlockExtension(children: [], name: 'x.box', fallback: [], version: '1');
            },
        );
        $source = "{.hardbreaks}\n::: box\na\nb\n:::\n\n{.hardbreaks}\n::: box [L]\na\nb\n:::\n";
        foreach ([null, new Social(resolveMention: static fn (): ?string => null)] as $social) {
            Carve::render($source, new Options(extensions: [$definition], social: $social));
        }

        $this->assertSame(["a\\\nb\n", "a\\\nb\n", "a\\\nb\n", "a\\\nb\n"], $bodies);
    }

    #[DataProvider('nested')]
    public function testAnInnerBlockLeavesTheLineEndsBehindItBare(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nested(): iterable
    {
        yield 'a hard-break block' => [":::: \\\n::: \\\nx\ny\n:::\n\na\nb\n::::\n"];
        yield 'a line block' => [":::: \\\n::: |\nx\ny\n:::\n\na\nb\n::::\n"];
    }

    private static function definition(string $name): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'x.' . $name,
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, $name),
            transform: static function (Claim $claim) use ($name): BlockExtension {
                $core = $claim->typedNode();
                $children = $core instanceof Div ? $core->children : [];

                return new BlockExtension(children: $children, name: 'x.' . $name, fallback: $children, version: '1');
            },
        );
    }
}
