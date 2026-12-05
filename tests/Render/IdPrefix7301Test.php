<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\IdPrefix;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class IdPrefix7301Test extends TestCase
{
    public function testStagedReadinessCases(): void
    {
        $data = json_decode((string)file_get_contents(__DIR__ . '/IdPrefix7301Cases.json'), true);
        foreach ($data['cases'] as $case) {
            $input = $case['tree'] ?? $case['input'];
            $options = $case['options'];
            self::assertSame($case['expected']['html'], Carve::render($input, $options), $case['id'] . ' prefixed');
            unset($options['idPrefix']);
            self::assertSame($case['before']['html'], Carve::render($input, $options), $case['id'] . ' default');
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
        $this->expectException(OptionError::class);
        Carve::render('Hello', ['idPrefix' => 'bad prefix']);
    }
}
