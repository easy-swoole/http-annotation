<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class BetweenLen extends AbstractValidator
{
    public int $minLen;
    public int $maxLen;

    function __construct(int $minLen,int $maxLen,string|null $errorMsg = null)
    {
        $this->minLen = $minLen;
        $this->maxLen = $maxLen;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $data = $validateRequest->validateParam->parsedValue();

        if (is_numeric($data) || is_string($data)) {
            $len = strlen((string)$data);
            return $len >= $this->minLen && $len <= $this->maxLen;
        }

        if (is_array($data)) {
            $count = count($data);
            return $count >= $this->minLen && $count <= $this->maxLen;
        }

        return false;
    }

    public static function ruleName(): string
    {
        return "BetweenLen";
    }
}