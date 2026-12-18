<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class TimestampBefore extends AbstractValidator
{
    public $compare;

    function __construct(string $compare, string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
        $this->compare = $compare;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if(!is_numeric($itemData)){
            return false;
        }

        $compare = $this->compare;
        if(!is_numeric($compare)){
            $compare = strtotime($compare);
            if ($compare === false) {
                throw new Annotation("error arg:compare for TimestampBefore validate rule");
            }
        }
        return $itemData < $compare;
    }

    public static function ruleName(): string
    {
        return "TimestampBefore";
    }
}