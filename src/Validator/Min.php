<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Min extends AbstractValidator
{
    public function __construct(
        public readonly int|float $min,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (!is_finite($min)) {
            throw new Annotation('Min requires a finite minimum');
        }
    }

    public static function ruleName(): string
    {
        return 'Min';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $number = is_string($v) ? filter_var($v, FILTER_VALIDATE_FLOAT) : $v;
        if (!is_int($number) && !(is_float($number) && is_finite($number))) {
            return false;
        }
        // 纯整数字符串经一元 + 转为 float 时，已超出 PHP 整数范围。
        if (is_string($v) && strpbrk($v, '.eE') === false && !is_int(+$v)) {
            return false;
        }
        return $v >= $this->min;
    }
}
