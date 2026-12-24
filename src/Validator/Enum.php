<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use BackedEnum;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Enum extends AbstractValidator
{
    public readonly array $values;

    public function __construct(
        public readonly string $enum,
        public readonly bool $strict = true,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (!enum_exists($enum)) {
            throw new Annotation("Invalid enum $enum");
        }
        $this->values = array_column($enum::cases(), is_a($enum, BackedEnum::class, true) ? 'value' : 'name');
    }

    public static function ruleName(): string
    {
        return 'Enum';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        return in_array($v, $this->values, $this->strict);
    }
}
