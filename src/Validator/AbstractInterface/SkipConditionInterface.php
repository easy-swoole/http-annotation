<?php

namespace EasySwoole\HttpAnnotation\Validator\AbstractInterface;

use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

interface SkipConditionInterface
{
    /**
     * 判断是否应跳过当前参数的全部校验规则。
     * 返回 null 表示当前条件不决断，继续评估后续跳过规则。
     */
    public function shouldSkip(ValidateRequest $validateRequest): ?bool;
}
