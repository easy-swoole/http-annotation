<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionReference;

/** @internal 请求与响应 DTO 共用的属性声明信息。 */
final class DtoReflection
{
    /** 校验类声明并返回当前反射对象，供请求字段扫描继续使用。 */
    public static function assertValidDtoClass(string $class, string $context): ReflectionClass
    {
        if (trim($class) === '' || !class_exists($class)) {
            throw new Annotation("{$context}: DTO class {$class} does not exist");
        }
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait() || $ref->isEnum()) {
            throw new Annotation("{$context}: DTO class {$class} must be an instantiable class");
        }
        return $ref;
    }

    /** self 和 parent 按声明属性的类解析，普通类名保留原始大小写。 */
    public static function resolveClassName(ReflectionProperty $property, ReflectionNamedType $type): string
    {
        $name = $type->getName();
        return match (strtolower($name)) {
            'self' => $property->getDeclaringClass()->getName(),
            // trait 可以把 parent 类型的属性引入没有父类的 DTO。
            'parent' => ($property->getDeclaringClass()->getParentClass()
                ?: throw new Annotation('parent type requires a parent class'))->getName(),
            default => $name,
        };
    }

    /** @return array<string, true> */
    public static function explicitArgumentNames(string $attributeClass, array $arguments): array
    {
        $names = [];
        $parameters = null;
        foreach ($arguments as $key => $value) {
            if (is_string($key)) {
                $names[$key] = true;
                continue;
            }
            $parameters ??= (new ReflectionClass($attributeClass))->getConstructor()?->getParameters() ?? [];
            if (isset($parameters[$key])) {
                $names[$parameters[$key]->getName()] = true;
            }
        }
        return $names;
    }

    /** 只定位声明，推迟求值，避免扫描阶段执行提升参数中的 new 表达式。 */
    public static function defaultSource(ReflectionProperty $property): ReflectionProperty|ReflectionParameter|null
    {
        if ($property->isPromoted()) {
            $constructor = $property->getDeclaringClass()->getConstructor();
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->getName() === $property->getName()) {
                    return $parameter->isDefaultValueAvailable() ? $parameter : null;
                }
            }
        }
        return $property->hasDefaultValue() ? $property : null;
    }

    /** 默认值只允许标量、null 或由它们组成的数组。 */
    public static function isDataValue(mixed $value): bool
    {
        if (!is_array($value)) {
            return $value === null || is_scalar($value);
        }
        foreach ($value as $key => $item) {
            // 数组复制不会断开 PHP 引用，递归数组也会在引用处被拒绝。
            if (ReflectionReference::fromArrayElement($value, $key) !== null || !self::isDataValue($item)) {
                return false;
            }
        }
        return true;
    }
}
