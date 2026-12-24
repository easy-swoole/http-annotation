<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use DateTimeImmutable;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Date extends AbstractValidator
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
        public readonly string $date,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($this->parseDate($date) === null) {
            throw new Annotation("Date requires a valid target date: {$date}");
        }
    }

    public static function ruleName(): string
    {
        return 'Date';
    }

    public function validate(ValidateRequest $request): bool
    {
        $current = $this->parseDate($request->value());
        $target = $this->parseDate($this->date);
        return $current !== null && $target !== null
            && $current->format('Y-m-d') === $target->format('Y-m-d');
    }
}
