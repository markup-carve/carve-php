<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Html\IdPrefix;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class IdPrefix7301Test extends TestCase
{
    public function testStagedReadinessCases(): void
    {
        $data = json_decode((string)file_get_contents(__DIR__ . '/IdPrefix7301Cases.json'), true);
        foreach ($data['cases'] as $case) {
            $input = Opts::doc($case['tree'] ?? $case['input']);
            $options = $case['options'];
            self::assertSame($case['expected']['html'], Carve::render($input, ...Opts::render($options)), $case['id'] . ' prefixed');
            unset($options['idPrefix']);
            self::assertSame($case['before']['html'], Carve::render($input, ...Opts::render($options)), $case['id'] . ' default');
        }
    }

    public function testAttributeFamiliesAndEligibleNames(): void
    {
        $prefix = 'user-1-';
        foreach (
            [
                'aria-describedby', 'aria-labelledby', 'aria-controls', 'aria-owns', 'aria-activedescendant',
                'aria-details', 'aria-errormessage', 'aria-flowto', 'for', 'headers', 'list', 'form', 'itemref',
            ] as $name
        ) {
            self::assertSame('user-1-a user-1-b', IdPrefix::map($prefix, $name, 'a b'), $name);
        }
        self::assertSame(" user-1-a\tuser-1-b ", IdPrefix::map($prefix, 'headers', " a\tb "));
        self::assertSame('#user-1-a', IdPrefix::map($prefix, 'href', '#a'));
        self::assertSame('other.crv#a', IdPrefix::map($prefix, 'href', 'other.crv#a'));
        self::assertSame('#', IdPrefix::map($prefix, 'href', '#'));
        foreach (['a', 'img', 'form', 'embed', 'iframe', 'object'] as $element) {
            self::assertSame('user-1-n', IdPrefix::map($prefix, 'name', 'n', $element));
        }
        self::assertSame('n', IdPrefix::map($prefix, 'name', 'n', 'span'));
    }

    public function testInvalidPrefixIsRejected(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::render(Opts::doc('Hello'), ...Opts::render(['idPrefix' => 'bad prefix']));
    }

    public function testTrustedRawHtmlIsUnchanged(): void
    {
        $source = "```=html\n<a id=\"raw\" href=\"#raw\">x</a>\n```\n";
        self::assertStringContainsString(
            '<a id="raw" href="#raw">x</a>',
            Carve::render(Opts::doc($source), ...Opts::render(['idPrefix' => 'u-', 'rawHtml' => true])),
        );
    }

    public function testCodeGroupControls(): void
    {
        $source = "::: code-group\n```js [Install]\nnpm i\n```\n:::\n";
        foreach (['css', 'aria'] as $mode) {
            $options = ['extensions' => [CodeGroup::bundle(mode: TabsMode::from($mode))], 'idPrefix' => 'u-'];
            $html = Carve::render($source, ...Opts::render($options));
            self::assertStringContainsString('id="u-codegroup-1-tab-1"', $html);
            if ($mode === 'css') {
                self::assertStringContainsString('name="u-codegroup-1"', $html);
                self::assertStringContainsString('for="u-codegroup-1-tab-1"', $html);
            } else {
                self::assertStringContainsString('aria-controls="u-codegroup-1-panel-1"', $html);
                self::assertStringContainsString('aria-labelledby="u-codegroup-1-tab-1"', $html);
            }
        }
    }

    public function testImageFenceName(): void
    {
        $source = "{name=cookie #image}\n```img\n<svg><rect/></svg>\n```\n";
        $html = Carve::render(Opts::doc($source), ...Opts::render([
            'extensions' => ['carve.imgFence.img'],
            'renderers' => ['carve.imgFence.img' => 'standard'],
            'idPrefix' => 'u-',
        ]));
        self::assertStringContainsString('id="u-image" name="u-cookie"', $html);
    }
}
