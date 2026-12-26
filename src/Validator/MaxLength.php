<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class MaxLength extends AbstractValidator
{
    public function __construct(
        public readonly int $max,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($max < 0) {
            throw new Annotation('MaxLength requires max >= 0');
        }
    }

    public static function ruleName(): string
    {
        return 'MaxLength';
    }

    public function validate(ValidateRequest $request): bool
    {
        $size = $request->length();
        return $size !== null && $size <= $this->max;
    }
}
