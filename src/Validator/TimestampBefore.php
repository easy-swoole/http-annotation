<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class TimestampBefore extends AbstractValidator
{
    public function __construct(
        public readonly int|string $timestamp,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (is_string($timestamp) && !(str_starts_with($timestamp, 'now') && strtotime($timestamp) !== false)
            && !(preg_match('/^-?[0-9]+$/D', $timestamp) && filter_var($timestamp, FILTER_VALIDATE_INT) !== false)) {
            throw new Annotation('Invalid timestamp threshold');
        }
    }

    public static function ruleName(): string
    {
        return 'TimestampBefore';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (is_string($v) && preg_match('/^-?[0-9]+$/D', $v)) {
            $v = filter_var($v, FILTER_VALIDATE_INT);
        }
        $limit = is_string($this->timestamp) && str_starts_with($this->timestamp, 'now')
            ? strtotime($this->timestamp) : (int) $this->timestamp;
        return is_int($v) && $limit !== false && $v < $limit;
    }
}
