<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use DateTimeImmutable;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DateBeforeField extends AbstractValidator
{
    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $parts = date_parse($value);
        if ($parts['error_count'] || $parts['warning_count'] || $parts['year'] === false
            || $parts['month'] === false || $parts['day'] === false) {
            return null;
        }
        return new DateTimeImmutable($value);
    }

    public function __construct(
        public readonly string $field,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'DateBeforeField';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $current = $this->parseDate($v);
        $target = $this->parseDate($request->value($this->field));
        return $current !== null && $target !== null && $current < $target;
    }
}
