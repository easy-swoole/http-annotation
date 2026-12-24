<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Between extends AbstractValidator
{
    public function __construct(
        public readonly int|float $min,
        public readonly int|float $max,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (!is_finite($min) || !is_finite($max) || $min > $max) {
            throw new Annotation('Between requires finite bounds with min <= max');
        }
    }

    public static function ruleName(): string
    {
        return 'Between';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $number = is_string($v) ? filter_var($v, FILTER_VALIDATE_FLOAT) : $v;
        if (!is_int($number) && !(is_float($number) && is_finite($number))) {
            return false;
        }
        // 保留原整数参与比较，避免浮点舍入。
        return $v >= $this->min && $v <= $this->max;
    }
}
