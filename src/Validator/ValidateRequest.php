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

    // 判空和计数只读容器顶层。标量仍取校验值，以保留枚举的底层值。
    private function topValue(?string $field): mixed
    {
        $state = $this->state($field);
        return $state->containerType() !== null
            ? (array) $state->preparedValue
            : $state->validationValue();
    }

    public function isEmpty(?string $field = null): bool
    {
        return in_array($this->topValue($field), [null, '', []], true);
    }

    public function length(): ?int
    {
        $value = $this->topValue(null);
        return match (true) {
            is_array($value) => count($value),
            is_string($value), is_int($value), is_float($value) => strlen((string) $value),
            default => null,
        };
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
