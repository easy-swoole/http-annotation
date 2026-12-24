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
        return $request->value() === null;
    }
}
