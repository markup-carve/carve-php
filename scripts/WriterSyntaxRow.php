<?php

declare(strict_types=1);

/**
 * Validate each field at the boundary between the pinned JSON and generated PHP.
 */
final readonly class WriterSyntaxRow
{
    public function __construct(private stdClass $data, private string $path)
    {
    }

    public function text(string $field): string
    {
        $value = $this->data->{$field} ?? null;
        if (!is_string($value) || $value === '') {
            throw new UnexpectedValueException("$this->path.$field must be a nonempty string");
        }

        return $value;
    }

    public function integer(string $field): int
    {
        $value = $this->data->{$field} ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException("$this->path.$field must be an integer");
        }

        return $value;
    }

    public function named(string $field, string $name, string $key = 'name'): self
    {
        foreach ($this->rows($field) as $row) {
            if (($row->data->{$key} ?? null) === $name) {
                return $row;
            }
        }

        throw new UnexpectedValueException("Missing $this->path.$field row $name");
    }

    public function child(string $field): self
    {
        $value = $this->data->{$field} ?? null;
        if (!$value instanceof stdClass) {
            throw new UnexpectedValueException("$this->path.$field must be an object");
        }

        return new self($value, "$this->path.$field");
    }

    /**
     * @return list<self>
     */
    public function rows(string $field): array
    {
        $values = $this->data->{$field} ?? null;
        if (!is_array($values) || !array_is_list($values) || !$values) {
            throw new UnexpectedValueException("$this->path.$field must be a nonempty list");
        }
        $rows = [];
        foreach ($values as $i => $value) {
            if (!$value instanceof stdClass) {
                throw new UnexpectedValueException("$this->path.$field.$i must be an object");
            }
            $rows[] = new self($value, "$this->path.$field.$i");
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function strings(string $field): array
    {
        $values = $this->data->{$field} ?? null;
        if (!is_array($values) || !array_is_list($values) || array_filter($values, 'is_string') !== $values) {
            throw new UnexpectedValueException("$this->path.$field must be a list of strings");
        }

        return $values;
    }
}
