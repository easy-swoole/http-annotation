<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Message\UploadFile;
use EasySwoole\HttpAnnotation\Binding\FieldValue;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Validator as V;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum Label: string
{
    case BLANK = '';
}

final class RuleTest extends TestCase
{
    private static function request(mixed $value, mixed $other = 2, bool $missing = false): V\ValidateRequest
    {
        return new V\ValidateRequest([
            'a' => new FieldValue([], 'a', $missing, $value, $value),
            'b' => new FieldValue([], 'b', false, $other, $other),
        ], 'a');
    }

    public static function samples(): iterable
    {
        $date = '2024-02-29';
        $next = '2024-03-01';
        $rules = [
            [new V\Required(), false, null],
            [new V\NotEmpty(), 0, []],
            [new V\RequiredIf('b', 2), '', null],
            [new V\RequiredWith(['b']), 0, null],
            [new V\RequiredWithout(['b']), false, null, null],
            [new V\Optional(), null, 0],
            [new V\OptionalIfFieldUnset('b'), null, 0, null],
            [new V\OptionalIfFieldSet('b'), null, 0],
            [new V\OptionalIfFieldIn('b', [2]), null, false],
            [new V\OptionalUnlessFieldIn('b', [1]), null, ''],
            [new V\SkipIfEmpty(), [], '0'],
            [new V\SkipIfIn([0]), 0, '0'],
            [new V\InArray([1]), 1, '1'],
            [new V\NotInArray([1]), '1', 1],
            [new V\Equal(2), 2, '2'],
            [new V\Different(2), '2', 2],
            [new V\EqualToField('b'), 2, '2'],
            [new V\DifferentFromField('b'), '2', 2],
            [new V\Enum(HttpMethod::class), 'GET', 'get'],
            [new V\Integer(), '-2', 1.1],
            [new V\IsNumeric(), '3.14', '3a'],
            [new V\IsFloat(), '1.1', INF],
            [new V\IsBool(), 'FALSE', 2],
            [new V\Min(2), 2, 1],
            [new V\Max(2), 2, 3],
            [new V\Between(2, 3), 3, 1],
            [new V\GreaterThanField('b'), 3, 2],
            [new V\LessThanField('b'), 1, 2],
            [new V\MultipleOf(2), 4, 1],
            [new V\Decimal(2), '1.00', '1.001'],
            [new V\AllDigital(), '001', '-1'],
            [new V\Alpha(), 'ABC', 'A1'],
            [new V\AlphaNum(), 'a1', 'a-'],
            [new V\AlphaDash(), 'a_b-c', 'a_1'],
            [new V\IsPhoneNumber(), '13800138000', '12800138000'],
            [new V\Regex('/^a$/'), 'a', 'b'],
            [new V\IsEmail(), 'foo@example.org', 'foo'],
            [new V\IsUrl(['https']), 'https://example.org', 'http://example.org'],
            [new V\IsDomain(), 'example.org', '/example.org'],
            [new V\IsIp('IPV4'), '127.0.0.1', '::1'],
            [new V\Length(3), '中', [1, 2]],
            [new V\MinLength(2), [1, 2], 'a'],
            [new V\MaxLength(2), 'ab', '中'],
            [new V\BetweenLength(1, 2), [3], []],
            [new V\MbLength(1), '中', '中文'],
            [new V\MinMbLength(2), '中文', '中'],
            [new V\MaxMbLength(1), '中', '中文'],
            [new V\BetweenMbLength(1, 2), '中文', ''],
            [new V\Date($date), $date, $next],
            [new V\DateAfter($date), $next, $date],
            [new V\DateBefore($next), $date, $next],
            [new V\DateAfterField('b'), $next, $date, $date],
            [new V\DateBeforeField('b'), $date, $next, $next],
            [new V\DateDiffWithField('b', 60), "$date 00:00:59", "$date 00:01:00", $date],
            [new V\DateFormat('Y-m-d'), $date, '2023-02-29'],
            [new V\Timestamp(), '0', 1.2],
            [new V\TimestampAfter(0), '1', 0],
            [new V\TimestampBefore(1), 0, '1'],
            [new V\IsObject(), ['key' => 1], []],
            [new V\IsList(), [], [1 => 1]],
            [new V\DistinctInArray(), [1, '1'], [1, 1]],
            [new V\DistinctInString(), 'a,b', 'a,a'],
            [new V\IsFile(4, ['png']), new UploadFile('', 4, 0, 'a.PNG'), new UploadFile('', 5, 0, 'a.png')],
            [new V\Func(static fn(V\ValidateRequest $r): bool => $r->value() === 5), 5, '5'],
        ];
        foreach ($rules as $args) {
            yield $args[0]::ruleName() => $args;
        }
        yield 'IsPhoneNumber length' => [new V\IsPhoneNumber(), '19800138000', '123'];
    }

    #[DataProvider('samples')]
    public function testEachRule(object $rule, mixed $pass, mixed $fail, mixed $other = 2): void
    {
        $method = $rule instanceof SkipConditionInterface ? 'shouldSkip' : 'validate';
        self::assertTrue($rule->$method(self::request($pass, $other)));
        self::assertFalse($rule->$method(self::request($fail, $other)));
    }

    public function testDistinctInArrayComparesIntegerAndStringValuesStrictly(): void
    {
        $rule = new V\DistinctInArray();
        self::assertTrue($rule->validate(self::request([])));
        self::assertTrue($rule->validate(self::request([0, '0', -1, '-1', '001', '1', 's1'])));
        self::assertFalse($rule->validate(self::request(['1', 1, '1'])));
        foreach (['1', [null], [false], [1.0], [[]]] as $invalid) {
            self::assertFalse($rule->validate(self::request($invalid)));
        }
    }

    public function testPresenceAndLengthRulesLeaveNestedValuesLazy(): void
    {
        $row = (object) ['sku' => 'A'];
        $values = [
            'items' => new FieldValue([], 'items', false, [$row, null], null),
            'note' => new FieldValue([], 'note', true, null, null),
        ];
        $items = new V\ValidateRequest($values, 'items');
        self::assertFalse((new V\Optional())->shouldSkip($items));
        self::assertFalse((new V\SkipIfEmpty())->shouldSkip($items));
        self::assertTrue((new V\NotEmpty())->validate($items));
        foreach ([new V\Length(2), new V\MinLength(2), new V\MaxLength(2), new V\BetweenLength(2, 2)] as $rule) {
            self::assertTrue($rule->validate($items), $rule::ruleName());
        }

        $note = new V\ValidateRequest($values, 'note');
        self::assertFalse((new V\RequiredWith(['items']))->validate($note));
        self::assertTrue((new V\RequiredWithout(['items']))->validate($note));

        // 首次读取完整值才应生成数组。如果上述规则提前递归并缓存，这里仍会读到 A。
        $row->sku = 'B';
        self::assertSame([['sku' => 'B'], null], $note->value('items'));
    }

    public function testEmptyObjectHasZeroLengthAndKeepsItsShape(): void
    {
        $input = new V\ValidateRequest(['x' => new FieldValue([], 'x', false, new \stdClass(), null)], 'x');
        self::assertTrue($input->isEmpty());
        self::assertFalse((new V\NotEmpty())->validate($input));
        self::assertTrue((new V\SkipIfEmpty())->shouldSkip($input));
        self::assertSame(0, $input->length());
        self::assertSame([], $input->value());
        self::assertSame('object', $input->containerType());
    }

    public function testPresenceAndLengthUseDefaultsAndEnumBackingValues(): void
    {
        $values = [
            'count' => new FieldValue([], 'count', true, 10, 10),
            'label' => new FieldValue([], 'label', false, Label::BLANK, Label::BLANK->value),
            'note' => new FieldValue([], 'note', true, null, null),
        ];
        $count = new V\ValidateRequest($values, 'count');
        self::assertFalse((new V\Optional())->shouldSkip($count));
        self::assertSame(2, $count->length());
        self::assertTrue($count->isEmpty('label'));
        self::assertSame(0, (new V\ValidateRequest($values, 'label'))->length());
        $note = new V\ValidateRequest($values, 'note');
        self::assertTrue((new V\RequiredWith(['count', 'label']))->validate($note));
        self::assertFalse((new V\RequiredWithout(['count']))->validate($note));
        self::assertNull($note->length());
    }

    public function testLengthDistinguishesNumbersFromBooleans(): void
    {
        self::assertSame(4, self::request(-1.5)->length());
        self::assertNull(self::request(false)->length());
        self::assertFalse(self::request(false)->isEmpty());
    }

    public function testDatesCompareMicrosecondsAcrossOffsets(): void
    {
        $early = '2025-01-01T00:00:00.000001Z';
        $late = '2025-01-01T08:00:00.000002+08:00';
        $equal = '2025-01-01T08:00:00.000001+08:00';
        foreach ([new V\DateAfter($early), new V\DateAfterField('b')] as $rule) {
            self::assertTrue($rule->validate(self::request($late, $early)));
            self::assertFalse($rule->validate(self::request($equal, $early)));
        }
        foreach ([new V\DateBefore($equal), new V\DateBeforeField('b')] as $rule) {
            self::assertTrue($rule->validate(self::request('2025-01-01T00:00:00Z', $equal)));
            self::assertFalse($rule->validate(self::request($early, $equal)));
        }
    }

    public function testDateDiffUsesElapsedTimeAndExclusiveUpperBound(): void
    {
        $rule = new V\DateDiffWithField('b', 60);
        $start = '2025-01-01 00:00:00.900';
        self::assertFalse($rule->validate(self::request('2025-01-01 00:00:00.100', $start)));
        self::assertTrue($rule->validate(self::request($start, $start)));
        self::assertTrue($rule->validate(self::request('2025-01-01 00:01:00.899999', $start)));
        self::assertFalse($rule->validate(self::request('2025-01-01 00:01:00.900', $start)));
        self::assertFalse($rule->validate(self::request($start, '2025-02-29')));
        self::assertTrue($rule->validate(self::request(
            '2025-03-09 03:00:00.100 America/New_York',
            '2025-03-09 01:59:00.900 America/New_York',
        )));
    }

    public function testBranchSkipCannotSkipOuterRules(): void
    {
        $group = V\RuleGroup::compile([
            new V\WhenFieldIn('b', [2], then: [new V\SkipIfIn([1]), new V\Min(3)], else: [new V\Max(0)]),
            new V\WhenIn([1], then: [new V\Equal(2)]),
        ]);
        self::assertInstanceOf(V\Equal::class, $group->firstFailure(self::request(1)));
        self::assertInstanceOf(V\Max::class, $group->firstFailure(self::request(1, 3)));
        self::assertNull($group->firstFailure(self::request(3)));
        self::assertFalse((new V\Required())->validate(self::request(1, missing: true)));
    }

    public function testSkipConflictsWithRequiredInSameGroup(): void
    {
        $this->expectException(Annotation::class);
        V\RuleGroup::compile([new V\Required(), new V\Optional()]);
    }
}
