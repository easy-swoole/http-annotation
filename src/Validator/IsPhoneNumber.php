<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class IsPhoneNumber extends AbstractValidator
{

    function __construct(string|null $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }
    protected function validate(ValidateRequest $validateRequest): bool
    {
        return (bool)preg_match( '/^1[3456789]\d{9}$/', (string)$validateRequest->validateParam->parsedValue());
    }

    public static function ruleName(): string
    {
        return 'IsPhoneNumber';
    }
}