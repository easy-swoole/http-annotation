<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DistinctInArray extends AbstractValidator
{
    public function __construct(
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'DistinctInArray';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_array($v)) {
            return false;
        }
        $seen = [];
        foreach ($v as $item) {
            if (!is_int($item) && !is_string($item)) {
                return false;
            }
            if (!$this->strict) {
                if (in_array($item, $seen, false)) {
                    return false;
                }
                $seen[] = $item;
                continue;
            }
            $key = is_int($item) ? "i$item" : "s$item";
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }
        return true;
    }
}
