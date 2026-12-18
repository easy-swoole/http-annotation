<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\MsgMap\DefaultMap;

class WhenColumnValueInArray extends AbstractValidator
{
    private array $then;
    private array $else;

    public function __construct(
        protected string $column,
        protected array $values,
        array $then,
        array $else = [],
        protected bool $strict = false,
    ) {
        if (trim($column) === '') {
            throw new Annotation('WhenColumnValueInArray column must be a non-empty string');
        }
        $this->then = self::normalizeRules($then, 'WhenColumnValueInArray then');
        $this->else = self::normalizeRules($else, 'WhenColumnValueInArray else');
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $target = $this->requireTargetParam($validateRequest, $this->column);
        $rules = in_array($target->validationValue(), $this->values, $this->strict) ? $this->then : $this->else;
        self::validateRules($validateRequest, $rules, $validateRequest->validateMsgMapClass ?? DefaultMap::class);
        return true;
    }

    public function getRuleArgs(): array
    {
        $describe = static fn(AbstractValidator $rule): array => $rule->getRuleArgs();
        return [
            'column' => $this->column,
            'values' => $this->values,
            'strict' => $this->strict,
            'then' => array_map($describe, $this->then),
            'else' => array_map($describe, $this->else),
        ];
    }

    public function __clone()
    {
        foreach ($this->then as $name => $rule) {
            $this->then[$name] = clone $rule;
        }
        foreach ($this->else as $name => $rule) {
            $this->else[$name] = clone $rule;
        }
    }

    public static function ruleName(): string
    {
        return 'WhenColumnValueInArray';
    }
}
