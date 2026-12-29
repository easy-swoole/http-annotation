<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use BackedEnum;
use EasySwoole\HttpAnnotation\Attributes\ListItems;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlItem;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlText;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\RuleGroup;
use ReflectionAttribute;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Throwable;

final class FieldScanner
{
    public static function fromParameter(ReflectionParameter $parameter, Param $param): FieldDefinition
    {
        if ($parameter->isVariadic() || $parameter->isPassedByReference()) {
            $kind = $parameter->isVariadic() ? 'Variadic' : 'Reference';
            throw new Annotation(self::location($parameter) . ": $kind parameter is not supported");
        }
        return self::build($parameter, $param);
    }

    public static function fromProperty(ReflectionProperty $property, Param $param): FieldDefinition
    {
        if (!$property->isPublic() || $property->isStatic() || $property->isReadOnly()
            || (PHP_VERSION_ID >= 80400 && ($property->isPrivateSet() || $property->isProtectedSet() || $property->getHooks()))) {
            throw new Annotation(self::location($property) . ': Expected a writable public property');
        }
        return self::build($property, $param);
    }

    public static function param(ReflectionParameter|ReflectionProperty $field): ?Param
    {
        try {
            $param = self::attribute($field, Param::class);
        } catch (Throwable $e) {
            throw new Annotation(self::location($field) . ': ' . $e->getMessage(), previous: $e);
        }
        if ($param === null) {
            self::rejectFieldMarkers($field, 'requires Param');
        }
        return $param;
    }

    public static function rejectFieldMarkers(ReflectionParameter|ReflectionProperty $field, string $reason): void
    {
        foreach ([ListItems::class, XmlAttribute::class, XmlItem::class, XmlText::class] as $extra) {
            if ($field->getAttributes($extra)) {
                $name = substr($extra, strrpos($extra, '\\') + 1);
                throw new Annotation(self::location($field) . ": $name $reason");
            }
        }
    }

    public static function attribute(\Reflector $target, string $type): ?object
    {
        $matches = $target->getAttributes($type, ReflectionAttribute::IS_INSTANCEOF);
        if (count($matches) > 1) {
            throw new Annotation("Duplicate $type on $target->name");
        }
        return $matches ? $matches[0]->newInstance() : null;
    }

    private static function location(ReflectionParameter|ReflectionProperty $field): string
    {
        $owner = $field->getDeclaringClass()?->getName();
        if ($field instanceof ReflectionParameter) {
            $owner .= '::' . $field->getDeclaringFunction()->getName();
        }
        return "$owner.$field->name";
    }

    private static function build(ReflectionParameter|ReflectionProperty $field, Param $param): FieldDefinition
    {
        $name = $field->getName();
        try {
            $list = self::attribute($field, ListItems::class);
            $type = $field->getType();
            if (!$type instanceof ReflectionNamedType) {
                throw new Annotation('Expected Param and one named type');
            }
            $php = $type->getName();
            $sources = $param->from === null ? null : ParamFrom::normalize($param->from, $name);
            $scalar = $enum = $dto = $item = null;
            if ($list && $php !== 'array') {
                throw new Annotation('ListItems requires array');
            }
            if ($php === 'array') {
                $target = $list?->type;
                if ($target instanceof ParamType) {
                    $scalar = $target;
                } elseif ($target !== null) {
                    if (is_a($target, BackedEnum::class, true) && enum_exists($target)) {
                        $enum = $target;
                    } elseif (is_subclass_of($target, AbstractDto::class)) {
                        $item = $target;
                        if ($list->validate) {
                            throw new Annotation('DTO items must declare their own rules');
                        }
                    } else {
                        throw new Annotation("Invalid list item type $target");
                    }
                }
            } elseif ($type->isBuiltin()) {
                $scalar = match ($php) {
                    'string' => ParamType::STRING,
                    'int' => ParamType::INT,
                    'float' => ParamType::FLOAT,
                    'bool' => ParamType::BOOL,
                    default => throw new Annotation("Unsupported type $php"),
                };
            } elseif (enum_exists($php) && is_a($php, BackedEnum::class, true)) {
                $enum = $php;
            } elseif ($sources !== [ParamFrom::FILE]) {
                if (!is_subclass_of($php, AbstractDto::class)) {
                    throw new Annotation("Expected a request DTO, got $php");
                }
                $dto = $php;
            }
            if ($enum !== null) {
                $scalar = (new ReflectionEnum($enum))->getBackingType()->getName() === 'int'
                    ? ParamType::INT : ParamType::STRING;
            }

            $xml = null;
            foreach ([XmlAttribute::class, XmlText::class, XmlItem::class] as $marker) {
                if ($attr = self::attribute($field, $marker)) {
                    if ($xml !== null) {
                        throw new Annotation('Multiple XML markers');
                    }
                    $xml = $attr;
                }
            }
            if ($xml instanceof XmlItem) {
                if (!$list || !preg_match('/^[\pL_][\pL\pN_.-]*$/uD', $xml->name)) {
                    throw new Annotation('Invalid XmlItem');
                }
            } elseif ($xml && (!$scalar || $list || ($xml instanceof XmlText && $param->key !== null))) {
                throw new Annotation('Invalid XML scalar mapping');
            }
            if ($param->preHandler !== null && !self::validHandler($param->preHandler)) {
                throw new Annotation('Invalid preHandler');
            }
            foreach ($param->treatAsMissing as $candidate) {
                if (in_array($candidate, $param->treatAsNull, true)) {
                    throw new Annotation('Conflicting input policies for ' . var_export($candidate, true));
                }
            }
            $default = $field instanceof ReflectionParameter ? $field->isDefaultValueAvailable() : $field->hasDefaultValue();
            return new FieldDefinition(
                name: $name, key: $param->key ?? $name, type: $php, nullable: $type->allowsNull(),
                isList: $list !== null, scalarType: $scalar, enumClass: $enum, dtoClass: $dto, itemClass: $item,
                preHandler: $param->preHandler, treatAsMissing: $param->treatAsMissing, treatAsNull: $param->treatAsNull,
                hasDefault: $default, defaultValue: $default ? $field->getDefaultValue() : null,
                group: $param->validate ? RuleGroup::compile($param->validate) : null,
                itemGroup: $list?->validate ? RuleGroup::compile($list->validate) : null,
                sources: $sources, xml: $xml,
            );
        } catch (Throwable $e) {
            throw new Annotation(self::location($field) . ': ' . $e->getMessage(), previous: $e);
        }
    }

    private static function validHandler(mixed $handler): bool
    {
        if (is_string($handler)) {
            return function_exists($handler);
        }
        if (!is_callable($handler)) {
            return false;
        }
        if (!is_array($handler)) {
            return true;
        }
        [$target, $method] = $handler;
        if (!method_exists($target, $method)) {
            return false;
        }
        $ref = new ReflectionMethod($target, $method);
        return $ref->isPublic() && !$ref->isAbstract() && ($ref->isStatic() || is_object($target));
    }

    public static function checkGroups(array $fields, string $location): void
    {
        foreach ($fields as $name => $field) {
            $field->group?->checkReferences($fields, $name, "$location.$name");
            $field->itemGroup?->checkReferences([], $name, "$location.$name" . '[]');
        }
    }
}
