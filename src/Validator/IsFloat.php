<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsFloat extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'IsFloat';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (is_string($v)) {
            $v = filter_var($v, FILTER_VALIDATE_FLOAT);
        }
        return is_int($v) || (is_float($v) && is_finite($v));
    }
}
