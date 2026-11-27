<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;


class MinLength extends AbstractValidator
{
    protected int $minLen;

    function __construct(int $minLen,string|null $errorMsg = null)
    {
        $this->minLen = $minLen;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if (is_numeric($itemData) || is_string($itemData)) {
            return strlen($itemData) >= $this->minLen;
        }
        if (is_array($itemData)) {
            return count($itemData) >= $this->minLen;
        }
        return false;
    }

    public static function ruleName(): string
    {
        return "MinLength";
    }
}