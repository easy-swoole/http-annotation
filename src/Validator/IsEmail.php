<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsEmail extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'IsEmail';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    }
}
