<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\Spl\SplBean;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;

/**
 * 解析并缓存 DTO/Bean 类的字段定义，同时负责将校验通过的数据填充为 DTO 实例。
 * @internal
 */
class DtoSchemaCache
{
    use Singleton;

    /** @var array<string, array{fields: array<string, Param>, properties: array<string, array{name: string, nullable: bool, property: ReflectionProperty}>, reflection: ReflectionClass, canDirectNew: bool, constructSplBeanWithData: bool}> */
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

    public function isFieldNullable(string $class, string $fieldName): bool
    {
        return $this->parse($class)['properties'][$fieldName]['nullable'] ?? true;
    }

    public function hydrate(string $class, array $data): object
    {
        $schema = $this->parse($class);
        if ($schema['constructSplBeanWithData']) {
            $propData = [];
            foreach ($schema['properties'] as $fieldName => $meta) {
                if (array_key_exists($fieldName, $data)) {
                    $val = $data[$fieldName];
                    if ($val === null && !$meta['nullable']) {
                        continue;
                    }
                    $propData[$meta['name']] = $val;
                } elseif (!$meta['nullable']) {
                    // SplBean 在构造器内部执行 initialize()，必须提前确认省略的属性有 PHP 默认值。
                    $this->checkOmittedField($class, $schema['fields'][$fieldName], $meta['property']);
                }
            }
            return new $class($propData);
        }

        $instance = $schema['canDirectNew']
            ? new $class()
            : $schema['reflection']->newInstanceWithoutConstructor();

        foreach ($schema['properties'] as $fieldName => $meta) {
            if (array_key_exists($fieldName, $data)) {
                $val = $data[$fieldName];
                if ($val === null && !$meta['nullable']) {
                    continue;
                }
                $instance->{$meta['name']} = $val;
            } elseif (!$meta['nullable']) {
                $this->checkOmittedField($class, $schema['fields'][$fieldName], $meta['property'], $instance);
            } elseif (!$meta['property']->isInitialized($instance)) {
                $instance->{$meta['name']} = null;
            }
        }
        return $instance;
    }

    private function checkOmittedField(string $class, Param $field, ReflectionProperty $property, ?object $instance = null): void
    {
        if (!$field instanceof ObjectParam && !$field instanceof ListParam) {
            return;
        }
        $initialized = $instance === null ? $property->hasDefaultValue() : $property->isInitialized($instance);
        if (!$initialized) {
            throw new Annotation("DTO {$class}::\${$property->getName()} cannot use ignorePassArgWhenNotSet without initializing the non-nullable property");
        }
    }

    /** @return array{fields: array<string, Param>, properties: array<string, array{name: string, nullable: bool, property: ReflectionProperty}>, reflection: ReflectionClass, canDirectNew: bool, constructSplBeanWithData: bool} */
    private function parse(string $class): array
    {
        return $this->cache[$class] ??= $this->buildSchema($class);
    }

    private function buildSchema(string $class): array
    {
        self::assertValidDtoClass($class, 'DtoSchemaCache');

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $canDirectNew = $constructor === null || $constructor->getNumberOfRequiredParameters() === 0;
        $fields = [];
        $properties = [];

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $attrs = $property->getAttributes(Param::class, ReflectionAttribute::IS_INSTANCEOF);
            if ($attrs === []) {
                continue;
            }
            $context = "DTO {$class}::\${$property->getName()}";
            if (count($attrs) > 1) {
                throw new Annotation("{$context} must define at most one Param attribute");
            }

            if ($property->isReadOnly()) {
                throw new Annotation("{$context} request field must not be readonly");
            }

            $attr = $attrs[0];
            $propType = $property->getType();
            try {
                /** @var Param $param */
                $param = $attr->newInstance();
                if (trim($param->name) === '') {
                    $param->name = $property->getName();
                }
                $explicitArgs = DtoReflection::explicitArgumentNames($attr->getName(), $attr->getArguments());
                if ($param instanceof ObjectParam) {
                    $this->resolveObjectClass($param, $property);
                } elseif ($param instanceof ListParam) {
                    $this->assertArrayFieldType($propType, 'ListParam');
                } elseif (!isset($explicitArgs['type'])) {
                    $param->type = $this->inferParamType($property);
                }
            } catch (Annotation $error) {
                throw new Annotation("{$context}: {$error->getMessage()}", previous: $error);
            }

            if ($param->ignoreAction !== []) {
                throw new Annotation("{$context} must not define ignoreAction");
            }

            if (isset($fields[$param->name])) {
                throw new Annotation("DTO {$class} duplicate param name {$param->name}");
            }

            $nullable = $propType === null || $propType->allowsNull();
            $explicitValue = isset($explicitArgs['value']);
            $hasPropertyDefault = $this->resolveFieldDefault($param, $property, $explicitValue, $context);
            if ($param instanceof ObjectParam && !$nullable) {
                $this->configureNonNullableObject($param, $hasPropertyDefault || $explicitValue, $context);
            }

            $fields[$param->name] = $param;
            $properties[$param->name] = [
                'name' => $property->getName(),
                'nullable' => $nullable,
                'property' => $property,
            ];
        }

        // 仅当 DTO 直接继承 SplBean::__construct(?array $data = null) 未重写构造器时，才以数组入参构造，
        // 避免把整份 DTO 数据误传给子类自定义构造器的第一个参数。
        $constructSplBeanWithData = $reflection->isSubclassOf(SplBean::class)
            && $constructor !== null
            && $constructor->getDeclaringClass()->getName() === SplBean::class;
        return [
            'fields' => $fields,
            'properties' => $properties,
            'reflection' => $reflection,
            'canDirectNew' => $canDirectNew,
            'constructSplBeanWithData' => $constructSplBeanWithData,
        ];
    }

    /** 检查并应用默认值，返回 PHP 属性或提升形参自身是否声明默认值。 */
    private function resolveFieldDefault(Param $param, ReflectionProperty $property, bool $explicitValue, string $context): bool
    {
        $source = DtoReflection::defaultSource($property);
        if ($source === null) {
            return false;
        }
        $type = $property->getType();
        if ($type instanceof ReflectionNamedType && !$type->allowsNull() && !$type->isBuiltin()) {
            throw new Annotation("{$context} must not declare an object default value");
        }
        try {
            $value = $source->getDefaultValue();
        } catch (\Throwable $error) {
            throw new Annotation("{$context} cannot evaluate default value: {$error->getMessage()}", previous: $error);
        }
        if (!DtoReflection::isDataValue($value)) {
            throw new Annotation("{$context} default value must contain only scalars, null or arrays without references");
        }
        if (!$explicitValue) {
            $param->value = $value;
        }
        return true;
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

    private function assertArrayFieldType(?ReflectionType $type, string $rule): void
    {
        if (!$type instanceof ReflectionNamedType || $type->getName() !== 'array') {
            $actual = $type === null ? 'untyped' : (string) $type;
            throw new Annotation("{$rule} requires array or ?array, got {$actual}");
        }
    }

    private function resolveObjectClass(ObjectParam $param, ReflectionProperty $property): void
    {
        $type = $property->getType();
        if ($param->asArray) {
            $this->assertArrayFieldType($type, 'ObjectParam asArray=true');
            if ($param->class === null) {
                throw new Annotation('ObjectParam asArray=true must specify a DTO class');
            }
            return;
        }

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            $actual = $type === null ? 'untyped' : (string) $type;
            throw new Annotation("ObjectParam asArray=false requires a DTO class or nullable DTO class, got {$actual}");
        }
        $class = DtoReflection::resolveClassName($property, $type);
        if ($param->class === null) {
            $param->setDtoClass($class);
        } elseif (!is_a($param->class, $class, true)) {
            throw new Annotation("ObjectParam class {$param->class} is not assignable to {$class}");
        }
    }

    private function configureNonNullableObject(ObjectParam $param, bool $hasDefault, string $context): void
    {
        // 只检查外层规则。分支内的跳过不会阻止对象实例化。
        foreach ($param->validate as $rule) {
            if ($rule instanceof SkipConditionInterface) {
                if (!$param->asArray) {
                    throw new Annotation("{$context} non-nullable ObjectParam cannot use " . $rule::ruleName());
                }
                if (!$hasDefault) {
                    $param->deferArrayCreationWhenMissing();
                }
                return;
            }
        }

        if ($hasDefault || isset($param->validate['Required']) || isset($param->validate['NotEmpty'])) {
            return;
        }
        // 缺省时按空对象执行子字段校验，再为本次请求创建独立 DTO。
        $param->value = [];
    }
}
