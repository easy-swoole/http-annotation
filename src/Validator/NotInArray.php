<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class NotInArray extends AbstractValidator
{
    public function __construct(
        public readonly array $values,
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'NotInArray';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return !in_array($v, $this->values, $this->strict);
    }
}
