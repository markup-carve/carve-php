<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\CarveNodeError;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\CarveException;
use PHPUnit\Framework\TestCase;

/**
 * carve#8042 F4: a typed AST constructor refuses a value with a `CarveNodeError` that names the class and field.
 */
final class CarveNodeErrorTest extends TestCase
{
    public function testAFieldOutsideTheSchemaNamesItsClassAndField(): void
    {
        $error = $this->refusal(static fn (): object => new Heading([], 0));

        self::assertSame(Heading::class, $error->owner);
        self::assertSame('level', $error->field);
        self::assertSame('Invalid level', $error->getMessage());
        self::assertInstanceOf(CarveException::class, $error);
        self::assertInstanceOf(InvalidArgumentException::class, $error);
    }

    public function testAValueClassRefusesTheSameWay(): void
    {
        $error = $this->refusal(static fn (): object => new Position(0, 1, 1, 1, 0, 0));

        self::assertSame([Position::class, 'startLine'], [$error->owner, $error->field]);
    }

    public function testAListElementNamesTheFieldThatHoldsIt(): void
    {
        $error = $this->refusal(static fn (): object => new Attributes(classes: ['a', 1]));

        self::assertSame([Attributes::class, 'classes'], [$error->owner, $error->field]);
    }

    public function testAMissingValueAsAWholeHasAnEmptyField(): void
    {
        $error = $this->refusal(static fn (): object => new Attributes());

        self::assertSame([Attributes::class, ''], [$error->owner, $error->field]);
    }

    public function testAChildOfTheWrongKindIsRefused(): void
    {
        $error = $this->refusal(static fn (): object => new Paragraph([new Paragraph([])]));

        self::assertSame([Paragraph::class, 'children'], [$error->owner, $error->field]);
    }

    /**
     * @param \Closure(): object $build
     */
    private function refusal(Closure $build): CarveNodeError
    {
        try {
            $build();
        } catch (CarveNodeError $error) {
            return $error;
        }
        self::fail('The constructor took the value');
    }
}
