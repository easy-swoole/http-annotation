<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\Spl\SplBean;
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

    /** @var array<string, array{fields: array<string, Param>, propertyMap: array<string, string>, propertyMeta: array<string, array{nullable: bool, property: ReflectionProperty}>, reflection: ReflectionClass, canDirectNew: bool, constructSplBeanWithData: bool}> */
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
        return $this->parse($class)['propertyMeta'][$fieldName]['nullable'] ?? true;
    }

    public function hydrate(string $class, array $data): object
    {
        $schema = $this->parse($class);
        $propertyMeta = $schema['propertyMeta'];
        if ($schema['constructSplBeanWithData']) {
            $propData = [];
            foreach ($schema['propertyMap'] as $fieldName => $propertyName) {
                if (array_key_exists($fieldName, $data)) {
                    $val = $data[$fieldName];
                    if ($val === null && !$propertyMeta[$fieldName]['nullable']) {
                        continue;
                    }
                    $propData[$propertyName] = $val;
                }
            }
            return new $class($propData);
        }

        $instance = $schema['canDirectNew']
            ? new $class()
            : $schema['reflection']->newInstanceWithoutConstructor();

        foreach ($schema['propertyMap'] as $fieldName => $propertyName) {
            $meta = $propertyMeta[$fieldName];
            if (array_key_exists($fieldName, $data)) {
                $val = $data[$fieldName];
                if ($val === null && !$meta['nullable']) {
                    continue;
                }
                $instance->{$propertyName} = $val;
            } elseif ($meta['nullable'] && !$meta['property']->isInitialized($instance)) {
                // 仅当可空属性确实未被构造器初始化时补写 null，保留构造器已设置的值。
                $instance->{$propertyName} = null;
            }
        }
        return $instance;
    }

    /** @return array{fields: array<string, Param>, propertyMap: array<string, string>, propertyMeta: array<string, array{nullable: bool, property: ReflectionProperty}>, reflection: ReflectionClass, canDirectNew: bool, constructSplBeanWithData: bool} */
    private function parse(string $class): array
    {
        if (isset($this->cache[$class])) {
            return $this->cache[$class];
        }
        self::assertValidDtoClass($class, 'DtoSchemaCache');

        $reflection = new ReflectionClass($class);
        $fields = [];
        $propertyMap = [];
        $propertyMeta = [];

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
                // 非可空 ObjectParam 在未传 key 且未声明 Optional/Required/NotEmpty/默认值时，按空对象走子字段校验并实例化独立对象。
                $propType = $property->getType();
                if (!isset($explicitArgs['value'])
                    && !$property->hasDefaultValue()
                    && !isset($param->validate['Optional'])
                    && !isset($param->validate['IgnoreValidatorWhenEmpty'])
                    && !isset($param->validate['Required'])
                    && !isset($param->validate['NotEmpty'])
                    && $propType instanceof ReflectionNamedType
                    && !$propType->allowsNull()
                ) {
                    if ($param->ignorePassArgWhenNotSet) {
                        throw new Annotation("DTO {$class}::\${$property->getName()} non-nullable ObjectParam without default value cannot enable ignorePassArgWhenNotSet");
                    }
                    $param->value = [];
                }
            } elseif (!$param instanceof ListParam && !isset($explicitArgs['type'])) {
                $param->type = $this->inferParamType($property);
            }

            $propType = $property->getType();
            $fields[$param->name] = $param;
            $propertyMap[$param->name] = $property->getName();
            $propertyMeta[$param->name] = [
                'nullable' => $propType === null || $propType->allowsNull(),
                'property' => $property,
            ];
        }

        $constructor = $reflection->getConstructor();
        $canDirectNew = $constructor === null || $constructor->getNumberOfRequiredParameters() === 0;
        // 仅当 DTO 直接继承 SplBean::__construct(?array $data = null) 未重写构造器时，才以数组入参构造，
        // 避免把整份 DTO 数据误传给子类自定义构造器的第一个参数。
        $constructSplBeanWithData = $reflection->isSubclassOf(SplBean::class)
            && $constructor !== null
            && $constructor->getDeclaringClass()->getName() === SplBean::class;
        return $this->cache[$class] = [
            'fields' => $fields,
            'propertyMap' => $propertyMap,
            'propertyMeta' => $propertyMeta,
            'reflection' => $reflection,
            'canDirectNew' => $canDirectNew,
            'constructSplBeanWithData' => $constructSplBeanWithData,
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
