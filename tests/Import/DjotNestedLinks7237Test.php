<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/djot-nested-links-7237.test.ts (carve-js#6043).
final class DjotNestedLinks7237Test extends TestCase
{
    public function testKeepsTheOuterReferenceAroundAnUnresolvedInnerReference(): void
    {
        $input = "[[a][] y][k]\n\n[k]: outer\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($input, $result->source);
        self::assertSame('<p><a href="outer">[a][] y</a></p>', Carve::toHtml($result->source));
    }

    public function testKeepsBothResolvedLinkNodesInsideAReferencedOuterLink(): void
    {
        $result = Carve::importDocument("[a [b](u\nv) c][]\n\n[a b c]: x\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("[a [b](uv) c](x)\n", $result->source);
        self::assertSame('<p><a href="x">a b c</a></p>', Carve::toHtml($result->source));
        self::assertSame([], $result->diagnostics);
    }

    public function testUsesAFullOuterReferenceWhenCollapsedTextWouldNameAnotherKey(): void
    {
        $result = Carve::importDocument("[[a][missing] y][]\n\n[a y]: outer\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("[[a][missing] y][a y]\n\n[a y]: outer\n", $result->source);
        self::assertSame('<p><a href="outer">[a][missing] y</a></p>', Carve::toHtml($result->source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function containers(): array
    {
        return [
            'inline destination' => ['[[a][] y](outer)', "[[a][] y](outer)\n"],
            'list container' => ["- [[a][] y][k]\n\n[k]: outer", "- [[a][] y][k]\n\n[k]: outer\n"],
            'quote container' => ["> [[a][] y][k]\n\n[k]: outer", "> [[a][] y][k]\n\n[k]: outer\n"],
            'sibling links' => ["[[a][] y][k] and [z](u)\n\n[k]: outer", "[[a][] y][k] and [z](u)\n\n[k]: outer\n"],
        ];
    }

    #[DataProvider('containers')]
    public function testKeepsTheOuterDestination(string $input, string $source): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($source, $result->source);
        self::assertStringContainsString('<a href="outer">[a][] y</a>', Carve::toHtml($result->source));
    }

    /**
     * The readiness cases of markup-carve/carve#7265.
     *
     * @return array<string, array{array<string>, string, string}>
     */
    public static function readinessCases(): array
    {
        return [
            'CC-2672' => [
                ['import', '--from', 'djot', '--allow-loss', 'structure-unspellable', '-'],
                "[[a][] y][k]\n\n[k]: outer\n",
                "[[a][] y][k]\n\n[k]: outer\n",
            ],
            'CC-2673' => [['import', '--from', 'djot', '-'], "[a [b](u\nv) c][]\n\n[a b c]: x\n", "[a [b](uv) c](x)\n"],
        ];
    }

    /**
     * @param array<string> $args
     * @param string $stdout
     * @param string $stdin
     */
    #[DataProvider('readinessCases')]
    public function testReadinessCase(array $args, string $stdin, string $stdout): void
    {
        [$status, $out, $err] = self::runCli($args, $stdin);

        self::assertSame(0, $status, $err);
        self::assertSame($stdout, $out);
        self::assertDoesNotMatchRegularExpression('/^carve\[/', $err);
    }

    /**
     * @param array<string> $args
     * @param string $stdin
     *
     * @return array{int, string, string}
     */
    private static function runCli(array $args, string $stdin): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
