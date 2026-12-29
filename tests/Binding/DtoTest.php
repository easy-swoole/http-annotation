<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ListItems, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, ConversionFailure, DtoSchema};
use EasySwoole\HttpAnnotation\Validator\{DistinctInArray, EqualToField, IsList, IsObject, MaxLength, Min, NotEmpty, Optional, Required, WhenFieldIn};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum State: int
{
    case Off = 0;
    case On = 1;
}

final class StateUpdate extends AbstractDto
{
    #[Param(preHandler: [self::class, 'normalize'], treatAsMissing: [0])]
    public ?State $state = null;

    #[Param(preHandler: 'trim')]
    public ?State $channel = null;

    public static function normalize(State|int $value): int
    {
        return $value instanceof State ? $value->value : $value;
    }
}

final class StateFilter extends AbstractDto
{
    #[Param(validate: [new IsList()])]
    #[ListItems(State::class, validate: [new Min(0)])]
    public array $states = ['0', '1'];
}

final class FilterController extends AnnotationController
{
    #[Api]
    public function search(#[Param] StateFilter $filter): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function export(#[Param] StateFilter $filter): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON)]
    public function batch(
        #[Param(key: 'order_ids')]
        #[ListItems(ParamType::INT, validate: [new Optional(), new Min(1)])]
        ?array $ids,
        #[Param] #[ListItems(validate: [new Optional()])] array $raw = [],
    ): void {}
}

final class Detail extends AbstractDto
{
    #[Param(key: 'user_id')]
    public int $id = 7;

    public int $initialized = 0;

    protected function initialize(): void
    {
        ++$this->initialized;
    }
}

final class Update extends AbstractDto
{
    #[Param(key: 'display_name', preHandler: 'trim', treatAsMissing: [null], treatAsNull: [''])]
    public ?string $name = 'initial';

    #[Param(preHandler: 'trim', treatAsMissing: [null, ''], validate: [new Optional(), new \EasySwoole\HttpAnnotation\Validator\MinLength(1)])]
    public ?string $password;

    #[Param]
    public State $state = State::Off;

    #[Param(validate: [new WhenFieldIn('state', [1], then: [new Required(), new Min(1)])])]
    public ?int $amount;

    #[Param]
    public Detail $auto;

    #[Param(validate: [new Optional(), new IsObject()])]
    public ?Detail $detail;

    #[Param]
    #[ListItems(Detail::class)]
    public array $rows = [];

    #[Param]
    #[ListItems(State::class, validate: [new Required()])]
    public array $states = [];

    #[Param]
    #[ListItems(ParamType::INT, validate: [new Min(1)])]
    public array $numbers = [];

    #[Param(from: ParamFrom::COOKIE, key: 'provided_flag')]
    public bool $provided = false;
}

final class StateBatch extends AbstractDto
{
    #[Param(validate: [new NotEmpty(), new MaxLength(2)])]
    #[ListItems(State::class)]
    public array $states = ['0', 1];

    #[Param(validate: [new Optional(), new EqualToField('states')])]
    public ?array $expected;
}

enum ChannelCode: string
{
    case A = '001';
    case B = '1';
}

final class DistinctBatch extends AbstractDto
{
    #[Param(validate: [new DistinctInArray(errorMsg: '订单编号重复')])]
    #[ListItems(ParamType::INT)]
    public array $ids = [];

    #[Param(validate: [new DistinctInArray()])]
    #[ListItems(ParamType::STRING)]
    public array $codes = [];

    #[Param(validate: [new DistinctInArray()])]
    #[ListItems(ChannelCode::class)]
    public array $channels = [];
}

final class BatchValues extends AbstractDto
{
    #[Param]
    public array $extra = [];

    #[Param]
    #[ListItems]
    public array $raw = [];

    #[Param]
    #[ListItems(validate: [new IsObject()])]
    public array $objects = [];

    #[Param]
    #[ListItems(ParamType::INT)]
    public array $ids = ['1', '2'];

    #[Param]
    #[ListItems(ParamType::FLOAT)]
    public array $rates = [];

    #[Param]
    #[ListItems(State::class, validate: [new Optional()])]
    public array $flags = [];
}

final class DtoTest extends TestCase
{
    public function testEnumInputRunsHandlerBeforeMissingPolicy(): void
    {
        $dto = StateUpdate::validate(['state' => State::Off]);
        self::assertNull($dto->state);
        self::assertFalse($dto->hasProvided('state'));
        self::assertSame([], $dto->toArray(AbstractDto::FILTER_PROVIDED));
        self::assertSame(State::On, StateUpdate::validate(['state' => State::On])->state);
        self::assertSame(State::Off, (new StateUpdate(['channel' => State::Off]))->channel);
        try {
            StateUpdate::validate(['channel' => State::Off]);
            self::fail('Expected trim to reject the enum instance');
        } catch (ParamValidateFail $error) {
            self::assertSame('input.preHandler', $error->messageKey);
            self::assertSame('channel', $error->fieldPath);
            self::assertInstanceOf(\TypeError::class, $error->getPrevious());
        }
    }

    public function testEnumListDefinitionIsSharedWithoutSharingSourcesOrSubmission(): void
    {
        $original = DtoSchema::get(StateFilter::class)['states'];
        $actions = ControllerSchema::get(FilterController::class)->actions;
        self::assertSame([State::Off, State::On], $original->defaultValue);
        foreach (['search' => ParamFrom::GET, 'export' => ParamFrom::JSON] as $name => $source) {
            $field = $actions[$name]->method->parameters['filter']->fields['states'];
            $expected = get_object_vars($original);
            $expected['sources'] = [$source];
            self::assertSame($expected, get_object_vars($field));
        }
        $bind = static function (string $name, array $query, string $body) use ($actions): StateFilter {
            $request = (new Request())->withQueryParams($query)->withBody(new Stream($body));
            $binder = new ArgumentBinder(new RequestInput($request));
            return $binder->arguments($actions[$name]->method)[0];
        };
        $query = ['states' => ['1']];
        $body = '{"states":[0]}';
        $search = $bind('search', $query, $body);
        $export = $bind('export', $query, $body);
        self::assertSame([State::On], $search->states);
        self::assertSame([State::Off], $export->states);
        self::assertTrue($search->hasProvided('states'));
        self::assertTrue($export->hasProvided('states'));
        $default = $bind('export', $query, '{}');
        self::assertFalse($default->hasProvided('states'));
        $default->states[0] = State::On;
        $again = $bind('search', [], $body);
        self::assertSame([State::Off, State::On], $again->states);
        self::assertFalse($again->hasProvided('states'));
        self::assertNull($original->sources);
    }

    public function testListsReuseConvertedValuesAndPreserveInputShapeForValidation(): void
    {
        $dto = BatchValues::validate([
            'raw' => [(object) ['a' => (object) ['b' => 1]], null],
            'objects' => [(object) [], (object) ['0' => 'ok']],
            'flags' => [0, '1'],
        ]);
        self::assertSame([['a' => ['b' => 1]], null], $dto->raw);
        self::assertSame([[], ['ok']], $dto->objects);
        self::assertSame([State::Off, State::On], $dto->flags);
        self::assertSame([1, 2], $dto->ids);
        $dto->ids[0] = 9;
        self::assertSame([1, 2], BatchValues::validate([])->ids);
        self::assertSame([3, 4], BatchValues::validate(['ids' => ['3', '4']])->ids);
    }

    public function testNestedArraysPreserveKeysAndOnlyConvertObjectsInTheResult(): void
    {
        $input = ['extra' => [
            'lines' => [7 => ['qty' => 0, 'flags' => [false, null]]],
            'address' => ['city' => (object) ['name' => '杭州']],
        ]];
        $dto = BatchValues::validate($input);

        self::assertSame($input['extra']['lines'], $dto->extra['lines']);
        self::assertSame(['city' => ['name' => '杭州']], $dto->extra['address']);

        $dto->extra['lines'][7]['qty'] = 2;
        $input['extra']['address']['city']->name = '北京';
        self::assertSame(0, $input['extra']['lines'][7]['qty']);
        self::assertSame('杭州', $dto->extra['address']['city']['name']);
    }

    public function testAlreadyTypedListsRemainIndependentAfterMutation(): void
    {
        $input = ['ids' => [1, 2], 'flags' => [State::Off, State::On]];
        $validated = BatchValues::validate($input);
        $restored = new BatchValues($input);

        $validated->ids[0] = 9;
        $restored->flags[0] = State::On;
        self::assertSame([1, 2], $input['ids']);
        self::assertSame([State::Off, State::On], $input['flags']);

        $input['ids'][1] = 8;
        $input['flags'][1] = State::Off;
        self::assertSame([1, 2], $restored->ids);
        self::assertSame([State::Off, State::On], $validated->flags);
    }

    public function testMixedListsKeepConvertedTypesWithoutChangingInput(): void
    {
        $input = ['ids' => [1, '2', 3], 'rates' => [0.5, 1, '2.5'], 'flags' => [State::Off, '1']];
        foreach ([BatchValues::validate($input), new BatchValues($input)] as $dto) {
            self::assertSame([1, 2, 3], $dto->ids);
            self::assertSame([0.5, 1.0, 2.5], $dto->rates);
            self::assertSame([State::Off, State::On], $dto->flags);
        }
        self::assertSame([1, '2', 3], $input['ids']);
        self::assertSame([0.5, 1, '2.5'], $input['rates']);
        self::assertSame([State::Off, '1'], $input['flags']);
    }

    public function testDistinctInArrayChecksConvertedValuesAndEnumBackingValues(): void
    {
        $dto = DistinctBatch::validate(['codes' => ['001', 1], 'channels' => ['001', '1']]);
        self::assertSame(['001', '1'], $dto->codes);
        self::assertSame([ChannelCode::A, ChannelCode::B], $dto->channels);

        foreach (['ids' => [1, '1'], 'codes' => [1, '1'], 'channels' => [ChannelCode::B, '1']] as $field => $items) {
            try {
                DistinctBatch::validate([$field => $items]);
                self::fail('Expected duplicate values in ' . $field);
            } catch (ParamValidateFail $e) {
                self::assertSame($field, $e->fieldPath);
                self::assertSame('rule.DistinctInArray', $e->messageKey);
                self::assertSame([], $e->ruleParams);
                if ($field === 'ids') {
                    self::assertSame('订单编号重复', $e->getMessage());
                }
            }
        }
    }

    public function testEnumListExposesBackingValuesOnlyToRulesAndExport(): void
    {
        $dto = StateBatch::validate(['states' => ['1', State::Off]]);
        self::assertSame([State::On, State::Off], $dto->states);
        self::assertSame([1, 0], $dto->toArray()['states']);

        $checked = StateBatch::validate(['states' => ['1', '0'], 'expected' => [1, 0]]);
        self::assertSame($dto->states, $checked->states);
        $checked->states[0] = State::Off;
        self::assertSame([0, 0], $checked->toArray()['states']);
        $default = StateBatch::validate(['expected' => [0, 1]]);
        self::assertFalse($default->hasProvided('states'));
        self::assertSame([State::Off, State::On], $default->states);
    }

    public function testListNullChecksKeepConversionAndRuleOrder(): void
    {
        foreach ([
            [BatchValues::class, ['ids' => [null, null]], 'ids[0]', 'field.null'],
            [BatchValues::class, ['ids' => [0, null]], 'ids[1]', 'field.null'],
            [BatchValues::class, ['ids' => [null, 'bad']], 'ids[1]', 'type.int'],
            [BatchValues::class, ['ids' => [1, '2', 'bad']], 'ids[2]', 'type.int'],
            [BatchValues::class, ['flags' => [State::Off, '1', 9]], 'flags[2]', 'type.enum'],
            [StateBatch::class, ['states' => [null, 1, 0]], 'states', 'rule.MaxLength'],
            [StateBatch::class, ['states' => [0, null], 'expected' => [0, null]], 'states[1]', 'field.null'],
            [StateBatch::class, ['states' => [null, 9]], 'states[1]', 'type.enum'],
            [StateBatch::class, ['expected' => ['0', '1']], 'expected', 'rule.EqualToField'],
            [Update::class, ['numbers' => [0, null]], 'numbers[0]', 'rule.Min'],
        ] as [$class, $data, $path, $key]) {
            try {
                $class::validate($data);
                self::fail('Expected list failure');
            } catch (ParamValidateFail $e) {
                self::assertSame($path, $e->fieldPath);
                self::assertSame($key, $e->messageKey);
            }
        }
    }

    public function testRestoreChecksOnlyTypedListsAndReportsFirstNull(): void
    {
        self::assertSame([false, 0, '', null], (new BatchValues(['raw' => [false, 0, '', null]]))->raw);
        foreach ([
            [BatchValues::class, ['ids' => [null, 0]], 'ids[0]'],
            [StateBatch::class, ['states' => [0, null, null]], 'states[1]'],
        ] as [$class, $data, $path]) {
            try {
                new $class($data);
                self::fail('Expected null element failure');
            } catch (\InvalidArgumentException $e) {
                self::assertSame("$class.$path (field.null)", $e->getMessage());
            }
        }
    }

    public function testPlainArrayPreservesNestedKeysAndScalarTypes(): void
    {
        $channel = (object) ['code' => '007', 'enabled' => false, 'limit' => 0];
        $extra = (object) ['channels' => [7 => $channel, '08' => null], 'rates' => [0.5, 1]];
        $dto = BatchValues::validate(['extra' => $extra]);
        self::assertSame([
            'channels' => [7 => ['code' => '007', 'enabled' => false, 'limit' => 0], '08' => null],
            'rates' => [0.5, 1],
        ], $dto->extra);
        self::assertSame($channel, $extra->channels[7]);
    }

    public function testOptionalSkipsItemRulesButKeepsTypedListDeliveryChecks(): void
    {
        $method = ControllerSchema::get(FilterController::class)->actions['batch']->method;
        $bind = static function (string $json) use ($method): array {
            $request = (new Request())->withMethod('POST')->withBody(new Stream($json));
            return (new ArgumentBinder(new RequestInput($request)))->arguments($method);
        };
        self::assertSame([null, [null]], $bind('{"order_ids":null,"raw":[null]}'));

        foreach ([
            ['{"order_ids":[null,0]}', 'order_ids[0]', 'field.null', null],
            ['{"order_ids":[0,null]}', 'order_ids[0]', 'rule.Min', Min::class],
            ['{"order_ids":[null,"bad"]}', 'order_ids[1]', 'type.int', null],
        ] as [$json, $path, $key, $rule]) {
            try {
                $bind($json);
                self::fail('Expected list failure');
            } catch (ParamValidateFail $e) {
                self::assertSame(ParamFrom::JSON, $e->source);
                self::assertSame($path, $e->fieldPath);
                self::assertSame($key, $e->messageKey);
                self::assertSame($rule, $e->ruleClass);
                if ($key === 'type.int') {
                    self::assertInstanceOf(ConversionFailure::class, $e->getPrevious());
                    self::assertSame(1, $e->getPrevious()->index);
                } else {
                    self::assertNull($e->getPrevious());
                }
            }
        }
    }

    public function testElementChecksRetainIndexAndRunAfterSkip(): void
    {
        foreach ([
            ['ids', [1, null], 'field.null'],
            ['flags', [State::On, null], 'field.null'],
            ['objects', [(object) [], []], 'rule.IsObject'],
        ] as [$name, $items, $key]) {
            try {
                BatchValues::validate([$name => $items]);
                self::fail('Expected element failure');
            } catch (ParamValidateFail $e) {
                self::assertSame($name . '[1]', $e->fieldPath);
                self::assertSame($key, $e->messageKey);
                if ($name === 'ids') {
                    self::assertInstanceOf(ConversionFailure::class, $e->getPrevious());
                } else {
                    self::assertNull($e->getPrevious());
                }
            }
        }
    }

    public function testMixedUpdatesAndPerLevelSubmission(): void
    {
        $dto = Update::validate(['name' => '  ', 'password' => ' ', 'detail' => [],
            'states' => ['1', State::Off], 'rows' => [[], ['id' => '4']], 'provided' => 'true']);
        self::assertSame([State::On, State::Off], $dto->states);
        self::assertTrue($dto->hasProvided('name'));
        self::assertFalse($dto->hasProvided('password'));
        self::assertFalse($dto->hasProvided('auto'));
        self::assertSame(1, $dto->auto->initialized);
        self::assertSame([], $dto->detail->toArray(AbstractDto::FILTER_PROVIDED));
        self::assertSame(['name' => null, 'detail' => ['id' => 7], 'rows' => [['id' => 7], ['id' => 4]],
            'states' => [1, 0], 'provided' => true], $dto->toArray(AbstractDto::FILTER_PROVIDED));
        self::assertSame(['provided' => true], $dto->toArray(3, only: ['provided', 'name', 'detail'], except: ['detail']));
        self::assertSame($dto->toArray(), json_decode(json_encode($dto), true));
        $next = Update::validate(['name' => null]);
        self::assertNotSame($dto->auto, $next->auto);
        self::assertSame('initial', $next->name);
        self::assertSame([], $next->toArray(1));
        self::assertSame([], $next->toArray(only: []));
    }

    public function testRestoreUsesPropertiesWithoutHttpPolicies(): void
    {
        $row = new Detail(['id' => '2']);
        $dto = new Update(['display_name' => 'ignored', 'name' => '  ', 'state' => '1',
            'amount' => -1, 'detail' => ['user_id' => 9], 'rows' => [$row], 'numbers' => ['0']]);
        self::assertSame('  ', $dto->name);
        self::assertSame($row, $dto->rows[0]);
        self::assertSame(7, $dto->detail->id);
        self::assertSame([0], $dto->numbers);
        self::assertSame(State::On, $dto->state);
        self::assertSame(-1, $dto->amount);
    }

    public static function invalidData(): iterable
    {
        yield [['state' => '1'], 'amount', 'rule.Required'];
        yield [['state' => 1, 'amount' => 0], 'amount', 'rule.Min'];
        yield [['state' => 1, 'numbers' => ['x']], 'numbers[0]', 'type.int'];
        yield [['states' => [0, 2]], 'states[1]', 'type.enum'];
        yield [['states' => [null]], 'states[0]', 'rule.Required'];
        yield [['numbers' => [0]], 'numbers[0]', 'rule.Min'];
        yield [['rows' => [[], ['id' => 'bad']]], 'rows[1].id', 'type.int'];
        yield [['rows' => [null]], 'rows[0]', 'type.object'];
        yield [['detail' => [7]], 'detail', 'type.object'];
        yield [['password' => []], 'password', 'input.preHandler'];
        yield [['provided' => 'yes'], 'provided', 'type.bool'];
        yield [['auto' => null], 'auto', 'field.null'];
    }

    #[DataProvider('invalidData')]
    public function testFailureLocation(array $data, string $path, string $key): void
    {
        try {
            Update::validate($data);
            self::fail();
        } catch (ParamValidateFail $e) {
            self::assertSame('validate', $e->methodName);
            self::assertNull($e->source);
            self::assertSame($path, $e->fieldPath);
            self::assertSame($key, $e->messageKey);
            self::assertSame(match ($key) {
                'rule.Required' => Required::class,
                'rule.Min' => Min::class,
                default => null,
            }, $e->ruleClass);
            if ($key === 'rule.Min') {
                self::assertSame("$path >= 1", $e->formatMessage(['rule.Min' => '{path} >= {min}']));
            }
            if ($key === 'input.preHandler') {
                self::assertInstanceOf(\TypeError::class, $e->getPrevious());
            }
        }
    }

    public function testRestoreError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(Update::class . '.states[0] (type.enum)');
        new Update(['states' => [9]]);
    }

    public function testRestoreDoesNotRewriteChildException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(Detail::class . '.id (type.int)');
        new Update(['rows' => [['id' => 'bad']]]);
    }
}
