<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DistinctInArray extends AbstractValidator
{
    public static function ruleName(): string
    {
        return 'DistinctInArray';
    }

    public function validate(ValidateRequest $request): bool
    {
        $value = $request->value();
        if (!is_array($value)) {
            return false;
        }

        $seen = [];
        foreach ($value as $item) {
            if (!is_int($item) && !is_string($item)) {
                return false;
            }

            // 给字符串加前缀，避免 PHP 将 "1" 和 1 映射到同一个数组键。
            $key = is_int($item) ? $item : "s$item";
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }
        return true;
    }
}
