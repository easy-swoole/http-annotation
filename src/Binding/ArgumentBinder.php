<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Schema\ConversionFailure;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Schema\MethodDefinition;
use EasySwoole\HttpAnnotation\Validator\ValidateRequest;
use stdClass;

final class ArgumentBinder
{
    public function __construct(
        private readonly ?RequestInput $requestInput,
        private readonly ValidationMessage $messages,
    ) {}

    /** @internal */
    public static function validateDto(string $class, array $data, array $messages): AbstractDto
    {
        $templates = $messages === [] ? null : static fn(): array => $messages;
        $binder = new self(null, new ValidationMessage($templates));
        return $binder->bindDto($class, DtoSchema::get($class), 'validate', $data);
    }

    public function arguments(MethodDefinition $method): array
    {
        if ($method->fields === []) {
            return [];
        }

        if ($method->dtoClass === null) {
            $arguments = [];
            foreach ($this->bindFields($method->fields, $method->name) as $field) {
                $arguments[] = $field->deliveredValue;
            }
            return $arguments;
        }

        return [$this->bindDto($method->dtoClass, $method->fields, $method->name)];
    }

    private function bindDto(
        string $class,
        array $fields,
        string $method,
        array|stdClass|null $input = null,
        array $sources = [],
        string $prefix = '',
    ): AbstractDto {
        $data = $this->bindFields($fields, $method, $input, $sources, $prefix);
        return new $class($data);
    }

    private function bindFields(
        array $fields,
        string $method,
        array|stdClass|null $input = null,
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
                throw $this->messages->ruleFailure($method, $values[$name], $failed);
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
            return $this->bindChildDto($field->dtoClass, [], $method, $state->sources, $state->path);
        }
        if ($state->preparedValue === null) {
            if (!$field->nullable) {
                $key = $state->fieldMissing ? 'field.missing' : 'field.null';
                throw $this->messages->failure($method, $state->sources, $state->path, $key);
            }
            return null;
        }
        if ($field->dtoClass !== null) {
            return $this->bindChildDto(
                $field->dtoClass, $state->preparedValue, $method, $state->sources, $state->path,
            );
        }
        if ($field->isList) {
            return $this->deliverList($field, $state, $method);
        }
        return $field->enumClass !== null ? $state->preparedValue : $state->validationValue();
    }

    private function bindChildDto(
        string $class,
        array|stdClass $input,
        string $method,
        array $sources,
        string $path,
    ): AbstractDto {
        return $this->bindDto($class, DtoSchema::get($class), $method, $input, $sources, $path);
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
            throw $this->messages->failure($method, $sources, $path, 'input.preHandler', previous: $e);
        }
    }

    public static function path(string $prefix, string $key): string
    {
        if ($key === '' || strpbrk($key, '.[]') !== false) {
            return $prefix . '[' . json_encode($key, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . ']';
        }
        return $prefix === '' ? $key : "$prefix.$key";
    }

    private function prepareField(
        FieldDefinition $field,
        string $method,
        array|stdClass|null $input,
        array $sources,
        string $prefix,
    ): FieldValue {
        if ($input === null) {
            [$missing, $value, $sources] = $this->requestInput->read($field, $method);
        }
        $key = $this->requestInput === null ? $field->name
            : ($sources === [ParamFrom::XML] ? XmlInput::key($field) : $field->key);
        $path = self::path($prefix, $key);
        if ($input !== null) {
            $data = (array) $input;
            $missing = !array_key_exists($key, $data);
            $value = $data[$key] ?? null;
        }
        if (!$missing) {
            $value = $this->preprocess($field, $value, $method, $sources, $path);
            if (in_array($value, $field->treatAsMissing, true)) {
                $missing = true;
            } elseif (in_array($value, $field->treatAsNull, true)) {
                $value = null;
            }
        }

        $direct = $this->requestInput !== null && $field->sourcesDirect();
        try {
            $preparedValue = match (true) {
                $missing => $field->defaultValue,
                $value === null => null,
                $direct => $field->checkDirectValue($value),
                $field->dtoClass && $value === [] && !$this->requestInput => new stdClass(),
                !$field->isList && $field->type === 'array' && $value instanceof stdClass => $value,
                default => $field->prepare($value, false),
            };
        } catch (ConversionFailure $e) {
            if ($e->index !== null) {
                $path .= "[$e->index]";
            }
            throw $this->messages->failure($method, $sources, $path, $e->messageKey, $e);
        }
        $validationValue = match (true) {
            $field->enumClass !== null => $field->enumValues($preparedValue),
            $missing || $direct || $field->scalarType !== null => $preparedValue,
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
                    throw $this->messages->failure($method, $state->sources, $path, $e->messageKey, $e);
                }
                $result[] = $this->bindChildDto($field->itemClass, $item, $method, $state->sources, $path);
            }
            return $result;
        }

        $values = $state->validationValue();
        if ($field->scalarType === null && $field->itemGroup === null) {
            return $values;
        }
        foreach ($state->preparedValue as $i => $item) {
            if ($field->itemGroup !== null) {
                $entry = new FieldValue($state->sources, $state->path . "[$i]", false, $item, $values[$i]);
                $failed = $field->itemGroup->firstFailure(new ValidateRequest([$i => $entry], (string) $i));
                if ($failed) {
                    throw $this->messages->ruleFailure($method, $entry, $failed);
                }
            }
            try {
                $field->assertItem($item);
            } catch (ConversionFailure $e) {
                throw $this->messages->failure($method, $state->sources, $state->path . "[$i]", $e->messageKey, $e);
            }
        }
        return $field->scalarType === null ? $values : $state->preparedValue;
    }
}
