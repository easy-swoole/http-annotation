<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;


class MaxLength extends AbstractValidator
{
    protected int $maxLen;

    function __construct(int $maxLen,string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
        $this->maxLen = $maxLen;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if (is_numeric($itemData) || is_string($itemData)) {
            return strlen($itemData) <= $this->maxLen;
        }
        if (is_array($itemData)) {
            return count($itemData) <= $this->maxLen;
        }
        return false;
    }

    public static function ruleName(): string
    {
        return "MaxLength";
    }
}