<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class IgnoreValidatorWhenValueInArray extends AbstractValidator implements SkipConditionInterface
{
    public function __construct(protected array $array, protected bool $strict = false, ?string $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    public function shouldSkip(ValidateRequest $validateRequest): ?bool
    {
        return in_array($validateRequest->validateParam->parsedValue(), $this->array, $this->strict) ? true : null;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'IgnoreValidatorWhenValueInArray';
    }
}
