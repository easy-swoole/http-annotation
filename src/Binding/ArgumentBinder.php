<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\ConversionFailure;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Schema\MethodDefinition;
use EasySwoole\HttpAnnotation\Schema\RootDtoDefinition;
use EasySwoole\HttpAnnotation\Validator\RuleGroup;
use EasySwoole\HttpAnnotation\Validator\ValidateRequest;
use stdClass;

final class ArgumentBinder
{
    public function __construct(private readonly ?RequestInput $requestInput) {}

    /** @internal */
    public static function validateDto(string $class, array $data): AbstractDto
    {
        $binder = new self(null);
        return $binder->bindDto($class, $data, 'validate');
    }

    public function arguments(MethodDefinition $method): array
    {
        $arguments = [];
        foreach ($method->parameters as $name => $parameter) {
            if ($parameter instanceof RootDtoDefinition) {
                $class = $parameter->class;
                $arguments[] = new $class($this->bindFields($parameter->fields, $method->name));
            } else {
                // Ordinary parameters can refer to each other across intervening DTOs.
                $fields ??= $this->bindFields($method->fields, $method->name);
                $arguments[] = $fields[$name]->deliveredValue;
            }
        }
        return $arguments;
    }

    private function bindDto(
        string $class,
        array|stdClass $input,
        string $method,
        array $sources = [],
        string $prefix = '',
    ): AbstractDto {
        $fields = DtoSchema::get($class);
        $data = $this->bindFields($fields, $method, (array) $input, $sources, $prefix);
        return new $class($data);
    }

    private function bindFields(
        array $fields,
        string $method,
        ?array $input = null,
        array $sources = [],
        string $prefix = '',
    ): array {
        $values = [];
        foreach ($fields as $name => $field) {
            $values[$name] = $this->prepareField($field, $method, $input, $sources, $prefix);
        }

        foreach ($fields as $name => $field) {
            if ($field->group === null) {
                continue;
            }
            $failed = $field->group->firstFailure(new ValidateRequest($values, $name));
            if ($failed !== null) {
                $state = $values[$name];
                $references = [];
                if ($this->requestInput !== null) {
                    foreach (RuleGroup::references($failed) as $ref) {
                        $from = $values[$ref]->sources;
                        $source = $from === $state->sources ? '' : implode('|', array_column($from, 'name'));
                        $references[] = FieldDefinition::appendKey($source, self::externalKey($fields[$ref], $from));
                    }
                }
                throw new ParamValidateFail($method, $state->sources, $state->path, $failed, references: $references);
            }
        }

        foreach ($fields as $name => $field) {
            $state = $values[$name];
            $state->deliveredValue = $this->deliverField($field, $state, $method);
        }
        return $values;
    }

    private function deliverField(FieldDefinition $field, FieldValue $state, string $method): mixed
    {
        if ($field->shouldAutoCreate($state->fieldMissing)) {
            return $this->bindDto($field->dtoClass, [], $method, $state->sources, $state->path);
        }
        if ($state->preparedValue === null) {
            if (!$field->nullable) {
                $key = $state->fieldMissing ? 'field.missing' : 'field.null';
                throw new ParamValidateFail($method, $state->sources, $state->path, $key);
            }
            return null;
        }
        if ($field->dtoClass !== null) {
            return $this->bindDto(
                $field->dtoClass, $state->preparedValue, $method, $state->sources, $state->path,
            );
        }
        if ($field->isList) {
            return $this->deliverList($field, $state, $method);
        }
        return $field->enumClass !== null ? $state->preparedValue : $state->validationValue();
    }

    private function preprocess(
        FieldDefinition $field,
        mixed $value,
        string $method,
        array $sources,
        string $path,
    ): mixed {
        $handler = $field->preHandler;
        if ($handler === null || $value === null) {
            return $value;
        }

        try {
            return $handler($value);
        } catch (\Swoole\Coroutine\CanceledException | \Swoole\Coroutine\TimeoutException | \Swoole\ExitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ParamValidateFail($method, $sources, $path, 'input.preHandler', previous: $e);
        }
    }

    private static function externalKey(FieldDefinition $field, array $sources): string
    {
        return $sources === [ParamFrom::XML] ? $field->xmlKey() : $field->key;
    }

    private function prepareField(
        FieldDefinition $field,
        string $method,
        ?array $input,
        array $sources,
        string $prefix,
    ): FieldValue {
        if ($input === null) {
            [$missing, $value, $sources] = $this->requestInput->read($field, $method);
        }
        $key = $this->requestInput === null ? $field->name : self::externalKey($field, $sources);
        $path = FieldDefinition::appendKey($prefix, $key);
        if ($input !== null) {
            $missing = !array_key_exists($key, $input);
            $value = $input[$key] ?? null;
        }
        if (!$missing) {
            $value = $this->preprocess($field, $value, $method, $sources, $path);
            if (in_array($value, $field->treatAsMissing, true)) {
                $missing = true;
            } elseif (in_array($value, $field->treatAsNull, true)) {
                $value = null;
            }
        }

        try {
            $preparedValue = match (true) {
                $missing => $field->defaultValue,
                $value === null => null,
                $field->dtoClass && $value === [] && !$this->requestInput => new stdClass(),
                !$field->isList && $field->type === 'array' && $value instanceof stdClass => $value,
                default => $field->prepare($value, false),
            };
        } catch (ConversionFailure $e) {
            if ($e->index !== null) {
                $path .= "[$e->index]";
            }
            throw new ParamValidateFail($method, $sources, $path, $e->messageKey, $e);
        }
        if ($field->isList && $field->enumClass !== null) {
            return new FieldValue($sources, $path, $missing, $preparedValue, null, enumList: $field);
        }
        $validationValue = match (true) {
            $field->enumClass !== null => $field->enumValues($preparedValue),
            $missing || $field->scalarType !== null => $preparedValue,
            $field->type === 'array' || $field->dtoClass !== null => null,
            default => $preparedValue,
        };
        return new FieldValue($sources, $path, $missing, $preparedValue, $validationValue);
    }

    private function deliverList(FieldDefinition $field, FieldValue $state, string $method): array
    {
        if ($field->itemClass !== null) {
            $result = [];
            foreach ($state->preparedValue as $i => $item) {
                $path = $state->path . "[$i]";
                if ($item === [] && !$this->requestInput) {
                    $item = new stdClass();
                }
                try {
                    $field->assertObject($item);
                } catch (ConversionFailure $e) {
                    throw new ParamValidateFail($method, $state->sources, $path, $e->messageKey, $e);
                }
                $result[] = $this->bindDto($field->itemClass, $item, $method, $state->sources, $path);
            }
            return $result;
        }

        $values = $field->scalarType === null ? $state->validationValue() : $state->preparedValue;
        if ($field->itemGroup === null) {
            // 默认列表已在扫描时检查。提交的列表要等整组规则通过后再检查 null。
            if (!$state->fieldMissing) {
                try {
                    $field->assertNoNullItems($values);
                } catch (ConversionFailure $e) {
                    throw new ParamValidateFail($method, $state->sources, $state->path . "[$e->index]", $e->messageKey, $e);
                }
            }
            return $values;
        }
        foreach ($state->preparedValue as $i => $item) {
            $value = $field->enumClass !== null ? $item?->value : $values[$i];
            $entry = new FieldValue($state->sources, $state->path . "[$i]", false, $item, $value);
            $failed = $field->itemGroup->firstFailure(new ValidateRequest([$i => $entry], (string) $i));
            if ($failed !== null) {
                throw new ParamValidateFail($method, $entry->sources, $entry->path, $failed);
            }
            if ($item === null && $field->scalarType !== null) {
                throw new ParamValidateFail($method, $entry->sources, $entry->path, 'field.null');
            }
        }
        return $values;
    }
}
