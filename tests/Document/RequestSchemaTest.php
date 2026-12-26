<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiResponse, ListItems, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput, ValidationMessage};
use EasySwoole\HttpAnnotation\Document\{RequestSchema, ResponseSchema, RuleDescription};
use EasySwoole\HttpAnnotation\Enum\{ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, DtoSchema};
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\{Different, Equal, InArray, IsFile, IsUrl, Min, RequiredIf, RuleGroup, ValidateRequest};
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
    public function read(VersionInput $data): void {}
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
            public static function ruleName(): string { return 'ProductCode'; }
            public function validate(ValidateRequest $request): bool { return true; }
        };
        $magic = new class extends AbstractValidator {
            public static function ruleName(): string { return 'CustomCheck'; }
            public function validate(ValidateRequest $request): bool { return true; }
            public function __isset(string $name): bool { throw new \LogicException("Unexpected read of $name"); }
        };
        $descriptions = new RuleDescription(['ProductCode' => '商品编码格式检查']);
        $group = RuleGroup::compile([$custom, $magic, new InArray([0, 0.0], strict: false)]);
        self::assertSame(
            ['商品编码格式检查', '自定义校验', '允许值为 [0, 0.0]（宽松比较）'],
            array_column($descriptions->describe($group, [])['rules'], 'description'),
        );
    }

    public function testUnlimitedRuleOptionsOnlyAffectDefaultDescriptions(): void
    {
        $doc = new RuleDescription();
        $group = RuleGroup::compile([new IsFile(), new IsUrl(), new Equal(null), new InArray([])]);
        $rules = $doc->describe($group, [])['rules'];
        self::assertSame([
            '上传成功，最大字节数 不限，扩展名 不限',
            '必须为有效 URL，协议不限',
            '必须等于 null',
            '允许值为 []',
        ], array_column($rules, 'description'));
        self::assertSame(['maxSize' => null, 'allowExt' => []], $rules[0]['params']);
        self::assertSame(['schemes' => []], $rules[1]['params']);

        $custom = new RuleDescription(['IsFile' => '{maxSize}/{allowExt}', 'IsUrl' => '{schemes}']);
        $overrides = $custom->describe($group, [])['rules'];
        self::assertSame('null/[]', $overrides[0]['description']);
        self::assertSame('[]', $overrides[1]['description']);

        $limited = RuleGroup::compile([new IsFile(0), new IsUrl(['https'])]);
        self::assertSame(['上传成功，最大字节数 0，扩展名 不限', '必须为有效 URL，协议限制 ["https"]'],
            array_column($doc->describe($limited, [])['rules'], 'description'));
        $extension = RuleGroup::compile([new IsFile(allowExt: ['JPG'])]);
        self::assertSame('上传成功，最大字节数 不限，扩展名 ["jpg"]', $doc->describe($extension, [])['rules'][0]['description']);
    }

    public function testHeaderDecodingPreservesChildKeysAndListSemantics(): void
    {
        $schema = ControllerSchema::get(FilterApi::class);
        $action = $schema->actions['search'];
        $request = (new Request())->withHeader('x-filter', '{"token":"A","Token":"B","ids":["1","2"]}');
        $messages = new ValidationMessage();
        $binder = new ArgumentBinder(new RequestInput($request, $messages), $messages);
        [$filter] = $binder->arguments($action->method);
        self::assertSame(['primary' => 'A', 'secondary' => 'B', 'ids' => [1, 2]], $filter->toArray());

        $children = (new RequestSchema())->build($schema, $action)['fields'][0]['fields'];
        self::assertSame(['token', 'Token', 'ids'], array_column($children, 'key'));
        self::assertSame('token', $children[1]['rules'][0]['params']['field']);
        self::assertSame(['HEADER'], $children[2]['sources']);
        self::assertSame('int', $children[2]['items']['type']);
        self::assertNull(DtoSchema::get(HeaderFilter::class)['ids']->sources);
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

        $messages = new ValidationMessage();
        $binder = new ArgumentBinder(new RequestInput(new Request(), $messages), $messages);
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('invalid[0]');
        $binder->arguments($action->method);
    }

    public function testNamedComparisonsUseSameParametersInDocsAndMessages(): void
    {
        $schema = ControllerSchema::get(VersionApi::class);
        $fields = (new RequestSchema())->build($schema, $schema->actions['read'])['fields'];
        self::assertSame(['compare' => 1], $fields[0]['rules'][0]['params']);
        self::assertSame(['compare' => null], $fields[1]['rules'][0]['params']);
        self::assertSame('必须等于 1', $fields[0]['rules'][0]['description']);
        self::assertSame('不能等于 null', $fields[1]['rules'][0]['description']);
        self::assertSame(1, VersionInput::validate(['version' => '1', 'name' => 'ok'])->version);
        foreach ([
            [['version' => 2, 'name' => 'ok'], 'version 必须等于 1'],
            [['version' => 1, 'name' => null], 'name 不能等于 null'],
        ] as [$input, $expected]) {
            try {
                VersionInput::validate($input);
                self::fail('Expected comparison failure');
            } catch (ParamValidateFail $e) {
                self::assertSame($expected, $e->getMessage());
            }
        }
    }
}
