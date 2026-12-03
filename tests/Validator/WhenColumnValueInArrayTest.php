<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\BigThanColumn;
use EasySwoole\HttpAnnotation\Validator\Equal;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\WhenColumnValueInArray;
use EasySwoole\HttpAnnotation\Validator\Required;
use PHPUnit\Framework\TestCase;

class WhenColumnValueInArrayTest extends TestCase
{
    private function context(Param $current, mixed $minimum): ValidateRequest
    {
        $target = new Param('min', type: null);
        $target->parseValue($minimum);
        $request = new ValidateRequest($current, allDefineParams: ['min' => $target]);
        $request->parameterPath = 'order.max';
        return $request;
    }

    public function testBothBranchesValidateCurrentValueAndReportLeaf(): void
    {
        $rule = new WhenColumnValueInArray('min', [0], [new Equal(0, errorMsg: '{#validateParam} zero')], [new BigThanColumn('min')]);
        foreach ([[0, 0, null], ['0', 5, Equal::class], [10, 11, null], [10, 10, BigThanColumn::class]] as [$min, $max, $failure]) {
            $p = new Param('max', type: null, validate: [$rule]);
            $p->parseValue($max);
            try {
                self::assertTrue(AbstractValidator::validateParam($this->context($p, $min)));
                self::assertNull($failure);
            } catch (ParamValidateFail $e) {
                self::assertSame($failure, $e->getFailRule()::class);
                self::assertSame('order.max', $e->getParamName());
                if ($failure === Equal::class) {
                    self::assertStringContainsString('order.max zero', $e->getMessage());
                }
            }
        }
    }

    public function testStrictComparisonDefaultAndOuterSkip(): void
    {
        $rule = new WhenColumnValueInArray('min', [0], [new Equal(1)], strict: true);
        $p = new Param('max', type: null, validate: [$rule]);
        $p->parseValue(2);
        self::assertTrue(AbstractValidator::validateParam($this->context($p, '0')));
        $optional = new Param('max', validate: [new Optional(), $rule]);
        self::assertFalse(AbstractValidator::validateParam(new ValidateRequest($optional)));
        $request = new ValidateRequest($p, allDefineParams: ['min' => new Param('min', value: 0)]);
        $this->expectException(ParamValidateFail::class);
        AbstractValidator::validateParam($request);
    }

    public function testSkippedBranchContinuesOuterRulesAndStructureRunsOnce(): void
    {
        $branch = new WhenColumnValueInArray('min', [0], [new Optional(), new Equal(55)], [new Required()]);
        $param = new class('max', validate: [$branch]) extends Param {
            public int $calls = 0;

            public function validateStructure(ValidateRequest $request, string $map): void
            {
                ++$this->calls;
            }
        };
        $request = $this->context($param, 0);
        self::assertTrue(AbstractValidator::validateParam($request));
        self::assertSame(1, $param->calls);
        $outer = new Required();
        $param->validate['Required'] = $outer;
        try {
            AbstractValidator::validateParam($request);
            self::fail('Expected the outer Required rule to run');
        } catch (ParamValidateFail $failure) {
            self::assertSame($outer, $failure->getFailRule());
            self::assertSame(1, $param->calls);
            self::assertNull($request->skipValidationCache);
        }
    }

    public function testConflictsAreRejectedInEitherBranch(): void
    {
        $conflict = [new Optional(), new Required()];
        foreach (['then', 'else'] as $branch) {
            try {
                new WhenColumnValueInArray('min', [0], $branch === 'then' ? $conflict : [], $branch === 'else' ? $conflict : []);
                self::fail('Expected conflicting branch rules to be rejected');
            } catch (Annotation $failure) {
                self::assertStringContainsString($branch, $failure->getMessage());
                self::assertStringContainsString('mutually exclusive', $failure->getMessage());
            }
        }
    }

    public function testUndefinedSibling(): void
    {
        $p = new Param('max', validate: [new WhenColumnValueInArray('missing', [], [])]);
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('undefined parameter missing');
        AbstractValidator::validateParam(new ValidateRequest($p));
    }

    public function testClonedParamsHaveIndependentBranchRules(): void
    {
        $once = new class extends AbstractValidator {
            private int $calls = 0;
            protected function validate(ValidateRequest $request): bool { return ++$this->calls === 1; }
            public static function ruleName(): string { return 'Once'; }
        };
        $definition = new Param('max', validate: [new WhenColumnValueInArray('min', [0], [$once], [clone $once])]);
        foreach ([0, 0, 1, 1] as $min) {
            self::assertTrue(AbstractValidator::validateParam($this->context(clone $definition, $min)));
        }
    }
}
