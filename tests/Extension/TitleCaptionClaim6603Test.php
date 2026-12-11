<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class TitleCaptionClaim6603Test extends TestCase
{
    public function testClaimsInlineExtensionsInTitlesAndCaptions(): void
    {
        $source = "::: note \"Title :spoiler[a]\"\nBody :spoiler[b]\n:::\n\n![i](a.png)\n^ Caption :spoiler[c]\n";
        $expected = <<<'HTML'
<aside class="admonition note" aria-labelledby="adm-1">
  <p class="admonition-title" id="adm-1">Title <span class="spoiler">a</span></p>
  <p>Body <span class="spoiler">b</span></p>
</aside>
<figure>
  <img src="a.png" alt="i">
  <figcaption>Caption <span class="spoiler">c</span></figcaption>
</figure>
HTML;
        $options = ['extensions' => [Spoiler::bundle()]];

        self::assertSame($expected, Carve::render($source, ...Opts::render($options)));
        $json = Carve::encodeTree(Carve::parse($source, Opts::of($options)));
        self::assertSame(4, substr_count($json, '"name":"carve.spoiler"'));
        self::assertSame($expected, Carve::render(Carve::decodeTree($json, ...Opts::tree($options)), ...Opts::render($options)));
    }

    public function testClaimsInTableAndCodeCaptions(): void
    {
        $source = "|= Name |\n| :spoiler[cell] |\n^ Caption :spoiler[table]\n\n```txt\ncode\n```\n^ Caption :spoiler[code]\n";
        $html = Carve::render($source, ...Opts::render(['extensions' => [Spoiler::bundle()]]));

        self::assertStringContainsString('<caption>Caption <span class="spoiler">table</span></caption>', $html);
        self::assertStringContainsString('<td><span class="spoiler">cell</span></td>', $html);
        self::assertStringContainsString('<figcaption>Caption <span class="spoiler">code</span></figcaption>', $html);
    }

    public function testClaimsCopiedIncludeCaptionOnlyOnce(): void
    {
        $files = ['c.txt' => "code\n", 'c.csv' => "A,B\n1,2\n"];
        $resolver = static fn (array $request): array => ['text' => $files[$request['path']], 'id' => $request['path']];
        foreach (
            [
                "{{ c.txt @code:txt }}\n^ Caption :ping[x]\n",
                "{table}\n{{ c.csv @code:csv }}\n^ Caption :ping[y]\n",
            ] as $source
        ) {
            $calls = 0;
            $extension = new ExtensionDefinition(
                'test.ping',
                '1',
                matcher: new Matcher(InlineExtensionForm::Inline, 'ping'),
                transform: static function () use (&$calls): null {
                    $calls++;

                    return null;
                },
            );

            Carve::render($source, ...Opts::render(['includes' => $resolver, 'extensions' => [$extension]]));
            self::assertSame(1, $calls, $source);
        }
    }
}
