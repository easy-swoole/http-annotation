<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class Min extends AbstractValidator
{
    protected int|float $min;

    function __construct(int|float $min,string|null $errorMsg = null)
    {
        $this->min = $min;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $data = $validateRequest->validateParam->parsedValue();
        if(!is_numeric($data)){
            return false;
        }
        return ($data * 1) >= $this->min;
    }

    public static function ruleName(): string
    {
        return "Min";
    }
}