<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class RequiredIf extends AbstractValidator
{
    public function __construct(
        public readonly string $field,
        public readonly mixed $value,
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'RequiredIf';
    }

    public function validate(ValidateRequest $request): bool
    {
        if (!$request->hasSet($this->field)) {
            return true;
        }
        $other = $request->value($this->field);
        return !($this->strict ? $other === $this->value : $other == $this->value) || $request->hasSet();
    }
}
