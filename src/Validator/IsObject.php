<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class IsObject extends AbstractValidator
{
    public function __construct(?string $errorMsg = null)
    {
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $data = $validateRequest->validateParam->parsedValue();
        // JSON 关联数组解码下，空对象 {} 与空列表 [] 均为 []，此处兼容空对象。
        return is_array($data) && ($data === [] || !array_is_list($data));
    }

    public static function ruleName(): string
    {
        return 'IsObject';
    }
}
