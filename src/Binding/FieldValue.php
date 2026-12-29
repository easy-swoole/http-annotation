<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;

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
        private readonly ?FieldDefinition $enumList = null,
    ) {}

    public function hasSet(): bool
    {
        return !$this->fieldMissing && $this->preparedValue !== null;
    }

    public function validationValue(): mixed
    {
        if ($this->preparedValue === null) {
            return null;
        }

        return $this->validationValue ??= $this->enumList !== null
            ? $this->enumList->enumValues($this->preparedValue)
            : self::normalizeArray($this->preparedValue);
    }

    private static function normalizeArray(array|\stdClass $value): array
    {
        $value = (array) $value;
        foreach ($value as $key => $item) {
            if (is_array($item) || $item instanceof \stdClass) {
                $converted = self::normalizeArray($item);
                // 只写回发生转换的分支，避免复制未变化的父数组。
                if ($converted !== $item) {
                    $value[$key] = $converted;
                }
            }
        }
        return $value;
    }

    /** @return 'object'|'list'|null */
    public function containerType(): ?string
    {
        if (is_array($this->preparedValue)) {
            return array_is_list($this->preparedValue) ? 'list' : 'object';
        }
        return $this->preparedValue instanceof \stdClass ? 'object' : null;
    }
}
