<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use DateTimeImmutable;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DateFormat extends AbstractValidator
{
    public function __construct(
        public readonly string $format,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'DateFormat';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_string($v) || str_contains($v, "\0")) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!' . $this->format, $v);
        return $date !== false && !$date::getLastErrors() && $date->format($this->format) === $v;
    }
}
