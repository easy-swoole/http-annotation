<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsDomain extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'IsDomain';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return is_string($v) && filter_var($v, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.[a-z]{2,}$/iD', $v) === 1;
    }
}
