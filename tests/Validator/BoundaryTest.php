<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\HttpAnnotation\Binding\FieldValue;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator as V;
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
