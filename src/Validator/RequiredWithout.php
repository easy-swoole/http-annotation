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
            $present = $request->hasSet($field) && !in_array($request->value($field), ['', []], true);
            if (!$present) {
                return $request->hasSet();
            }
        }
        return true;
    }
}
