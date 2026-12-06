<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-M-052: a `lang` that is no language tag is the ordinary key `lang` (carve#7533).
final class LangKey7533Test extends TestCase
{
    /**
     * @param string $input
     * @param string $source
     * @param array<string> $codes
     */
    private function assertImport(string $input, string $source, array $codes = []): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'html']));

        $this->assertSame($source, $result->source, $input);
        $this->assertSame($codes, $result->codes(), $input);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: array<string>}>
     */
    public static function caseProvider(): array
    {
        $figure = '<figure lang="%s"><blockquote lang="%s"><p>x</p></blockquote><figcaption>c</figcaption></figure>';
        $dropped = ['import-attribute-dropped'];

        return [
            'CC-2948' => ["<p>x <span lang=\"en_US\">t</span></p>\n<p lang=\"en_US\">y</p>", "x [t]{lang=en_US}\n\n{lang=en_US}\ny\n"],
            'CC-2949' => [
                "<p title=\"t\" lang=\"C.UTF-8\" id=\"i\">x</p>\n<p title=\"t\" lang=\"de-CH\">y</p>",
                "{#i title=t lang=C.UTF-8}\nx\n\n{:de-CH title=t}\ny\n",
            ],
            'CC-2950' => [sprintf($figure, 'en_US', 'de'), "{:de}\n> x\n^ c\n", $dropped],
            'CC-2951' => [sprintf($figure, 'de', 'en_US'), "{lang=en_US}\n> x\n^ c\n", $dropped],
            'two keys' => [sprintf($figure, 'en_US', 'fr_FR'), "{lang=fr_FR}\n> x\n^ c\n", $dropped],
            'two tags' => [sprintf($figure, 'fr', 'de'), "{:de}\n> x\n^ c\n", $dropped],
            'figure only' => [
                '<figure lang="en_US"><blockquote><p>x</p></blockquote><figcaption>c</figcaption></figure>',
                "{lang=en_US}\n> x\n^ c\n",
            ],
        ];
    }

    /**
     * @param string $input
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('caseProvider')]
    public function testCase(string $input, string $source, array $codes = []): void
    {
        $this->assertImport($input, $source, $codes);
    }

    public function testLanguageTagStaysTheLanguagePart(): void
    {
        foreach (['de', 'de-CH-1996', '', '12'] as $tag) {
            $this->assertImport('<p lang="' . $tag . '">y</p>', '{:' . $tag . "}\ny\n");
        }
    }

    public function testOtherValueReadsBack(): void
    {
        foreach (['en_US', 'en.US', 'en:US', 'en--US', '-en', 'en-', '日本', ' en', 'a b', 'x}y', 'a&quot;b'] as $value) {
            $result = Carve::importDocument('<p id="i" lang="' . $value . '" title="t">y</p>', ...Opts::import(['from' => 'html']));

            $this->assertSame([], $result->codes(), $value);
            $this->assertStringContainsString('lang="' . $value . '"', Carve::render(Opts::doc((string)$result->source)), $value);
        }
    }
}
