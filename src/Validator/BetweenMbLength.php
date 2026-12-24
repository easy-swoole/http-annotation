<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class BetweenMbLength extends AbstractValidator
{
    public function __construct(
        public readonly int $min,
        public readonly int $max,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($min < 0 || $min > $max) {
            throw new Annotation('BetweenMbLength requires 0 <= min <= max');
        }
    }

    public static function ruleName(): string
    {
        return 'BetweenMbLength';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $size = match (true) {
            is_string($v), is_int($v), is_float($v) => mb_strlen((string) $v, 'UTF-8'),
            default => null,
        };
        return $size !== null && $size >= $this->min && $size <= $this->max;
    }
}
