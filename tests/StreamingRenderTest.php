<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\StreamOutcome;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StreamingRenderTest extends TestCase
{
    public function testEveryClauseCaseStreamsExactlyItsNormalHtml(): void
    {
        foreach (ClauseCasesTest::cases() as [$row]) {
            self::assertIsString($row['input'] ?? null);
            self::assertIsString($row['case'] ?? null);
            self::assertIsArray($row['options'] ?? null);
            $options = Corpus::parseOptions($row['options']);
            $chunks = [];
            $outcome = Carve::tryRenderHtmlStreaming($row['input'], static function (string $html) use (&$chunks): void {
                $chunks[] = $html;
            }, ...Opts::render($options));
            self::assertSame(StreamOutcome::Complete, $outcome, $row['case']);
            self::assertSame([Carve::render(Opts::doc($row['input']), ...Opts::render($options))], $chunks, $row['case']);
        }
    }

    public function testEmptyOutputStillCallsTheSinkOnce(): void
    {
        $chunks = [];
        self::assertSame(StreamOutcome::Complete, Carve::tryRenderHtmlStreaming('', static function (string $html) use (&$chunks): void {
            $chunks[] = $html;
        }));
        self::assertSame([Carve::render('')], $chunks);
    }

    public function testSinkExceptionsPropagate(): void
    {
        $this->expectException(RuntimeException::class);
        Carve::tryRenderHtmlStreaming('hello', static function (): void {
            throw new RuntimeException('sink failed');
        });
    }
}
