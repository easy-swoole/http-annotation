<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Timestamp extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'Timestamp';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (is_string($v) && preg_match('/^-?[0-9]+$/D', $v)) {
            $v = filter_var($v, FILTER_VALIDATE_INT);
        }
        return is_int($v);
    }
}
