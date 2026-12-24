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
        foreach ([$v, $other] as $number) {
            if (is_string($number)) {
                $number = filter_var($number, FILTER_VALIDATE_FLOAT);
            }
            if (!is_int($number) && !(is_float($number) && is_finite($number))) {
                return false;
            }
        }
        // 保留原整数参与比较，避免浮点舍入。
        return $v > $other;
    }
}
