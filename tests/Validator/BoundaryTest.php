<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Message\UploadFile;
use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, Param};
use EasySwoole\HttpAnnotation\Binding\FieldValue;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator as V;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class InvalidRegexController extends AnnotationController
{
    #[Api]
    public function search(#[Param(validate: [new V\Regex('^[a-z]+$')])] string $code): void {}
}

final class BoundaryTest extends TestCase
{
    private function request(mixed $value, mixed $base = 0): V\ValidateRequest
    {
        return new V\ValidateRequest([
            'x' => new FieldValue([], 'x', false, $value, $value),
            'base' => new FieldValue([], 'base', false, $base, $base),
        ], 'x');
    }

    public function testStrictAndLooseMembership(): void
    {
        $strict = new V\InArray([0]);
        $loose = new V\InArray([0], strict: false);
        foreach ([null, false, 0.0, '0', '00'] as $value) {
            self::assertFalse($strict->validate($this->request($value)));
            self::assertTrue($loose->validate($this->request($value)));
        }
        self::assertFalse($loose->validate($this->request('')));
        self::assertTrue((new V\IsUrl(['HTTPS']))->validate($this->request('https://example.org')));
    }

    #[TestWith([V\Regex::class, ['^[a-z]+$']])]
    #[TestWith([V\Regex::class, ['/[a-z/']])]
    #[TestWith([V\Min::class, [-INF]])]
    #[TestWith([V\Max::class, [NAN]])]
    #[TestWith([V\Between::class, [NAN, 1]])]
    #[TestWith([V\Between::class, [0, INF]])]
    #[TestWith([V\Between::class, [10, 5]])]
    #[TestWith([V\Length::class, [-1]])]
    #[TestWith([V\MinLength::class, [-1]])]
    #[TestWith([V\MaxLength::class, [-1]])]
    #[TestWith([V\BetweenLength::class, [-1, 1]])]
    #[TestWith([V\BetweenLength::class, [2, 1]])]
    #[TestWith([V\MbLength::class, [-1]])]
    #[TestWith([V\MinMbLength::class, [-1]])]
    #[TestWith([V\MaxMbLength::class, [-1]])]
    #[TestWith([V\BetweenMbLength::class, [-1, 1]])]
    #[TestWith([V\BetweenMbLength::class, [2, 1]])]
    #[TestWith([V\Date::class, ['2026-02-30']])]
    #[TestWith([V\DateAfter::class, ['invalid']])]
    #[TestWith([V\DateBefore::class, ['12:00:00']])]
    public function testInvalidRuleConfigurationFailsAtConstruction(string $class, array $args): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage($class::ruleName());
        new $class(...$args);
    }

    public function testScanLocatesInvalidPatternBeforeAnyRequest(): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage(InvalidRegexController::class . '::search.code');
        AnnotationChecker::check(__FILE__);
    }

    public function testEmptyMatchAndInclusiveBoundsAreValid(): void
    {
        self::assertTrue((new V\Regex('/^$/'))->validate($this->request('')));
        self::assertTrue((new V\Regex('/^[a-z]+$/'))->validate($this->request('abc')));
        self::assertTrue((new V\Between(-10, -1))->validate($this->request('-1')));
        self::assertTrue((new V\Between(0, 0))->validate($this->request(0)));
        foreach ([
            new V\Length(0), new V\MinLength(0), new V\MaxLength(0), new V\BetweenLength(0, 0),
            new V\MbLength(0), new V\MinMbLength(0), new V\MaxMbLength(0), new V\BetweenMbLength(0, 0),
        ] as $rule) {
            self::assertTrue($rule->validate($this->request('')), $rule::ruleName());
        }
    }

    public function testFiniteNumbersAndExactIntegerComparison(): void
    {
        $rule = new V\Min(PHP_INT_MAX);
        self::assertTrue($rule->validate($this->request((string) PHP_INT_MAX)));
        self::assertFalse($rule->validate($this->request((string) (PHP_INT_MAX - 1))));
        $rule = new V\Max(PHP_INT_MAX - 1);
        self::assertFalse($rule->validate($this->request((string) PHP_INT_MAX)));
        $rule = new V\Between(PHP_INT_MAX, PHP_INT_MAX);
        self::assertFalse($rule->validate($this->request((string) (PHP_INT_MAX - 1))));
        foreach ([new V\Min(0), new V\Max(10), new V\Between(0, 10)] as $rule) {
            self::assertTrue($rule->validate($this->request('1e1')));
            foreach ([NAN, INF, null, false, true, new \stdClass(), '1e999'] as $value) {
                self::assertFalse($rule->validate($this->request($value)));
            }
        }
    }

    #[TestWith(['9223372036854775808'])]
    #[TestWith(['-9223372036854775809'])]
    #[TestWith([' +009223372036854775808 '])]
    public function testOutOfRangeIntegerStringsFailNumericComparisons(string $value): void
    {
        $request = $this->request($value);
        foreach ([new V\Min(PHP_INT_MIN), new V\Max(PHP_INT_MAX), new V\Between(PHP_INT_MIN, PHP_INT_MAX)] as $rule) {
            self::assertFalse($rule->validate($request), $rule::ruleName());
        }
        foreach ([new V\GreaterThanField('base'), new V\LessThanField('base')] as $rule) {
            self::assertFalse($rule->validate($request), $rule::ruleName());
            self::assertFalse($rule->validate($this->request(0, $value)), $rule::ruleName());
        }
    }

    public function testNumericComparisonsKeepIntegerPrecisionAndFloatSyntax(): void
    {
        $min = (string) PHP_INT_MIN;
        self::assertTrue((new V\Between(PHP_INT_MIN, PHP_INT_MIN))->validate($this->request($min)));
        self::assertTrue((new V\LessThanField('base'))->validate($this->request($min, PHP_INT_MIN + 1)));
        self::assertTrue((new V\GreaterThanField('base'))->validate($this->request((string) PHP_INT_MAX, PHP_INT_MAX - 1)));

        foreach (['0012', ' +12 ', '12.0', '1.2e1'] as $value) {
            $request = $this->request($value, '0011');
            self::assertTrue((new V\Between(12, 12))->validate($request));
            self::assertTrue((new V\GreaterThanField('base'))->validate($request));
            self::assertSame($value, $request->value());
        }
        foreach (['1e19', '10000000000000000000.0', 1e19] as $value) {
            self::assertTrue((new V\Min(0))->validate($this->request($value)));
        }
    }

    #[TestWith([0.00001, 5, true])]
    #[TestWith([0.00001, 4, false])]
    #[TestWith([-1.25e-5, 7, true])]
    #[TestWith([-1.25e-5, 6, false])]
    #[TestWith([1.23, 2, true])]
    #[TestWith([1.230000000000001, 2, false])]
    #[TestWith([0.1 + 0.2, 2, false])]
    #[TestWith([4.123456789012345, 15, true])]
    #[TestWith([1e15, 0, true])]
    #[TestWith([100.0, 0, true])]
    #[TestWith(['100.0', 0, false])]
    #[TestWith(['1.230', 2, false])]
    #[TestWith(['1e-5', 5, false])]
    #[TestWith(['0.00001', 5, true])]
    #[TestWith([PHP_INT_MAX, 0, true])]
    #[TestWith([INF, 2, false])]
    #[TestWith([NAN, 2, false])]
    #[TestWith([true, 2, false])]
    public function testDecimalChecksTextFormatAndFloatScale(mixed $value, int $precision, bool $valid): void
    {
        self::assertSame($valid, (new V\Decimal($precision))->validate($this->request($value)));
    }

    public function testFileExtensionsIgnoreCaseOnBothSides(): void
    {
        $rule = new V\IsFile(allowExt: ['JPG', 'PnG']);
        self::assertSame(['jpg', 'png'], $rule->allowExt);
        self::assertTrue($rule->validate($this->request(new UploadFile('', 1, 0, 'a.jpg'))));
        self::assertTrue($rule->validate($this->request(new UploadFile('', 1, 0, 'b.PNG'))));
        self::assertFalse($rule->validate($this->request(new UploadFile('', 1, 0, 'c.gif'))));
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testDateDiffRequiresPositiveSeconds(int $seconds): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('DateDiffWithField requires positive seconds');
        new V\DateDiffWithField('start', $seconds);
    }

    public function testTimestampThresholds(): void
    {
        $now = time();
        self::assertTrue((new V\TimestampBefore('now +30sec'))->validate($this->request($now)));
        self::assertTrue((new V\TimestampAfter('now -30 seconds'))->validate($this->request($now)));
        self::assertFalse((new V\TimestampBefore('now +30sec'))->validate($this->request('1e3')));
        $this->expectException(Annotation::class);
        new V\TimestampAfter('now bad-value');
    }

    public function testDateUsesLocalCalendarDaysAndTimeComparisonsUseInstants(): void
    {
        $original = date_default_timezone_get();
        $local = '2026-12-24T01:30:00+08:00';
        $utc = '2026-12-23T17:30:00Z';
        try {
            foreach (['UTC', 'Asia/Shanghai'] as $zone) {
                date_default_timezone_set($zone);
                self::assertTrue((new V\Date('2026-12-24'))->validate($this->request($local)));
                self::assertFalse((new V\Date($local))->validate($this->request($utc)));
                self::assertFalse((new V\DateAfter($utc))->validate($this->request($local)));
                self::assertFalse((new V\DateBefore($utc))->validate($this->request($local)));
            }
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testUnzonedThresholdUsesTheTimeZoneAtValidation(): void
    {
        $original = date_default_timezone_get();
        try {
            date_default_timezone_set('UTC');
            $rule = new V\DateAfter('2026-12-24 00:00:00');
            $input = $this->request('2026-12-23T17:30:00Z');
            self::assertFalse($rule->validate($input));
            date_default_timezone_set('Asia/Shanghai');
            self::assertTrue($rule->validate($input));
        } finally {
            date_default_timezone_set($original);
        }
    }

    public function testInvalidDateNotRolledForward(): void
    {
        $request = $this->request('2025-02-29');
        self::assertFalse((new V\Date('2025-03-01'))->validate($request));
        self::assertFalse((new V\DateAfter('2025-02-28'))->validate($request));
        self::assertFalse((new V\DateFormat('Y-m-d'))->validate($request));
    }
}
