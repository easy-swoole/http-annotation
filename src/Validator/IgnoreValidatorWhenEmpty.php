<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class IgnoreValidatorWhenEmpty extends AbstractValidator implements SkipConditionInterface
{

    function __construct(string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    public function shouldSkip(ValidateRequest $validateRequest): ?bool
    {
        $param = $validateRequest->validateParam;
        if (!$param->hasSet() || self::isEmptyValue($param->parsedValue())) {
            return true;
        }
        return null;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'IgnoreValidatorWhenEmpty';
    }
}