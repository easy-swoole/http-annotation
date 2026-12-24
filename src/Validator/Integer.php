<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Integer extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'Integer';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return is_int($v) || (is_string($v) && filter_var($v, FILTER_VALIDATE_INT) !== false);
    }
}
