<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class AlphaNum extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'AlphaNum';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return (is_string($v) || is_int($v)) && preg_match('/^[a-zA-Z0-9]+$/D', (string) $v) === 1;
    }
}
