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
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\ValidateFuncInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\DistinctInArray;
use EasySwoole\HttpAnnotation\Validator\EqualWithColumn;
use EasySwoole\HttpAnnotation\Validator\Func;
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenEmpty;
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenValueInArray;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\IsList;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\MultipleOf;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\OptionalIfParamMiss;
use EasySwoole\HttpAnnotation\Validator\Required;
use EasySwoole\HttpAnnotation\Validator\RequiredIf;
use EasySwoole\HttpAnnotation\Validator\WhenColumnValueInArray;
use EasySwoole\HttpAnnotation\Validator\OptionalIfParamValInArray;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function testSiblingComparisonsUseStableValuesInEitherOrder(): void
    {
        foreach ([false, true] as $reverse) {
            $fields = [
                'a' => new ObjectParam('a', class: NestedDetailDto::class),
                'b' => new ObjectParam('b', class: NestedDetailDto::class, validate: [new EqualWithColumn('a', strict: true)]),
                'ids' => new ListParam('ids', itemType: ParamType::INT),
                'copy' => new ListParam('copy', itemType: ParamType::INT, validate: [new EqualWithColumn('ids', strict: true)]),
            ];
            $fields['a']->parseValue(['count' => '1']);
            $fields['b']->parseValue(['count' => '1']);
            $fields['ids']->parseValue(['1']);
            $fields['copy']->parseValue(['1']);
            foreach ($reverse ? array_reverse($fields) : $fields as $field) {
                AbstractValidator::validateParam(new ValidateRequest($field, allDefineParams: $fields));
            }
            self::assertSame(['count' => '1'], $fields['a']->validationValue());
            self::assertSame(1, $fields['a']->parsedValue()->count);
            self::assertSame(['1'], $fields['ids']->validationValue());
            self::assertSame([1], $fields['ids']->parsedValue());
            self::assertNull((clone $fields['ids'])->validationValue());
        }
    }

    public function testBranchSkipAndCallbackSeeTheOriginalSiblingStructure(): void
    {
        $ids = $this->parse(new ListParam('ids', itemType: ParamType::INT), ['1']);
        $calls = 0;
        $check = new Func(static function (ValidateRequest $request) use (&$calls): bool {
            $calls++;
            return $request->allDefineParams['ids']->validationValue() === ['1'];
        });
        $branch = new Param('value', validate: [
            new WhenColumnValueInArray('ids', [['1']], [$check], [new Required()], strict: true),
        ]);
        self::assertTrue(AbstractValidator::validateParam(new ValidateRequest($branch, allDefineParams: ['ids' => $ids])));
        self::assertSame(1, $calls);

        $object = $this->parse(new ObjectParam('object', class: NestedDetailDto::class), ['count' => '1']);
        $optional = new Param('value', validate: [new OptionalIfParamValInArray('object', [['count' => '1']]), new Integer()]);
        self::assertFalse(AbstractValidator::validateParam(new ValidateRequest($optional, allDefineParams: ['object' => $object])));
    }

    public function testNestedSiblingComparisonsPreserveChildTypes(): void
    {
        $input = ['first' => ['count' => '2'], 'second' => ['count' => '2']];
        $definition = new ObjectParam('pair', class: SiblingPairDto::class);
        $pair = $this->parse($definition, $input)->parsedValue();
        self::assertSame(2, $pair->second->count);
        $input['second']['count'] = '3';
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('pair.second');
        $this->parse($definition, $input);
    }

    public function testPromotedRequestDefaultsApplyBeforeValidationInBothModes(): void
    {
        $definition = new ObjectParam('item', class: PromotedRequestDto::class);
        $dto = $this->parse($definition, [])->parsedValue();
        self::assertSame(42, $dto->stock);
        self::assertNull($dto->label);
        $definition->asArray = true;
        self::assertSame(['stock' => 42, 'label' => null], $this->parse($definition, [])->parsedValue());
        self::assertSame(['stock' => 0, 'label' => 'x'], $this->parse($definition, ['stock' => '0', 'label' => 'x'])->parsedValue());
    }

    #[TestWith([InvalidPromotedObject::class, 'default value'])]
    #[TestWith([InvalidNullableObject::class, 'default value'])]
    #[TestWith([InvalidAttributeObject::class, 'default value'])]
    #[TestWith([InvalidListDefault::class, 'default value'])]
    #[TestWith([OverriddenObjectDefault::class, 'default value'])]
    #[TestWith([OverriddenListDefault::class, 'default value'])]
    #[TestWith([ThrowingOverriddenDefault::class, 'cannot evaluate default value'])]
    #[TestWith([ReadonlyInput::class, 'readonly'])]
    #[TestWith([InvalidOptionalObject::class, 'Optional'])]
    #[TestWith([InvalidConditionalObject::class, 'OptionalIfParamMiss'])]
    #[TestWith([InvalidIgnoreObject::class, 'IgnoreValidatorWhenValueInArray'])]
    #[TestWith([UnionArrayConfig::class, 'array|int'])]
    #[TestWith([UnionObjectConfig::class, 'DefaultConfigDto|int'])]
    #[TestWith([NullableUnionConfig::class, 'array|string|null'])]
    #[TestWith([MixedObjectConfig::class, 'mixed'])]
    #[TestWith([ScalarObjectConfig::class, 'int'])]
    #[TestWith([UntypedObjectConfig::class, 'untyped'])]
    #[TestWith([ArrayInObjectMode::class, 'asArray=false'])]
    #[TestWith([ObjectInArrayMode::class, 'asArray=true'])]
    #[TestWith([MissingArrayDtoClass::class, 'must specify a DTO class'])]
    #[TestWith([IncompatibleObjectConfig::class, RequiredIdDto::class])]
    #[TestWith([ScalarListConfig::class, 'ListParam requires array or ?array, got string'])]
    #[TestWith([MixedListConfig::class, 'got mixed'])]
    #[TestWith([UntypedListConfig::class, 'got untyped'])]
    #[TestWith([UnionListConfig::class, 'got array|int'])]
    #[TestWith([IterableListConfig::class, 'got iterable'])]
    #[TestWith([ParentlessRequest::class, 'parent type requires a parent class'])]
    public function testInvalidDtoDeclarationsFailWhenReadingFields(string $class, string $reason): void
    {
        try {
            DtoSchemaCache::getInstance()->getFields($class);
            self::fail('Invalid field was accepted');
        } catch (Annotation $error) {
            self::assertStringContainsString($class . '::$config', $error->getMessage());
            self::assertStringContainsString($reason, $error->getMessage());
        }
    }

    #[TestWith([[], true, false, 'fallback'])]
    #[TestWith([['key' => null], false, false, null])]
    #[TestWith([['key' => ''], false, true, ''])]
    #[TestWith([['key' => 0], false, true, 0])]
    #[TestWith([['key' => '0'], false, true, '0'])]
    #[TestWith([['key' => false], false, true, false])]
    #[TestWith([['key' => []], false, true, []])]
    public function testNestedFieldPresenceBeforeAndAfterConversion(array $input, bool $missing, bool $hasSet, mixed $expected): void
    {
        $param = new Param('key', value: 'fallback', type: null);
        $param->parseField($input);
        self::assertSame($missing, $param->fieldMissing());
        self::assertSame($hasSet, $param->hasSet());
        self::assertSame($expected, $param->validationValue());
        self::assertSame($expected, $param->parsedValue());
        self::assertFalse((clone $param)->fieldMissing());

        $param->type = ParamType::NULL_WHILE_EMPTY;
        $param->parseField($input);
        self::assertSame($missing, $param->fieldMissing());
        self::assertSame($hasSet, $param->hasSet());
        self::assertSame(in_array($expected, ['', []], true) ? null : $expected, $param->parsedValue());
    }

    #[TestWith(['value', ['timeout' => '8']])]
    #[TestWith(['request', ['timeout' => '8']])]
    #[TestWith(['root', ['timeout' => '8']])]
    #[TestWith(['value', [1]])]
    #[TestWith(['request', [1]])]
    #[TestWith(['root', [1]])]
    public function testDeferredArrayOnlyDefaultsWhenItsParentLacksTheField(string $source, array $input): void
    {
        $param = clone DtoSchemaCache::getInstance()->getFields(DeferredConfigHolder::class)['optional'];
        $request = new Request();
        $request->withQueryParams($source === 'root' ? $input : ['optional' => $input]);
        $context = new ValidateRequest($param, $request);
        match ($source) {
            'value' => $param->parseValue($input),
            'request' => $param->parsedValue($request),
            'root' => $param->parseRootValue($request, $context),
        };
        self::assertFalse($param->fieldMissing());
        if (array_is_list($input)) {
            $this->expectException(ParamValidateFail::class);
            $this->expectExceptionMessage('optional');
        }
        AbstractValidator::validateParam($context);
        self::assertSame(['timeout' => 8], $param->parsedValue());
    }

    public function testObjectTypesAllowCompatibleClassesAndLeavePlainParamsUnchanged(): void
    {
        $definition = new ObjectParam('user', class: CompatibleConfigHolder::class);
        $dto = $this->parse($definition, ['filter' => 0, 'config' => ['base' => []]])->parsedValue();
        self::assertSame(0, $dto->filter);
        self::assertInstanceOf(ExtendedConfigDto::class, $dto->config);
        self::assertInstanceOf(DefaultConfigDto::class, $dto->config->base);
        self::assertSame(30, $dto->config->base->timeout);
    }

    public function testAutoCreatedObjectKeepsEmptyArrayForLocalAndSiblingRules(): void
    {
        $definition = new ObjectParam('user', class: AutoCreatedSiblingHolder::class);
        $dto = $this->parse($definition, ['token' => 'ok'])->parsedValue();
        self::assertSame(30, $dto->config->timeout);
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('user.token');
        $this->parse($definition, []);
    }

    public function testPromotedObjectsAreFreshAndBranchSkipDoesNotSkipHydration(): void
    {
        $definition = new ObjectParam('user', class: PromotedConfigHolder::class);
        $first = $this->parse($definition, ['mode' => 0])->parsedValue();
        $first->config->timeout = 1;
        $second = $this->parse($definition, ['mode' => 0])->parsedValue();
        self::assertNotSame($first->config, $second->config);
        self::assertSame(30, $second->config->timeout);

        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('user.config.id');
        $this->parse(new ObjectParam('user', class: PromotedRequiredHolder::class), []);
    }

    public function testSkippedObjectIsNullOnlyWhenConvertingToDto(): void
    {
        $definition = new ObjectParam('user', class: SkippedConfigHolder::class);
        $dto = $this->parse($definition, ['config' => [], 'raw' => [], 'byValue' => 0])->parsedValue();
        self::assertNull($dto->config);
        self::assertNull($dto->byValue);
        self::assertNull($dto->conditional);
        self::assertSame([], $dto->raw);
        $dto = $this->parse($definition, ['config' => ['timeout' => '5']])->parsedValue();
        self::assertSame(5, $dto->config->timeout);
        $definition->asArray = true;
        $result = $this->parse($definition, ['config' => [], 'byValue' => 0])->parsedValue();
        self::assertSame([], $result['config']);
        self::assertSame(0, $result['byValue']);
    }

    public function testArrayFieldWaitsForSkipDecisionBeforeApplyingChildDefaults(): void
    {
        $definition = new ObjectParam('user', class: DeferredConfigHolder::class);
        $dto = $this->parse($definition, [])->parsedValue();
        self::assertSame([], $dto->conditional);
        self::assertSame([], $dto->optional);
        self::assertSame([], $dto->empty);
        self::assertSame(['timeout' => 30], $dto->declared);
        self::assertSame(['timeout' => 12], $dto->overridden);
        self::assertNull($dto->nullable);
        self::assertSame(['timeout' => 30], $dto->byValue);

        $dto = $this->parse($definition, ['id' => 1, 'optional' => [], 'byValue' => []])->parsedValue();
        self::assertSame(['timeout' => 30], $dto->conditional);
        self::assertSame(['timeout' => 30], $dto->optional);
        self::assertSame([], $dto->byValue);

        $explicit = ['conditional' => ['timeout' => '7']];
        self::assertSame(['timeout' => 7], $this->parse($definition, $explicit)->parsedValue()->conditional);
        self::assertSame([], $this->parse($definition, [])->parsedValue()->conditional);
        $definition->asArray = true;
        $array = $this->parse($definition, ['optional' => null])->parsedValue();
        self::assertArrayHasKey('optional', $array);
        self::assertNull($array['optional']);
        self::assertArrayNotHasKey('omitted', $array);
    }

    #[TestWith(['config', '', IsObject::class])]
    #[TestWith(['nullable', '', IsObject::class])]
    #[TestWith(['nullable', 0, IsObject::class])]
    #[TestWith(['tags', '', IsList::class])]
    #[TestWith(['ids', '', IsList::class])]
    #[TestWith(['ids', 0, IsList::class])]
    #[TestWith(['ids', false, IsList::class])]
    public function testSkippedArrayFieldRejectsScalarsOnlyWhenWritingADto(string $name, mixed $value, string $rule): void
    {
        $input = [[$name => $value]];
        $arrays = new ListParam('users', itemClass: SkippedArrayFields::class, asArray: true);
        self::assertSame($value, $this->parse($arrays, $input)->parsedValue()[0][$name]);

        $objects = new ListParam('users', itemClass: SkippedArrayFields::class);
        try {
            $this->parse($objects, $input);
            self::fail('Expected a validation error before assigning a scalar to an array');
        } catch (ParamValidateFail $error) {
            self::assertSame("users[0].{$name}", $error->getParamName());
            self::assertInstanceOf($rule, $error->getFailRule());
        }
    }

    public function testSkippedArrayFieldsKeepAssignableValuesWithoutRevalidating(): void
    {
        $definition = new ObjectParam('user', class: SkippedArrayFields::class);
        $dto = $this->parse($definition, ['nullable' => null])->parsedValue();
        self::assertSame([], $dto->config);
        self::assertNull($dto->nullable);
        self::assertSame(['id' => 7], $dto->omitted);
        // 跳过时只检查能否赋给数组属性，不再执行对象或子字段校验。
        $dto = $this->parse($definition, ['config' => [], 'nullable' => [1]])->parsedValue();
        self::assertSame([], $dto->config);
        self::assertSame([1], $dto->nullable);
    }

    public function testListDeliveryKeepsSkippedArraysAndStillConvertsValidatedItems(): void
    {
        $definition = new ObjectParam('user', class: SkippedArrayFields::class);
        $dto = $this->parse($definition, ['ids' => null])->parsedValue();
        self::assertNull($dto->ids);
        self::assertSame([], $dto->tags);
        self::assertSame([7], $dto->omittedList);

        $dto = $this->parse($definition, ['ids' => ['id' => '8'], 'tags' => ['9']])->parsedValue();
        self::assertSame(['id' => '8'], $dto->ids);
        self::assertSame([9], $dto->tags);
    }

    #[TestWith([SkippedScalarDefault::class])]
    #[TestWith([SkippedListScalarDefault::class])]
    public function testSkippedScalarDefaultForArrayIsAConfigurationError(string $class): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('user.config');
        $this->parse(new ObjectParam('user', class: $class), []);
    }

    public function testArrayModeRejectsPrebuiltDtoInListAtTheItemPath(): void
    {
        $items = new ListParam('users', itemClass: DefaultConfigDto::class, asArray: true);
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('users[1]');
        $this->parse($items, [['timeout' => 7], new DefaultConfigDto()]);
    }

    public function testDeferredArrayValidatesRequiredChildrenOnlyWhenNotSkipped(): void
    {
        $definition = new ObjectParam('user', class: DeferredRequiredHolder::class);
        self::assertSame([], $this->parse($definition, [])->parsedValue()->config);
        foreach ([[['id' => 1], 'user.config.id', Required::class],
                  [['id' => 1, 'config' => null], 'user.config', IsObject::class]] as [$input, $path, $rule]) {
            try {
                $this->parse($definition, $input);
                self::fail("Expected validation failure for {$path}");
            } catch (ParamValidateFail $error) {
                self::assertSame($path, $error->getParamName());
                self::assertInstanceOf($rule, $error->getFailRule());
            }
        }
    }

    public function testDeferredArrayKeepsTheOriginalSiblingInput(): void
    {
        $definition = new ObjectParam('user', class: DeferredSiblingHolder::class);
        $dto = $this->parse($definition, ['id' => 1])->parsedValue();
        self::assertSame(['timeout' => 30], $dto->config);
        self::assertNull($dto->before);
        self::assertNull($dto->after);
    }

    public function testDeferredArrayIsIsolatedBetweenListItems(): void
    {
        $items = $this->parse(new ListParam('users', itemClass: DeferredConfigHolder::class), [
            ['id' => 1], [], ['conditional' => ['timeout' => 7]], [],
        ])->parsedValue();
        self::assertSame([['timeout' => 30], [], ['timeout' => 7], []], array_column($items, 'conditional'));
    }

    public function testNotEmptyWithoutDefaultStillRejectsMissingIgnoredObject(): void
    {
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('user.config');
        $this->parse(new ObjectParam('user', class: NotEmptyIgnoredConfig::class), []);
    }

    #[TestWith([OmittedArrayField::class])]
    #[TestWith([IgnoredConfigDefault::class])]
    #[TestWith([IgnoredNotEmptyDefault::class, ['timeout' => 8]])]
    #[TestWith([SkippedPromotedArrayDefault::class])]
    #[TestWith([UninitializedInheritedList::class])]
    #[TestWith([OmittedListField::class])]
    #[TestWith([OmittedBeanList::class])]
    public function testOmissionChecksTheParentOutputModeEvenWithCachedFields(string $class, array $config = []): void
    {
        $definition = new ObjectParam('user', class: $class, asArray: true);
        self::assertArrayNotHasKey('config', $this->parse($definition, [])->parsedValue());
        $definition->asArray = false;
        $dto = $this->parse($definition, ['config' => $config])->parsedValue();
        self::assertTrue(isset($dto->config));
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('ignorePassArgWhenNotSet');
        $this->parse($definition, []);
    }

    public function testOmittedArrayFieldPreservesItsPhpDefault(): void
    {
        $dto = $this->parse(new ObjectParam('user', class: InitializedArrayField::class), [])->parsedValue();
        self::assertSame(['timeout' => 9], $dto->config);
    }

    public function testOmissionPreservesConstructorAndBeanDefaultsOnlyForMissingFields(): void
    {
        $definition = new ObjectParam('user', class: InitializedConfigHolder::class);
        $first = $this->parse($definition, [])->parsedValue();
        self::assertSame(15, $first->config->timeout);
        self::assertSame(30, $this->parse($definition, ['config' => []])->parsedValue()->config->timeout);
        $first->config->timeout = 1;
        self::assertSame(15, $this->parse($definition, [])->parsedValue()->config->timeout);

        $bean = new ObjectParam('user', class: InitializedBeanList::class);
        self::assertSame([1], $this->parse($bean, [])->parsedValue()->config);
        self::assertSame([], $this->parse($bean, ['config' => []])->parsedValue()->config);
    }

    public function testOmissionStillValidatesRequiredChildren(): void
    {
        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('user.config.id');
        $this->parse(new ObjectParam('user', class: IgnoredRequiredChild::class), []);
    }

    #[TestWith([DeferredConfigHolder::class, 'conditional'])]
    #[TestWith([DeferredConfigHolder::class, 'optional'])]
    #[TestWith([DeferredConfigHolder::class, 'declared'])]
    #[TestWith([OmittedArrayField::class, 'config'])]
    #[TestWith([OmittedListField::class, 'config'])]
    #[TestWith([InitializedBeanList::class, 'config'])]
    public function testExplicitNullCannotBeSkippedIntoNonNullableProperties(string $class, string $field): void
    {
        $items = new ListParam('users', itemClass: $class, asArray: true);
        $array = $this->parse($items, [[$field => null]])->parsedValue();
        self::assertArrayHasKey($field, $array[0]);
        self::assertNull($array[0][$field]);

        $items = new ListParam('users', itemClass: $class);
        try {
            $this->parse($items, [[$field => null]]);
            self::fail('Expected null to fail before DTO construction');
        } catch (ParamValidateFail $error) {
            self::assertSame("users[0].{$field}", $error->getParamName());
            self::assertInstanceOf(Required::class, $error->getFailRule());
        }
    }

    #[TestWith([OptionalListField::class])]
    #[TestWith([NullDefaultArrayField::class])]
    public function testSkippedMissingFieldWithoutAssignableDefaultIsAConfigurationError(string $class): void
    {
        $definition = new ObjectParam('user', class: $class);
        self::assertIsArray($this->parse($definition, ['config' => []])->parsedValue()->config);
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage($class . ' field user.config');
        $this->parse($definition, []);
    }

    public function testOnlyMissingKeysAreOmittedForAliasedAndConvertedFields(): void
    {
        $definition = new ObjectParam('user', class: AliasedOptionalFields::class);
        $dto = $this->parse($definition, [])->parsedValue();
        self::assertSame([1], $dto->ids);
        self::assertSame('guest', $dto->label);
        $input = ['user_ids' => null, 'display_name' => ''];
        $dto = $this->parse($definition, $input)->parsedValue();
        self::assertNull($dto->ids);
        self::assertNull($dto->label);

        $definition->asArray = true;
        self::assertSame([], $this->parse($definition, [])->parsedValue());
        self::assertSame(['user_ids' => null, 'display_name' => null], $this->parse($definition, $input)->parsedValue());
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

        // 实际省略非可空 ObjectParam 后，属性不能保持未初始化。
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

    #[ObjectParam(class: self::class, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?Self $child = null;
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

class ThrowingConfig
{
    public function __construct() { throw new \LogicException('Must not evaluate object default'); }
}

class InvalidPromotedObject
{
    public function __construct(#[ObjectParam] public ThrowingConfig $config = new ThrowingConfig()) {}
}

class InvalidNullableObject
{
    public function __construct(#[ObjectParam] public ?DefaultConfigDto $config = new DefaultConfigDto()) {}
}

class InvalidAttributeObject
{
    #[ObjectParam(value: new DefaultConfigDto())]
    public DefaultConfigDto $config;
}

class InvalidListDefault
{
    public function __construct(
        #[ListParam(itemClass: DefaultConfigDto::class)] public array $config = [new DefaultConfigDto()]
    ) {}
}

class OverriddenObjectDefault
{
    public function __construct(
        #[ObjectParam(value: null, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
        public ?RequiredIdDto $config = new RequiredIdDto()
    ) {}
}

class OverriddenListDefault
{
    public function __construct(
        #[ListParam(itemClass: RequiredIdDto::class, value: [], ignorePassArgWhenNotSet: true)]
        public array $config = [new RequiredIdDto()]
    ) {}
}

class ThrowingOverriddenDefault
{
    public function __construct(#[ObjectParam(value: null)] public ?ThrowingConfig $config = new ThrowingConfig()) {}
}

class IgnoredConfigDefault
{
    #[ObjectParam(value: ['timeout' => 8], ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;
}

class IgnoredNotEmptyDefault
{
    #[ObjectParam(value: ['timeout' => 8], validate: [new NotEmpty()], ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;
}

class NotEmptyIgnoredConfig
{
    #[ObjectParam(validate: [new NotEmpty()], ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;
}

class OmittedArrayField
{
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public array $config;
}

class InitializedArrayField
{
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, ignorePassArgWhenNotSet: true)]
    public array $config = ['timeout' => 9];
}

class SkippedPromotedArrayDefault
{
    public function __construct(
        public int $id,
        #[ObjectParam(class: DefaultConfigDto::class, asArray: true, ignorePassArgWhenNotSet: true)]
        public array $config = [],
    ) {}
}

class AutoCreatedSiblingHolder
{
    #[Param(validate: [new EqualWithColumn('config', strict: true)])] public array $before = [];
    #[ObjectParam(validate: [new IsObject()])] public DefaultConfigDto $config;
    #[Param(validate: [new EqualWithColumn('config', strict: true)])] public array $after = [];
    #[Param(validate: [new WhenColumnValueInArray('config', [[]], [new Required()], strict: true)])]
    public ?string $token;
}

class InitializedConfigHolder
{
    #[ObjectParam(ignorePassArgWhenNotSet: true)]
    public DefaultConfigDto $config;

    public function __construct()
    {
        $this->config = new DefaultConfigDto();
        $this->config->timeout = 15;
    }
}

class IgnoredRequiredChild
{
    #[ObjectParam(ignorePassArgWhenNotSet: true)]
    public RequiredIdDto $config;
}

class OptionalListField
{
    #[ListParam(validate: [new Optional()])]
    public array $config;
}

class ScalarListConfig
{
    #[ListParam]
    public string $config;
}

class MixedListConfig
{
    #[ListParam(asArray: true, itemClass: DefaultConfigDto::class)]
    public mixed $config;
}

class UntypedListConfig
{
    #[ListParam]
    public $config;
}

class UnionListConfig
{
    #[ListParam(validate: [new IgnoreValidatorWhenValueInArray([0], strict: true)])]
    public array|int $config;
}

class IterableListConfig
{
    #[ListParam]
    public iterable $config;
}

trait RequestParentField
{
    #[ObjectParam(validate: [new Optional()])]
    public ?parent $config;
}

class ParentlessRequest
{
    use RequestParentField;
}

class AliasedOptionalFields
{
    #[ListParam('user_ids', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?array $ids = [1];

    #[Param('display_name', type: ParamType::NULL_WHILE_EMPTY, ignorePassArgWhenNotSet: true)]
    public ?string $label = 'guest';
}

class NullDefaultArrayField
{
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, value: null, validate: [new Optional()])]
    public array $config;
}

class OmittedListField
{
    #[ListParam(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public array $config;
}

class PromotedListDefault
{
    public function __construct(
        #[ListParam(ignorePassArgWhenNotSet: true)]
        public array $config = [],
    ) {}
}

class UninitializedInheritedList extends PromotedListDefault
{
    // 未调用父构造器，父类的提升属性没有实际赋值。
    public function __construct() {}
}

class OmittedBeanList extends \EasySwoole\HttpAnnotation\Bean\AbstractDto
{
    #[ListParam(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public array $config;

    protected function initialize(): void
    {
        // 构造器返回之前就会读取属性。
        $this->config = array_values($this->config);
    }
}

class InitializedBeanList extends OmittedBeanList
{
    #[ListParam(validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public array $config = [1];
}

class DeferredConfigHolder
{
    #[Param] public ?int $id = null;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new OptionalIfParamMiss('id')])]
    public array $conditional;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()])]
    public array $optional;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new IgnoreValidatorWhenEmpty()])]
    public array $empty;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()])]
    public array $declared = [];
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()], value: ['timeout' => 12])]
    public array $overridden = ['timeout' => 9];
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()])]
    public ?array $nullable;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new IgnoreValidatorWhenValueInArray([[]], strict: true)])]
    public array $byValue;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?array $omitted;
}

class SkippedArrayFields
{
    #[ListParam(itemType: ParamType::INT, validate: [new IgnoreValidatorWhenEmpty()])]
    public array $tags = [];

    #[ListParam(itemType: ParamType::INT, validate: [
        new IgnoreValidatorWhenEmpty(), new IgnoreValidatorWhenValueInArray([0, false, ['id' => '8']], strict: true),
    ])]
    public ?array $ids = null;

    #[ListParam(value: '', validate: [new IgnoreValidatorWhenEmpty()], ignorePassArgWhenNotSet: true)]
    public array $omittedList = [7];

    #[ObjectParam(class: RequiredIdDto::class, asArray: true, validate: [new IgnoreValidatorWhenEmpty()])]
    public array $config;

    #[ObjectParam(class: RequiredIdDto::class, asArray: true, validate: [
        new IgnoreValidatorWhenEmpty(), new IgnoreValidatorWhenValueInArray([0, [1]], strict: true),
    ])]
    public ?array $nullable;

    #[ObjectParam(class: RequiredIdDto::class, asArray: true, value: 0, validate: [new IgnoreValidatorWhenEmpty()], ignorePassArgWhenNotSet: true)]
    public array $omitted = ['id' => 7];
}

class SkippedScalarDefault
{
    #[ObjectParam(class: RequiredIdDto::class, asArray: true, value: 0, validate: [new IgnoreValidatorWhenEmpty()])]
    public array $config;
}

class SkippedListScalarDefault
{
    #[ListParam(value: '', validate: [new IgnoreValidatorWhenEmpty()])]
    public array $config = [];
}

class DeferredRequiredHolder
{
    #[Param] public ?int $id = null;
    #[ObjectParam(class: RequiredIdDto::class, asArray: true, validate: [new OptionalIfParamMiss('id')])]
    public array $config;
}

class DeferredSiblingHolder
{
    #[Param] public ?int $id = null;
    #[Param(validate: [new EqualWithColumn('config', strict: true)])] public ?array $before;
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new OptionalIfParamMiss('id')])]
    public array $config;
    #[Param(validate: [new EqualWithColumn('config', strict: true)])] public ?array $after;
}

class ReadonlyInput
{
    public function __construct(#[Param] public readonly int $config = 1) {}
}

class ExtendedConfigDto extends DefaultConfigDto
{
    #[ObjectParam(validate: [new Optional()])]
    public ?PARENT $base;
}

class CompatibleConfigHolder
{
    #[Param(type: null)]
    public array|int $filter;

    #[ObjectParam(class: ExtendedConfigDto::class)]
    public DefaultConfigDto $config;
}

class UnionArrayConfig
{
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true, validate: [new IgnoreValidatorWhenValueInArray([0], strict: true)])]
    public array|int $config;
}

class UnionObjectConfig
{
    #[ObjectParam(class: DefaultConfigDto::class)]
    public DefaultConfigDto|int $config;
}

class NullableUnionConfig
{
    #[ObjectParam(class: DefaultConfigDto::class, asArray: true)]
    public array|string|null $config = null;
}

class MixedObjectConfig
{
    #[ObjectParam(class: DefaultConfigDto::class)]
    public mixed $config;
}

class ScalarObjectConfig
{
    #[ObjectParam(class: DefaultConfigDto::class)]
    public int $config;
}

class UntypedObjectConfig
{
    #[ObjectParam(class: DefaultConfigDto::class)]
    public $config;
}

class ArrayInObjectMode
{
    #[ObjectParam(class: DefaultConfigDto::class)]
    public ?array $config;
}

class ObjectInArrayMode
{
    #[ObjectParam(asArray: true)]
    public DefaultConfigDto $config;
}

class MissingArrayDtoClass
{
    #[ObjectParam(asArray: true)]
    public array $config;
}

class IncompatibleObjectConfig
{
    #[ObjectParam(class: RequiredIdDto::class)]
    public ?DefaultConfigDto $config;
}

class InvalidOptionalObject
{
    #[ObjectParam(validate: [new Optional()])]
    public DefaultConfigDto $config;
}

class InvalidConditionalObject
{
    #[ObjectParam(validate: [new OptionalIfParamMiss('id')])]
    public DefaultConfigDto $config;
}

class InvalidIgnoreObject
{
    #[ObjectParam(validate: [new IgnoreValidatorWhenValueInArray([0])])]
    public DefaultConfigDto $config;
}

class PromotedConfigHolder
{
    public function __construct(
        #[ObjectParam(validate: [new WhenColumnValueInArray('mode', [0], [new IgnoreValidatorWhenEmpty()])])]
        public DefaultConfigDto $config,
        #[Param] public int $mode = 0,
    ) {}
}

class PromotedRequiredHolder
{
    public function __construct(#[ObjectParam] public RequiredIdDto $config) {}
}

class SkippedConfigHolder
{
    #[ObjectParam(validate: [new Optional(), new IgnoreValidatorWhenValueInArray([0], strict: true)])]
    public ?DefaultConfigDto $byValue;
    #[ObjectParam(validate: [new IgnoreValidatorWhenEmpty()])]
    public ?DefaultConfigDto $config = null;
    #[ObjectParam(validate: [new OptionalIfParamMiss('id')])]
    public ?DefaultConfigDto $conditional = null;
    #[Param] public ?int $id = null;
    #[ObjectParam(class: DefaultConfigDto::class, validate: [new IgnoreValidatorWhenEmpty()], asArray: true)]
    public array $raw = [];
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

class SiblingPairDto
{
    #[ObjectParam]
    public NestedDetailDto $first;
    #[ObjectParam(validate: [new EqualWithColumn('first', strict: true)])]
    public NestedDetailDto $second;
}

class PromotedRequestDto
{
    public function __construct(
        #[Param(validate: [new Integer()])] public int $stock = 42,
        #[Param(value: null)] public ?string $label = 'not used',
    ) {}
}
