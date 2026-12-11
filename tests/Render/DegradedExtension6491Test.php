<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6491: a degraded extension keeps the text of its label (C2-H-165), as carve-js and carve-rs write it.
 */
final class DegradedExtension6491Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        return [
            'leaf extension' => ["::badge[New *x*]{.c}\n", '<p>New x</p>', '/children/0'],
            'media embed' => ["::youtube[ID]{title=\"T t\"}\n", '<p>ID</p>', '/children/0'],
            'empty label' => ["::embed[]\n", '', '/children/0'],
            'tight item' => ["- ::badge[New]\n", "<ul>\n  <li>New</li>\n</ul>", '/children/0/children/0/children/0'],
            'in a div' => ["::: note\n::badge[New *x*]\n:::\n", '<p>New x</p>', '/children/0'],
            'inline extension in a span' => ["a [:kbd[K] r]{.c}\n", '<p>a K r</p>', '/children/0/children/1'],
            'empty inline extension in a div' => ["::: note\n[:kbd[] r]{.c}\n:::\n", '<p> r</p>', '/children/0'],
            'qualified inline extension in a div' => [
                "::: note\n:badge[:ns.y[![a](i.png)]]\n:::\n",
                '<p>:ns.y[[img: a]]</p>',
                '/children/0',
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testDegradedExtensionKeepsItsLabel(string $source, string $html, string $path): void
    {
        foreach (['comment', 'minimal'] as $profile) {
            $result = Carve::renderWithDiagnostics($source, ...Opts::render(['profile' => $profile]));
            $diagnostics = array_map(static fn ($d): string => $d->code->value . ' ' . $d->path, $result->diagnostics);

            $this->assertSame($html, $result->html, $profile);
            $this->assertSame(['profile-construct-degraded ' . $path], $diagnostics, $profile);
        }
    }

    public function testImageInADegradedInlineExtensionTakesItsMark(): void
    {
        $result = Carve::renderWithDiagnostics("> :kbd[![a](i.png)]\n", ...Opts::render(['profile' => 'minimal']));

        $this->assertSame('<p>&gt; [img: a]</p>', $result->html);
    }

    public function testIndexExtensionGivesNoTextInABlockDegradedAsAWhole(): void
    {
        // C2-H-165 uses the C2-H-143 text there, and C2-H-143 gives an `index` extension nothing.
        $result = Carve::renderWithDiagnostics("::: note\n:badge[:index[s] t]\n:::\n", ...Opts::render(['profile' => 'minimal']));

        $this->assertSame('<p> t</p>', $result->html);
    }
}
