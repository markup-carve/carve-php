<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-016, C2-H-062: under `sourceLines` a captioned claimed fence renders on readonly nodes in every form. A parse
 * resolved again with other render options keeps the own lines of its captioned blocks; a decoded tree, which has no
 * own lines, writes the block's position as a captioned code block does.
 */
final class ClaimedFenceOwnLinesTest extends TestCase
{
    /**
     * @var string
     */
    private const FIGURE = "Intro.\n\n{#f .w}\n```mermaid\nA --> B\n```\n^ Figure #: A *diagram*\n\nSee </#f>.\n";

    /**
     * @var array<string, mixed>
     */
    private const CLAIMED = ['extensions' => ['carve.fencedRender.mermaid'], 'sourceLines' => true];

    /**
     * @var array<string, mixed>
     */
    private const RENDERER = ['renderers' => ['carve.fencedRender.mermaid' => 'standard']];

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function reResolved(): array
    {
        return [
            'claimed fence with a renderer' => [self::CLAIMED + self::RENDERER, self::CLAIMED],
            'claimed fence with a renderer under a shift' => [self::CLAIMED + self::RENDERER + ['headingShift' => 1], self::CLAIMED],
            'captioned code block without heading ids' => [['sourceLines' => true, 'headingIds' => 'off'], ['sourceLines' => true]],
        ];
    }

    /**
     * @param array<string, mixed> $render
     * @param array<string, mixed> $parse
     */
    #[DataProvider('reResolved')]
    public function testAParseResolvedAgainKeepsTheOwnLines(array $render, array $parse): void
    {
        [$options, $host] = Opts::render($render);
        $tree = Carve::parse(self::FIGURE, Opts::of(Corpus::parseOptions($parse)));

        $readonly = (new ReadonlyHtml())->result($tree, $options, $host);
        self::assertNotNull($readonly);
        self::assertSame(Carve::render(self::FIGURE, $options, $host), $readonly->html);
        self::assertStringContainsString('data-source-line="4"', $readonly->html);
        self::assertNotNull((new ReadonlyTransforms())->of($tree, [self::identity()], $options, $host));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function decoded(): array
    {
        return [
            'with a renderer' => [self::CLAIMED + self::RENDERER],
            'without a renderer' => [self::CLAIMED],
        ];
    }

    /**
     * @param array<string, mixed> $map
     */
    #[DataProvider('decoded')]
    public function testADecodedTreeWritesTheBlockPosition(array $map): void
    {
        [$options, $host] = Opts::render($map);
        $parseOptions = Opts::of(Corpus::parseOptions($map));
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse(self::FIGURE, $parseOptions)), $parseOptions);
        $plain = Carve::decodeTree(Carve::encodeTree(Carve::parse(self::FIGURE)));

        $readonly = (new ReadonlyHtml())->result($tree, $options, $host);
        self::assertNotNull($readonly);
        self::assertNotNull((new ReadonlyTransforms())->of($tree, [self::identity()], $options, $host));
        $line = self::preLine($readonly->html);
        self::assertSame('3', $line);
        self::assertSame(self::preLine(Carve::render($plain, ...Opts::render(['sourceLines' => true]))), $line);
    }

    /**
     * The source line of the first `<pre>`.
     */
    private static function preLine(string $html): ?string
    {
        return preg_match('/<pre[^>]* data-source-line="(\\d+)"/', $html, $m) === 1 ? $m[1] : null;
    }

    private static function identity(): DocumentTransform
    {
        return new DocumentTransform('identity', static fn (Document $view): Document => $view);
    }
}
