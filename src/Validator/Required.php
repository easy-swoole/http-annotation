<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Required extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'Required';
    }

    public function validate(ValidateRequest $request): bool
    {
        return $request->hasSet();
    }
}
