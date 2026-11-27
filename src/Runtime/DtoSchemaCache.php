<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * 解析并缓存 DTO/Bean 类的字段定义，同时负责将校验通过的数据填充为 DTO 实例。
 * @internal
 */
class DtoSchemaCache
{
    use Singleton;

    /** @var array<string, array{fields: array<string, Param>, propertyMap: array<string, string>, reflection: ReflectionClass}> */
    private array $cache = [];

    public static function assertValidDtoClass(string $class, string $context): void
    {
        if (trim($class) === '' || !class_exists($class)) {
            throw new Annotation("{$context}: DTO class {$class} does not exist");
        }
        $ref = new ReflectionClass($class);
        if ($ref->isAbstract() || $ref->isInterface() || $ref->isTrait() || $ref->isEnum()) {
            throw new Annotation("{$context}: DTO class {$class} must be an instantiable class");
        }
    }

    /** @return array<string, Param> */
    public function getFields(string $class): array
    {
        return $this->parse($class)['fields'];
    }

    public function hydrate(string $class, array $data, array $parsedParams): object
    {
        $schema = $this->parse($class);
        $reflection = $schema['reflection'];
        $constructor = $reflection->getConstructor();
        if ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0) {
            $instance = $reflection->newInstance();
        } else {
            $instance = $reflection->newInstanceWithoutConstructor();
        }

        foreach ($schema['propertyMap'] as $fieldName => $propertyName) {
            /** @var Param|null $param */
            $param = $parsedParams[$fieldName] ?? null;
            if ($param !== null && $param->ignorePassArgWhenNotSet && !$param->hasSet()) {
                continue;
            }
            if (array_key_exists($fieldName, $data)) {
                $instance->{$propertyName} = $data[$fieldName];
            }
        }
        return $instance;
    }

    /** @return array{fields: array<string, Param>, propertyMap: array<string, string>, reflection: ReflectionClass} */
    private function parse(string $class): array
    {
        if (isset($this->cache[$class])) {
            return $this->cache[$class];
        }
        self::assertValidDtoClass($class, 'DtoSchemaCache');

        $reflection = new ReflectionClass($class);
        $fields = [];
        $propertyMap = [];

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $attrs = $property->getAttributes(Param::class, ReflectionAttribute::IS_INSTANCEOF);
            if ($attrs === []) {
                continue;
            }
            if (count($attrs) > 1) {
                throw new Annotation("DTO {$class}::\${$property->getName()} must define at most one Param attribute");
            }

            $attr = $attrs[0];
            $explicitArgs = $this->resolveExplicitArgNames($attr);
            /** @var Param $param */
            $param = $attr->newInstance();

            if ($param->ignoreAction !== []) {
                throw new Annotation("DTO {$class}::\${$property->getName()} must not define ignoreAction");
            }

            if (trim($param->name) === '') {
                $param->name = $property->getName();
            }
            if (isset($fields[$param->name])) {
                throw new Annotation("DTO {$class} duplicate param name {$param->name}");
            }

            if (!isset($explicitArgs['value']) && $property->hasDefaultValue()) {
                $param->value = $property->getDefaultValue();
            }

            if ($param instanceof ObjectParam) {
                if ($param->class === null) {
                    $inferredClass = $this->inferObjectClass($property);
                    if ($inferredClass === null) {
                        throw new Annotation("DTO {$class}::\${$property->getName()} ObjectParam must specify class or declare a class property type");
                    }
                    $param->setDtoClass($inferredClass);
                }
            } elseif (!$param instanceof ListParam && !isset($explicitArgs['type'])) {
                $param->type = $this->inferParamType($property);
            }

            $fields[$param->name] = $param;
            $propertyMap[$param->name] = $property->getName();
        }

        return $this->cache[$class] = [
            'fields' => $fields,
            'propertyMap' => $propertyMap,
            'reflection' => $reflection,
        ];
    }

    /** @return array<string, true> */
    private function resolveExplicitArgNames(ReflectionAttribute $attribute): array
    {
        $args = $attribute->getArguments();
        if ($args === []) {
            return [];
        }
        $constructor = (new ReflectionClass($attribute->getName()))->getConstructor();
        $params = $constructor ? $constructor->getParameters() : [];
        $explicit = [];
        foreach ($args as $key => $unused) {
            if (is_string($key)) {
                $explicit[$key] = true;
            } elseif (isset($params[$key])) {
                $explicit[$params[$key]->getName()] = true;
            }
        }
        return $explicit;
    }

    private function inferParamType(ReflectionProperty $property): ?ParamType
    {
        $type = $property->getType();
        if (!$type instanceof ReflectionNamedType) {
            return null;
        }
        if (!$type->isBuiltin()) {
            return ParamType::OBJECT;
        }
        return match ($type->getName()) {
            'string' => ParamType::STRING,
            'int' => ParamType::INT,
            'float' => ParamType::FLOAT,
            'bool' => ParamType::BOOLEAN,
            'array' => ParamType::ARRAY,
            default => null,
        };
    }

    private function inferObjectClass(ReflectionProperty $property): ?string
    {
        $type = $property->getType();
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $type->getName();
        }
        return null;
    }
}
