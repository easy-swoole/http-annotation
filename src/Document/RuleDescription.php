<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use Closure;
use EasySwoole\HttpAnnotation\Binding\ArgumentBinder;
use EasySwoole\HttpAnnotation\Binding\XmlInput;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\RuleGroup;
use EasySwoole\HttpAnnotation\Validator\WhenFieldIn;
use EasySwoole\HttpAnnotation\Validator\WhenIn;
use ReflectionProperty;

final class RuleDescription
{
    public const MAP = [
        'Required' => '必须提交且不能为 null',
        'NotEmpty' => '不能为 null、空字符串或空数组',
        'RequiredIf' => '{field} 已设置且等于 {value} 时必填',
        'RequiredWith' => '{fields} 中任一字段已设置且非空时必填',
        'RequiredWithout' => '{fields} 中任一字段未设置或为空时必填',
        'Optional' => '值为 null 时跳过本组',
        'OptionalIfFieldUnset' => '当前字段未设置且 {field} 未设置时跳过本组',
        'OptionalIfFieldSet' => '当前字段未设置且 {field} 已设置时跳过本组',
        'OptionalIfFieldIn' => '当前字段未设置且 {field} 已设置且属于 {values} 时跳过本组',
        'OptionalUnlessFieldIn' => '当前字段未设置且 {field} 未设置或不属于 {values} 时跳过本组',
        'SkipIfEmpty' => '为 null、空字符串或空数组时跳过本组',
        'SkipIfIn' => '属于 {values} 时跳过本组',
        'InArray' => '允许值为 {values}',
        'NotInArray' => '禁止值为 {values}',
        'Equal' => '必须等于 {compare}',
        'Different' => '不能等于 {compare}',
        'EqualToField' => '必须等于 {field}',
        'DifferentFromField' => '不能等于 {field}',
        'Enum' => '枚举允许值为 {values}',
        'Integer' => '必须为整数',
        'IsNumeric' => '必须为数字或数值字符串',
        'IsFloat' => '必须为有限数值',
        'IsBool' => '必须为布尔值或 0、1、true、false',
        'Min' => '最小值为 {min}',
        'Max' => '最大值为 {max}',
        'Between' => '取值在 {min} 至 {max} 之间',
        'GreaterThanField' => '必须大于 {field}',
        'LessThanField' => '必须小于 {field}',
        'MultipleOf' => '必须为 {step} 的整数倍',
        'Decimal' => '最多 {precision} 位小数',
        'AllDigital' => '只能包含数字',
        'Alpha' => '只能包含英文字母',
        'AlphaNum' => '只能包含英文字母和数字',
        'AlphaDash' => '只能包含英文字母、短横线和下划线',
        'IsPhoneNumber' => '必须为 11 位手机号',
        'Regex' => '必须匹配 {pattern}',
        'IsEmail' => '必须为有效邮箱',
        'IsUrl' => '必须为有效 URL，协议限制 {schemes}',
        'IsDomain' => '必须为有效域名',
        'IsIp' => '必须为有效 IP 地址（{version}）',
        'Length' => '字节数或元素数为 {length}',
        'MinLength' => '字节数或元素数至少为 {min}',
        'MaxLength' => '字节数或元素数最多为 {max}',
        'BetweenLength' => '字节数或元素数在 {min} 至 {max} 之间',
        'MbLength' => '字符数为 {length}',
        'MinMbLength' => '字符数至少为 {min}',
        'MaxMbLength' => '字符数最多为 {max}',
        'BetweenMbLength' => '字符数在 {min} 至 {max} 之间',
        'Date' => '日期为 {date}',
        'DateAfter' => '晚于 {date}',
        'DateBefore' => '早于 {date}',
        'DateAfterField' => '晚于 {field}',
        'DateBeforeField' => '早于 {field}',
        'DateDiffWithField' => '相对 {field} 的间隔非负且小于 {seconds} 秒',
        'DateFormat' => '日期格式为 {format}',
        'Timestamp' => '必须为整数秒时间戳',
        'TimestampAfter' => '时间戳晚于 {timestamp}',
        'TimestampBefore' => '时间戳早于 {timestamp}',
        'IsObject' => '必须为对象',
        'IsList' => '必须为列表',
        'DistinctInArray' => '元素必须为整数或字符串且不重复',
        'DistinctInString' => '按 {separator} 分隔后不能重复',
        'IsFile' => '上传成功，最大字节数 {maxSize}，扩展名 {allowExt}',
        'Func' => '自定义校验',
        'WhenIn' => '当前值属于 {values} 时执行命中分支',
        'WhenFieldIn' => '{field} 的生效值属于 {values} 时执行命中分支',
    ];

    public function __construct(private readonly array $templates = []) {}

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
        $branch = $rule instanceof WhenIn || $rule instanceof WhenFieldIn;
        $names = [];
        $hidden = false;
        foreach (RuleGroup::references($rule) as $ref) {
            $target = $fields[$ref];
            $sources = $parentSources ?? $target->sources;
            if ($sources[0]->isInjected()) {
                $hidden = true;
                break;
            }
            $names[] = $this->label($target, $fields, $sources);
        }
        if ($hidden) {
            $description = match (true) {
                $skip => '满足服务端条件时跳过本组',
                $branch => '按服务端条件选择分支',
                str_starts_with($name, 'Required') => '满足服务端条件时必填',
                default => strtr(self::MAP[$name], ['{field}' => '服务端提供的值', '{seconds}' => (string) ($rule->seconds ?? '')]),
            };
            $params = [];
        } else {
            $template = $this->templates[$name] ?? self::MAP[$name]
                ?? ($skip ? '满足自定义条件时跳过本组' : '自定义校验');
            [$params, $tokens] = $this->parameters($rule, self::MAP[$name] ?? $template, $names);
            $description = strtr($template, $tokens);
            // 仅内置规则约定 strict 表示比较方式，不能探测扩展对象的同名属性。
            $builtIn = isset(self::MAP[$name]) && $rule::class === 'EasySwoole\\HttpAnnotation\\Validator\\' . $name;
            if ($builtIn && ($rule->strict ?? true) === false) {
                $description .= '（宽松比较）';
            }
        }
        $result = compact('name', 'description', 'params');
        if ($branch) {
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
                $tokens['{' . $name . '}'] = implode('、', $names);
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
            if ($target !== $other && $target->key === $other->key && !($other->sources ?? $sources)[0]->isInjected()) {
                $qualify = true;
            }
        }
        $names = [];
        foreach ($sources as $source) {
            $key = $source === ParamFrom::XML ? XmlInput::key($target) : $target->key;
            $names[] = ArgumentBinder::path($qualify ? $source->name : '', $key);
        }
        return implode(' → ', $names);
    }
}
