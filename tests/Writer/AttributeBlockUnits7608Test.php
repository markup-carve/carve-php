<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Plan;
use MarkupCarve\Carve\Writer\PlanLeaf;
use MarkupCarve\Carve\Writer\PlanLines;
use MarkupCarve\Carve\Writer\PlanPlaces;
use MarkupCarve\Carve\Writer\PlanResolver;
use PHPUnit\Framework\TestCase;

final class AttributeBlockUnits7608Test extends TestCase
{
    public function testLiteralAttributesStayIntactWithOrWithoutFinalLineFeed(): void
    {
        $sources = [
            '*a*/b/!{k=é}', '[]{}[x][]x{k=é}', '/b/*a*!{k=漢}x', '*a*/b/!{k=🌍}x',
            '*a*/b/!{k="é}🌍"}x', '*a*/b/!{k=é}{l=漢}', '*a*/b/!{k=é}\\*x*',
            "*a*/b/!{k=e\u{0301}}", '*a*/b/!{k=aé水🌍}',
        ];
        foreach ($sources as $source) {
            $this->checkFormat($source, $source);
            $this->checkFormat($source . "\n", $source);
        }
    }

    public function testGluedAndSeparatedAttributesAfterOneToThreeSpans(): void
    {
        $spans = [
            '*b*', '/b/', '{_b_}', '{~b~}', '{=b=}', '{^b^}', '{,b,}', '{+b+}', '{-b-}', '{#b#}',
            '`b`', '!`b`', '$`b`', '[b](u)', '![b](i)', '[b][]', '<https://a.org>', '^[b]', '[^b]', ':smile:',
        ];
        foreach ($spans as $span) {
            $first = $span === '*b*' ? '/a/' : '*a*';
            foreach (['', $first, '{_z_}' . $first] as $prefix) {
                foreach (['{k=é}', '!{k=漢}', ' {k=🌍}', '\\{k=é}'] as $tail) {
                    $source = $prefix . $span . $tail;
                    $this->checkFormat($source, $source);
                }
            }
        }
        $this->checkFormat('*a*[b]{}{k=é}', '*a*[b]{k=é}');
        $this->checkFormat('*a*[b]{}!{k=é}', '*a*[b]{}!{k=é}');
        $this->checkFormat('{*b*}{k=é}', '*b*{k=é}');
        $this->checkFormat('*a*{/b/}!{k=é}', '*a*/b/!{k=é}');
    }

    public function testOnlyTheAttributeIsOpaque(): void
    {
        $plan = new Plan();
        $leaf = new PlanLeaf($plan->read);
        $leaf->pushText('x{k=é🌍}next}', '/text');
        PlanResolver::analyze($leaf, $plan, Plan::AFTER_MARK, 0, null, false, false);

        // The astral character occupies two units. The following text starts at unit 8.
        self::assertNotNull($leaf->opaque);
        self::assertSame(range(1, 7), array_keys(array_filter($leaf->opaque)));
    }

    public function testTextBehindRowAttributesPreventsARowClose(): void
    {
        $plan = new Plan();
        PlanPlaces::note($plan, Carve::parse('x')->children, '/children', true);
        $place = PlanPlaces::get($plan, '/children/0/children');
        self::assertNotNull($place);
        foreach (['| a |{k=é}x', '| a |{k=🌍}{i=q}x', '| a |{k=漢}{x'] as $source) {
            $leaf = new PlanLeaf($plan->read);
            $leaf->pushText($source, '/text');
            self::assertSame(PlanLines::NO_ESCAPE, (new PlanLines($leaf, $place))->lineEscape(0, true), $source);
        }
    }

    private function checkFormat(string $source, string $expected): void
    {
        $written = Carve::format($source);
        self::assertSame($expected . "\n", $written, $source);
        self::assertSame($written, Carve::format($written), $source);
    }
}
