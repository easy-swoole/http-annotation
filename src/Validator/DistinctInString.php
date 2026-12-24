<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class DistinctInString extends AbstractValidator
{
    public function __construct(
        public readonly string $separator = ',',
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if ($separator === '') {
            throw new Annotation('Empty separator');
        }
    }

    public static function ruleName(): string
    {
        return 'DistinctInString';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_string($v)) {
            return false;
        }
        $items = explode($this->separator, $v);
        return count($items) === count(array_unique($items, SORT_STRING));
    }
}
