<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Min extends AbstractValidator
{
    public function __construct(
        public readonly int|float $min,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'Min';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        foreach ([$v, $this->min] as $number) {
            if (is_string($number)) {
                $number = filter_var($number, FILTER_VALIDATE_FLOAT);
            }
            if (!is_int($number) && !(is_float($number) && is_finite($number))) {
                return false;
            }
        }
        // 保留原整数参与比较，避免浮点舍入。
        return $v >= $this->min;
    }
}
