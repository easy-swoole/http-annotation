<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final class OptionalIfFieldSet implements SkipConditionInterface
{
    public function __construct(public readonly string $field) {}

    public static function ruleName(): string
    {
        return 'OptionalIfFieldSet';
    }

    public function shouldSkip(ValidateRequest $request): bool
    {
        return !$request->hasSet() && $request->hasSet($this->field);
    }
}
