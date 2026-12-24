<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Bean;

use EasySwoole\HttpAnnotation\Binding\ArgumentBinder;
use EasySwoole\HttpAnnotation\Binding\FieldValue;
use EasySwoole\HttpAnnotation\Schema\ConversionFailure;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use InvalidArgumentException;

abstract class AbstractDto implements \JsonSerializable
{
    public const FILTER_PROVIDED = 1;
    public const FILTER_NOT_NULL = 2;

    /** @var array<string, true> */
    private readonly array $provided;

    final public static function validate(array $data, array $messages = []): static
    {
        return ArgumentBinder::validateDto(static::class, $data, $messages);
    }

    final public function __construct(array $data = [])
    {
        $provided = [];
        foreach (DtoSchema::get(static::class) as $name => $field) {
            $value = $data[$name] ?? null;
            if ($value instanceof FieldValue) {
                $missing = $value->fieldMissing;
                $value = $value->deliveredValue;
            } else {
                $missing = !array_key_exists($name, $data);
                $value = $this->restoreField($field, $value, $missing);
            }

            $field->writeTo($this, $value);
            if (!$missing) {
                $provided[$name] = true;
            }
        }

        $this->provided = $provided;
        $this->initialize();
    }

    private function restoreField(FieldDefinition $field, mixed $value, bool $missing): mixed
    {
        if ($field->shouldAutoCreate($missing)) {
            $class = $field->dtoClass;
            return new $class([]);
        }
        if ($field->dtoClass !== null && !$missing && $value !== null) {
            return $this->restoreObject($field, $field->dtoClass, $value);
        }

        try {
            $value = $field->prepare($value, $missing);
        } catch (ConversionFailure $e) {
            throw $this->restoreError($field, $e->messageKey, $e->index, $e);
        }
        if ($value === null && !$field->nullable) {
            throw $this->restoreError($field, $missing ? 'field.missing' : 'field.null');
        }
        if ($value === null || !$field->isList) {
            return $value;
        }
        foreach ($value as $index => $item) {
            if ($field->itemClass !== null) {
                $value[$index] = $this->restoreObject($field, $field->itemClass, $item, $index);
            } else {
                try {
                    $field->assertItem($item);
                } catch (ConversionFailure $e) {
                    throw $this->restoreError($field, $e->messageKey, $index, $e);
                }
            }
        }
        return $value;
    }

    private function restoreObject(
        FieldDefinition $field,
        string $class,
        mixed $data,
        ?int $index = null,
    ): AbstractDto {
        if (is_object($data) && $data::class === $class) {
            return $data;
        }
        if (!is_array($data)) {
            throw $this->restoreError($field, 'type.object', $index);
        }
        if ($data !== []) {
            try {
                $field->assertObject($data);
            } catch (ConversionFailure $e) {
                throw $this->restoreError($field, $e->messageKey, $index, $e);
            }
        }
        return new $class($data);
    }

    private function restoreError(
        FieldDefinition $field,
        string $key,
        ?int $index = null,
        ?ConversionFailure $previous = null,
    ): InvalidArgumentException {
        $location = static::class . '.' . $field->name;
        if ($index !== null) {
            $location .= "[$index]";
        }
        return new InvalidArgumentException("$location ($key)", previous: $previous);
    }

    protected function initialize(): void {}

    final public function hasProvided(string $property): bool
    {
        return isset($this->provided[$property]);
    }

    /**
     * @param list<string>|null $only
     * @param list<string> $except
     */
    final public function toArray(
        int $filter = 0,
        ?array $only = null,
        array $except = [],
    ): array {
        if (($filter & ~(self::FILTER_PROVIDED | self::FILTER_NOT_NULL)) !== 0) {
            throw new \ValueError('Unknown DTO filter');
        }

        $fields = DtoSchema::get(static::class);
        if (($filter & self::FILTER_PROVIDED) !== 0) {
            $fields = array_intersect_key($fields, $this->provided);
        }
        if ($only !== null) {
            $fields = array_intersect_key($fields, array_flip($only));
        }
        if ($except !== []) {
            $fields = array_diff_key($fields, array_flip($except));
        }

        $result = [];
        foreach ($fields as $name => $field) {
            $value = $field->readFrom($this);
            if ($value === null) {
                if (($filter & self::FILTER_NOT_NULL) === 0) {
                    $result[$name] = null;
                }
                continue;
            }
            $result[$name] = match (true) {
                $field->dtoClass !== null => $value->toArray(),
                $field->enumClass !== null => $field->enumValues($value),
                $field->itemClass !== null => array_map(
                    static fn(self $item): array => $item->toArray(),
                    $value,
                ),
                default => $value,
            };
        }
        return $result;
    }

    final public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
