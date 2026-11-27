<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class Max extends AbstractValidator
{
    protected int|float $max;

    function __construct(int|float $max,string|null $errorMsg = null)
    {
        $this->max = $max;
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
        return ($data * 1) <= $this->max;
    }

    public static function ruleName(): string
    {
        return "Max";
    }
}