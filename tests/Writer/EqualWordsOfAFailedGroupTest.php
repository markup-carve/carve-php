<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: the plain fallback compares equal plain words in equal containers once, and the output stays the same.
 */
final class EqualWordsOfAFailedGroupTest extends TestCase
{
    public function testEqualWordsInEachContainerStayBare(): void
    {
        $html = '<blockquote><p>a. b!<em>{/</em><em>{/</em></p><p>ok</p>'
            . '<ul><li>ok</li><li>ok</li><li><p>x</p><p>ok</p></li></ul><p class="k">ok</p><p>ok</p>'
            . '<table><tr><th>ok</th><td>ok</td></tr><tr><td>ok</td><td colspan="2">ok</td></tr></table><p>ok</p></blockquote>';
        $written = Carve::importDocument($html);

        self::assertSame(<<<'CRV'
> a\. b\!/\{\//{/\{\//}
>
> ok
>
> - ok
>
> - ok
>
> - x
>
>   ok
>
> {.k}
> ok
>
> ok
>
> |= ok | ok |
> | ok | ok | < |
>
> ok
CRV . "\n", $written->source);
        self::assertSame([], $written->diagnostics);
    }
}
