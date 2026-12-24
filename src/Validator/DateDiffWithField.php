<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use DateTimeImmutable;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DateDiffWithField extends AbstractValidator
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
        public readonly int $seconds,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($seconds <= 0) {
            throw new Annotation('DateDiffWithField requires positive seconds');
        }
    }

    public static function ruleName(): string
    {
        return 'DateDiffWithField';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        $current = $this->parseDate($v);
        $target = $this->parseDate($request->value($this->field));
        if ($current === null || $target === null || $current < $target) {
            return false;
        }
        // 先按时间戳计算实际经过的整秒差，再处理跨秒时的小数部分借位。
        $elapsed = $current->getTimestamp() - $target->getTimestamp();
        if ($current->format('u') < $target->format('u')) {
            --$elapsed;
        }
        return $elapsed < $this->seconds;
    }
}
