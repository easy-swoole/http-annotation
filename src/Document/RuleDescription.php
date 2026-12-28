<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use Closure;
use EasySwoole\HttpAnnotation\Binding\ArgumentBinder;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Language\EnglishMap;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\IsFile;
use EasySwoole\HttpAnnotation\Validator\IsUrl;
use EasySwoole\HttpAnnotation\Validator\RuleGroup;
use EasySwoole\HttpAnnotation\Validator\WhenFieldIn;
use EasySwoole\HttpAnnotation\Validator\WhenIn;
use ReflectionProperty;

final readonly class RuleDescription
{
    private array $templates;

    public function __construct(array $map = EnglishMap::RULES, private array $overrides = [])
    {
        $this->templates = $overrides + $map + EnglishMap::RULES;
    }

    public function describe(?RuleGroup $group, array $fields, ?array $parentSources = null): array
    {
        $describe = fn(object $rule) => $this->rule($rule, $fields, $parentSources);
        return [
            'skipRules' => array_map($describe, $group?->skipRules ?? []),
            'rules' => array_map($describe, $group?->rules ?? []),
        ];
    }

    private function rule(object $rule, array $fields, ?array $parentSources): array
    {
        $name = $rule::ruleName();
        $skip = $rule instanceof SkipConditionInterface;
        $names = [];
        foreach (RuleGroup::references($rule) as $ref) {
            $target = $fields[$ref];
            $names[] = $this->label($target, $fields, $parentSources ?? $target->sources);
        }
        $template = $this->templates[$name] ?? $this->templates[$skip ? 'default.skip' : 'default'];
        // 内置规则可公开的参数由英文模板确定，语言和业务文案只影响展示。
        $builtIn = isset(EnglishMap::RULES[$name]) && $rule::class === 'EasySwoole\\HttpAnnotation\\Validator\\' . $name;
        [$params, $tokens] = $this->parameters($rule, $builtIn ? EnglishMap::RULES[$name] : $template, $names);
        if (!isset($this->overrides[$name])) {
            if ($rule instanceof IsFile) {
                if ($rule->maxSize === null) {
                    $tokens['{maxSize}'] = $this->templates['unlimited'];
                }
                if ($rule->allowExt === []) {
                    $tokens['{allowExt}'] = $this->templates['unlimited'];
                }
            } elseif ($rule instanceof IsUrl && $rule->schemes === []) {
                $tokens['{schemes}'] = $this->templates['unlimited'];
            }
        }
        $description = strtr($template, $tokens);
        if ($builtIn && ($rule->strict ?? true) === false) {
            $description .= $this->templates['loose'];
        }
        $result = compact('name', 'description', 'params');
        if ($rule instanceof WhenIn || $rule instanceof WhenFieldIn) {
            $result['then'] = $this->describe($rule->then, $fields, $parentSources);
            $result['else'] = $this->describe($rule->else, $fields, $parentSources);
        }
        return $result;
    }

    private function parameters(object $rule, string $template, array $names): array
    {
        $params = $tokens = [];
        preg_match_all('/\{(\w+)\}/', $template, $matches);
        foreach (array_unique($matches[1]) as $name) {
            if (in_array($name, ['errorMsg', 'func', 'then', 'else'], true) || !property_exists($rule, $name)) {
                continue;
            }
            $property = new ReflectionProperty($rule, $name);
            if (!$property->isPublic() || !$property->isReadOnly()) {
                continue;
            }
            $value = $rule->{$name};
            if ($names && ($name === 'field' || $name === 'fields')) {
                $params[$name] = $name === 'field' ? $names[0] : $names;
                $tokens['{' . $name . '}'] = implode($this->templates['separator'], $names);
            } elseif (!$value instanceof Closure) {
                $entry = FieldFormat::matchValue($value);
                $params[$name] = $entry['value'];
                $tokens['{' . $name . '}'] = $entry['text'];
            }
        }
        return [$params, $tokens];
    }

    private function label(FieldDefinition $target, array $fields, array $sources): string
    {
        $qualify = count($sources) > 1;
        foreach ($fields as $other) {
            if ($target !== $other && $target->key === $other->key) {
                $qualify = true;
                break;
            }
        }
        $names = [];
        foreach ($sources as $source) {
            $key = $source === ParamFrom::XML ? $target->xmlKey() : $target->key;
            $names[] = ArgumentBinder::path($qualify ? $source->name : '', $key);
        }
        return implode(' → ', $names);
    }
}
