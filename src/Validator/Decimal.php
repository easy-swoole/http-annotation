<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class Decimal extends AbstractValidator
{
    public int|null $accuracy;

    function __construct(int|null $accuracy = null,string|null $errorMsg = null)
    {
        if($accuracy !== null && $accuracy < 0){
            $accuracy = 0;
        }
        $this->accuracy = $accuracy;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $itemData = $validateRequest->validateParam->parsedValue();
        if ((!is_string($itemData) && !is_int($itemData) && !is_float($itemData))
            || (is_float($itemData) && !is_finite($itemData))) {
            return false;
        }
        //没有传参则降级验证为浮点数即可
        if ($this->accuracy === null) {
            return is_float($itemData);
        }
        if ($this->accuracy === 0) {
            // 容错处理 如果小数点后设置0位 则验整数
            return is_float($itemData) && filter_var($itemData, FILTER_VALIDATE_INT) !== false;
        }
        return (bool)preg_match( "/^-?(([1-9]\d*)|0)\.\d{1,$this->accuracy}$/D", (string)$itemData);
    }

    public static function ruleName(): string
    {
        return "Decimal";
    }
}
