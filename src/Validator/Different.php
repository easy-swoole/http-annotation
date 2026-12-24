<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Different extends AbstractValidator
{
    public function __construct(
        public readonly string|int|float|bool|null $compare,
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'Different';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return $this->strict ? $v !== $this->compare : $v != $this->compare;
    }
}
