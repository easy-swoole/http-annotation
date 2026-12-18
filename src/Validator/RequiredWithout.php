<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class RequiredWithout extends AbstractValidator
{
    protected array $paramNames;

    public function __construct(array $paramNames, string|null $errorMsg = null)
    {
        if ($paramNames === []) {
            throw new Annotation('RequiredWithout paramNames must not be empty');
        }
        foreach ($paramNames as $paramName) {
            if (!is_string($paramName) || trim($paramName) === '') {
                throw new Annotation('RequiredWithout parameter names must be non-empty strings');
            }
        }
        $this->paramNames = $paramNames;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $targets = [];
        // Check all definitions before evaluating the condition.
        foreach ($this->paramNames as $paramName) {
            $targets[] = $this->requireTargetParam($validateRequest, $paramName);
        }
        $required = false;
        foreach ($targets as $param) {
            if (!$param->hasSet() || self::isEmptyValue($param->validationValue())) {
                $required = true;
                break;
            }
        }
        if (!$required) {
            return true;
        }

        $current = $validateRequest->validateParam;
        return $current->hasSet() && !self::isEmptyValue($current->validationValue());
    }

    public static function ruleName(): string
    {
        return 'RequiredWithout';
    }
}
