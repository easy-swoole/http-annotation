<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Alpha;
use EasySwoole\HttpAnnotation\Validator\AlphaDash;
use EasySwoole\HttpAnnotation\Validator\AlphaNum;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\Decimal;
use EasySwoole\HttpAnnotation\Validator\IsFloat;
use EasySwoole\HttpAnnotation\Validator\Timestamp;
use PHPUnit\Framework\TestCase;
use stdClass;
use EasySwoole\Http\Message\UploadFile;
use EasySwoole\HttpAnnotation\Validator\AllDigital;
use EasySwoole\HttpAnnotation\Validator\IsFile;
use EasySwoole\HttpAnnotation\Validator\IsPhoneNumber;
use EasySwoole\HttpAnnotation\Validator\Money;
use EasySwoole\HttpAnnotation\Validator\TimestampAfter;
use EasySwoole\HttpAnnotation\Validator\TimestampBefore;

class ValidatorInputBoundaryTest extends TestCase
{
    public function testAlphabetRulesRejectUnsupportedTypes(): void
    {
        foreach ([new Alpha(), new AlphaNum(), new AlphaDash()] as $rule) {
            foreach ([[], ['abc'], new stdClass(), null, true, false, INF, -INF, NAN] as $value) {
                $this->assertRejected($rule, $value);
            }
        }
        foreach ([[new Alpha(), 'abc'], [new AlphaNum(), 'abc123'], [new AlphaNum(), 123],
            [new AlphaNum(), 0], [new AlphaDash(), 'abc-def_ghi']] as [$rule, $value]) {
            self::assertTrue($rule->execute(new ValidateRequest(new Param('value', type: null, value: $value))));
        }
    }

    public function testTimestampRejectsFractionalAndOverflowValues(): void
    {
        $rule = new Timestamp();
        foreach (['1e999', '999999999999999999999', '1.5', '1e2', 1.5, 1.0,
            true, false, [], new stdClass(), null, INF, NAN] as $value) {
            $this->assertRejected($rule, $value);
        }
        foreach ([0, '0', -1, '-1', 1700000000, '1700000000'] as $value) {
            self::assertTrue($rule->execute(new ValidateRequest(new Param('value', type: null, value: $value))));
        }
    }

    public function testFloatRejectsBooleansAndNonFiniteValues(): void
    {
        $rule = new IsFloat();
        foreach ([true, false, INF, -INF, NAN, '1e999', '', [], new stdClass(), null] as $value) {
            $this->assertRejected($rule, $value);
        }
        foreach ([0, 0.0, '0', 1, 1.5, '-1.5', '1e2'] as $value) {
            self::assertTrue($rule->execute(new ValidateRequest(new Param('value', type: null, value: $value))));
        }
    }

    public function testDecimalRejectsUnsupportedTypesForEveryAccuracyMode(): void
    {
        foreach ([null, 0, 2] as $accuracy) {
            foreach ([[], ['1.5'], new stdClass(), true, false, null, INF, -INF, NAN] as $value) {
                $this->assertRejected(new Decimal($accuracy), $value);
            }
        }
        foreach ([[null, 1.5], [0, 2.0], [2, 1.25], [2, '1.25']] as [$accuracy, $value]) {
            self::assertTrue((new Decimal($accuracy))->execute(new ValidateRequest(new Param('value', type: null, value: $value))));
        }
    }

    public function testFullStringRulesRejectWrongTypesAndTrailingNewlines(): void
    {
        foreach ([new Money(2), new AllDigital(), new IsPhoneNumber()] as $rule) {
            foreach ([[], ['123'], new stdClass(), true, false, null, INF, NAN] as $value) {
                $this->assertRejected($rule, $value);
            }
        }
        foreach ([[new AllDigital(), '123'], [new IsPhoneNumber(), '13800000000'],
            [new Alpha(), 'abc'], [new AlphaDash(), 'a-b'], [new AlphaNum(), 'abc123'],
            [new Money(), '10'], [new Money(2), '1.20'], [new Decimal(2), '1.20']] as [$rule, $value]) {
            $this->assertRejected($rule, $value . "\n");
        }
    }

    public function testUploadStatusAndExtension(): void
    {
        $rule = new IsFile(1024, ['png']);
        $this->assertRejected($rule, new UploadFile('', 100, UPLOAD_ERR_PARTIAL, 'image.png'));
        $this->assertRejected($rule, new UploadFile('', 100, UPLOAD_ERR_OK, 'png'));
        $this->assertRejected($rule, new UploadFile('', 1025, UPLOAD_ERR_OK, 'image.png'));
        $file = new UploadFile('', 100, UPLOAD_ERR_OK, 'image.PNG');
        $param = new Param('file', type: null);
        $param->parseValue($file);
        self::assertTrue($rule->execute(new ValidateRequest($param)));
    }

    public function testEpochIsAValidComparisonDate(): void
    {
        $epoch = '1970-01-01 00:00:00 UTC';
        foreach ([[new TimestampBefore($epoch), -1], [new TimestampAfter($epoch), 1]] as [$rule, $value]) {
            self::assertTrue($rule->execute(new ValidateRequest(new Param('time', type: null, value: $value))));
            $this->assertRejected($rule, 0);
        }
    }

    private function assertRejected(AbstractValidator $rule, mixed $value): void
    {
        $param = new Param('value', type: null, validate: [$rule]);
        $param->parseValue($value);
        try {
            AbstractValidator::validateParam(new ValidateRequest($param));
            self::fail($rule::ruleName() . ' must reject ' . get_debug_type($value));
        } catch (ParamValidateFail $exception) {
            self::assertSame('value', $exception->getParamName());
            self::assertSame($rule, $exception->getFailRule());
        }
    }
}
