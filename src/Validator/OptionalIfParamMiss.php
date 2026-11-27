<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class OptionalIfParamMiss extends AbstractValidator implements SkipConditionInterface
{
    protected string $paramName;

    function __construct(string $paramName,string|null $errorMsg = null)
    {
        $this->paramName = $paramName;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    public function shouldSkip(ValidateRequest $validateRequest): ?bool
    {
        if ($validateRequest->validateParam->hasSet()) {
            return false;
        }
        $target = $validateRequest->allDefineParams[$this->paramName] ?? null;
        return $target === null ? true : !$target->hasSet();
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'OptionalIfParamMiss';
    }
}