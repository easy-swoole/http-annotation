<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\HttpAnnotation\Attributes\{ListItems, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\{ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\{Different, Equal, InArray, IsFile, Min, RequiredIf, ValidateRequest, WhenIn};
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

final class Amounts extends AbstractDto
{
    #[Param]
    #[ListItems(ParamType::INT, validate: [new WhenIn([0], then: [new Min(10)], else: [new Min(100)])])]
    public array $amounts;
}

final class ParamValidateFailTest extends TestCase
{
    public function testParseFailureCanBeFormattedRepeatedlyWithoutChangingTheDiagnostic(): void
    {
        $cause = new \JsonException();
        $error = new ParamValidateFail('save', [ParamFrom::JSON], null, 'parse.json', $cause);
        self::assertSame('请检查报文格式', $error->formatMessage(['parse.json' => '请检查报文格式']));
        self::assertSame('JSON 格式错误', $error->formatMessage(ChineseMap::MESSAGES));
        self::assertSame('Invalid JSON format', $error->formatMessage(['default' => '未知错误']));
        self::assertSame('[save] Invalid JSON format', $error->getMessage());
        self::assertNull($error->fieldPath);
        self::assertNull($error->ruleClass);
        self::assertSame([], $error->ruleParams);
        self::assertSame($cause, $error->getPrevious());
    }

    public function testListBranchRecordsTheFailedRuleAndItsOwnParameters(): void
    {
        foreach ([0 => 10, 50 => 100] as $amount => $min) {
            try {
                Amounts::validate(['amounts' => [150, $amount]]);
                self::fail('Expected the second amount to fail');
            } catch (ParamValidateFail $error) {
                self::assertSame('amounts[1]', $error->fieldPath);
                self::assertSame('rule.Min', $error->messageKey);
                self::assertSame(Min::class, $error->ruleClass);
                self::assertSame(['min' => $min], $error->ruleParams);
                self::assertSame("amounts[1] 不能小于 $min", $error->formatMessage(ChineseMap::MESSAGES));
                self::assertSame("amounts[1] must be at least $min", $error->getMessage());
                self::assertSame($error->getMessage(), $error->formatMessage(['rule.Max' => '最大值为 {max}']));
            }
        }
    }

    public function testRuleArgumentsKeepTheirTypesAndCanBeUsedInCustomTemplates(): void
    {
        $error = new ParamValidateFail('validate', [], 'status', new InArray([0, 0.0, '0']));
        self::assertSame([0, 0.0, '0'], $error->ruleParams['values']);
        self::assertTrue($error->ruleParams['strict']);
        self::assertSame('status 允许值为 [0,0.0,"0"]', $error->formatMessage(ChineseMap::MESSAGES));

        $error = new ParamValidateFail('upload', [ParamFrom::FILE], 'image', new IsFile(2048, ['JPG']));
        self::assertSame('image 最大 2048 字节，限 ["jpg"]', $error->formatMessage([
            'rule.IsFile' => '{path} 最大 {maxSize} 字节，限 {allowExt}',
        ]));
    }

    public function testComparisonValuesKeepTheirTypesInMessages(): void
    {
        foreach ([
            ['', '""'], ['0', '"0"'], [0, '0'], [0.0, '0.0'],
            ['null', '"null"'], [null, 'null'], [false, 'false'],
        ] as [$value, $expected]) {
            $error = new ParamValidateFail('validate', [], 'status', new Equal($value));
            self::assertSame("status must equal $expected", $error->getMessage());
            self::assertSame("status 必须等于 $expected", $error->formatMessage(ChineseMap::MESSAGES));
            self::assertSame($value, $error->ruleParams['compare']);
        }

        $error = new ParamValidateFail('validate', [], 'code', new Different('0'));
        self::assertSame('code 不能等于 "0"', $error->formatMessage(ChineseMap::MESSAGES));
        $error = new ParamValidateFail('validate', [], 'id', new RequiredIf('type', '会员'));
        self::assertSame('type 已设置且等于 "会员" 时，id 必填', $error->formatMessage(ChineseMap::MESSAGES));
        self::assertSame('type = "会员"', $error->formatMessage(['rule.RequiredIf' => '{field} = {value}']));
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testCollectingRuleParametersDoesNotReadUnrelatedGetters(): void
    {
        $rule = require __DIR__ . '/Fixtures/HookedRule.inc';
        $error = new ParamValidateFail('save', [ParamFrom::JSON], 'code', $rule);
        self::assertSame('Invalid code', $error->getMessage());
        self::assertSame(['limit' => 4], $error->ruleParams);
    }

    public function testCustomRuleExposesOnlyReadonlyData(): void
    {
        $rule = new class(12, new \stdClass()) extends AbstractValidator {
            public int $calls = 1;
            public readonly array $handlers;

            public function __construct(
                public readonly int $limit,
                public readonly object $service,
                private readonly string $secret = 'private',
                public readonly string $value = '0',
            ) {
                parent::__construct();
                $this->handlers = [['callback' => static fn() => true]];
            }

            public static function ruleName(): string { return 'Quota'; }
            public function validate(ValidateRequest $request): bool { return false; }
        };
        $error = new ParamValidateFail('save', [ParamFrom::GET], 'count', $rule);
        self::assertSame($rule::class, $error->ruleClass);
        self::assertSame(['limit' => 12, 'value' => '0'], $error->ruleParams);
        self::assertSame('[save] GET.count failed validation', $error->getMessage());
        self::assertSame('count 校验失败', $error->formatMessage(ChineseMap::MESSAGES));
        self::assertSame('count 超出额度 12', $error->formatMessage(['rule.Quota' => '{path} 超出额度 {limit}']));
        self::assertSame('count != "0"', $error->formatMessage(['rule.Quota' => '{path} != {value}']));
    }

    public function testUnencodableOptionsKeepFailureLocationAndRule(): void
    {
        foreach ([[INF], ["\xff"]] as $values) {
            $error = new ParamValidateFail('save', [ParamFrom::JSON], 'items[1].status', new InArray($values));
            self::assertSame('[save] JSON.items[1].status failed validation', $error->getMessage());
            self::assertSame('items[1].status', $error->fieldPath);
            self::assertSame(ParamFrom::JSON, $error->source);
            self::assertSame(InArray::class, $error->ruleClass);
            self::assertSame('rule.InArray', $error->messageKey);
            self::assertInstanceOf(\JsonException::class, $error->getPrevious());
            self::assertSame('items[1].status 校验失败', $error->formatMessage(ChineseMap::MESSAGES));
            self::assertSame('items[1].status 无效', $error->formatMessage(['rule.InArray' => '{path} 无效']));
        }
        $rule = new InArray([INF], errorMsg: 'literal {path}');
        $error = new ParamValidateFail('save', [ParamFrom::JSON], 'status', $rule);
        self::assertNull($error->getPrevious());
        self::assertSame('literal {path}', $error->getMessage());
        self::assertSame('literal {path}', $error->formatMessage(ChineseMap::MESSAGES));
    }
}
