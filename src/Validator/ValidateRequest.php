<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Binding\FieldValue;
use InvalidArgumentException;

final readonly class ValidateRequest
{
    /** @param array<string, FieldValue> $values */
    public function __construct(private array $values, private string $name) {}

    private function state(?string $field): FieldValue
    {
        $name = $field ?? $this->name;
        return $this->values[$name] ?? throw new InvalidArgumentException("Unknown field $name");
    }

    public function value(?string $field = null): mixed
    {
        return $this->state($field)->validationValue();
    }

    public function isMissing(?string $field = null): bool
    {
        return $this->state($field)->fieldMissing;
    }

    public function hasSet(?string $field = null): bool
    {
        return $this->state($field)->hasSet();
    }

    public function containerType(): ?string
    {
        return $this->state(null)->containerType();
    }
}
