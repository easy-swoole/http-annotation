<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Length extends AbstractValidator
{
    public function __construct(
        public readonly int $length,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($length < 0) {
            throw new Annotation('Length requires length >= 0');
        }
    }

    public static function ruleName(): string
    {
        return 'Length';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $size = match (true) {
            is_array($v) => count($v),
            is_string($v), is_int($v), is_float($v) => strlen((string) $v),
            default => null,
        };
        return $size !== null && $size === $this->length;
    }
}
