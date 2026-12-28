<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Exception;

use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Language\EnglishMap;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use JsonException;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class ParamValidateFail extends RuntimeException
{
    public readonly ?ParamFrom $source;
    public readonly string $messageKey;
    /** @var class-string<AbstractValidator>|null */
    public readonly ?string $ruleClass;
    public readonly array $ruleParams;
    private readonly ?string $errorMsg;

    /**
     * @param list<ParamFrom> $sources
     * @param list<string> $references HTTP 绑定时按规则声明顺序解析的同级字段位置
     */
    public function __construct(
        public readonly string $methodName,
        array $sources,
        public readonly ?string $fieldPath,
        string|AbstractValidator $reason,
        ?Throwable $previous = null,
        array $references = [],
    ) {
        $this->source = count($sources) === 1 ? $sources[0] : null;
        $rule = $reason instanceof AbstractValidator ? $reason : null;
        $this->messageKey = $rule ? 'rule.' . $rule::ruleName() : $reason;
        $this->ruleClass = $rule ? $rule::class : null;
        $this->ruleParams = $rule ? self::parameters($rule, $references) : [];
        $this->errorMsg = $rule?->errorMsg;

        $path = $fieldPath ?? '';
        if ($sources && $fieldPath !== null) {
            $from = implode('|', array_column($sources, 'name'));
            $path = $from . (str_starts_with($path, '[') ? '' : '.') . $path;
        }
        $prefix = $sources ? "[$methodName] " : '';
        $message = $this->errorMsg ?? $prefix . $this->render($path, [], $previous);
        parent::__construct($message, 0, $previous);
    }

    /** @param array<string, string> $map */
    public function formatMessage(array $map = []): string
    {
        return $this->errorMsg ?? $this->render($this->fieldPath ?? '', $map);
    }

    private function render(string $path, array $map, ?Throwable &$previous = null): string
    {
        $default = $map['default'] ?? EnglishMap::MESSAGES['default'];
        $template = $map[$this->messageKey] ?? EnglishMap::MESSAGES[$this->messageKey] ?? $default;
        $tokens = ['{path}' => $path];
        try {
            foreach ($this->ruleParams as $name => $value) {
                $token = '{' . $name . '}';
                if ($name !== 'path' && str_contains($template, $token)) {
                    $plainText = is_string($value) && !in_array($name, ['compare', 'value'], true);
                    $tokens[$token] = $plainText ? $value : json_encode(
                        $value,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                    );
                }
            }
        } catch (JsonException $error) {
            $previous ??= $error;
            $template = $default;
        }
        return strtr($template, $tokens);
    }

    private static function parameters(AbstractValidator $rule, array $references): array
    {
        $params = [];
        // 先筛选再取值，避免触发与规则配置无关的属性钩子。
        $reflection = new ReflectionClass($rule);
        foreach ($reflection->getProperties(ReflectionProperty::IS_READONLY) as $property) {
            if (!$property->isPublic() || $property->name === 'errorMsg') {
                continue;
            }
            $value = $property->getValue($rule);
            if (self::isData($value)) {
                $params[$property->name] = $value;
            }
        }
        if ($references !== []) {
            // RequiredWith 和 RequiredWithout 即使只引用一个字段也保留列表。
            if (isset($params['fields'])) {
                $params['fields'] = $references;
            } else {
                $params['field'] = $references[0];
            }
        }
        return $params;
    }

    private static function isData(mixed $value): bool
    {
        if (!is_array($value)) {
            return $value === null || is_scalar($value);
        }
        foreach ($value as $item) {
            if (!self::isData($item)) {
                return false;
            }
        }
        return true;
    }
}
