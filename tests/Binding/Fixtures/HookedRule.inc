<?php

declare(strict_types=1);

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\ValidateRequest;

return new class extends AbstractValidator {
    public string $label {
        get => throw new LogicException('Unexpected label read');
    }

    public function __construct(public readonly int $limit = 4)
    {
        parent::__construct('Invalid code');
    }

    public static function ruleName(): string { return 'Code'; }
    public function validate(ValidateRequest $request): bool { return false; }
};
