<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;

final readonly class WhenFieldIn
{
    public RuleGroup $then;
    public RuleGroup $else;

    public function __construct(
        public string $field,
        public array $values,
        array $then = [],
        array $else = [],
        public bool $strict = true,
    ) {
        if (!$then && !$else) {
            throw new Annotation('WhenFieldIn requires a branch');
        }
        $this->then = RuleGroup::compile($then);
        $this->else = RuleGroup::compile($else);
    }

    public static function ruleName(): string
    {
        return 'WhenFieldIn';
    }

    public function select(ValidateRequest $request): RuleGroup
    {
        return in_array($request->value($this->field), $this->values, $this->strict) ? $this->then : $this->else;
    }
}
