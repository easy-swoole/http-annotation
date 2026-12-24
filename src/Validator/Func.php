<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use Closure;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;

final class Func extends AbstractValidator
{
    private readonly Closure $func;

    public function __construct(
        callable $func,
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        $this->func = Closure::fromCallable($func);
    }

    public static function ruleName(): string
    {
        return 'Func';
    }

    public function validate(ValidateRequest $request): bool
    {
        return ($this->func)($request);
    }
}
