<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Held;
use MarkupCarve\Carve\Test\Support\WriterGate;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-002, C2-W-003, C2-A-162: every Carve input of the corpus writes to a source that reads back as an equal tree,
 * and writing that tree again gives the same bytes.
 */
final class CorpusRoundTripTest extends TestCase
{
    // C2-W-146, carve#8287: remove each failure with the hard-break repair in #7521.
    /**
     * @var array<string>
     */
    private const KNOWN_FAILURES = [
        'CC-8192 (fmt: stable)',
        'CC-8193 (fmt: stable)',
        'CC-8194 (fmt: stable)',
        'CC-8196 (fmt: stable)',
    ];

    public function testCorpusRoundTrip(): void
    {
        Held::run('writer-corpus-roundtrip', function (): void {
            $failed = [];
            $inputs = WriterGate::corpusInputs(__DIR__ . '/../../spec/conformance');
            foreach ($inputs as $id => $input) {
                $why = WriterGate::check($input);
                if ($why !== null) {
                    $failed[] = $id . ' (write: ' . $why . ')';
                }
                $why = WriterGate::checkFormat($input);
                if ($why !== null) {
                    $failed[] = $id . ' (fmt: ' . $why . ')';
                }
            }

            $this->assertGreaterThan(500, count($inputs));
            $this->assertSame(self::KNOWN_FAILURES, $failed);
        });
    }
}
