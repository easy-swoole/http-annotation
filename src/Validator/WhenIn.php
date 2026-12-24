<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;

final readonly class WhenIn
{
    public RuleGroup $then;
    public RuleGroup $else;

    public function __construct(
        public array $values,
        array $then = [],
        array $else = [],
        public bool $strict = true,
    ) {
        if (!$then && !$else) {
            throw new Annotation('WhenIn requires a branch');
        }
        $this->then = RuleGroup::compile($then);
        $this->else = RuleGroup::compile($else);
    }

    public static function ruleName(): string
    {
        return 'WhenIn';
    }

    public function select(ValidateRequest $request): RuleGroup
    {
        return in_array($request->value(), $this->values, $this->strict) ? $this->then : $this->else;
    }
}
