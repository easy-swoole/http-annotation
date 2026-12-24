<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use Closure;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use JsonException;
use Throwable;

final class ValidationMessage
{
    private const GENERIC_FAILURE = '{field} 校验失败';

    public const MAP = [
        'parse.json' => 'JSON 格式错误',
        'parse.xml' => 'XML 格式错误',
        'input.xml' => '参数 {field} 的 XML 结构不合法',
        'input.upload' => '文件 {field} 上传失败',
        'input.preHandler' => '参数 {field} 在预处理阶段失败',
        'field.missing' => '缺少参数 {field}',
        'field.null' => '{field} 不允许为 null',
        'type.int' => '{field} 必须为整数',
        'type.string' => '{field} 必须为字符串',
        'type.float' => '{field} 必须为有限数值',
        'type.bool' => '{field} 必须为布尔值',
        'type.array' => '{field} 必须为数组',
        'type.list' => '{field} 必须为列表',
        'type.object' => '{field} 必须为对象',
        'type.enum' => '{field} 必须为有效的枚举值',
        'rule.Required' => '{field} 必须提交且不能为 null',
        'rule.NotEmpty' => '{field} 不能为 null、空字符串或空数组',
        'rule.RequiredIf' => '{field} {other} 已设置且等于 {value} 时必填',
        'rule.RequiredWith' => '{field} {fields} 中任一字段已设置且非空时必填',
        'rule.RequiredWithout' => '{field} {fields} 中任一字段未设置或为空时必填',
        'rule.InArray' => '{field} 允许值为 {values}',
        'rule.NotInArray' => '{field} 禁止值为 {values}',
        'rule.Equal' => '{field} 必须等于 {compare}',
        'rule.Different' => '{field} 不能等于 {compare}',
        'rule.EqualToField' => '{field} 必须等于 {other}',
        'rule.DifferentFromField' => '{field} 不能等于 {other}',
        'rule.Enum' => '{field} 枚举允许值为 {values}',
        'rule.Integer' => '{field} 必须为整数',
        'rule.IsNumeric' => '{field} 必须为数字或数值字符串',
        'rule.IsFloat' => '{field} 必须为有限数值',
        'rule.IsBool' => '{field} 必须为布尔值或 0、1、true、false',
        'rule.Min' => '{field} 不能小于 {min}',
        'rule.Max' => '{field} 不能大于 {max}',
        'rule.Between' => '{field} 取值在 {min} 至 {max} 之间',
        'rule.GreaterThanField' => '{field} 必须大于 {other}',
        'rule.LessThanField' => '{field} 必须小于 {other}',
        'rule.MultipleOf' => '{field} 必须为 {step} 的整数倍',
        'rule.Decimal' => '{field} 最多 {precision} 位小数',
        'rule.AllDigital' => '{field} 只能包含数字',
        'rule.Alpha' => '{field} 只能包含英文字母',
        'rule.AlphaNum' => '{field} 只能包含英文字母和数字',
        'rule.AlphaDash' => '{field} 只能包含英文字母、短横线和下划线',
        'rule.IsPhoneNumber' => '{field} 必须为 11 位手机号',
        'rule.Regex' => '{field} 必须匹配 {pattern}',
        'rule.IsEmail' => '{field} 必须为有效邮箱',
        'rule.IsUrl' => '{field} 必须为有效 URL',
        'rule.IsDomain' => '{field} 必须为有效域名',
        'rule.IsIp' => '{field} 必须为有效 IP 地址',
        'rule.Length' => '{field} 字节数或元素数为 {length}',
        'rule.MinLength' => '{field} 字节数或元素数至少为 {min}',
        'rule.MaxLength' => '{field} 字节数或元素数最多为 {max}',
        'rule.BetweenLength' => '{field} 字节数或元素数在 {min} 至 {max} 之间',
        'rule.MbLength' => '{field} 字符数为 {length}',
        'rule.MinMbLength' => '{field} 字符数至少为 {min}',
        'rule.MaxMbLength' => '{field} 字符数最多为 {max}',
        'rule.BetweenMbLength' => '{field} 字符数在 {min} 至 {max} 之间',
        'rule.Date' => '{field} 日期为 {date}',
        'rule.DateAfter' => '{field} 晚于 {date}',
        'rule.DateBefore' => '{field} 早于 {date}',
        'rule.DateAfterField' => '{field} 晚于 {other}',
        'rule.DateBeforeField' => '{field} 早于 {other}',
        'rule.DateDiffWithField' => '{field} 相对 {other} 的间隔非负且小于 {seconds} 秒',
        'rule.DateFormat' => '{field} 日期格式为 {format}',
        'rule.Timestamp' => '{field} 必须为整数秒时间戳',
        'rule.TimestampAfter' => '{field} 时间戳晚于 {timestamp}',
        'rule.TimestampBefore' => '{field} 时间戳早于 {timestamp}',
        'rule.IsObject' => '{field} 必须为对象',
        'rule.IsList' => '{field} 必须为列表',
        'rule.DistinctInArray' => '{field} 元素必须为整数或字符串且不重复',
        'rule.DistinctInString' => '{field} 按 {separator} 分隔后不能重复',
        'rule.IsFile' => '{field} 必须是成功上传的文件',
        'rule.Func' => '{field} 校验失败',
    ];

    public function __construct(private readonly ?Closure $templates = null) {}

    public function ruleFailure(string $method, FieldValue $state, AbstractValidator $failed): ParamValidateFail
    {
        return $this->failure($method, $state->sources, $state->path, 'rule.' . $failed::ruleName(), rule: $failed);
    }

    public function failure(
        string $method,
        array $sources,
        ?string $path,
        string $key,
        ?Throwable $previous = null,
        ?AbstractValidator $rule = null,
    ): ParamValidateFail {
        $message = $rule?->errorMsg;
        if ($message === null) {
            $custom = $this->templates === null ? [] : ($this->templates)();
            $useDefault = !isset($custom[$key]);
            $template = $custom[$key] ?? self::MAP[$key] ?? self::GENERIC_FAILURE;
            $params = ['{field}' => $path ?? ''];
            foreach ($rule ? get_object_vars($rule) : [] as $name => $value) {
                $token = $name === 'field' ? '{other}' : '{' . $name . '}';
                if (is_object($value) || !str_contains($template, $token)) {
                    continue;
                }
                try {
                    $params[$token] = is_string($value) ? $value
                        : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
                } catch (JsonException $error) {
                    $previous ??= $error;
                    $template = self::GENERIC_FAILURE;
                    $useDefault = true;
                    break;
                }
            }
            if ($sources && $useDefault) {
                $from = implode('|', array_column($sources, 'name'));
                $label = $from . ($path === null || str_starts_with($path, '[') ? '' : '.') . $path;
                $template = "[$method] " . ($path === null ? "$label " : '') . $template;
                $params['{field}'] = $label;
            }
            $message = strtr($template, $params);
        }
        return new ParamValidateFail($message, $method, count($sources) === 1 ? $sources[0] : null,
            $path, $rule ? $rule::ruleName() : null, $key, $previous);
    }
}
