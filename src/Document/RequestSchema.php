<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\Attributes\ParamDoc;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlItem;
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlText;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\ActionDefinition;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Schema\FieldScanner;
use EasySwoole\HttpAnnotation\Schema\RootDtoDefinition;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use Throwable;

final class RequestSchema
{
    public function __construct(private readonly RuleDescription $rules = new RuleDescription()) {}

    public function build(ControllerSchema $controller, ActionDefinition $action): array
    {
        $body = array_flip(array_column($action->bodySources, 'name'));
        $bodyMode = match (true) {
            isset($body['FILE']) => 'multipart',
            isset($body['POST']) => 'form',
            isset($body['JSON']) => isset($body['RAW_POST']) ? 'json-raw' : 'json',
            isset($body['XML']) => 'xml',
            isset($body['RAW_POST']) => 'raw',
            default => 'none',
        };
        $fields = [];
        foreach ([...$action->onRequests, $action->method] as $method) {
            $ref = new ReflectionMethod($controller->class, $method->name);
            foreach ($method->parameters as $name => $parameter) {
                if ($parameter instanceof RootDtoDefinition) {
                    $entries = $this->fields($parameter->fields, $method->name, new ReflectionClass($parameter->class));
                } else {
                    $entries = $this->fields([$name => $parameter], $method->name, $ref, scope: $method->fields);
                }
                array_push($fields, ...$entries);
            }
        }
        return compact('bodyMode', 'fields');
    }

    private function children(?string $class, array $sources, string $method): array
    {
        if (!$class) {
            return [];
        }
        return $this->fields(DtoSchema::get($class), $method, new ReflectionClass($class), $sources);
    }

    private function fields(
        array $fields,
        string $method,
        ReflectionClass|ReflectionMethod $ref,
        ?array $parentSources = null,
        ?array $scope = null,
    ): array {
        $entries = [];
        foreach ($fields as $name => $field) {
            $sources = $parentSources ?? $field->sources;
            try {
                $target = $ref instanceof ReflectionClass ? $ref->getProperty($name) : new ReflectionParameter([$ref->class, $ref->name], $name);
                $doc = FieldScanner::attribute($target, ParamDoc::class);
                $group = $this->rules->describe($field->group, $scope ?? $fields, $parentSources);
                [$required, $autoCreate] = $this->presence($field, $group);
                $enum = $field->enumClass === null ? [] : ['enum' => FieldFormat::enumCases($field->enumClass)];
                $default = $enum ? $field->enumValues($field->defaultValue) : $field->defaultValue;
                $items = $field->isList ? [
                    'type' => $field->itemClass ? 'object' : ($field->scalarType ? strtolower($field->scalarType->name) : null),
                    ...$enum,
                    ...$this->rules->describe($field->itemGroup, []),
                    'fields' => $this->children($field->itemClass, $sources, $method),
                ] : null;
                $entries[] = [
                    'method' => $method, 'key' => $field->key, 'sources' => array_column($sources, 'name'),
                    'description' => FieldFormat::description($doc?->description)['description'],
                    'examples' => $doc ? FieldFormat::normalizeExamples($doc->examples) : [],
                    'deprecated' => $doc?->deprecated ?? false,
                    'type' => match (true) {
                        $field->dtoClass !== null => 'object',
                        $field->isList => 'array',
                        $field->enumClass !== null => strtolower($field->scalarType->name),
                        default => $field->type,
                    },
                    ...($field->isList ? [] : $enum),
                    'nullable' => $field->nullable, 'hasDefault' => $field->hasDefault,
                    'default' => $default, 'defaultText' => $field->hasDefault ? FieldFormat::text($default) : null,
                    'preHandler' => $field->preHandler !== null,
                    'treatAsMissing' => array_map(FieldFormat::matchValue(...), $field->treatAsMissing),
                    'treatAsNull' => array_map(FieldFormat::matchValue(...), $field->treatAsNull),
                    'required' => $required, 'autoCreate' => $autoCreate,
                    'xml' => !in_array(ParamFrom::XML, $sources, true) ? null : match (true) {
                        $field->xml instanceof XmlAttribute => ['kind' => 'attribute'],
                        $field->xml instanceof XmlText => ['kind' => 'text'],
                        $field->xml instanceof XmlItem => ['kind' => 'item', 'name' => $field->xml->name],
                        default => null,
                    },
                    ...$group,
                    'fields' => $this->children($field->dtoClass, $sources, $method),
                    'items' => $items,
                ];
            } catch (Throwable $e) {
                throw new Annotation("$method.$name: " . $e->getMessage(), previous: $e);
            }
        }
        return $entries;
    }

    private function presence(FieldDefinition $field, array $group): array
    {
        $rules = array_column($group['rules'], 'name');
        if ($field->sources === [ParamFrom::RAW_POST]) {
            // 空正文也会命中来源，只有显式匹配缺失策略时才会使用默认值。
            $optional = !$rules && match (true) {
                in_array('', $field->treatAsMissing, true) => $field->hasDefault || $field->nullable,
                in_array('', $field->treatAsNull, true) => $field->nullable,
                default => $field->type === 'string',
            };
            return [$optional ? 'optional' : 'constrained', false];
        }
        $skip = array_column($group['skipRules'], 'name');
        $auto = $field->shouldAutoCreate(true);
        if (in_array('Required', $rules, true) || (!$field->nullable && !$field->hasDefault && !$auto)
            || ($auto && in_array('NotEmpty', $rules, true))) {
            return ['required', false];
        }
        if (!$rules) {
            $checkItems = $field->isList && !empty($field->defaultValue) && !empty($field->itemGroup?->rules);
            return [$checkItems ? 'constrained' : 'optional', $auto];
        }
        if ($field->defaultValue === null && array_intersect(['Optional', 'SkipIfEmpty'], $skip)) {
            return ['optional', $auto];
        }
        return [$this->conditional($group) ? 'conditional' : 'constrained', $auto];
    }

    private function conditional(array $group): bool
    {
        foreach ($group['rules'] as $rule) {
            if (in_array($rule['name'], ['Required', 'RequiredIf', 'RequiredWith', 'RequiredWithout'], true)
                || (isset($rule['then']) && ($this->conditional($rule['then']) || $this->conditional($rule['else'])))) {
                return true;
            }
        }
        return false;
    }
}
