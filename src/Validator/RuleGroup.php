<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;

final readonly class RuleGroup
{
    public function __construct(public array $skipRules, public array $rules) {}

    public function firstFailure(ValidateRequest $request): ?AbstractValidator
    {
        foreach ($this->skipRules as $skip) {
            if ($skip->shouldSkip($request)) {
                return null;
            }
        }
        foreach ($this->rules as $rule) {
            if ($rule instanceof WhenIn || $rule instanceof WhenFieldIn) {
                $failed = $rule->select($request)->firstFailure($request);
                if ($failed !== null) {
                    return $failed;
                }
                continue;
            }
            if (!$rule->validate($request)) {
                return $rule;
            }
        }
        return null;
    }

    public static function compile(array $input): self
    {
        $skip = $rules = $seen = [];
        $required = null;
        foreach ($input as $rule) {
            if (!$rule instanceof SkipConditionInterface && !$rule instanceof AbstractValidator
                && !$rule instanceof WhenIn && !$rule instanceof WhenFieldIn) {
                throw new Annotation('Unsupported validation rule: ' . get_debug_type($rule));
            }
            $name = $rule::ruleName();
            if (isset($seen[$name])) {
                throw new Annotation("Duplicate rule $name");
            }
            $seen[$name] = true;
            if ($rule instanceof SkipConditionInterface) {
                $skip[] = $rule;
            } else {
                $rules[] = $rule;
                if (in_array($rule::class, [
                    Required::class, RequiredIf::class, RequiredWith::class, RequiredWithout::class, NotEmpty::class,
                ], true)) {
                    $required = $name;
                }
            }
        }
        if ($skip && $required !== null) {
            throw new Annotation("$required conflicts with " . $skip[0]::ruleName());
        }
        return new self($skip, $rules);
    }

    /** @return list<string> */
    public static function references(object $rule): array
    {
        return match ($rule::class) {
            RequiredWith::class, RequiredWithout::class => $rule->fields,
            WhenFieldIn::class, RequiredIf::class,
            OptionalIfFieldUnset::class,
            OptionalIfFieldSet::class,
            OptionalIfFieldIn::class,
            OptionalUnlessFieldIn::class,
            EqualToField::class,
            DifferentFromField::class,
            GreaterThanField::class,
            LessThanField::class,
            DateAfterField::class,
            DateBeforeField::class,
            DateDiffWithField::class => [$rule->field],
            default => [],
        };
    }

    public function checkReferences(array $fields, string $name, string $location): void
    {
        foreach ([...$this->skipRules, ...$this->rules] as $rule) {
            foreach (self::references($rule) as $target) {
                if (!is_string($target) || $target === $name || !isset($fields[$target])) {
                    throw new Annotation("$location: invalid reference " . var_export($target, true) . ' in ' . $rule::ruleName());
                }
            }
            if ($rule instanceof WhenIn || $rule instanceof WhenFieldIn) {
                $rule->then->checkReferences($fields, $name, $location . '.then');
                $rule->else->checkReferences($fields, $name, $location . '.else');
            }
        }
    }
}
