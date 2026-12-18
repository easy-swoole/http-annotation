<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class OptionalIfParamValNoInArray extends AbstractValidator implements SkipConditionInterface
{

    protected string $paramName;
    protected array $inVal;

    function __construct(string $paramName,array $inVal,string|null $errorMsg = null)
    {
        $this->inVal = $inVal;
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
        if ($target !== null && $target->hasSet()) {
            return !in_array($target->validationValue(), $this->inVal);
        }
        return true;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'OptionalIfParamValNoInArray';
    }
}