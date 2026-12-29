<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use ReflectionClass;

final class DtoSchema
{
    private static array $cache = [];

    /** @return array<string, FieldDefinition> */
    public static function get(string $class): array
    {
        return self::$cache[$class] ?? self::scan($class, []);
    }

    private static function scan(string $class, array $path): array
    {
        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }
        if (isset($path[$class])) {
            $root = array_key_first($path);
            throw new Annotation('Circular DTO: ' . $root . '.' . implode('.', $path) . ' -> ' . $class);
        }
        $ref = new ReflectionClass($class);
        if (!$ref->isSubclassOf(AbstractDto::class) || !$ref->isInstantiable()) {
            throw new Annotation("Invalid DTO $class");
        }
        $fields = [];
        foreach ($ref->getProperties() as $property) {
            if ($param = FieldScanner::param($property)) {
                $fields[$property->name] = FieldScanner::fromProperty($property, $param);
            }
        }
        if (!$fields) {
            throw new Annotation("$class has no Param properties");
        }
        FieldScanner::checkGroups($fields, $class);
        foreach ($fields as $field) {
            $nested = $field->dtoClass ?? $field->itemClass;
            if ($nested !== null) {
                $step = $field->name . ($field->itemClass ? '[]' : '');
                self::scan($nested, $path + [$class => $step]);
            }
        }
        return self::$cache[$class] ??= $fields;
    }
}
