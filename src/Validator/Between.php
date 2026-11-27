<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class Between extends AbstractValidator
{
    protected float|int $min;
    protected float|int $max;

    function __construct(float|int $min,float|int $max,string|null $errorMsg = null)
    {
        $this->min = $min;
        $this->max = $max;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $data = $validateRequest->validateParam->parsedValue();
        if (!is_numeric($data)) {
            return false;
        }

        return $data <= $this->max && $data >= $this->min;
    }

    public static function ruleName(): string
    {
        return "Between";
    }
}