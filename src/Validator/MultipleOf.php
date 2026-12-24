<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class MultipleOf extends AbstractValidator
{
    public function __construct(
        public readonly int $step,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($step <= 0) {
            throw new Annotation('MultipleOf requires a positive step');
        }
    }

    public static function ruleName(): string
    {
        return 'MultipleOf';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (is_string($v)) {
            $v = filter_var($v, FILTER_VALIDATE_INT);
        }
        return is_int($v) && $v % $this->step === 0;
    }
}
