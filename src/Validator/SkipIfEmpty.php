<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final class SkipIfEmpty implements SkipConditionInterface
{
    public static function ruleName(): string
    {
        return 'SkipIfEmpty';
    }

    public function shouldSkip(ValidateRequest $request): bool
    {
        $v = $request->value();
        return in_array($v, [null, '', []], true);
    }
}
