<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7100: a Tiptap task item reads its labeled box as the task box (C2-M-032, C2-M-102).
 * Port of 0.1.18 tests/TestCase/Converter/AConsumedCheckboxIsNotReportedAsDroppedTest.php.
 */
final class HtmlTiptapTaskTest extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function items(): array
    {
        $item = static fn (string $attrs, string $box, string $body): string => '<ul data-type="taskList"><li' . $attrs . '><label>'
            . $box . '</label><div>' . $body . '</div></li></ul>';

        return [
            'the 0.1 reproduction' => [$item(' data-checked="false"', '<input type="checkbox">', 'a'), "- [ ] a\n", []],
            'an upper-case box type' => [$item(' data-checked="false"', '<input type="CHECKBOX">', 'a'), "- [ ] a\n", []],
            'checked by data-checked' => [$item(' data-checked="true"', '<input type="checkbox">', 'a'), "- [x] a\n", []],
            'what Tiptap writes' => [
                '<ul data-type="taskList"><li data-checked="true" data-type="taskItem"><label><input type="checkbox" checked="checked">'
                . '<span></span></label><div><p>a</p></div></li><li data-checked="false" data-type="taskItem"><label>'
                . '<input type="checkbox"><span></span></label><div><p>b</p></div></li></ul>',
                "- [x] a\n- [ ] b\n",
                [],
            ],
            'other editor values stay keys' => [
                '<ul data-type="x"><li data-checked="maybe" class="c"><label><input type="checkbox"></label><div>a</div></li></ul>',
                "{data-type=x}\n-{.c data-checked=maybe} [ ] a\n",
                [],
            ],
            'no box, no task' => [
                '<ul data-type="taskList"><li data-checked="false">a</li></ul>',
                "{data-type=taskList}\n-{data-checked=false} a\n",
                [],
            ],
            'a further direct box' => [
                $item('', '<input type="checkbox">', '<input type="checkbox">a'),
                "- [ ] a\n",
                ['import-element-dropped'],
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('items')]
    public function testALabeledBoxIsTheTaskBox(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html', 'adapter' => 'tiptap']));
        $this->assertSame($source, $result->source);
        $this->assertSame($codes, $result->codes());
    }

    public function testTheGenericAdapterReadsTheSame(): void
    {
        $html = '<ul data-type="taskList"><li data-checked="false"><label><input type="checkbox"></label><div>a</div></li></ul>';
        $this->assertSame("- [ ] a\n", Carve::importDocument($html, ...Opts::import(['from' => 'html', 'adapter' => 'generic']))->source);
    }

    public function testTheBodyDivIsNoLooseSignButDataCarveLooseHolds(): void
    {
        $item = static fn (string $body): string => '<li><label><input type="checkbox"></label><div><p>' . $body . '</p></div></li>';
        $items = $item('a') . $item('b') . '</ul>';
        $this->assertSame(
            "- [ ] a\n- [ ] b\n",
            Carve::importDocument('<ul data-type="taskList">' . $items, ...Opts::import(['from' => 'html']))->source,
        );
        $this->assertSame(
            "- [ ] a\n\n- [ ] b\n",
            Carve::importDocument('<ul data-carve-loose>' . $items, ...Opts::import(['from' => 'html']))->source,
        );
    }
}
