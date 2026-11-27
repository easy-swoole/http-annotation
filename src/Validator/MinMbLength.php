<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;


class MinMbLength extends AbstractValidator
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
            return mb_strlen($itemData,mb_internal_encoding()) >= $this->minLen;
        }
        return false;
    }

    public static function ruleName(): string
    {
        return "MinMbLength";
    }
}