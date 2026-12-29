<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class GreaterThanField extends AbstractValidator
{
    public function __construct(
        public readonly string $field,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'GreaterThanField';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $other = $request->value($this->field);
        foreach ([$v, $other] as $value) {
            $number = is_string($value) ? filter_var($value, FILTER_VALIDATE_FLOAT) : $value;
            if (!is_int($number) && !(is_float($number) && is_finite($number))) {
                return false;
            }
            // 纯整数字符串经一元 + 转为 float 时，已超出 PHP 整数范围。
            if (is_string($value) && strpbrk($value, '.eE') === false && !is_int(+$value)) {
                return false;
            }
        }
        return $v > $other;
    }
}
