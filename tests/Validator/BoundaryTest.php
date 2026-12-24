<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Message\UploadFile;
use EasySwoole\HttpAnnotation\Binding\FieldValue;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator as V;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BoundaryTest extends TestCase
{
    private function request(mixed $value): V\ValidateRequest
    {
        return new V\ValidateRequest(['x' => new FieldValue([], 'x', false, $value, $value)], 'x');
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

    public function testFiniteNumbersAndExactIntegerComparison(): void
    {
        $rule = new V\Min(PHP_INT_MAX);
        self::assertTrue($rule->validate($this->request((string) PHP_INT_MAX)));
        self::assertFalse($rule->validate($this->request((string) (PHP_INT_MAX - 1))));
        $rule = new V\Between(0, 10);
        foreach ([NAN, INF, null, false, true, new \stdClass(), '1e999'] as $value) {
            self::assertFalse($rule->validate($this->request($value)));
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

    public function testInvalidDateNotRolledForward(): void
    {
        $request = $this->request('2025-02-29');
        self::assertFalse((new V\Date('2025-03-01'))->validate($request));
        self::assertFalse((new V\DateAfter('2025-02-28'))->validate($request));
        self::assertFalse((new V\DateFormat('Y-m-d'))->validate($request));
    }
}
