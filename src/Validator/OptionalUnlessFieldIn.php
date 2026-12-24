<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final class OptionalUnlessFieldIn implements SkipConditionInterface
{
    public function __construct(public readonly string $field, public readonly array $values, public readonly bool $strict = true) {}

    public static function ruleName(): string
    {
        return 'OptionalUnlessFieldIn';
    }

    public function shouldSkip(ValidateRequest $request): bool
    {
        if ($request->hasSet()) {
            return false;
        }
        $hit = $request->hasSet($this->field)
            && in_array($request->value($this->field), $this->values, $this->strict);
        return !$hit;
    }
}
