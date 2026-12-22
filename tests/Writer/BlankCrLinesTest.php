<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-117: a first line of one CR loses only its own value (carve 8428).
 */
final class BlankCrLinesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function provideSources(): array
    {
        $first = '/children/0/children/0/value';
        $third = '/children/0/children/2/value';
        $quoted = '/children/0/children/0/children/0/value';

        return [
            'two CR lines' => ["\r\r\n\r", "\r\n\r\n", [$first, $third]],
            'two lines below' => ["\r\r\na\nb", "\r\na\nb\n", [$first]],
            'three lines below' => ["\r\r\na\nb\nc", "\r\na\nb\nc\n", [$first]],
            'two CR lines above text' => ["\r\r\n\r\r\na\nb", "\r\n\r\na\nb\n", [$first, $third]],
            'a later CR' => ["\r\r\na\r\r\nb", "\r\na\r\nb\n", [$first, $third]],
            'no needless escape' => ["\r\r\n!x\nb", "\r\n!x\nb\n", [$first]],
            'block opener' => ["\r\r\n- a\nb", "\r\n\\- a\nb\n", [$first]],
            'quote' => ["> \r\r\n> a\n> b", "> \r\n> a\n> b\n", [$quoted]],
            'quote paragraphs' => [
                "> \r\r\n>\n> z\r",
                "> \r\n>\n> z\r\n",
                [$quoted, '/children/0/children/1/children/0/value'],
            ],
            'authored arrow first' => ["\r\r\n\\---->\nb", "\r\n\\---->\nb\n", [$first]],
            'authored arrow below' => ["\r\r\na\n\\---->", "\r\na\n\\---->\n", [$first]],
            'authored arrow above a last CR' => [
                "\r\r\n\\---->\na\r",
                "\r\n\\---->\na\r\n",
                [$first, '/children/0/children/5/value'],
            ],
            'authored arrow above a pair and a last CR' => [
                "\r\r\n\\---->\n*a*\r",
                "\r\n\\---->\n*a*\r\n",
                [$first, '/children/0/children/6/value'],
            ],
            'authored arrow above a last CR only' => ["\\---->\na\r", "\\---->\na\r\n", ['/children/0/children/3/value']],
            'authored arrow above two CRs' => [
                "\r\r\n\\---->\na\r\r",
                "\r\n\\---->\na\r\r\n",
                [$first, '/children/0/children/5/value'],
            ],
            'authored arrow above a last line of one CR' => [
                "\r\r\n\\---->\na\n\r",
                "\r\n\\---->\na\n\r\n",
                [$first, '/children/0/children/7/value'],
            ],
            'collapsed reference above a last CR' => [
                "\r\r\n^ ^[\\][^[{,]][]\r",
                "\r\n\\^ ^[\\][^[{,]][]\r\n",
                [$first, '/children/0/children/4/value'],
            ],
            'collapsed reference before a CR' => [
                "^ ^[\\][^[ab]][]\r",
                "\\^ ^[\\][^[ab]][]\r\n",
                ['/children/0/children/2/value'],
            ],
            'collapsed reference in a heading before a CR' => [
                "= ^ ^[\\][^[{,]][]\r",
                "= ^ ^[\\][^[{,]][]\r\n",
                ['/children/0/children/2/value'],
            ],
            'authored arrow in a heading before a CR' => [
                "= \\---->\r",
                "= \\---->\r\n",
                ['/children/0/children/2/value'],
            ],
            'authored arrow behind a block opener' => [
                "\r\r\n> \\---->\n> b",
                "\r\n\\> \\---->\n> b\n",
                [$first],
            ],
            'collapsed reference behind a block opener' => [
                "\r\r\n- ^ ^[\\][^[{,]][]\n- b",
                "\r\n\\- ^ ^[\\][^[{,]][]\n\\- b\n",
                [$first],
            ],
            'collapsed reference above an arrow before a CR' => [
                "\r\r\n+ ^ ^[\\][^[{,]][]\n\\---->\r",
                "\r\n+ ^ ^[\\][^[{,]][]\n\\---->\r\n",
                [$first, '/children/0/children/7/value'],
            ],
            'number sign heading before a CR' => [
                "# \\----> ^[\\][^[a]][]\r",
                "= \\----> ^[\\][^[a]][]\r\n",
                ['/children/0/children/4/value'],
            ],
            'authored blanks at a line end' => [
                "\r\r\n- ^[\\][^[a]][]\n- b  ",
                "\r\n\\- ^[\\][^[a]][]\n\\- b\n",
                [$first],
            ],
            'authored lint escape before an arrow' => [
                "= \\<u> \\---->\r",
                "= \\<u> \\---->\r\n",
                ['/children/0/children/2/value'],
            ],
            'lint escape of the rounds before a collapsed reference' => [
                "= <u> ^ ^[\\][^[{,]][]\r",
                "= \\<u> ^ ^[\\][^[{,]][]\r\n",
                ['/children/0/children/2/value'],
            ],
            'collapsed reference above a separator the writer adds' => [
                "> = ^ ^[\\][^[{,]][]\n> \\---->\r",
                "> = ^ ^[\\][^[{,]][]\n>\n> \\---->\r\n",
                ['/children/0/children/1/children/2/value'],
            ],
            'caret line with an arrow before a CR' => [
                "^ hi \\---->\r",
                "\\^ hi \\---->\r\n",
                ['/children/0/children/2/value'],
            ],
            'double star pair with an arrow before a CR' => [
                "**hi** \\---->\r",
                "\\*\\*hi** \\---->\r\n",
                ['/children/0/children/2/value'],
            ],
            'authored lint escape above a lazy line' => [
                "1. \\<u> \\---->\n\\---->\r",
                "1. \\<u> \\---->\n   \\---->\r\n",
                ['/children/0/children/0/children/0/children/5/value'],
            ],
            'needless authored escape before an arrow' => [
                "\\! \\---->\r",
                "! \\---->\r\n",
                ['/children/0/children/2/value'],
            ],
            'number signs in a lazy line' => [
                "- a ^ ^[\\][^[{,]][]\n## b \\---->\r",
                "- a ^ ^[\\][^[{,]][]\n  ## b \\---->\r\n",
                ['/children/0/children/0/children/0/children/5/value'],
            ],
            'tag behind an ordered marker' => [
                "\r\r\n1. \\{#a}*x*\n1. b",
                "\r\n1\\. \\{#a}*x*\n1\\. b\n",
                [$first],
            ],
            'tag behind a later CR' => [
                "\r\r\na\r\r\n\\{#a}*x*\nb",
                "\r\na\r\n\\{#a}*x*\nb\n",
                [$first, $third],
            ],
            'authored arrow in a quote' => ["> \r\r\n> *a*\n> \\---->", "> \r\n> *a*\n> \\---->\n", [$quoted]],
        ];
    }

    /**
     * @param string $source
     * @param string $expected
     * @param list<string> $paths
     */
    #[DataProvider('provideSources')]
    public function testLosses(string $source, string $expected, array $paths): void
    {
        $result = Carve::formatWithDiagnostics($source);
        $lost = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->channel === Channel::RenderLoss) {
                $this->assertSame('field-unspellable', $entry->code->value);
                $lost[] = $entry->path;
            }
        }
        $this->assertSame($expected, $result->source);
        $this->assertSame($paths, $lost);
    }

    /**
     * C2-W-117: a loss in another block leaves the authored arrow of the paragraph alone.
     */
    public function testOtherBlockLosesItsStructure(): void
    {
        $result = Carve::formatWithDiagnostics("\r\r\n\\---->\na\r\r\nb\n\n- \r");

        $this->assertSame("\r\n\\---->\na\r\nb\n\n- \r\n", $result->source);
        $this->assertSame(
            ['/children/0/children/0/value', '/children/0/children/5/value', '/children/1/children/0/children/0/children/0'],
            array_map(static fn ($entry): string => $entry->path, $result->diagnostics),
        );
    }
}
