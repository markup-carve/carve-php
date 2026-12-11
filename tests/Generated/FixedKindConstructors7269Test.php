<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\MetadataValueBlocks;
use MarkupCarve\Carve\Ast\Value\MetadataValueBoolean;
use MarkupCarve\Carve\Ast\Value\MetadataValueInlines;
use MarkupCarve\Carve\Ast\Value\MetadataValueList;
use MarkupCarve\Carve\Ast\Value\MetadataValueMap;
use MarkupCarve\Carve\Ast\Value\MetadataValueMapValue;
use MarkupCarve\Carve\Ast\Value\MetadataValueNumber;
use MarkupCarve\Carve\Ast\Value\MetadataValueString;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FixedKindConstructors7269Test extends TestCase
{
    public function testEveryFixedVariantOwnsItsDiscriminator(): void
    {
        foreach (
            [
                ListNodeMarkerBullet::class,
                ListNodeMarkerOrdered::class,
                MetadataValueBlocks::class,
                MetadataValueBoolean::class,
                MetadataValueInlines::class,
                MetadataValueList::class,
                MetadataValueMap::class,
                MetadataValueNumber::class,
                MetadataValueString::class,
            ] as $class
        ) {
            $reflection = new ReflectionClass($class);
            $names = array_map(static fn ($arg): string => $arg->getName(), $reflection->getConstructor()->getParameters());
            self::assertNotContains('kind', $names, $class);
            self::assertFalse($reflection->hasMethod('withKind'), $class);
            self::assertTrue($reflection->hasProperty('kind'), $class);
        }
        $variants = [
            new ListNodeMarkerBullet(BulletChar::Hyphen),
            new ListNodeMarkerOrdered(OrderedStyle::Decimal, OrderedDelimiter::Period),
            new MetadataValueBlocks([]),
            new MetadataValueBoolean(true),
            new MetadataValueInlines([]),
            new MetadataValueList([]),
            new MetadataValueMap(new MetadataValueMapValue(['k' => new MetadataValueString('v')])),
            new MetadataValueNumber(1.0),
            new MetadataValueString('text'),
        ];
        self::assertSame(
            ['bullet', 'ordered', 'blocks', 'boolean', 'inlines', 'list', 'map', 'number', 'string'],
            array_map(static fn ($variant): string => $variant->kind, $variants),
        );
        self::assertSame('string', (new MetadataValueString('text'))->withValue('new')->kind);
    }
}
