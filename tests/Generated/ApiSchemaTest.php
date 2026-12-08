<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\CarveAnnotation;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\MetadataRootFields;
use MarkupCarve\Carve\Ast\Value\MetadataValueString;
use MarkupCarve\Carve\Ast\Value\NodeData;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The additive public AST surface follows every kind and field in the pinned schema.
 */
final class ApiSchemaTest extends TestCase
{
    public function testEveryPinnedKindHasAReadonlyConstructibleClass(): void
    {
        $schema = json_decode(
            (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/ast-schema.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $defs = $schema['$defs'];
        self::assertCount(76, $defs);
        self::assertCount(76, NodeType::cases());

        foreach ($defs as $kind => $definition) {
            $type = NodeType::from($kind);
            $class = 'MarkupCarve\\Carve\\Ast\\Generated\\' . $type->name;
            $reflection = new ReflectionClass($class);
            self::assertTrue($reflection->isReadOnly(), $kind);
            self::assertTrue($reflection->isSubclassOf(Node::class), $kind);
            foreach ($definition['properties'] as $field => $shape) {
                if ($field !== 'type') {
                    self::assertTrue($reflection->hasProperty($field), "$kind.$field");
                }
            }
            $args = [];
            foreach ($definition['required'] as $field) {
                if ($field !== 'type') {
                    $args[$field] = $this->sample($definition['properties'][$field], $field);
                    $declared = $reflection->getProperty($field)->getType();
                    if ($declared instanceof ReflectionNamedType && enum_exists($declared->getName()) && is_string($args[$field])) {
                        $args[$field] = $declared->getName()::from($args[$field]);
                    }
                }
            }
            if ($kind === 'image') {
                $args['decorative'] = true;
            }
            $node = $reflection->newInstanceArgs($args);
            self::assertSame($type, $node->type(), $kind);
        }
    }

    public function testConstructionChecksKindsBoundsAndPositions(): void
    {
        $position = new Position(1, 1, 1, 3, 0, 2);
        $tree = new Document([], '3.0', pos: $position);
        self::assertSame($position, $tree->pos);

        foreach (
            [
                fn (): Heading => new Heading([], 0),
                fn (): Heading => new Heading([new Paragraph([])], 1),
                fn (): Document => new Document([], '4.0'),
                fn (): Position => new Position(0, 1, 1, 1, 0, 0),
                fn (): Attributes => new Attributes(),
                fn (): NodeSlots => new NodeSlots([]),
                fn (): NodeSlots => new NodeSlots(['body' => [new Document([], '3.0')]]),
                fn (): IncludeNodeOptions => new IncludeNodeOptions(cols: []),
                fn (): IncludeNodeOptions => new IncludeNodeOptions(shift: 1000000000),
                fn (): IncludeNodeOptions => new IncludeNodeOptions(code: '<'),
                fn (): Document => new Document([new SnippetUse('x', SnippetMode::Inline)], '3.0'),
                fn (): Paragraph => new Paragraph([new SnippetUse('x', SnippetMode::Block)]),
                fn (): InlineExtension => new InlineExtension([], 'x', slots: new NodeSlots(['body' => [new Paragraph([])]])),
                fn (): Attributes => new Attributes(keyValues: [[17]]),
                fn (): Attributes => new Attributes(keyValues: [['id', 'x']]),
                fn (): MetadataRootFields => new MetadataRootFields(['' => new MetadataValueString('string', 'x')]),
                fn (): MetadataRootFields => new MetadataRootFields(['x' => new Text('not metadata')]),
                fn (): DocumentData => new DocumentData(['carve.source' => new JsonValue('42')]),
                fn (): NodeData => new NodeData(['not.namespaced' => new JsonValue('42'), 'bad' => new JsonValue('1')]),
                fn (): TableColumn => new TableColumn(width: 0.0),
                fn (): TableColumn => new TableColumn(width: NAN),
                fn (): Image => new Image(key: 'x'),
                fn (): Image => new Image(alt: 'x', decorative: true),
                fn (): Math => new Math(false, 'x', number: 1, numberPrefix: 'x'),
                fn (): InlineExtension => new InlineExtension([], 'org.example'),
                fn (): IncludeNode => new IncludeNode('p', caption: new Caption([])),
                fn (): IncludeNode => new IncludeNode('p', invalid: ['bad']),
                fn (): IncludeNodeOptions => new IncludeNodeOptions(cols: ['']),
                fn (): CarveAnnotation => new CarveAnnotation(['']),
                fn (): ListNodeMarkerOrdered => new ListNodeMarkerOrdered('ordered', OrderedStyle::Decimal, OrderedDelimiter::Period, 1),
            ] as $invalid
        ) {
            try {
                $invalid();
                self::fail('Expected generated constructor to reject an invalid tree or position');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(NodeType::Text, (new Text('ok'))->type());
        self::assertSame(2, (new ListNodeMarkerOrdered('ordered', OrderedStyle::Decimal, OrderedDelimiter::Period, 2))->start);
        self::assertNotNull((new IncludeNode(
            'p',
            options: new IncludeNodeOptions(code: true),
            caption: new Caption([]),
        ))->caption);
        self::assertSame('42', (new DocumentData(['example.meta' => new JsonValue('42')]))->items['example.meta']->json);
        $field = new MetadataValueString('string', 'x');
        self::assertSame($field, (new MetadataRootFields(['0' => $field]))->items[0]);
    }

    public function testNamedSlotsKeepTheirDeclaredKinds(): void
    {
        $generic = new BlockExtension(
            [],
            'example.generic',
            [],
            '1',
            slots: new NodeSlots(['body' => [new SnippetUse('inline-snippet', SnippetMode::Inline)]]),
        );
        self::assertSame(SnippetMode::Inline, $generic->slots->items['body'][0]->mode);
        $tab = new BlockExtension(
            [],
            'carve.tab',
            [],
            '1',
            slots: new NodeSlots(['title' => [new Text('Title')], 'body' => [new Paragraph([])]]),
        );
        $tabs = new BlockExtension([], 'carve.tabs', [], '1', slots: new NodeSlots(['tabs' => [$tab]]));
        self::assertSame($tab, $tabs->slots->items['tabs'][0]);
        self::assertSame('x', (new Attributes(keyValues: [['data-x', 'x']]))->keyValues[0][1]);
        try {
            new BlockExtension([], 'carve.tab', [], '1', slots: new NodeSlots(['body' => [new Text('wrong slot')]]));
            self::fail('Expected a tab body to reject an inline child');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testWithMethodsCopyOnlyTheEditedPath(): void
    {
        $heading = new Heading([new Text('one')], 1);
        $document = new Document([$heading], '3.0');
        $changed = $document->withChildren([$heading->withLevel(2)]);

        self::assertNotSame($document, $changed);
        self::assertSame(1, $heading->level);
        self::assertSame(1, $document->children[0]->level);
        self::assertSame(2, $changed->children[0]->level);
        self::assertSame($heading->children[0], $changed->children[0]->children[0]);
    }

    public function testCheckedInFilesMatchPinnedSchema(): void
    {
        $root = dirname(__DIR__, 2);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/generate-api.php') . ' --check 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }

    /**
     * @param array<string, scalar|array|object|null> $shape
     * @param string $field
     *
     * @throws \InvalidArgumentException
     *
     * @return object|array<int, scalar|object|null>|scalar
     */
    private function sample(array $shape, string $field): object|array|string|float|int|bool
    {
        if ($field === 'marker') {
            return new ListNodeMarkerBullet('bullet', BulletChar::Hyphen);
        }
        if (isset($shape['const'])) {
            return $shape['const'];
        }
        if (isset($shape['enum'])) {
            return $shape['enum'][0];
        }

        return match ($shape['type'] ?? null) {
            'array' => $this->sampleList($shape),
            'integer' => max(1, $shape['minimum'] ?? 0),
            'number' => 1.0,
            'boolean' => true,
            'string' => $this->sampleString($shape, $field),
            default => throw new InvalidArgumentException("No minimal value for $field"),
        };
    }

    /**
     * @param array<string, scalar|array|object|null> $shape
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Generated\Text>
     */
    private function sampleList(array $shape): array
    {
        return ($shape['minItems'] ?? 0) === 1 ? [new Text('x')] : [];
    }

    /**
     * @param array<string, scalar|array|object|null> $shape
     * @param string $field
     */
    private function sampleString(array $shape, string $field): string
    {
        if ($field === 'astVersion') {
            return '3.0';
        }
        if ($field === 'name' && isset($shape['pattern'])) {
            $regex = '~' . str_replace('~', '\\~', $shape['pattern']) . '~uD';

            return preg_match($regex, 'x') === 1 ? 'x' : 'org.example';
        }

        return 'x';
    }
}
