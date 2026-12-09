<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-079: under `roundtrip` a render that reports losses writes expanded includes from readonly nodes and reports
 * each one no expanded include holds, as the engine path does.
 */
final class ReadonlyRoundtripIncludeTest extends TestCase
{
    /**
     * @var array<string, array{text: string}>
     */
    private const FILES = [
        'a.crv' => ['text' => "x\n"],
        'b.crv' => ['text' => "{{ a.crv }}\n\ny\n"],
    ];

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function sources(): array
    {
        return [
            'one include' => ["{{ a.crv }}\n", ['roundtrip' => true], ['/children/0']],
            'nested include, reported once' => ["{{ b.crv }}\n", ['roundtrip' => true], ['/children/0']],
            'includes in a quote and a list' => [
                "> {{ a.crv }}\n\n- {{ b.crv }}\n",
                ['roundtrip' => true],
                ['/children/0/children/0', '/children/1/children/0/children/0'],
            ],
            // C2-H-165: a quote the profile degrades writes its text and holds no include.
            'include in a degraded quote' => ["> {{ a.crv }}\n", ['roundtrip' => true, 'profile' => 'minimal'], []],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $map
     * @param list<string> $paths
     */
    #[DataProvider('sources')]
    public function testExpandedIncludesAreReportedFromReadonlyNodes(string $source, array $map, array $paths): void
    {
        [$options, $host] = Opts::render(Corpus::caseOptions(['options' => $map, 'files' => self::FILES]));
        $result = (new ReadonlyHtml())->ofSource($source, $options, true, $host);
        $engine = Engine::renderWithDiagnostics($source, $options, $host);

        $this->assertNotNull($result);
        $this->assertSame($engine->html, $result->html);
        $this->assertSame(
            array_map(static fn ($entry): string => (string)json_encode($entry), $engine->diagnostics),
            array_map(static fn ($entry): string => (string)json_encode($entry), $result->diagnostics),
        );
        $reported = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code === 'include-expanded-roundtrip') {
                $reported[] = (string)$entry->path;
            }
        }
        sort($reported);
        $this->assertSame($paths, $reported);
    }
}
