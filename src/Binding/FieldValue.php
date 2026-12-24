<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use EasySwoole\HttpAnnotation\Enum\ParamFrom;

/** @internal */
final class FieldValue
{
    public mixed $deliveredValue; // 交付成功后由 bindFields 写入一次

    /** @param list<ParamFrom> $sources */
    public function __construct(
        public readonly array $sources,
        public readonly string $path,
        public readonly bool $fieldMissing,
        public readonly mixed $preparedValue,
        private mixed $validationValue,
    ) {}

    public function source(): ?ParamFrom
    {
        return count($this->sources) === 1 ? $this->sources[0] : null;
    }

    public function hasSet(): bool
    {
        return !$this->fieldMissing && $this->preparedValue !== null;
    }

    public function validationValue(): mixed
    {
        if ($this->preparedValue === null) {
            return null;
        }

        return $this->validationValue ??= self::normalizeArray($this->preparedValue);
    }

    private static function normalizeArray(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        return is_array($value) ? array_map(self::normalizeArray(...), $value) : $value;
    }

    /** @return 'object'|'list'|null */
    public function containerType(): ?string
    {
        if (is_array($this->preparedValue)) {
            return array_is_list($this->preparedValue) ? 'list' : 'object';
        }
        if ($this->preparedValue instanceof \stdClass) {
            // 直接交付的服务实例始终原样保留，输入对象的校验值只能是 null 或数组。
            return $this->validationValue === $this->preparedValue ? null : 'object';
        }
        return null;
    }
}
