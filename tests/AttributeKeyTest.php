<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class AttributeKeyTest extends TestCase
{
    public function testDistinctBareKeysInAnIncompleteBlockStayLiteral(): void
    {
        $text = 'p { k0 k1';
        self::assertSame('<p>p { k0 k1!</p>', Carve::render($text . '!'));
        for ($i = 2; $i < 16000; $i++) {
            $text .= ' k' . $i;
        }
        self::assertSame('<p>' . $text . '!</p>', Carve::render($text . '!'));
        self::assertSame('<p>' . $text . '</p>', Carve::render($text));
    }

    public function testRepeatedKeysKeepTheirFirstPlaceAcrossBlocksAndDiscardFailedParts(): void
    {
        $valid = '{One a=first TWO one=last}{b A TWO=middle two=end}';
        $text = $valid . '{a=lost c!';
        $attrs = new Attrs();
        self::assertSame(strlen($valid), AttributeParser::readRun($text, 0, strlen($text), $attrs));
        self::assertSame([['One', 'last'], ['a', ''], ['TWO', 'end'], ['b', '']], $attrs->pairs);
    }

    public function testSemanticKeysKeepTwoSpellingsOnlyOnSpans(): void
    {
        foreach (['abbr', 'time', 'kbd'] as $name) {
            $upper = strtoupper($name);
            $text = '{' . $upper . '=one x ' . $name . '=two}{' . ucfirst($name) . '=three}';
            $attrs = new Attrs();
            self::assertSame(strlen($text), AttributeParser::readRun($text, 0, strlen($text), $attrs));
            self::assertSame([[$upper, 'three'], ['x', ''], [$name, 'two']], $attrs->finishTyped(span: true)?->keyValues);
            self::assertSame([[$upper, 'three'], ['x', '']], $attrs->finishTyped()?->keyValues);
            $attrs->setKey($name, 'four');
            self::assertSame([[$upper, 'four'], ['x', '']], $attrs->finishTyped()?->keyValues);
        }
    }

    public function testSuppliedRemovedAndClonedPairsCanBeUpdated(): void
    {
        $attrs = new Attrs();
        $attrs->pairs = [['a', '1'], ['B', '2'], ['C', '3']];
        $attrs->setKey('b', '4');
        $attrs->removeExact('a');
        $attrs->setKey('c', '5');
        self::assertSame([['B', '4'], ['C', '5']], $attrs->pairs);
        $attrs->remove('b');
        $attrs->setKey('c', '6');
        $copy = clone $attrs;
        $copy->pairs = [['D', '7']];
        $copy->setKey('d', '8');
        self::assertSame([['D', '8']], $copy->pairs);
        self::assertSame([['C', '6']], $attrs->pairs);
    }

    public function testReplacingOrReorderingPairsBetweenWritesStartsANewIndex(): void
    {
        $attrs = new Attrs();
        $attrs->setKey('a', '1');
        $attrs->pairs = [['b', '2']];
        $attrs->setKey('a', '3');
        self::assertSame([['b', '2'], ['a', '3']], $attrs->pairs);
        $attrs->pairs = array_reverse($attrs->pairs);
        $attrs->setKey('B', '4');
        self::assertSame([['a', '3'], ['b', '4']], $attrs->pairs);
    }

    public function testGluedBlocksUseActualPositionsAfterSparsePairs(): void
    {
        $attrs = new Attrs();
        $attrs->pairs = [1 => ['a', '1']];
        $text = '{b=2}{B=3}';
        self::assertSame(strlen($text), AttributeParser::readRun($text, 0, strlen($text), $attrs));
        self::assertSame([1 => ['a', '1'], 2 => ['b', '3']], $attrs->pairs);
    }

    public function testMergeResumesIndexingAfterAnEarlyReplacement(): void
    {
        $attrs = new Attrs();
        $attrs->pairs = [['A', '1'], ['b', '2'], ['C', '3'], ['d', '4']];
        $text = '{a=first}{c=third B=second}{e=last}{D=fourth}';
        self::assertSame(strlen($text), AttributeParser::readRun($text, 0, strlen($text), $attrs));
        self::assertSame(
            [['A', 'first'], ['b', 'second'], ['C', 'third'], ['d', 'fourth'], ['e', 'last']],
            $attrs->pairs,
        );
    }

    public function testAccumulatedBlockKeysKeepOrderAndStopBeforeInvalidParts(): void
    {
        $run = '{a}{b}{A=2}';
        self::assertSame("<ul>\n  <li a=\"2\" b=\"\">item</li>\n</ul>", Carve::render('-' . $run . ' item'));
        self::assertSame('<p a="2" b="">p</p>', Carve::render("{a}\n{b}\n{A=2}\np"));
        self::assertSame(
            "<table>\n  <tbody>\n    <tr a=\"2\" b=\"\"><td a=\"2\" b=\"\">x</td></tr>\n  </tbody>\n</table>",
            Carve::render('|' . $run . ' x |' . $run),
        );
        self::assertSame('<p>-{a}{bad! item</p>', Carve::render('-{a}{bad! item'));
    }
}
