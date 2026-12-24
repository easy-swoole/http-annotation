<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use BackedEnum;
use EasySwoole\HttpAnnotation\Attributes\ApiResponse;
use EasySwoole\HttpAnnotation\Attributes\ResponseField;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\ResponseType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\FieldScanner;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use Throwable;

final class ResponseSchema
{
    public function build(ApiResponse $response): array
    {
        return [
            'statusCode' => $response->statusCode,
            'contentType' => $response->contentType instanceof ContentType ? $response->contentType->value : $response->contentType,
            'headers' => $response->headers,
            ...FieldFormat::description($response->description),
            ...$this->shape($response->schema, $response->items, []),
        ];
    }

    private function shape(ResponseType|array|string|null $type, ResponseType|string|null $items, array $path): array
    {
        if ($items !== null) {
            if ($type !== null) {
                throw new Annotation('items conflicts with schema or type');
            }
            return ['type' => 'array', 'fields' => [], 'items' => $this->resolveItems($items, $path)];
        }
        if (is_string($type)) {
            return $this->resolveClass($type, $path) + ['items' => null];
        }
        if (is_array($type)) {
            $fields = [];
            foreach ($type as $field) {
                if (!$field instanceof ResponseField || $field->name === '' || isset($fields[$field->name])) {
                    throw new Annotation('Expected uniquely named ResponseField entries');
                }
                $fields[$field->name] = $this->field($field, null, $path);
            }
            return ['type' => 'object', 'fields' => array_values($fields), 'items' => null];
        }
        return ['type' => $type?->value, 'fields' => [], 'items' => null];
    }

    private function resolveItems(ResponseType|string $items, array $path): array
    {
        if (is_string($items)) {
            return $this->resolveClass($items, $path);
        }
        if ($items === ResponseType::ARRAY || $items === ResponseType::OBJECT) {
            throw new Annotation('Expected scalar, enum or response class for items');
        }
        return ['type' => $items->value, 'fields' => []];
    }

    private function resolveClass(string $class, array $path): array
    {
        if (enum_exists($class) && is_a($class, BackedEnum::class, true)) {
            return [
                'type' => (new ReflectionEnum($class))->getBackingType()->getName(),
                'fields' => [], 'enum' => FieldFormat::enumCases($class),
            ];
        }
        if (!class_exists($class) || enum_exists($class)) {
            throw new Annotation("Invalid response class $class");
        }
        $ref = new ReflectionClass($class);
        if (isset($path[$ref->name])) {
            return ['type' => 'object', 'fields' => []];
        }
        $path[$ref->name] = true;
        $fields = [];
        foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $field = FieldScanner::attribute($property, ResponseField::class);
            if (!$field) {
                continue;
            }
            $name = $field->name === '' ? $property->name : $field->name;
            if (isset($fields[$name])) {
                throw new Annotation("Duplicate field $class.$name");
            }
            $fields[$name] = $this->field($field, $property, $path);
        }
        if (!$fields) {
            throw new Annotation("$class needs a public non-static ResponseField");
        }
        return ['type' => 'object', 'fields' => array_values($fields)];
    }

    private function field(ResponseField $field, ?ReflectionProperty $property, array $path): array
    {
        $name = $field->name !== '' ? $field->name : $property->name;
        $php = $property?->getType();
        $type = $field->type;
        try {
            if ($type === null && $field->items === null) {
                $type = match (true) {
                    $php === null => ResponseType::STRING,
                    !$php instanceof ReflectionNamedType => throw new Annotation('Explicit type required'),
                    $php->getName() === 'self' => $property->class,
                    !$php->isBuiltin() => $php->getName(),
                    in_array($php->getName(), ['string', 'int', 'float', 'bool', 'array'], true) => ResponseType::from($php->getName()),
                    default => throw new Annotation('Explicit type required'),
                };
            }
            return [
                'name' => $name, 'nullable' => $php?->allowsNull(),
                'description' => FieldFormat::description($field->description)['description'],
                'examples' => FieldFormat::normalizeExamples($field->examples),
                'deprecated' => $field->deprecated,
                ...$this->shape($type, $field->items, $path),
            ];
        } catch (Throwable $e) {
            throw new Annotation("ResponseField $name: " . $e->getMessage(), previous: $e);
        }
    }
}
