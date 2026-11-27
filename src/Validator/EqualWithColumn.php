<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class EqualWithColumn extends AbstractValidator
{

    public $compare;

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
        $itemData = $validateRequest->validateParam->parsedValue();
        $compare = $this->requireTargetParam($validateRequest, $this->compare)->parsedValue();

        if($this->strict){
            return  $itemData === $compare;
        }else{
            return  $itemData == $compare;
        }
    }

    public static function ruleName(): string
    {
        return "EqualWithColumn";
    }
}