<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsBool extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'IsBool';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return in_array(is_string($v) ? strtolower($v) : $v, [true, false, 1, 0, '1', '0', 'true', 'false'], true);
    }
}
