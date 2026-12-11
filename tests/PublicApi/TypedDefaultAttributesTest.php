<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\DefaultAttributes;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve#8042 F17: default attributes are typed entries of a node type and its attributes.
 */
final class TypedDefaultAttributesTest extends TestCase
{
    public function testEntriesMergeUnderTheAuthoredAttributesInTheOrderGiven(): void
    {
        $bundle = Transforms::defaultAttributes(
            new DefaultAttributes(NodeType::Heading, new Attributes('x', ['h'], [['data-a', '1']])),
            new DefaultAttributes(NodeType::Heading, new Attributes(classes: ['h', 'g'])),
        );

        self::assertSame('<h1 id="own" class="h g" data-a="2">H</h1>', $this->html("{#own data-a=2}\n# H\n", $bundle));
        self::assertSame('<p>p</p>', $this->html("p\n", $bundle));
    }

    public function testTheConfigurationNameKeepsTheMapForm(): void
    {
        $bundle = Name::DefaultAttributes->create(['defaults' => ['heading' => ['class' => 'a b', 'data-k' => 'v']]]);

        self::assertSame('<h1 id="H" class="a b" data-k="v">H</h1>', $this->html("# H\n", $bundle));
    }

    public function testTheConfigurationNameRefusesAnUnknownNodeType(): void
    {
        $this->expectException(CarveOptionError::class);

        Name::DefaultAttributes->create(['defaults' => ['headline' => ['class' => 'a']]]);
    }

    private function html(string $source, Bundle $bundle): string
    {
        return Carve::renderWithDocumentTransforms($source, $bundle->transforms(), new Options(sections: false))->html;
    }
}
