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

    public function flag(string $field): bool
    {
        $value = $this->data->{$field} ?? null;
        if (!is_bool($value)) {
            throw new UnexpectedValueException("$this->path.$field must be a boolean");
        }

        return $value;
    }

    public function pairMark(): string
    {
        $pairs = $this->data->pairs ?? null;
        if (!is_array($pairs) || !is_string($pairs[1] ?? null) || $pairs[1] === '') {
            throw new UnexpectedValueException("$this->path.pairs must name a delimiter");
        }

        return $pairs[1];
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
            if (
                $key === 'kind' && $field === 'runs' && ($row->data->replaced ?? null) === false
                && !property_exists($row->data, 'kind')
            ) {
                continue;
            }
            if ($row->text($key) === $name) {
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

    /**
     * @return list<int>
     */
    public function codePoints(string $field): array
    {
        $codes = [];
        foreach ($this->strings($field) as $entry) {
            $chars = mb_str_split($entry, 1, 'UTF-8');
            if (count($chars) === 1) {
                $codes[] = mb_ord($chars[0], 'UTF-8');
                continue;
            }
            if (count($chars) !== 3 || $chars[1] !== '-') {
                throw new UnexpectedValueException("Invalid range in $this->path.$field");
            }
            $start = mb_ord($chars[0], 'UTF-8');
            $end = mb_ord($chars[2], 'UTF-8');
            if ($end < $start) {
                throw new UnexpectedValueException("Reversed range in $this->path.$field");
            }
            for ($cp = $start; $cp <= $end; $cp++) {
                $codes[] = $cp;
            }
        }

        return $codes;
    }

    public function ascii(string $field): string
    {
        $result = '';
        foreach ($this->codePoints($field) as $cp) {
            if ($cp < 0 || $cp >= 128) {
                throw new UnexpectedValueException("Expected ASCII in $this->path.$field");
            }
            $result .= chr($cp);
        }

        return $result;
    }

    public function optionStartingWith(string $part): self
    {
        $options = $this->data->options ?? null;
        if (!is_array($options) || !array_is_list($options)) {
            throw new UnexpectedValueException("$this->path.options must be a list");
        }
        foreach ($options as $i => $option) {
            $first = is_array($option) ? ($option[0] ?? null) : null;
            if (!$first instanceof stdClass) {
                throw new UnexpectedValueException("Missing first part in $this->path.options.$i");
            }
            $row = new self($first, "$this->path.options.$i.0");
            if ($row->text('part') === $part) {
                return $row;
            }
        }

        throw new UnexpectedValueException("Missing $part option at $this->path");
    }
}
