<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-058, C2-N-080: the writer writes an include as its directive and reports no loss for its children, so a link
 * in an included file is not compared with the definitions of the file that includes it.
 */
final class IncludedLinkLabels7974Test extends TestCase
{
    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function documents(): array
    {
        return [
            'the same label in both files' => [
                "[a][x]\n\n[x]: https://one.example\n\n{{ part.crv }}\n",
                ['part.crv' => "[b][x]\n\n[x]: https://two.example\n"],
            ],
            'the label in the included file only' => [
                "a\n\n{{ part.crv }}\n",
                ['part.crv' => "[b][x]\n\n[x]: https://two.example\n"],
            ],
            'an include in a container' => [
                "[a][x]\n\n[x]: https://one.example\n\n> {{ part.crv }}\n",
                ['part.crv' => "[b][x]\n\n[x]: https://two.example\n"],
            ],
            'a nested include' => [
                "[a][x]\n\n[x]: https://one.example\n\n{{ part.crv }}\n",
                ['part.crv' => "[b][x]\n\n{{ deep.crv }}\n\n[x]: https://two.example\n", 'deep.crv' => "[c][x]\n\n[x]: /three\n"],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    #[DataProvider('documents')]
    public function testTheTreeWritesBackAsItsSource(string $source, array $files): void
    {
        $tree = Carve::parse($source, new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        )));

        self::assertSame($source, Carve::write($tree));
        self::assertSame($source, Carve::write(Carve::decodeTree(Carve::encodeTree($tree))));
    }

    public function testALinkBesideTheIncludeIsStillCompared(): void
    {
        $json = Carve::encodeTree(Carve::parse("[a][x]\n\n[x]: https://one.example\n\n{{ part.crv }}\n"));
        $changed = preg_replace('~https://one\.example~', 'https://two.example', $json, 1);

        $this->expectException(CarveWriteError::class);
        $this->expectExceptionMessage('/children/0/children/0/href');
        Carve::write(Carve::decodeTree((string)$changed));
    }
}
