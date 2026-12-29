<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ListItems, OnRequest, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput};
use EasySwoole\HttpAnnotation\Enum\{ParamFrom, ParamType};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Validator\{Min, NotEmpty};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request as SwooleRequest;

final class StoreHeaders extends AbstractDto
{
    #[Param([ParamFrom::HEADER, ParamFrom::GET], 'X-Store-Id', treatAsMissing: [['']])]
    #[ListItems(ParamType::INT, validate: [new Min(1)])]
    public array $ids = [];
}

final class HeaderController extends AnnotationController
{
    #[OnRequest]
    protected function checkToken(#[Param(ParamFrom::HEADER, 'X-Token')] ?string $token = null): bool
    {
        return true;
    }

    #[Api]
    public function tokens(#[Param(ParamFrom::HEADER, 'X-Token')] ?array $tokens = null): void {}

    #[Api]
    public function stores(#[Param] StoreHeaders $input): void {}

    #[Api]
    public function tags(
        #[Param(ParamFrom::HEADER, 'X-Tag', preHandler: 'array_reverse')]
        #[ListItems(validate: [new NotEmpty()])]
        array $tags,
    ): void {}
}

final class HeaderTest extends TestCase
{
    public static function values(): iterable
    {
        yield 'missing' => [[], null, null];
        yield 'one' => [['a'], 'a', ['a']];
        yield 'repeated' => [['a', 'b'], 'a', ['a', 'b']];
        yield 'duplicates' => [['a', 'a'], 'a', ['a', 'a']];
        yield 'empty' => [[''], '', ['']];
        yield 'empty first' => [['', 'b'], '', ['', 'b']];
        yield 'zero' => [['0'], '0', ['0']];
        yield 'combined' => [['a, b'], 'a, b', ['a, b']];
    }

    #[DataProvider('values')]
    public function testHookAndActionReadTheSameHeaderByDeclaredType(array $values, ?string $first, ?array $all): void
    {
        $request = new Request();
        foreach ($values as $value) {
            $request = $request->withAddedHeader('x-token', $value);
        }
        $action = ControllerSchema::get(HeaderController::class)->actions['tokens'];
        $binder = new ArgumentBinder(new RequestInput($request));
        self::assertSame([$first], $binder->arguments($action->onRequests[0]));
        self::assertSame([$all], $binder->arguments($action->method));
    }

    public function testNativeRepeatedHeadersKeepOrderDuplicatesAndCommas(): void
    {
        $native = SwooleRequest::create();
        $native->parse("GET /tokens HTTP/1.1\r\nHost: localhost\r\n"
            . "X-Token: 0\r\nx-token: a,b\r\nX-Token: 0\r\n\r\n");
        self::assertTrue($native->isCompleted());

        $action = ControllerSchema::get(HeaderController::class)->actions['tokens'];
        $binder = new ArgumentBinder(new RequestInput(new Request($native)));
        self::assertSame(['0'], $binder->arguments($action->onRequests[0]));
        self::assertSame([['0', 'a,b', '0']], $binder->arguments($action->method));
    }

    public function testOnlyMissingHeaderFallsThroughToQuery(): void
    {
        $method = ControllerSchema::get(HeaderController::class)->actions['stores']->method;
        $request = (new Request())->withQueryParams(['X-Store-Id' => ['7']]);
        $binder = new ArgumentBinder(new RequestInput($request));
        self::assertSame([7], $binder->arguments($method)[0]->ids);

        $request->withHeader('x-store-id', ['12', '34']);
        self::assertSame([12, 34], $binder->arguments($method)[0]->ids);
        $request->withHeader('x-store-id', '');
        self::assertSame([], $binder->arguments($method)[0]->ids);
    }

    public function testItemFailuresKeepHeaderSourceAndIndex(): void
    {
        $method = ControllerSchema::get(HeaderController::class)->actions['stores']->method;
        foreach ([['1,2', 'type.int'], ['0', 'rule.Min']] as [$invalid, $key]) {
            $request = (new Request())->withQueryParams(['X-Store-Id' => ['7']])
                ->withHeader('x-store-id', ['12', $invalid]);
            try {
                (new ArgumentBinder(new RequestInput($request)))->arguments($method);
                self::fail('Expected header item failure');
            } catch (ParamValidateFail $e) {
                self::assertSame(ParamFrom::HEADER, $e->source);
                self::assertSame('X-Store-Id[1]', $e->fieldPath);
                self::assertSame($key, $e->messageKey);
            }
        }
    }

    public function testPreHandlerReceivesAllValuesOnceBeforeItemValidation(): void
    {
        $method = ControllerSchema::get(HeaderController::class)->actions['tags']->method;
        $request = (new Request())->withHeader('X-Tag', 'a');
        $binder = new ArgumentBinder(new RequestInput($request));
        self::assertSame([['a']], $binder->arguments($method));
        $request->withHeader('X-Tag', ['a', 'b']);
        self::assertSame([['b', 'a']], $binder->arguments($method));

        $request->withHeader('X-Tag', ['', 'b']);
        try {
            $binder->arguments($method);
            self::fail('Expected empty tag after reversal');
        } catch (ParamValidateFail $e) {
            self::assertSame('X-Tag[1]', $e->fieldPath);
            self::assertSame(NotEmpty::class, $e->ruleClass);
        }
    }
}
