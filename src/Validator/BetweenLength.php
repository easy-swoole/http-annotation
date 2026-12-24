<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class BetweenLength extends AbstractValidator
{
    public function __construct(
        public readonly int $min,
        public readonly int $max,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($min < 0 || $min > $max) {
            throw new Annotation('BetweenLength requires 0 <= min <= max');
        }
    }

    public static function ruleName(): string
    {
        return 'BetweenLength';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $size = match (true) {
            is_array($v) => count($v),
            is_string($v), is_int($v), is_float($v) => strlen((string) $v),
            default => null,
        };
        return $size !== null && $size >= $this->min && $size <= $this->max;
    }
}
