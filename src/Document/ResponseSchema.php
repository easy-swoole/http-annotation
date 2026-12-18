<?php

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Runtime\DtoReflection;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/** @internal 只读取响应字段声明，不实例化 DTO，也不参与请求参数校验。 */
final class ResponseSchema
{
    /** @var array<class-string, list<ResParam>> 仅缓存相对字段名，不缓存具体接口的路径。 */
    private array $fields = [];

    public function build(array|ResParam $params): array
    {
        $rows = [];
        if ($params instanceof ResParam) {
            $this->expand($params->class ?? $params->itemClass, $params->itemClass !== null ? '[]' : '', [], $rows);
        } else {
            foreach ($params as $param) {
                $this->append($param, $param->name, [], $rows);
            }
        }
        return array_values($rows);
    }

    private function append(ResParam $param, string $path, array $ancestors, array &$rows): void
    {
        if (isset($rows[$path])) {
            throw new Annotation("responseParam {$path} define duplicate");
        }
        $rows[$path] = [
            'name' => $path,
            'exampleValue' => $param->exampleValue,
            'type' => $param->paramType->value,
            'description' => is_string($param->description)
                ? $param->description : $param->description?->toString(),
        ];
        $dto = $param->class ?? $param->itemClass;
        if ($dto !== null) {
            $this->expand($dto, $path . ($param->itemClass !== null ? '[]' : ''), $ancestors, $rows);
        }
    }

    private function expand(string $class, string $prefix, array $ancestors, array &$rows): void
    {
        // 仅截断当前路径上的循环引用，兄弟字段仍可复用同一个 DTO。
        if (isset($ancestors[$class])) {
            return;
        }
        if (count($ancestors) >= ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation("responseParam {$prefix} exceeds maximum DTO nesting depth");
        }
        $ancestors[$class] = true;
        $fields = $this->fields[$class] ??= $this->readFields($class);
        foreach ($fields as $param) {
            $path = $prefix === '' ? $param->name : $prefix . '.' . $param->name;
            $this->append($param, $path, $ancestors, $rows);
        }
    }

    private function readFields(string $class): array
    {
        $fields = [];
        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $attrs = $property->getAttributes(ResParam::class);
            if ($property->isStatic() || !$attrs) {
                continue;
            }
            $context = "response DTO {$class}::\${$property->getName()}";
            if (count($attrs) > 1) {
                throw new Annotation("{$context} must define at most one ResParam attribute");
            }
            try {
                $fields[] = $this->resolveField($property, $attrs[0]->getArguments());
            } catch (\Throwable $error) {
                throw new Annotation("{$context}: {$error->getMessage()}", previous: $error);
            }
        }
        if (!$fields) {
            // 日期子类也可以声明响应字段，仅在没有可展开字段时提示指定类型。
            if (is_a($class, \DateTimeInterface::class, true)) {
                throw new Annotation("{$class} cannot be expanded as a response DTO, specify paramType explicitly");
            }
            throw new Annotation("response DTO {$class} must define at least one public non-static #[ResParam] property");
        }
        return $fields;
    }

    private function resolveField(ReflectionProperty $property, array $args): ResParam
    {
        $param = new ResParam(...$args);
        if ($param->name === '') {
            $param->name = $property->getName();
        }
        if (trim($param->name) === '') {
            throw new Annotation('ResParam name must not be empty');
        }
        $explicit = DtoReflection::explicitArgumentNames(ResParam::class, $args);
        $type = $property->getType();
        // 显式 exampleValue（包括 null）优先，不能先求值再丢弃对象默认值。
        if (!isset($explicit['exampleValue'])) {
            $param->exampleValue = $this->inferExample($property, $param);
        }
        if (!$type instanceof ReflectionNamedType || isset($explicit['paramType'])
            || $param->class !== null || $param->itemClass !== null) {
            return $param;
        }
        if ($type->isBuiltin()) {
            $param->paramType = ResParamType::tryFrom($type->getName()) ?? ResParamType::string;
        } else {
            $param->class = DtoReflection::resolveClassName($property, $type);
            if (strcasecmp($param->class, \DateTimeInterface::class) === 0 || enum_exists($param->class)) {
                throw new Annotation("{$param->class} cannot be expanded as a response DTO, specify paramType explicitly");
            }
            DtoSchemaCache::assertValidDtoClass($param->class, "ResParam {$param->name}");
            $param->paramType = ResParamType::object;
        }
        return $param;
    }

    private function inferExample(ReflectionProperty $property, ResParam $param): mixed
    {
        $type = $property->getType();
        if ($param->class !== null || ($type instanceof ReflectionNamedType && !$type->isBuiltin())) {
            return null;
        }
        // 提升形参的默认值可能含 new（包括数组元素），只读取明确声明为标量的形参。
        if ($property->isPromoted() && (!$type instanceof ReflectionNamedType
            || !in_array($type->getName(), ['int', 'float', 'bool', 'string'], true))) {
            return null;
        }
        $value = DtoReflection::defaultSource($property)?->getDefaultValue();
        if ($param->itemClass !== null && $value !== []) {
            return null;
        }
        return DtoReflection::isDataValue($value) ? $value : null;
    }
}
