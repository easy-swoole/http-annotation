<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Regex extends AbstractValidator
{
    public function __construct(
        public readonly string $pattern,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (@preg_match($pattern, '') === false) {
            throw new Annotation("Invalid Regex pattern: {$pattern}");
        }
    }

    public static function ruleName(): string
    {
        return 'Regex';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return (is_string($v) || is_int($v) || is_float($v)) && preg_match($this->pattern, (string) $v) === 1;
    }
}
