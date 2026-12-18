<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class Money extends AbstractValidator
{
    public int|null $precision; // null 0 1 2

    function __construct(int|null $precision = null, string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
        $this->precision = $precision;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if ((!is_string($itemData) && !is_int($itemData) && !is_float($itemData))
            || (is_float($itemData) && !is_finite($itemData))) {
            return false;
        }
        $precision = $this->precision;

        $regex = "/^-?(([1-9]\d*)|0)\.\d{1,{$precision}}$/D";

        if (is_null($precision) || $precision === 0) {
            $regex = "/^-?(([1-9]\d*)|0)$/D";
        }

        return (bool)preg_match($regex, (string)$itemData);
    }

    public static function ruleName(): string
    {
        return "Money";
    }
}