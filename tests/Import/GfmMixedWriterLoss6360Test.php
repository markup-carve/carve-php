<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmMixedWriterLoss6360Test extends TestCase
{
    public function testAnUnspellableCodeSpanKeepsTheRepairsOfEarlierTables(): void
    {
        $input = <<<'MARKDOWN'
| ID | Text |
| --- | --- |
| A | See [Page][]. |

| ID | Text |
| --- | --- |
| B | a ----------- b |

| ID | What you wrote | 0.1 | 0.2 now and tool |
| --- | --- | --- | --- |
MARKDOWN;
        $input .= "\n" . implode('', [
            '| U-368 | Under C2-B-118, a backtick in the info string of a backtick fence: ',
            '```` ```js ` ```` above ```` ``` ```` **SILENT** | A code block with the language: ',
            '`<pre><code class="language-js"></code></pre>`. | The line is no opener and is paragraph text, ',
            'and the next run opens a code block to the end of its container: `<p>```js `</p>` and ',
            '`<pre><code></code></pre>`. Remove the backtick from the info string, ```` ```js ````; rewrite |',
        ]) . "\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertStringContainsString("| A | See \\[Page]\\[]. |\n", $result->source);
        self::assertStringContainsString("| B | a -\\--\\-\\--\\--\\--\\- b |\n", $result->source);
        self::assertSame(
            [
                ['structure-unspellable', '/children/2/children/1/children/0/children/3/children/0/children/1'],
                ['structure-unspellable', '/children/2/children/1/children/0/children/3/children/0/children/3'],
            ],
            array_values(array_map(
                static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->path],
                array_filter($result->diagnostics, static fn ($diagnostic): bool => str_contains($diagnostic->code->value, 'unspellable')),
            )),
        );
    }
}
