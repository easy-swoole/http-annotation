<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class DifferentWithColumn extends AbstractValidator
{
    public string $compare;
    protected bool $strict;

    function __construct(string $compare,bool $strict = false,string|null $errorMsg = null)
    {
        $this->compare = $compare;
        $this->strict = $strict;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->validationValue();
        $compare = $this->requireTargetParam($validateRequest, $this->compare)->validationValue();

        if($this->strict){
            return  $itemData !== $compare;
        }else{
            return  $itemData != $compare;
        }
    }

    public static function ruleName(): string
    {
        return "DifferentWithColumn";
    }

}