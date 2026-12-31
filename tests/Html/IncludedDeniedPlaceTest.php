<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-063, C2-W-138: the entry of a denied destination has a range that counts in the file it names, for a copied title
 * as for its heading, and the range is that of the definition the reference used.
 */
final class IncludedDeniedPlaceTest extends TestCase
{
    /**
     * @return array<string, array{\MarkupCarve\Carve\Extension\Bundle, string, string}>
     */
    public static function copies(): array
    {
        return [
            'toc' => [Navigation::tableOfContents(), '', ''],
            'tocPlacement' => [Navigation::tocPlacement(), "::: toc\n:::\n\n", ''],
            'headingNumbers' => [Navigation::headingNumbers(), '', "\n\nSee </#Hi>.\n"],
        ];
    }

    #[DataProvider('copies')]
    public function testTheCopyAndTheHeadingNameTheFile(Bundle $extension, string $before, string $after): void
    {
        foreach (["{#Hi}\n= Hi ![A](file:pic)\n", "{#Hi}\n= Hi ![A][r]\n\n[r]: file:pic\n"] as $part) {
            $flat = $this->denied($before . $part . $after, [], [$extension]);
            $included = $this->denied($before . '{{ p }}' . $after, ['p' => $part], [$extension]);

            self::assertSame([['', 'file:pic'], ['', 'file:pic']], $flat);
            self::assertSame([['p', 'file:pic'], ['p', 'file:pic']], $included);
        }
    }

    public function testEachSelectionNamesTheDefinitionItUsed(): void
    {
        $two = "= One ![A][x]\n\n[x]: /ok\n\n= Two ![B][x]\n\n[x]: javascript:second\n\n= Three ![C][x]\n\n[x]: javascript:third\n";
        $second = ['two', 'javascript:second'];
        $third = ['two', 'javascript:third'];
        $first = '{{ two @lines:1-3 }}';
        $later = "{{ two @lines:5-7 }}\n\n{{ two @lines:9-11 }}";
        $policy = new UrlPolicy();
        foreach (["{$first}\n\n{$later}\n", "{$later}\n\n{$first}\n"] as $main) {
            self::assertSame([$second, $third], $this->denied($main, ['two' => $two], [], $policy));
            foreach ([Navigation::tableOfContents(), Navigation::tocPlacement()] as $extension) {
                $entries = $this->denied("::: toc\n:::\n\n" . $main, ['two' => $two], [$extension], $policy);
                self::assertSame([$second, $third, $second, $third], $entries);
            }
        }
    }

    public function testADeniedAttributeOfTheUsedDefinition(): void
    {
        $part = "![A][x]\n\n{srcset=\"/a\"}\n[x]: /1\n\n![B][x]\n\n{srcset=\"ftp:b\"}\n[x]: /2\n";
        $main = "{{ p @lines:1-4 }}\n\n{{ p @lines:6-9 }}\n";

        self::assertSame([['p', 'ftp:b']], $this->denied($main, ['p' => $part], [], new UrlPolicy(allow: ['https'])));
    }

    public function testADefinitionOfTheIncludingFileKeepsTheRangeOfTheReference(): void
    {
        $main = "[r]: file:out\n\n{{ p }}\n";

        self::assertSame(
            [['p', '![A][r]'], ['p', '![A][r]']],
            $this->denied($main, ['p' => "= Hi ![A][r]\n"], [Navigation::tableOfContents()]),
        );
    }

    /**
     * The file and the text at the range of each denied destination, from both paths.
     *
     * @param string $main
     * @param array<string, string> $files
     * @param array<\MarkupCarve\Carve\Extension\Bundle> $extensions
     * @param \MarkupCarve\Carve\Option\UrlPolicy $policy
     *
     * @return list<array{string, string}>
     */
    private function denied(string $main, array $files, array $extensions, UrlPolicy $policy = new UrlPolicy(allow: ['https'])): array
    {
        $options = new Options(extensions: $extensions, urlPolicy: $policy, includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
        $result = Carve::renderWithDiagnostics($main, $options);
        self::assertEquals($result, Engine::renderWithDiagnostics($main, $options));
        $entries = array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss
                && $d->code->value === DiagnosticCode::DestinationDenied->value,
        );

        return array_values(array_map(static function (Diagnostic $d) use ($main, $files): array {
            self::assertNotNull($d->range);
            $text = $d->file === null ? $main : $files[$d->file];

            return [(string)$d->file, substr($text, $d->range->startOffset, $d->range->endOffset - $d->range->startOffset)];
        }, $entries));
    }
}
