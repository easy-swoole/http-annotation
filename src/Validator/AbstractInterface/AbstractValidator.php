<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator\AbstractInterface;

use EasySwoole\HttpAnnotation\Validator\ValidateRequest;

abstract class AbstractValidator
{
    public function __construct(public readonly ?string $errorMsg = null) {}

    abstract public static function ruleName(): string;
    abstract public function validate(ValidateRequest $request): bool;
}
