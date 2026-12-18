<?php

namespace EasySwoole\HttpAnnotation\Validator;

use DateTimeImmutable;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use Throwable;

class DateDiffWithColumn extends AbstractValidator
{
    protected string $compare;

    protected int $maxSeconds;

    public function __construct(string $compare, int $maxSeconds, ?string $errorMsg = null)
    {
        if (trim($compare) === '') {
            throw new Annotation('DateDiffWithColumn compare parameter name must be a non-empty string');
        }
        if ($maxSeconds <= 0) {
            throw new Annotation('DateDiffWithColumn maxSeconds must be greater than 0');
        }
        $this->compare = $compare;
        $this->maxSeconds = $maxSeconds;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $compareValue = $this->requireTargetParam($validateRequest, $this->compare)->validationValue();
        $compareDate = $this->parseDateTime($compareValue);
        if ($compareDate === null) {
            return false;
        }

        $currentDate = $this->parseDateTime($validateRequest->validateParam->validationValue());
        if ($currentDate === null) {
            return false;
        }

        $diffSeconds = $currentDate->getTimestamp() - $compareDate->getTimestamp();
        $diffMicroseconds = (int)$currentDate->format('u') - (int)$compareDate->format('u');
        if ($diffMicroseconds < 0) {
            $diffSeconds--;
            $diffMicroseconds += 1_000_000;
        }

        return $diffSeconds >= 0 && $diffSeconds < $this->maxSeconds;
    }

    private function parseDateTime(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '' || str_contains($value, "\0")) {
            return null;
        }
        try {
            $dateTime = new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }
        return $dateTime;
    }

    public static function ruleName(): string
    {
        return 'DateDiffWithColumn';
    }
}
