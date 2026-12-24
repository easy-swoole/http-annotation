<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\OnRequest;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Attributes\Property\Context;
use EasySwoole\HttpAnnotation\Attributes\Property\Di;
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
use Throwable;

final class ControllerSchema
{
    /** @var array<class-string, self> */
    private static array $cache = [];

    /** @param array<string, ActionDefinition> $actions */
    private function __construct(
        public readonly string $class,
        public readonly ?PreCall $preCall,
        public readonly array $properties,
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
            return new self($class, FieldScanner::attribute($ref, PreCall::class), self::properties($ref), $actions);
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

    private static function properties(ReflectionClass $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            $di = FieldScanner::attribute($property, Di::class);
            $context = FieldScanner::attribute($property, Context::class);
            if (!$di && !$context) {
                continue;
            }
            $cannotSet = PHP_VERSION_ID >= 80400 && ($property->isPrivateSet()
                || ($property->isVirtual() && !$property->hasHook(\PropertyHookType::Set)));
            if (($di && $context) || $property->isStatic() || $property->isReadOnly() || $property->isPrivate() || $cannotSet) {
                throw new Annotation("Invalid injection property $property->name");
            }
            $properties[$property->name] = $di ?? $context;
        }
        return $properties;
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
        $parameters = $method->getParameters();
        $fields = [];
        $dto = null;
        foreach ($parameters as $p) {
            if (FieldScanner::hasParam($p)) {
                $fields[$p->name] = FieldScanner::fromParameter($p);
                continue;
            }
            $type = $p->getType();
            if (count($parameters) !== 1 || $p->isPassedByReference() || $p->isVariadic() || $p->isDefaultValueAvailable()
                || !$type instanceof ReflectionNamedType || $type->allowsNull()
                || !is_subclass_of($type->getName(), AbstractDto::class)) {
                throw new Annotation("Invalid argument $location.$p->name");
            }
            $dto = $type->getName();
            $fields = DtoSchema::get($dto);
        }
        if ($dto === null) {
            FieldScanner::checkGroups($fields, $location);
        }
        $fields = self::resolveFields($annotation, $fields, $location);
        self::checkPositions($fields, $location);
        return new MethodDefinition($method->name, $fields, $dto);
    }

    private static function checkPositions(array $fields, string $location, ?array $parentSources = null): void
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
                    throw new Annotation("$location: $name and $seen[$position] both read $position");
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

    private static function resolveFields(Api|OnRequest $declaration, array $fields, string $location): array
    {
        $defaults = null;
        if ($declaration->paramFrom !== null) {
            $defaults = ParamFrom::normalize($declaration->paramFrom, $location);
            foreach ($defaults as $source) {
                if (!$source->allowsMethodDefault()) {
                    throw new Annotation("Invalid paramFrom $source->name at $location");
                }
            }
        } elseif ($declaration instanceof Api
            && in_array($declaration->allowMethod, [HttpMethod::GET, HttpMethod::HEAD], true)) {
            $defaults = [ParamFrom::GET];
        }

        foreach ($fields as $name => $field) {
            if ($field->sources !== null) {
                continue;
            }
            if ($defaults === null) {
                throw new Annotation("$location.$name: Missing source");
            }
            try {
                $fields[$name] = $field->withSources($defaults);
            } catch (Annotation $e) {
                throw new Annotation("$location.$name: " . $e->getMessage(), previous: $e);
            }
        }
        return $fields;
    }

    /** @return list<ParamFrom> */
    private static function collectBodySources(array $onRequests, MethodDefinition $method): array
    {
        $sources = [];
        foreach ([...$onRequests, $method] as $current) {
            foreach ($current->fields as $field) {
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
