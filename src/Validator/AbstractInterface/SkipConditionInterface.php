<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator\AbstractInterface;

use EasySwoole\HttpAnnotation\Validator\ValidateRequest;

interface SkipConditionInterface
{
    public static function ruleName(): string;
    public function shouldSkip(ValidateRequest $request): bool;
}
