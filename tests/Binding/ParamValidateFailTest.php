<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ListItems, Param};
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput};
use EasySwoole\HttpAnnotation\Document\RequestSchema;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\{Different, Equal, EqualToField, GreaterThanField, InArray, IsFile, Min,
    RequiredIf, RequiredWith, RequiredWithout, ValidateRequest, WhenIn};
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

final class Amounts extends AbstractDto
{
    #[Param]
    #[ListItems(ParamType::INT, validate: [new WhenIn([0], then: [new Min(10)], else: [new Min(100)])])]
    public array $amounts;
}

final class PriceLimit extends AbstractDto
{
    #[Param(key: 'min_price')]
    public int $minPrice;

    #[Param(validate: [new WhenIn([0], then: [new GreaterThanField('minPrice')])])]
    public int $price;
}

final class InvoiceLine extends AbstractDto
{
    #[Param(key: 'price.tax/rate')]
    public int $rate;

    #[Param(key: 'unit/price')]
    public int $unitPrice;

    #[Param(key: 'amount.total/CNY', validate: [new RequiredWith(['rate', 'unitPrice'])])]
    public ?int $total;
}

final class CustomFieldRule extends AbstractValidator
{
    public function __construct(public readonly string $field, public readonly array $fields)
    {
        parent::__construct();
    }

    public static function ruleName(): string { return 'CustomFieldRule'; }
    public function validate(ValidateRequest $request): bool { return false; }
}

final class ReferenceController extends AnnotationController
{
    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function save(#[Param] #[ListItems(PriceLimit::class)] array $items): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function invoice(#[Param] #[ListItems(InvoiceLine::class)] array $items): void {}

    #[Api]
    public function detail(
        #[Param(from: ParamFrom::ROUTE, key: 'id')] int $routeId,
        #[Param(key: 'id', validate: [new EqualToField('routeId')])] int $queryId,
    ): void {}

    #[Api(HttpMethod::POST, ParamFrom::POST)]
    public function contact(
        #[Param(from: [ParamFrom::GET, ParamFrom::POST], key: 'user_name')] ?string $userName,
        #[Param(key: 'user_phone')] ?string $userPhone,
        #[Param(validate: [new RequiredWith(['userName', 'userPhone'])])] ?string $code,
        #[Param(validate: [new RequiredWithout(['userName'])])] ?string $alias,
    ): void {}

    #[Api(HttpMethod::POST, ParamFrom::XML)]
    public function payment(
        #[Param(key: 'currency')] #[XmlAttribute] string $currencyCode,
        #[Param(validate: [new RequiredIf('currencyCode', 'CNY', errorMsg: '请填写金额')])] ?int $amount,
    ): void {}

    #[Api]
    public function custom(#[Param(key: 'user_id', validate: [new CustomFieldRule('id', ['id'])])] int $id): void {}
}

final class ParamValidateFailTest extends TestCase
{
    private function failure(string $action, Request $request): ParamValidateFail
    {
        $method = ControllerSchema::get(ReferenceController::class)->actions[$action]->method;
        try {
            (new ArgumentBinder(new RequestInput($request)))->arguments($method);
            self::fail("Expected $action to fail");
        } catch (ParamValidateFail $error) {
            return $error;
        }
    }

    public function testBranchUsesSiblingKeyWithoutRepeatingListPathOrChangingDtoRules(): void
    {
        $body = '{"items":[{"min_price":1,"price":2},{"min_price":1,"price":0}]}';
        $error = $this->failure('save', (new Request())->withMethod('POST')->withBody(new Stream($body)));
        self::assertSame(GreaterThanField::class, $error->ruleClass);
        self::assertSame('items[1].price', $error->fieldPath);
        self::assertSame(['field' => 'min_price'], $error->ruleParams);
        self::assertSame('[save] JSON.items[1].price must be greater than min_price', $error->getMessage());
        self::assertSame('items[1].price 必须大于 min_price', $error->formatMessage(ChineseMap::MESSAGES));
        self::assertSame('items[1].price > min_price', $error->formatMessage(['rule.GreaterThanField' => '{path} > {field}']));

        try {
            PriceLimit::validate(['minPrice' => 1, 'price' => 0]);
            self::fail('Expected a price error');
        } catch (ParamValidateFail $dtoError) {
            self::assertSame(['field' => 'minPrice'], $dtoError->ruleParams);
            self::assertSame('price must be greater than minPrice', $dtoError->formatMessage());
        }
    }

    public function testLiteralKeysKeepSlashesInPathsMessagesAndRuleDescriptions(): void
    {
        $body = new Stream('{"items":[{"price.tax/rate":5,"unit/price":100}]}');
        $error = $this->failure('invoice', (new Request())->withMethod('POST')->withBody($body));
        self::assertSame('items[0]["amount.total/CNY"]', $error->fieldPath);
        self::assertSame(['["price.tax/rate"]', 'unit/price'], $error->ruleParams['fields']);
        self::assertSame(
            '["[\"price.tax/rate\"]","unit/price"]',
            $error->formatMessage(['rule.RequiredWith' => '{fields}']),
        );

        $schema = ControllerSchema::get(ReferenceController::class);
        $fields = (new RequestSchema())->build($schema, $schema->actions['invoice'])['fields'];
        $rule = $fields[0]['items']['fields'][2]['rules'][0];
        self::assertSame($error->ruleParams['fields'], $rule['params']['fields']);
        self::assertStringContainsString('["price.tax/rate"], unit/price', $rule['description']);
    }

    public function testSameKeyAcrossSourcesIncludesTheReferencedSource(): void
    {
        $request = (new Request())->withQueryParams(['id' => '2']);
        $request->setRouteParams(['id' => '1']);
        $error = $this->failure('detail', $request);
        self::assertSame('ROUTE.id', $error->ruleParams['field']);
        self::assertTrue($error->ruleParams['strict']);
        self::assertSame('id 必须等于 ROUTE.id', $error->formatMessage(ChineseMap::MESSAGES));
    }

    public function testReferencesUseActualSourcesOnEachRequestAndKeepFieldsAsAList(): void
    {
        $request = (new Request())->withMethod('POST');
        $first = $this->failure('contact', $request->withQueryParams(['user_name' => 'A']));
        $second = $this->failure('contact', (new Request())->withMethod('POST')->withParsedBody(['user_name' => 'B']));
        self::assertSame(['GET.user_name', 'user_phone'], $first->ruleParams['fields']);
        self::assertSame(['user_name', 'user_phone'], $second->ruleParams['fields']);
        self::assertSame('["GET.user_name","user_phone"]', $first->formatMessage(['rule.RequiredWith' => '{fields}']));

        $missing = $this->failure('contact', (new Request())->withMethod('POST'));
        self::assertSame(['GET|POST.user_name'], $missing->ruleParams['fields']);
    }

    public function testXmlReferenceResolvesEvenWithLiteralMessage(): void
    {
        $body = new Stream('<payment currency="CNY"/>');
        $error = $this->failure('payment', (new Request())->withMethod('POST')->withBody($body));
        self::assertSame('@currency', $error->ruleParams['field']);
        self::assertSame('CNY', $error->ruleParams['value']);
        self::assertSame('请填写金额', $error->formatMessage());
    }

    public function testCustomFieldParametersAreNotReferences(): void
    {
        $error = $this->failure('custom', (new Request())->withQueryParams(['user_id' => '1']));
        self::assertSame(['field' => 'id', 'fields' => ['id']], $error->ruleParams);
    }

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
