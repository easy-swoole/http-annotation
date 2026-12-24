<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Alpha extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'Alpha';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return (is_string($v) || is_int($v)) && preg_match('/^[a-zA-Z]+$/D', (string) $v) === 1;
    }
}
