<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Date extends AbstractValidator
{
    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $parts = date_parse($value);
        if ($parts['error_count'] || $parts['warning_count'] || $parts['year'] === false
            || $parts['month'] === false || $parts['day'] === false) {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    public function __construct(
        public readonly string $date,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'Date';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $current = $this->timestamp($v);
        $target = $this->timestamp($this->date);
        return $current !== null && $target !== null && date('Y-m-d', $current) === date('Y-m-d', $target);
    }
}
