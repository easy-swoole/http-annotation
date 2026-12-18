<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class SmallThanColumn extends AbstractValidator
{

    function __construct(public string $paramName,string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->validationValue();
        $compare = $this->requireTargetParam($validateRequest, $this->paramName)->validationValue();
        if (!is_numeric($itemData) || !is_numeric($compare)) {
            return false;
        }
        return $itemData < $compare;
    }

    public static function ruleName(): string
    {
        return 'SmallThanColumn';
    }
}