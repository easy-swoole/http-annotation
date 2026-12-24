<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class MbLength extends AbstractValidator
{
    public function __construct(
        public readonly int $length,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($length < 0) {
            throw new Annotation('MbLength requires length >= 0');
        }
    }

    public static function ruleName(): string
    {
        return 'MbLength';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $size = match (true) {
            is_string($v), is_int($v), is_float($v) => mb_strlen((string) $v, 'UTF-8'),
            default => null,
        };
        return $size !== null && $size === $this->length;
    }
}
