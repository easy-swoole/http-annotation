<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsUrl extends AbstractValidator
{
    public function __construct(
        public readonly array $schemes = [],
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string
    {
        return 'IsUrl';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_string($v) || filter_var($v, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = (string) parse_url($v, PHP_URL_SCHEME);
        foreach ($this->schemes as $allowed) {
            if (strcasecmp($scheme, $allowed) === 0) {
                return true;
            }
        }
        return !$this->schemes;
    }
}
