<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class MinLength extends AbstractValidator
{
    public function __construct(
        public readonly int $min,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($min < 0) {
            throw new Annotation('MinLength requires min >= 0');
        }
    }

    public static function ruleName(): string
    {
        return 'MinLength';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $size = match (true) {
            is_array($v) => count($v),
            is_string($v), is_int($v), is_float($v) => strlen((string) $v),
            default => null,
        };
        return $size !== null && $size >= $this->min;
    }
}
