<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class NotEmpty extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'NotEmpty';
    }

    public function validate(ValidateRequest $request): bool
    {
        return !$request->isEmpty();
    }
}
