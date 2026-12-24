<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class AlphaDash extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'AlphaDash';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return (is_string($v) || is_int($v)) && preg_match('/^[a-zA-Z_-]+$/D', (string) $v) === 1;
    }
}
