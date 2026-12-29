<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlText;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\ReflectionCache;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

final class ControllerSchema
{
    /** @var array<class-string, self> */
    private static array $cache = [];

    /** @param array<string, ActionDefinition> $actions */
    private function __construct(
        public readonly string $class,
        public readonly ?PreCall $preCall,
        public readonly array $actions,
    ) {}

    public static function get(string $class): self
    {
        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }

        $schema = self::scan($class);

        return self::$cache[$class] ??= $schema;
    }

    public function findApi(?string $action): ?ActionDefinition
    {
        return $action === null ? null : ($this->actions[$action] ?? null);
    }

    private static function scan(string $class): self
    {
        $ref = ReflectionCache::getClassReflection($class);
        if (!$ref->isSubclassOf(AnnotationController::class) || $ref->isAbstract()) {
            throw new Annotation("Expected a concrete annotation controller: $class");
        }
        try {
            $hooks = self::hooks($ref);
            $actions = [];
            foreach ($ref->getMethods() as $method) {
                $api = FieldScanner::attribute($method, Api::class);
                if (!$api) {
                    continue;
                }
                $name = $method->name;
                $location = "$class::$name";
                if (!$method->isPublic() || self::invalidMethod($method)) {
                    throw new Annotation("Invalid Api method $location");
                }
                $remaining = $hooks;
                foreach ($api->ignoreOnRequest as $ignore) {
                    if (!is_string($ignore) || !isset($hooks[strtolower($ignore)])) {
                        throw new Annotation("Unknown OnRequest in $location: " . var_export($ignore, true));
                    }
                    unset($remaining[strtolower($ignore)]);
                }
                $definition = self::method($method, $api);
                $body = self::collectBodySources($remaining, $definition);
                self::checkBody($api, $body, $location);
                $actions[$name] = new ActionDefinition($api, $definition, array_values($remaining), $body,
                    FieldScanner::attribute($method, PreCall::class));
            }
            return new self($class, FieldScanner::attribute($ref, PreCall::class), $actions);
        } catch (Throwable $e) {
            if ($e instanceof Annotation && str_starts_with($e->getMessage(), $class . '::')) {
                throw $e;
            }
            throw new Annotation("$class: " . $e->getMessage(), previous: $e);
        }
    }

    private static function invalidMethod(ReflectionMethod $method): bool
    {
        return $method->isStatic() || str_starts_with($method->name, '__')
            || method_exists(AnnotationController::class, $method->name)
            || method_exists(Controller::class, $method->name);
    }

    /** @return array<string, MethodDefinition> */
    private static function hooks(ReflectionClass $class): array
    {
        $lineage = [];
        for ($ref = $class; $ref->name !== AnnotationController::class; $ref = $ref->getParentClass()) {
            $lineage[] = $ref;
        }
        $methods = $orders = [];
        foreach (array_reverse($lineage) as $ref) {
            foreach ($ref->getMethods() as $method) {
                if ($method->class !== $ref->name) {
                    continue;
                }
                $key = strtolower($method->name);
                $hook = FieldScanner::attribute($method, OnRequest::class);
                $location = "$ref->name::$method->name";
                if (!$hook) {
                    if (isset($methods[$key])) {
                        throw new Annotation("Override $location must declare OnRequest");
                    }
                    continue;
                }
                if (!$method->isProtected() || self::invalidMethod($method) || (string) $method->getReturnType() !== 'bool'
                    || $method->getAttributes(Api::class) || $method->getAttributes(PreCall::class)) {
                    throw new Annotation("Invalid OnRequest method $location");
                }
                $orders[$key] = $hook->order ?? $orders[$key] ?? null;
                $methods[$key] = [$method, $hook];
            }
        }
        if (count($orders) > 1) {
            $used = [];
            foreach ($orders as $key => $order) {
                $name = $methods[$key][0]->name;
                if ($order === null) {
                    throw new Annotation("Missing OnRequest order for $name");
                }
                if (isset($used[$order])) {
                    throw new Annotation("Duplicate OnRequest order $order for $used[$order] and $name");
                }
                $used[$order] = $name;
            }
            asort($orders);
        }
        $hooks = [];
        foreach ($orders as $key => $order) {
            [$method, $hook] = $methods[$key];
            $hooks[$key] = self::method($method, $hook);
        }
        return $hooks;
    }

    private static function method(ReflectionMethod $method, Api|OnRequest $annotation): MethodDefinition
    {
        $location = "$method->class::$method->name";
        $defaults = self::defaultSources($annotation->paramFrom, $location);
        if ($defaults === null && $annotation instanceof Api
            && in_array($annotation->allowMethod, [HttpMethod::GET, HttpMethod::HEAD], true)) {
            $defaults = [ParamFrom::GET];
        }

        $parameters = [];
        foreach ($method->getParameters() as $p) {
            $at = "$location.$p->name";
            $param = FieldScanner::param($p) ?? throw new Annotation("$at requires Param");
            $type = $p->getType();
            if ($param->key === null && $type instanceof ReflectionNamedType && !$type->isBuiltin()
                && is_subclass_of($type->getName(), AbstractDto::class)) {
                $parameters[$p->name] = self::rootDto($p, $param, $type->getName(), $defaults, $at);
            } else {
                $parameters[$p->name] = self::resolveField(FieldScanner::fromParameter($p, $param), $defaults, $at);
            }
        }

        $definition = new MethodDefinition($method->name, $parameters);
        FieldScanner::checkGroups($definition->fields, $location);
        self::checkPositions($definition->requestFields(), $location);
        return $definition;
    }

    private static function rootDto(
        ReflectionParameter $parameter,
        Param $param,
        string $class,
        ?array $defaults,
        string $location,
    ): RootDtoDefinition {
        if ($parameter->allowsNull() || $parameter->isDefaultValueAvailable()
            || $parameter->isPassedByReference() || $parameter->isVariadic()) {
            throw new Annotation("$location: Root DTO must be non-nullable, by value and without a default or variadic");
        }
        if ($param->preHandler !== null || $param->validate || $param->treatAsMissing || $param->treatAsNull) {
            throw new Annotation("$location: Root DTO only accepts from, specify key to bind an object field");
        }
        FieldScanner::rejectFieldMarkers($parameter, 'cannot be applied to a root DTO');
        $sources = self::defaultSources($param->from, $location) ?? $defaults;
        $fields = DtoSchema::get($class);
        foreach ($fields as $name => $field) {
            $fields[$name] = self::resolveField($field, $sources, "$location.$name");
        }
        return new RootDtoDefinition($class, $fields);
    }

    private static function checkPositions(iterable $fields, string $location, ?array $parentSources = null): void
    {
        $seen = [];
        $text = $child = false;
        foreach ($fields as $name => $field) {
            if ($parentSources !== null && $field->sources !== null) {
                throw new Annotation("Nested field $location.$name cannot declare from");
            }
            $sources = $parentSources ?? $field->sources;
            foreach ($sources as $from) {
                if ($from === ParamFrom::RAW_POST) {
                    continue;
                }
                $key = $field->key;
                if ($parentSources === null && $from === ParamFrom::HEADER) {
                    $key = strtolower($key);
                } elseif ($from === ParamFrom::XML) {
                    $key = $field->xmlKey();
                    if ($field->xml instanceof XmlText) {
                        $text = true;
                    } elseif (!$field->xml instanceof XmlAttribute) {
                        $child = true;
                    }
                    if ($text && $child) {
                        throw new Annotation("XmlText cannot coexist with child elements at $location");
                    }
                }
                $position = "$from->name.$key";
                if (isset($seen[$position])) {
                    throw new Annotation("$location: $seen[$position] and $name both read $position");
                }
                $seen[$position] = $name;
            }
            $nested = $field->dtoClass ?? $field->itemClass;
            if ($nested !== null) {
                self::checkPositions(DtoSchema::get($nested), "$location.$name", $sources);
            }
        }
    }

    private static function checkBody(Api $api, array $body, string $location): void
    {
        $from = array_flip(array_column($body, 'name'));
        if (($body && in_array($api->allowMethod, [HttpMethod::GET, HttpMethod::HEAD], true))
            || isset($from['FILE'], $from['RAW_POST'])
            || (int) isset($from['JSON']) + (int) isset($from['XML']) + (int) (isset($from['FILE']) || isset($from['POST'])) > 1) {
            throw new Annotation("Incompatible body sources for $location: " . implode(', ', array_keys($from)));
        }
    }

    private static function defaultSources(ParamFrom|array|null $from, string $location): ?array
    {
        if ($from === null) {
            return null;
        }
        $sources = ParamFrom::normalize($from, $location);
        foreach ($sources as $source) {
            if (!$source->allowsMethodDefault()) {
                throw new Annotation("Invalid default source $source->name at $location");
            }
        }
        return $sources;
    }

    private static function resolveField(FieldDefinition $field, ?array $defaults, string $location): FieldDefinition
    {
        if ($field->sources !== null) {
            return $field;
        }
        if ($defaults === null) {
            throw new Annotation("$location: Missing source");
        }
        try {
            return $field->withSources($defaults);
        } catch (Annotation $e) {
            throw new Annotation("$location: " . $e->getMessage(), previous: $e);
        }
    }

    /** @return list<ParamFrom> */
    private static function collectBodySources(array $onRequests, MethodDefinition $method): array
    {
        $sources = [];
        foreach ([...$onRequests, $method] as $current) {
            foreach ($current->requestFields() as $field) {
                foreach ($field->sources as $source) {
                    if ($source->isBodySource()) {
                        $sources[$source->name] = $source;
                    }
                }
            }
        }
        return array_values($sources);
    }
}
