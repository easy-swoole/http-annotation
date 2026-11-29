<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\ValidateFuncInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\DistinctInArray;
use EasySwoole\HttpAnnotation\Validator\EqualWithColumn;
use EasySwoole\HttpAnnotation\Validator\Func;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\IsList;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\MultipleOf;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\Required;
use EasySwoole\HttpAnnotation\Validator\RequiredIf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class NestedValidationTest extends TestCase
{
    private function parse(Param $definition, mixed $value, ?string $map = null): Param
    {
        $param = clone $definition;
        $request = new Request();
        $request->withQueryParams([$param->name => $value]);
        $param->parsedValue($request);
        AbstractValidator::validateParam(new ValidateRequest($param, $request), $map ?? ChineseMap::class);
        return $param;
    }

    public function testNestedDtoHydrationDefaultsAndAsArrayMode(): void
    {
        $definition = new ListParam('boxes', itemClass: NestedBoxDto::class);
        $value = [['id' => '0', 'detail' => ['count' => '2'], 'extra' => 'kept']];

        $parsed = $this->parse($definition, $value);
        $boxes = $parsed->parsedValue();
        self::assertCount(1, $boxes);
        self::assertInstanceOf(NestedBoxDto::class, $boxes[0]);
        self::assertSame(0, $boxes[0]->id);
        self::assertTrue($boxes[0]->enabled);
        self::assertNull($boxes[0]->optional);
        self::assertInstanceOf(NestedDetailDto::class, $boxes[0]->detail);
        self::assertSame(2, $boxes[0]->detail->count);

        // asArray 模式保留未知字段并省略 ignorePassArgWhenNotSet
        $arrayDefinition = new ListParam('boxes', itemClass: NestedBoxArrayDto::class, asArray: true);
        $arrayParsed = $this->parse($arrayDefinition, $value);
        self::assertSame([['id' => 0, 'detail' => ['count' => 2], 'extra' => 'kept', 'enabled' => true]], $arrayParsed->parsedValue());
        self::assertNull($definition->parsedValue());
        self::assertFalse($definition->hasSet());
    }

    #[DataProvider('invalidStructures')]
    public function testStructuralTypesAreChecked(string $kind, mixed $value): void
    {
        $definition = $kind === 'object'
            ? new ObjectParam('data', class: EmptyDto::class)
            : new ListParam('data');
        try {
            $this->parse($definition, $value);
            self::fail('Expected structural failure');
        } catch (ParamValidateFail $exception) {
            self::assertInstanceOf($kind === 'object' ? IsObject::class : IsList::class, $exception->getFailRule());
            self::assertSame('data', $exception->getParamName());
        }
    }

    public static function invalidStructures(): array
    {
        return [
            ['object', 'text'], ['object', 1], ['object', true], ['object', new stdClass()],
            ['object', [1, 2]], ['list', 'text'], ['list', 1], ['list', false],
            ['list', ['id' => 1]], ['list', [1 => 'a']], ['list', new stdClass()],
        ];
    }

    public function testScalarListConversionAndValidation(): void
    {
        $definition = new ListParam(
            name: 'ids',
            validate: [new DistinctInArray()],
            itemType: ParamType::INT,
            itemValidate: [new Integer(), new Min(1)],
        );
        self::assertSame([1, 2, 3], $this->parse($definition, ['1', '2', 3])->parsedValue());

        try {
            $this->parse($definition, ['1', 'bad']);
            self::fail('Expected scalar item failure');
        } catch (ParamValidateFail $exception) {
            self::assertSame('ids[1]', $exception->getParamName());
            self::assertInstanceOf(Integer::class, $exception->getFailRule());
            self::assertStringStartsWith('ids[1] 必须为整数', $exception->getMessage());
        }
    }

    public function testListTreatsNullItemAsUnsetConsistentWithOptionalAndRequired(): void
    {
        $optionalList = new ListParam('ids', itemType: ParamType::INT, itemValidate: [new Optional(), new Integer()]);
        self::assertSame([1, null, 2], $this->parse($optionalList, ['1', null, 2])->parsedValue());

        $requiredList = new ListParam('ids', itemValidate: [new Required()]);
        try {
            $this->parse($requiredList, [1, null]);
            self::fail('Expected null list item to fail Required');
        } catch (ParamValidateFail $exception) {
            self::assertSame('ids[1]', $exception->getParamName());
            self::assertInstanceOf(Required::class, $exception->getFailRule());
        }
    }

    public function testEmptyContainersAndOptionalMissingObjects(): void
    {
        self::assertInstanceOf(EmptyDto::class, $this->parse(new ObjectParam('data', class: EmptyDto::class), [])->parsedValue());
        self::assertSame([], $this->parse(new ListParam('data'), [])->parsedValue());

        $definition = new ObjectParam('data', class: OptionalNestedHolderDto::class, asArray: true);
        self::assertSame([], $this->parse($definition, [])->parsedValue());
    }

    public function testNonNullableObjectParamAutoCreatesFreshInstanceWhileNullableStaysNull(): void
    {
        $definition = new ObjectParam('order', class: AutoCreateHolderDto::class);
        /** @var AutoCreateHolderDto $first */
        $first = $this->parse($definition, [])->parsedValue();
        /** @var AutoCreateHolderDto $second */
        $second = $this->parse($definition, [])->parsedValue();

        // 非可空属性自动创建独立新实例；可空 + Optional 保持 null 不创建
        self::assertInstanceOf(DefaultConfigDto::class, $first->config);
        self::assertSame(30, $first->config->timeout);
        self::assertInstanceOf(DefaultConfigDto::class, $second->config);
        self::assertNotSame($first->config, $second->config);
        self::assertNull($first->optionalConfig);

        // 非可空属性若显式配置 Required，缺省仍先被 Required 拦截
        try {
            $this->parse(new ObjectParam('order', class: RequiredObjectHolderDto::class), []);
            self::fail('Expected Required failure');
        } catch (ParamValidateFail $exception) {
            self::assertSame('order.config', $exception->getParamName());
            self::assertInstanceOf(Required::class, $exception->getFailRule());
        }

        // 非可空属性未配 Required，但内部子字段必填时，自动进入子字段并精准报错
        try {
            $this->parse(new ObjectParam('order', class: NonNullableRequiredChildHolderDto::class), []);
            self::fail('Expected child Required failure');
        } catch (ParamValidateFail $exception) {
            self::assertSame('order.detail.id', $exception->getParamName());
            self::assertInstanceOf(Required::class, $exception->getFailRule());
        }
    }

    public function testNestedFailureReportsFullPathLeafRuleAndMessageMap(): void
    {
        $definition = new ListParam('boxes', itemClass: DeepFailureOuterDto::class);
        try {
            $this->parse($definition, [['detail' => ['id' => '1']], ['detail' => ['id' => 'bad']]]);
            self::fail('Expected nested validation failure');
        } catch (ParamValidateFail $exception) {
            self::assertSame('boxes[1].detail.id', $exception->getParamName());
            self::assertInstanceOf(Integer::class, $exception->getFailRule());
            self::assertStringStartsWith('错误字段 boxes[1].detail.id', $exception->getMessage());
        }
    }

    public function testSiblingScopeAndConditionalRequired(): void
    {
        $definition = new ListParam('boxes', itemClass: SiblingScopeDto::class, asArray: true);
        self::assertSame(
            [['copy' => 1, 'ref' => 1], ['copy' => 2, 'ref' => 2]],
            $this->parse($definition, [['copy' => '1', 'ref' => '1'], ['copy' => '2', 'ref' => '2']])->parsedValue()
        );

        $insuredDef = new ListParam('boxes', itemClass: InsuredBoxDto::class, asArray: true);
        $data = [['value' => '0', 'insured' => 'true'], ['insured' => 'false']];
        self::assertSame(
            [['value' => 0, 'insured' => true], ['insured' => false, 'value' => null]],
            $this->parse($insuredDef, $data)->parsedValue()
        );

        try {
            $this->parse($insuredDef, [['insured' => 'true']]);
            self::fail('Expected conditional required failure');
        } catch (ParamValidateFail $exception) {
            self::assertSame('boxes[0].value', $exception->getParamName());
        }
    }

    public function testListClonesStatefulRulesForEveryItemAndRequest(): void
    {
        $callback = new NestedCountingCallback();
        $definition = new ListParam('items', itemValidate: [new Func($callback)]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            self::assertSame([1, 2, 3], $this->parse($definition, [1, 2, 3])->parsedValue());
        }
        self::assertSame(0, $callback->calls);
    }

    public function testNestedMultiDimensionalListAndSelfReferencingDepthLimit(): void
    {
        $matrix = new ListParam('matrix', itemList: new ListParam(itemType: ParamType::INT, itemValidate: [new Integer()]));
        self::assertSame([[1, 2], [3]], $this->parse($matrix, [['1', 2], ['3']])->parsedValue());

        // 自引用树形 DTO 正常支持多层，超出 32 层抛出 Annotation
        $nodeDef = new ObjectParam('root', class: RecursiveNodeDto::class);
        $valid = ['name' => 'leaf'];
        for ($i = 0; $i < 5; $i++) {
            $valid = ['name' => "level-{$i}", 'child' => $valid];
        }
        $parsedNode = $this->parse($nodeDef, $valid)->parsedValue();
        self::assertInstanceOf(RecursiveNodeDto::class, $parsedNode);
        self::assertSame('level-4', $parsedNode->name);

        $tooDeep = ['name' => 'leaf'];
        for ($i = 0; $i < 33; $i++) {
            $tooDeep = ['name' => "level-{$i}", 'child' => $tooDeep];
        }
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('32');
        $this->parse($nodeDef, $tooDeep);
    }

    public function testXmlSingleItemListNormalization(): void
    {
        // 每个请求运行在独立协程中，避免共享 ArgContext 协程请求体缓存。
        CoroutineRunner::run(function (): void {
            // XML 单元素对象列表
            $singleXml = '<root><item><id>1</id></item></root>';
            $request = new Request();
            $request->withBody(new Stream($singleXml));
            $param = new ListParam('item', from: ParamFrom::XML, itemClass: SimpleIdDto::class);
            $param->parsedValue($request);
            AbstractValidator::validateParam(new ValidateRequest($param, $request), ChineseMap::class);
            $result = $param->parsedValue();
            self::assertCount(1, $result);
            self::assertInstanceOf(SimpleIdDto::class, $result[0]);
            self::assertSame(1, $result[0]->id);
        });

        CoroutineRunner::run(function (): void {
            // XML 多元素对象列表
            $multiXml = '<root><item><id>1</id></item><item><id>2</id></item></root>';
            $request2 = new Request();
            $request2->withBody(new Stream($multiXml));
            $param2 = new ListParam('item', from: ParamFrom::XML, itemClass: SimpleIdDto::class);
            $param2->parsedValue($request2);
            AbstractValidator::validateParam(new ValidateRequest($param2, $request2), ChineseMap::class);
            $result2 = $param2->parsedValue();
            self::assertCount(2, $result2);
            self::assertSame(2, $result2[1]->id);
        });

        CoroutineRunner::run(function (): void {
            // XML 单元素标量列表
            $scalarXml = '<root><id>42</id></root>';
            $request3 = new Request();
            $request3->withBody(new Stream($scalarXml));
            $param3 = new ListParam('id', from: ParamFrom::XML, itemType: ParamType::INT, itemValidate: [new Integer()]);
            $param3->parsedValue($request3);
            AbstractValidator::validateParam(new ValidateRequest($param3, $request3), ChineseMap::class);
            self::assertSame([42], $param3->parsedValue());
        });

        CoroutineRunner::run(function (): void {
            // XML 空标签在 STRING 字段下转为空字符串 ''，JSON 空数组不受影响
            $emptyTagXml = '<root><remark></remark><note/></root>';
            $xmlRequest = new Request();
            $xmlRequest->withBody(new Stream($emptyTagXml));
            $remark = new Param('remark', from: ParamFrom::XML, type: ParamType::STRING);
            $note = new Param('note', from: ParamFrom::XML, type: ParamType::STRING);
            self::assertSame('', $remark->parsedValue($xmlRequest));
            self::assertSame('', $note->parsedValue($xmlRequest));

            $jsonRequest = new Request();
            $jsonRequest->withBody(new Stream('{"remark":[]}'));
            $jsonRemark = new Param('remark', from: ParamFrom::JSON, type: ParamType::STRING);
            self::assertSame([], $jsonRemark->parsedValue($jsonRequest));
        });
    }

    public function testInvalidNestedDefinitionsAreRejected(): void
    {
        foreach ([
            static fn() => new ObjectParam('x', class: 'NonExistentDtoClass'),
            static fn() => new ListParam('x', itemClass: 'NonExistentDtoClass'),
            static fn() => new ListParam('x', itemClass: EmptyDto::class, itemType: ParamType::INT),
            static fn() => new ListParam('x', itemValidate: [new Optional(), new Required()]),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected Annotation exception');
            } catch (Annotation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDimensionsAcceptIntegersAndThreeDecimalPlaces(): void
    {
        $definition = new ObjectParam('box', class: DimensionDto::class, asArray: true);
        foreach ([11, '11', '1.234'] as $value) {
            self::assertSame(['length' => (float)$value], $this->parse($definition, ['length' => $value])->parsedValue());
        }
        $this->expectException(ParamValidateFail::class);
        $this->parse($definition, ['length' => '1.2345']);
    }

    public function testAbstractDtoHydratesThroughSplBeanWithInitializeAndToArray(): void
    {
        $definition = new ObjectParam('order', class: SplBeanOrderDto::class);
        /** @var SplBeanOrderDto $dto */
        $dto = $this->parse($definition, [
            'first_name' => 'Zhang',
            'last_name' => 'San',
            'address' => ['city' => 'Xiamen'],
            'items' => [
                ['sku' => 'A1', 'qty' => '2'],
                ['sku' => 'B2', 'qty' => '3'],
            ],
        ])->parsedValue();

        self::assertInstanceOf(SplBeanOrderDto::class, $dto);
        self::assertSame('Zhang San', $dto->fullName);
        self::assertSame('Xiamen', $dto->address->city);
        self::assertCount(2, $dto->items);
        self::assertSame([
            'firstName' => 'Zhang',
            'lastName' => 'San',
            'fullName' => 'Zhang San',
            'address' => ['city' => 'Xiamen'],
            'items' => [
                ['sku' => 'A1', 'qty' => 2],
                ['sku' => 'B2', 'qty' => 3],
            ],
        ], $dto->toArray());
        self::assertStringContainsString('"city":"Xiamen"', (string)$dto);
    }

    public function testExplicitNullInObjectParamIsNotReplacedByDefaultValue(): void
    {
        $definition = new ObjectParam('holder', class: ExplicitNullHolderDto::class);
        /** @var ExplicitNullHolderDto $dto */
        $dto = $this->parse($definition, ['nickname' => null])->parsedValue();
        self::assertNull($dto->nickname);
        self::assertNull($dto->noDefaultNullable);

        // 未传可空无默认值且 ignorePassArgWhenNotSet=true 的字段，应初始化为 null 而不是未初始化
        /** @var ExplicitNullHolderDto $emptyDto */
        $emptyDto = $this->parse($definition, [])->parsedValue();
        self::assertSame('guest', $emptyDto->nickname);
        self::assertNull($emptyDto->noDefaultNullable);

        // 非空 ObjectParam 显式传 null 应校验失败，而不是当作未传自动创建默认对象
        $autoHolder = new ObjectParam('auto', class: AutoCreateHolderDto::class);
        try {
            $this->parse($autoHolder, ['config' => null]);
            self::fail('Expected explicit null on non-nullable ObjectParam to fail');
        } catch (ParamValidateFail) {
            $this->addToAssertionCount(1);
        }

        // 嵌套字段显式传 null 必须被 Required 拒绝
        $requiredDto = new ObjectParam('req', class: RequiredIdDto::class);
        try {
            $this->parse($requiredDto, ['id' => null]);
            self::fail('Expected explicit null on Required nested field to fail');
        } catch (ParamValidateFail $e) {
            self::assertSame('Required', $e->getFailRule()::ruleName());
        }

        // 自定义构造器的 SplBean 子类不应把整个 $propData 误传给第一个构造参数
        $customCtorDef = new ObjectParam('custom', class: CustomCtorSplBeanDto::class);
        /** @var CustomCtorSplBeanDto $customDto */
        $customDto = $this->parse($customCtorDef, ['name' => 'ok', 'tags' => ['a', 'b']])->parsedValue();
        self::assertSame('ok', $customDto->name);
        self::assertSame(['a', 'b'], $customDto->tags);
        self::assertSame([], $customDto->ctorReceived);

        // 重写 execute() 的自定义验证器不得被绕过
        $customRule = new CustomExecuteOverrideValidator();
        $param = new Param('x', validate: [$customRule]);
        $param->parseValue('val', true);
        try {
            \EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator::validateParam(
                new ValidateRequest($param, new Request(), ['x' => $param])
            );
            self::fail('Expected overridden execute() to reject');
        } catch (ParamValidateFail) {
            self::assertTrue($customRule->executeCalled);
        }

        // 省略字段时，构造器已初始化的可空属性必须保留构造器设置的值，不能被覆盖为 null
        $ctorInitDef = new ObjectParam('ctorInit', class: CtorInitializedNullableDto::class);
        /** @var CtorInitializedNullableDto $ctorInitDto */
        $ctorInitDto = $this->parse($ctorInitDef, [])->parsedValue();
        self::assertSame('guest', $ctorInitDto->name);

        // 非可空无默认值 ObjectParam 不能同时启用 ignorePassArgWhenNotSet
        try {
            $this->parse(new ObjectParam('conflict', class: ConflictingIgnoreObjectDto::class), []);
            self::fail('Expected Annotation exception for conflicting ignorePassArgWhenNotSet');
        } catch (Annotation $e) {
            self::assertStringContainsString('ignorePassArgWhenNotSet', $e->getMessage());
        }

        // 但无条件 Required 的非可空 ObjectParam 允许搭配 ignorePassArgWhenNotSet
        /** @var RequiredIgnoreObjectDto $reqIgnoreDto */
        $reqIgnoreDto = $this->parse(new ObjectParam('reqIgnore', class: RequiredIgnoreObjectDto::class), ['config' => []])->parsedValue();
        self::assertSame(30, $reqIgnoreDto->config->timeout);

        // 非可空标量字段显式传入 null 时应在校验阶段拒绝，返回具体字段路径；未传 key 时仍保留默认值
        $nonNullScalarDef = new ObjectParam('scalar', class: NonNullableScalarDto::class);
        /** @var NonNullableScalarDto $defaultScalar */
        $defaultScalar = $this->parse($nonNullScalarDef, ['name' => 'ok'])->parsedValue();
        self::assertSame('guest', $defaultScalar->role);

        foreach (['name', 'role'] as $field) {
            try {
                $this->parse($nonNullScalarDef, [$field => null]);
                self::fail("Expected explicit null on non-nullable scalar {$field} to fail");
            } catch (ParamValidateFail $e) {
                self::assertSame('scalar.' . $field, $e->getParamName());
            }
        }

        // 同一轮 validateParam() 中跳过判定仅评估一次，被后续规则 execute() 复用
        $countingSkip = new CountingSkipConditionValidator();
        $multiRuleParam = new Param('num', validate: [$countingSkip, new Integer(), new Min(1)]);
        $multiRuleParam->parseValue('5', true);
        self::assertTrue(\EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator::validateParam(
            new ValidateRequest($multiRuleParam, new Request(), ['num' => $multiRuleParam])
        ));
        self::assertSame(1, $countingSkip->skipChecks);

        // validateParam() 退出后必须恢复 skipValidationCache，复用同一 ValidateRequest 调用 execute() 不得命中过期缓存
        $intRule = new Integer();
        $reusedParam = new Param('age', validate: [new Optional(), $intRule]);
        $reusedParam->parseValue(null, false);
        $reusedRequest = new ValidateRequest($reusedParam, new Request(), ['age' => $reusedParam]);
        self::assertFalse(\EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator::validateParam($reusedRequest));
        $reusedParam->parseValue('invalid', true);
        self::assertFalse($intRule->execute($reusedRequest));
    }
}

class EmptyDto {}

class SimpleIdDto
{
    #[Param(validate: [new Required(), new Integer()])]
    public int $id;
}

class NestedDetailDto
{
    #[Param]
    public int $count;
}

class NestedBoxDto
{
    #[Param(from: [ParamFrom::HEADER], validate: [new Required(), new Integer()])]
    public int $id;

    #[Param]
    public bool $enabled = true;

    #[Param(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $optional = null;

    #[ObjectParam]
    public NestedDetailDto $detail;
}

class NestedBoxArrayDto
{
    #[Param(validate: [new Required(), new Integer()])]
    public int $id;

    #[Param]
    public bool $enabled = true;

    #[Param(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $optional = null;

    #[ObjectParam(class: NestedDetailDto::class, asArray: true)]
    public array $detail = [];
}

class RequiredIdDto
{
    #[Param(validate: [new Required()])]
    public string $id;
}

class OptionalNestedHolderDto
{
    #[ObjectParam(class: RequiredIdDto::class, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?RequiredIdDto $detail = null;
}

class DeepFailureInnerDto
{
    #[Param(validate: [new Integer('错误字段 {#validateParam}')])]
    public int $id;
}

class DeepFailureOuterDto
{
    #[ObjectParam]
    public DeepFailureInnerDto $detail;
}

class SiblingScopeDto
{
    #[Param(validate: [new EqualWithColumn('ref', true)])]
    public int $copy;

    #[Param(validate: [new Required()])]
    public int $ref;
}

class InsuredBoxDto
{
    #[Param(validate: [new RequiredIf('insured', true, true)])]
    public ?int $value = null;

    #[Param]
    public bool $insured = false;
}

class DimensionDto
{
    #[Param(validate: [new Min(0.001), new MultipleOf(0.001)])]
    public float $length;
}

class RecursiveNodeDto
{
    #[Param(validate: [new Required()])]
    public string $name;

    #[ObjectParam(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?RecursiveNodeDto $child = null;
}

class NestedCountingCallback implements ValidateFuncInterface
{
    public int $calls = 0;
    public function execute(ValidateRequest $validateRequest): bool { return ++$this->calls === 1; }
    public function functionName(): string { return 'nested counter'; }
}

class DefaultConfigDto
{
    #[Param]
    public int $timeout = 30;
}

class AutoCreateHolderDto
{
    #[ObjectParam]
    public DefaultConfigDto $config;

    #[ObjectParam(validate: [new Optional()])]
    public ?DefaultConfigDto $optionalConfig = null;
}

class RequiredObjectHolderDto
{
    #[ObjectParam(validate: [new Required()])]
    public DefaultConfigDto $config;
}

class NonNullableRequiredChildHolderDto
{
    #[ObjectParam]
    public RequiredIdDto $detail;
}

class SplBeanAddressDto extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    #[Param(validate: [new Required()])]
    public string $city;
}

class SplBeanItemDto extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    #[Param(validate: [new Required()])]
    public string $sku;

    #[Param(validate: [new Required(), new Integer()])]
    public int $qty;
}

class SplBeanOrderDto extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    #[Param(name: 'first_name', validate: [new Required()])]
    public string $firstName;

    #[Param(name: 'last_name', validate: [new Required()])]
    public string $lastName;

    public string $fullName = '';

    #[\EasySwoole\Spl\Attribute\ConvertBean(SplBeanAddressDto::class)]
    #[ObjectParam]
    public SplBeanAddressDto $address;

    /** @var list<SplBeanItemDto> */
    #[ListParam(itemClass: SplBeanItemDto::class)]
    public array $items = [];

    protected function initialize(): void
    {
        $this->fullName = trim($this->firstName . ' ' . $this->lastName);
    }
}

class ExplicitNullHolderDto extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    #[Param(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $nickname = 'guest';

    #[Param(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $noDefaultNullable;
}

class CustomCtorSplBeanDto extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    public array $ctorReceived = [];

    #[Param(validate: [new Required()])]
    public string $name = '';

    #[ListParam(itemType: ParamType::STRING)]
    public array $tags = [];

    public function __construct(array $initialTags = [])
    {
        $this->ctorReceived = $initialTags;
        parent::__construct();
    }
}

class CustomExecuteOverrideValidator extends \EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator
{
    public bool $executeCalled = false;

    public function execute(ValidateRequest $request): bool
    {
        $this->executeCalled = true;
        return false;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'CustomExecuteOverride';
    }
}

class CtorInitializedNullableDto
{
    #[Param(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $name;

    public function __construct()
    {
        $this->name = 'guest';
    }
}

class ConflictingIgnoreObjectDto
{
    #[ObjectParam(ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;
}

class RequiredIgnoreObjectDto
{
    #[ObjectParam(validate: [new Required()], ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;
}

class NonNullableScalarDto
{
    #[Param]
    public string $name;

    #[Param]
    public string $role = 'guest';
}

class CountingSkipConditionValidator extends \EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator implements \EasySwoole\HttpAnnotation\Validator\AbstractInterface\SkipConditionInterface
{
    public int $skipChecks = 0;

    public function shouldSkip(ValidateRequest $validateRequest): ?bool
    {
        $this->skipChecks++;
        return false;
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        return true;
    }

    public static function ruleName(): string
    {
        return 'CountingSkipCondition';
    }
}
