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
        $v = $request->value();
        return !in_array($v, [null, '', []], true);
    }
}
