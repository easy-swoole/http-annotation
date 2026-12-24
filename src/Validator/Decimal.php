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
        $value = $request->value();
        if (is_int($value)) {
            return true;
        }
        if (is_string($value)) {
            return preg_match('/^-?[0-9]+(?:\.([0-9]+))?$/D', $value, $matches) === 1
                && strlen($matches[1] ?? '') <= $this->precision;
        }
        if (!is_float($value) || !is_finite($value)) {
            return false;
        }

        // 用可还原该浮点数的十进制表示，忽略 1.0E-5 中格式化补出的零。
        [$number, $exponent] = explode('E', sprintf('%.*H', -1, $value)) + [1 => 0];
        $fraction = explode('.', $number)[1] ?? '';
        return strlen(rtrim($fraction, '0')) - (int) $exponent <= $this->precision;
    }
}
