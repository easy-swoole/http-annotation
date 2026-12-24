<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Decimal extends AbstractValidator
{
    public function __construct(
        public readonly int $precision,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($precision < 0) {
            throw new Annotation('Negative decimal precision');
        }
    }

    public static function ruleName(): string
    {
        return 'Decimal';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            return false;
        }
        return preg_match('/^-?[0-9]+(?:\.([0-9]+))?$/D', (string) $v, $matches) === 1
            && strlen($matches[1] ?? '') <= $this->precision;
    }
}
