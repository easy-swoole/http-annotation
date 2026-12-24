<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final class SkipIfIn implements SkipConditionInterface
{
    public function __construct(public readonly array $values, public readonly bool $strict = true) {}

    public static function ruleName(): string
    {
        return 'SkipIfIn';
    }

    public function shouldSkip(ValidateRequest $request): bool
    {
        $v = $request->value();
        return in_array($v, $this->values, $this->strict);
    }
}
