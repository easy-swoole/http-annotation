<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class DateAfter extends AbstractValidator
{
    public $date;

    function __construct(string $date,string|null $errorMsg = null)
    {
        $this->date = $date;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if (!is_string($itemData)) {
            return false;
        }

        if(is_numeric($this->date) && (strlen($this->date) == 10)){
            $afterUnixTime = $this->date;
        }else{
            $afterUnixTime = strtotime($this->date);
        }

        $unixTime = strtotime($itemData);

        if (is_bool($afterUnixTime)) {
            throw new Annotation("error arg:date for DateAfter validate rule");
        }

        if(is_bool($unixTime)){
            return false;
        }

        return $unixTime > $afterUnixTime;
    }

    public static function ruleName(): string
    {
        return "DateAfter";
    }
}