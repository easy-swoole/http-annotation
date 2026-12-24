<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DifferentFromField extends AbstractValidator
{
    public function __construct(
        public readonly string $field,
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'DifferentFromField';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return $this->strict ? $v !== $request->value($this->field) : $v != $request->value($this->field);
    }
}
