<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\DateDiffWithColumn;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\MsgMap\DefaultMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DateDiffWithColumnTest extends TestCase
{
    #[DataProvider('comparisonCases')]
    public function testDateDiffBoundariesAndInputs(mixed $start, mixed $end, int $maxSeconds, bool $expected): void
    {
        $request = new Request();
        $request->withQueryParams(['start_time' => $start, 'end_time' => $end]);
        $startParam = new Param('start_time', type: null);
        $endParam = new Param('end_time', type: null, validate: [new DateDiffWithColumn('start_time', $maxSeconds)]);
        $startParam->parsedValue($request);
        $endParam->parsedValue($request);

        $context = new ValidateRequest(
            validateParam: $endParam,
            request: $request,
            allDefineParams: ['start_time' => $startParam, 'end_time' => $endParam],
        );
        self::assertSame($expected, $endParam->validate['DateDiffWithColumn']->execute($context));
    }

    public static function comparisonCases(): array
    {
        return [
            'equal dates pass' => ['2026-01-01 00:00:00', '2026-01-01 00:00:00', 3600, true],
            'strictly less than maxSeconds passes' => ['2026-01-01 00:00:00', '2026-01-01 00:59:59.999999', 3600, true],
            'exact maxSeconds fails' => ['2026-01-01 00:00:00', '2026-01-01 01:00:00', 3600, false],
            'exact maxSeconds plus microsecond fails' => ['2026-01-01 00:00:00.000000', '2026-01-01 01:00:00.000001', 3600, false],
            'end earlier by microsecond fails' => ['2026-01-01 00:00:00.000001', '2026-01-01 00:00:00.000000', 3600, false],
            'timezone offsets resolved accurately' => ['2026-01-01T08:00:00+08:00', '2026-01-01T00:30:00+00:00', 3600, true],
            'timezone offsets reaching limit fails' => ['2026-01-01T08:00:00+08:00', '2026-01-01T01:00:00+00:00', 3600, false],
            'overflow calendar date fails' => ['2026-02-28', '2026-02-30', 7 * 86400, false],
            'integer timestamp rejected' => [1767225600, 1767225660, 3600, false],
            'empty string rejected' => ['2026-01-01', '', 3600, false],
            'null start rejected' => [null, '2026-01-01', 3600, false],
            'array input rejected' => [['2026-01-01'], '2026-01-01', 3600, false],
        ];
    }

    public function testWorksInsideObjectParamAndRendersMessages(): void
    {
        $definition = new ObjectParam('range', class: DateRangeDto::class);

        $request = new Request();
        $request->withQueryParams(['range' => ['start_time' => '2026-01-01 00:00:00', 'end_time' => '2026-01-01 01:00:00']]);
        $param = clone $definition;
        $param->parsedValue($request);

        try {
            AbstractValidator::validateParam(new ValidateRequest($param, $request), ChineseMap::class);
            self::fail('Expected ParamValidateFail');
        } catch (ParamValidateFail $exception) {
            self::assertSame('range.end_time', $exception->getParamName());
            self::assertInstanceOf(DateDiffWithColumn::class, $exception->getFailRule());
            self::assertStringStartsWith('range.end_time 必须不早于参数 start_time，且时间差小于 3600 秒', $exception->getMessage());
        }

        $rule = new DateDiffWithColumn('start_time', 3600);
        self::assertSame(
            'end_time must be on or after parameter start_time and less than 3600 seconds later',
            $rule->errorMsg('end_time', DefaultMap::class)
        );
    }

    public function testInvalidConfigurationThrowsAnnotation(): void
    {
        foreach ([['', 3600], ['   ', 3600], ['start_time', 0], ['start_time', -10]] as [$compare, $maxSeconds]) {
            try {
                new DateDiffWithColumn($compare, $maxSeconds);
                self::fail('Expected Annotation');
            } catch (Annotation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUndefinedCompareColumnThrowsAnnotation(): void
    {
        $param = new Param('end_time', type: null, value: '2026-01-01 00:00:00', validate: [
            new DateDiffWithColumn('start_time', 3600),
        ]);
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('not define');
        AbstractValidator::validateParam(new ValidateRequest($param));
    }
}

class DateRangeDto
{
    #[Param(type: null)]
    public mixed $start_time = null;

    #[Param(type: null, validate: [new DateDiffWithColumn('start_time', 3600)])]
    public mixed $end_time = null;
}
