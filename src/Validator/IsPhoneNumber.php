<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsPhoneNumber extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'IsPhoneNumber';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return (is_string($v) || is_int($v)) && preg_match('/^1[3-9][0-9]{9}$/D', (string) $v) === 1;
    }
}
