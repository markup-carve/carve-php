<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use InvalidArgumentException;
use MarkupCarve\Carve\CarveException;

/**
 * A value a typed AST constructor refuses: a field outside the schema or fields that contradict each other. It still
 * extends `InvalidArgumentException`, so a catch of that keeps working.
 */
final class CarveNodeError extends InvalidArgumentException implements CarveException
{
    /**
     * @param string $owner The class that refused the value, as `MarkupCarve\Carve\Ast\Node\Heading`.
     * @param string $field The refused field, as `level`; empty for the value as a whole.
     * @param string $message
     */
    public function __construct(public readonly string $owner, public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
