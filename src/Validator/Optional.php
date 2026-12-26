<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final class Optional implements SkipConditionInterface
{
    public static function ruleName(): string
    {
        return 'Optional';
    }

    public function shouldSkip(ValidateRequest $request): bool
    {
        // 已提交的非 null 值无需展开。缺键时仍需判断默认值。
        return !$request->hasSet() && $request->value() === null;
    }
}
