<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class RequiredWithout extends AbstractValidator
{
    public function __construct(
        public readonly array $fields,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'RequiredWithout';
    }

    public function validate(ValidateRequest $request): bool
    {
        foreach ($this->fields as $field) {
            if (!$request->hasSet($field) || $request->isEmpty($field)) {
                return $request->hasSet();
            }
        }
        return true;
    }
}
