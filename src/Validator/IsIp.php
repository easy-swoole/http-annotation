<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class IsIp extends AbstractValidator
{
    public function __construct(
        public readonly string $version = 'ANY',
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        if (!in_array($version, ['ANY', 'IPV4', 'IPV6'], true)) {
            throw new Annotation('Invalid IP version');
        }
    }

    public static function ruleName(): string
    {
        return 'IsIp';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!is_string($v)) {
            return false;
        }
        return filter_var($v, FILTER_VALIDATE_IP, match ($this->version) {
            'IPV4' => FILTER_FLAG_IPV4,
            'IPV6' => FILTER_FLAG_IPV6,
            'ANY' => 0,
        }) !== false;
    }
}
