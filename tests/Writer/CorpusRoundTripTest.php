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
    /**
     * carve#8736: comment lines above a lazy line move right on every run.
     *
     * @var list<string>
     */
    private const KNOWN_FAIL = ['CC-9080 (fmt: stable)', 'CC-9081 (fmt: stable)'];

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
            $this->assertSame(self::KNOWN_FAIL, $failed);
        });
    }
}
