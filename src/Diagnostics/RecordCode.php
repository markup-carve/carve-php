<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use JsonSerializable;
use MarkupCarve\Carve\CarveOptionError;
use Stringable;

final readonly class RecordCode implements JsonSerializable, Stringable
{
    public string $value;

    private ?DiagnosticCode $catalog;

    public function __construct(DiagnosticCode|string $code)
    {
        $value = $code instanceof DiagnosticCode ? $code->value : $code;
        if ($value === '') {
            throw new CarveOptionError('code', 'an extension diagnostic code must not be empty');
        }
        $this->value = $value;
        $this->catalog = $code instanceof DiagnosticCode ? $code : DiagnosticCode::tryFrom($code);
    }

    public function known(): ?DiagnosticCode
    {
        return $this->catalog;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
