<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiResponse, ListItems, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput};
use EasySwoole\HttpAnnotation\Document\{RequestSchema, ResponseSchema, RuleDescription};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\{ChineseMap, EnglishMap};
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, DtoSchema};
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\{AbstractValidator, SkipConditionInterface};
use EasySwoole\HttpAnnotation\Validator\{Different, Equal, InArray, IsFile, IsUrl, Min, NotEmpty, Required, RequiredIf, RequiredWith, RuleGroup, ValidateRequest};
use PHPUnit\Framework\TestCase;

final class HeaderFilter extends AbstractDto
{
    #[Param(key: 'token')]
    public string $primary;

    #[Param(key: 'Token', validate: [new RequiredIf('primary', 'A')])]
    public ?string $secondary;

    #[Param]
    #[ListItems(ParamType::INT)]
    public array $ids;
}

final class FilterApi extends AnnotationController
{
    #[Api]
    public function search(#[Param(ParamFrom::HEADER, 'X-Filter', preHandler: 'json_decode')] HeaderFilter $filter): void {}
}

final class ListApi extends AnnotationController
{
    #[Api]
    public function search(
        #[Param] #[ListItems(ParamType::INT, [new Min(1)])] array $invalid = [0],
        #[Param] #[ListItems(ParamType::INT, [new Min(1)])] array $valid = [1],
        #[Param] #[ListItems(ParamType::INT, [new Min(1)])] array $empty = [],
        #[Param] #[ListItems(ParamType::INT, [new Min(1)])] ?array $nullable = null,
        #[Param] #[ListItems(ParamType::INT)] array $plain = [0],
    ): void {}
}

final class RawBodyApi extends AnnotationController
{
    #[Api(HttpMethod::POST)]
    public function plain(#[Param(ParamFrom::RAW_POST)] string $body): void {}

    #[Api(HttpMethod::POST)]
    public function number(#[Param(ParamFrom::RAW_POST)] ?int $body = null): void {}

    #[Api(HttpMethod::POST)]
    public function clear(#[Param(ParamFrom::RAW_POST, treatAsNull: [''])] ?int $body = 42): void {}

    #[Api(HttpMethod::POST)]
    public function rejectNull(#[Param(ParamFrom::RAW_POST, treatAsNull: [''])] string $body = 'default'): void {}

    #[Api(HttpMethod::POST)]
    public function missing(#[Param(ParamFrom::RAW_POST, treatAsMissing: [''])] string $body): void {}

    #[Api(HttpMethod::POST)]
    public function fallback(#[Param(ParamFrom::RAW_POST, treatAsMissing: [''])] int $body = 42): void {}

    #[Api(HttpMethod::POST)]
    public function required(#[Param(ParamFrom::RAW_POST, validate: [new Required()])] string $body): void {}

    #[Api(HttpMethod::POST)]
    public function nonEmpty(#[Param(ParamFrom::RAW_POST, validate: [new NotEmpty()])] string $body): void {}
}

enum OrderId: int
{
    case Sample = 9007199254740993;
}

final class OrderDefaults extends AnnotationController
{
    #[Api]
    public function read(
        #[Param] int $page,
        #[Param] OrderId $id = OrderId::Sample,
        #[Param] #[ListItems(OrderId::class)] array $ids = [OrderId::Sample],
        #[Param] float $amount = 0.0,
        #[Param] ?string $note = null,
    ): void {}
}

final class VersionInput extends AbstractDto
{
    #[Param(validate: [new Equal(compare: 1)])]
    public int $version;

    #[Param(validate: [new Different(compare: null)])]
    public ?string $name;
}

final class VersionApi extends AnnotationController
{
    #[Api]
    public function read(#[Param] VersionInput $data): void {}
}

final class RequestSchemaTest extends TestCase
{
    public function testDefaultAndEnumTextPreservePhpValuesForTheBrowser(): void
    {
        $schema = ControllerSchema::get(OrderDefaults::class);
        $fields = (new RequestSchema())->build($schema, $schema->actions['read'])['fields'];
        self::assertSame([null, '9007199254740993', '[9007199254740993]', '0.0', 'null'],
            array_column($fields, 'defaultText'));
        self::assertSame(9007199254740993, $fields[1]['default']);
        self::assertSame([9007199254740993], $fields[2]['default']);
        $cases = [['name' => 'Sample', 'value' => 9007199254740993, 'text' => '9007199254740993']];
        self::assertSame($cases, $fields[1]['enum']);
        self::assertSame($cases, $fields[2]['items']['enum']);
        self::assertSame($cases, (new ResponseSchema())->build(new ApiResponse(OrderId::class))['enum']);
    }

    public function testOnlyBuiltInComparisonsInferLooseMode(): void
    {
        $custom = new class extends AbstractValidator {
            public bool $strict = false;
            public function __construct(public readonly int $size = 6) { parent::__construct(); }
            public static function ruleName(): string { return 'ProductCode'; }
            public function validate(ValidateRequest $request): bool { return true; }
        };
        $magic = new class extends AbstractValidator {
            public static function ruleName(): string { return 'CustomCheck'; }
            public function validate(ValidateRequest $request): bool { return true; }
            public function __isset(string $name): bool { throw new \LogicException("Unexpected read of $name"); }
        };
        $skip = new class implements SkipConditionInterface {
            public static function ruleName(): string { return 'SkipDraft'; }
            public function shouldSkip(ValidateRequest $request): bool { return false; }
        };
        $descriptions = new RuleDescription(ChineseMap::RULES, ['ProductCode' => '商品编码 {size} 位']);
        $group = RuleGroup::compile([$skip, $custom, $magic, new InArray([0, 0.0], strict: false)]);
        $result = $descriptions->describe($group, []);
        self::assertSame(
            ['商品编码 6 位', '自定义校验', '允许值为 [0, 0.0]（宽松比较）'],
            array_column($result['rules'], 'description'),
        );
        self::assertSame(['size' => 6], $result['rules'][0]['params']);
        self::assertSame(ChineseMap::RULES['@default.skip'], $result['skipRules'][0]['description']);
    }

    public function testPartialMapFallsBackToEnglishWithoutChangingPublishedParameters(): void
    {
        $fields = ControllerSchema::get(VersionApi::class)->actions['read']->method->parameters['data']->fields;
        $group = RuleGroup::compile([new RequiredWith(['version', 'name']), new Equal(3, strict: false), new Min(2)]);
        $english = (new RuleDescription())->describe($group, $fields)['rules'];
        $chinese = (new RuleDescription(ChineseMap::RULES))->describe($group, $fields)['rules'];
        self::assertStringContainsString('version, name', $english[0]['description']);
        self::assertStringContainsString('version、name', $chinese[0]['description']);

        $partial = new RuleDescription(
            map: ['RequiredWith' => 'Both fields', 'Equal' => 'From map'],
            overrides: ['Equal' => 'Overridden {strict}'],
        );
        $rules = $partial->describe($group, $fields)['rules'];
        self::assertSame('Both fields', $rules[0]['description']);
        self::assertSame('Overridden {strict}' . EnglishMap::RULES['@loose'], $rules[1]['description']);
        self::assertSame($english[2], $rules[2]);
        self::assertSame([['fields' => ['version', 'name']], ['compare' => 3], ['min' => 2]],
            array_column($rules, 'params'));
        self::assertSame(array_column($english, 'params'), array_column($chinese, 'params'));
    }

    public function testMissingRuleUsesEnglishForTheWholeDescription(): void
    {
        $fields = ControllerSchema::get(VersionApi::class)->actions['read']->method->parameters['data']->fields;
        $group = RuleGroup::compile([
            new Equal(2, strict: false), new IsFile(), new IsUrl(), new RequiredWith(['version', 'name']), new Min(1),
        ]);
        $map = ChineseMap::RULES;
        unset($map['Equal'], $map['IsFile'], $map['IsUrl'], $map['RequiredWith']);
        $english = (new RuleDescription())->describe($group, $fields)['rules'];
        $actual = (new RuleDescription($map))->describe($group, $fields)['rules'];
        self::assertSame(array_slice($english, 0, 4), array_slice($actual, 0, 4));
        self::assertSame('最小值为 1', $actual[4]['description']);

        $override = new RuleDescription($map, ['Equal' => '限定 {compare}']);
        self::assertSame('限定 2（宽松比较）', $override->describe($group, $fields)['rules'][0]['description']);
    }

    public function testCustomRuleNamesAreIndependentOfDescriptionHelpers(): void
    {
        $fields = ControllerSchema::get(VersionApi::class)->actions['read']->method->parameters['data']->fields;
        $rule = new class extends AbstractValidator {
            public static function ruleName(): string { return 'separator'; }
            public function validate(ValidateRequest $request): bool { return true; }
        };
        $group = RuleGroup::compile([$rule, new RequiredWith(['version', 'name'])]);
        $doc = new RuleDescription(ChineseMap::RULES);
        self::assertSame('自定义校验', $doc->describe($group, $fields)['rules'][0]['description']);
        $doc = new RuleDescription(ChineseMap::RULES, ['separator' => '检查分隔符']);
        $rules = $doc->describe($group, $fields)['rules'];
        self::assertSame('检查分隔符', $rules[0]['description']);
        self::assertStringContainsString('version、name', $rules[1]['description']);
    }

    public function testUnlimitedRuleOptionsOnlyAffectDefaultDescriptions(): void
    {
        $doc = new RuleDescription(ChineseMap::RULES);
        $group = RuleGroup::compile([new IsFile(), new IsUrl(), new Equal(null), new InArray([])]);
        $rules = $doc->describe($group, [])['rules'];
        self::assertSame([
            '上传成功，最大字节数 不限，扩展名 不限',
            '必须为有效 URL，允许的协议 不限',
            '必须等于 null',
            '允许值为 []',
        ], array_column($rules, 'description'));
        self::assertSame(['maxSize' => null, 'allowExt' => []], $rules[0]['params']);
        self::assertSame(['schemes' => []], $rules[1]['params']);

        $english = (new RuleDescription())->describe($group, [])['rules'];
        self::assertStringContainsString(EnglishMap::RULES['@unlimited'], $english[0]['description']);
        self::assertStringContainsString(EnglishMap::RULES['@unlimited'], $english[1]['description']);
        self::assertSame(array_column($rules, 'params'), array_column($english, 'params'));

        $custom = new RuleDescription(overrides: ['IsFile' => '{maxSize}/{allowExt}', 'IsUrl' => '{schemes}']);
        $overrides = $custom->describe($group, [])['rules'];
        self::assertSame('null/[]', $overrides[0]['description']);
        self::assertSame('[]', $overrides[1]['description']);

        $limited = RuleGroup::compile([new IsFile(0), new IsUrl(['https'])]);
        self::assertSame(['上传成功，最大字节数 0，扩展名 不限', '必须为有效 URL，允许的协议 ["https"]'],
            array_column($doc->describe($limited, [])['rules'], 'description'));
        $extension = RuleGroup::compile([new IsFile(allowExt: ['JPG'])]);
        self::assertSame('上传成功，最大字节数 不限，扩展名 ["jpg"]', $doc->describe($extension, [])['rules'][0]['description']);
    }

    public function testHeaderDecodingPreservesChildKeysAndListSemantics(): void
    {
        $schema = ControllerSchema::get(FilterApi::class);
        $action = $schema->actions['search'];
        $request = (new Request())->withHeader('x-filter', '{"token":"A","Token":"B","ids":["1","2"]}');
        $binder = new ArgumentBinder(new RequestInput($request));
        [$filter] = $binder->arguments($action->method);
        self::assertSame(['primary' => 'A', 'secondary' => 'B', 'ids' => [1, 2]], $filter->toArray());

        $children = (new RequestSchema())->build($schema, $action)['fields'][0]['fields'];
        self::assertSame(['token', 'Token', 'ids'], array_column($children, 'key'));
        self::assertSame('token', $children[1]['rules'][0]['params']['field']);
        self::assertSame(['HEADER'], $children[2]['sources']);
        self::assertSame('int', $children[2]['items']['type']);
        self::assertNull(DtoSchema::get(HeaderFilter::class)['ids']->sources);
    }

    public function testRawBodyPresenceDescribesEmptyInputWithoutTryingRules(): void
    {
        $schema = ControllerSchema::get(RawBodyApi::class);
        $binder = new ArgumentBinder(new RequestInput(new Request()));
        $document = new RequestSchema();
        foreach ([
            'plain' => ['optional', ['']],
            'number' => ['constrained', 'type.int'],
            'clear' => ['optional', [null]],
            'rejectNull' => ['constrained', 'field.null'],
            'missing' => ['constrained', 'field.missing'],
            'fallback' => ['optional', [42]],
            'required' => ['constrained', ['']],
            'nonEmpty' => ['constrained', 'rule.NotEmpty'],
        ] as $name => [$presence, $expected]) {
            $action = $schema->actions[$name];
            $request = $document->build($schema, $action);
            self::assertSame($presence, $request['fields'][0]['required'], $name);
            try {
                $result = $binder->arguments($action->method);
            } catch (ParamValidateFail $e) {
                $result = $e->messageKey;
            }
            self::assertSame($expected, $result, $name);
        }
    }

    public function testNonEmptyDefaultWithItemRulesIsConstrainedWithoutRunningRules(): void
    {
        $schema = ControllerSchema::get(ListApi::class);
        $action = $schema->actions['search'];
        $fields = (new RequestSchema())->build($schema, $action)['fields'];
        self::assertSame([
            'invalid' => 'constrained', 'valid' => 'constrained',
            'empty' => 'optional', 'nullable' => 'optional', 'plain' => 'optional',
        ], array_column($fields, 'required', 'key'));

        $binder = new ArgumentBinder(new RequestInput(new Request()));
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('invalid[0]');
        $binder->arguments($action->method);
    }

    public function testNamedComparisonsUseSameParametersInDocsAndMessages(): void
    {
        $schema = ControllerSchema::get(VersionApi::class);
        $request = new RequestSchema(new RuleDescription(ChineseMap::RULES));
        $fields = $request->build($schema, $schema->actions['read'])['fields'];
        self::assertSame(['compare' => 1], $fields[0]['rules'][0]['params']);
        self::assertSame(['compare' => null], $fields[1]['rules'][0]['params']);
        self::assertSame('必须等于 1', $fields[0]['rules'][0]['description']);
        self::assertSame('不能等于 null', $fields[1]['rules'][0]['description']);
        self::assertSame(1, VersionInput::validate(['version' => '1', 'name' => 'ok'])->version);
        foreach ([
            [['version' => 2, 'name' => 'ok'], 'version 必须等于 1'],
            [['version' => 1, 'name' => null], 'name 不能等于 null'],
        ] as $index => [$input, $expected]) {
            try {
                VersionInput::validate($input);
                self::fail('Expected comparison failure');
            } catch (ParamValidateFail $e) {
                self::assertSame($fields[$index]['key'], $e->fieldPath);
                self::assertSame($fields[$index]['rules'][0]['params']['compare'], $e->ruleParams['compare']);
                self::assertSame($expected, $e->formatMessage(ChineseMap::MESSAGES));
            }
        }
    }
}
