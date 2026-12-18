<?php

namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\ValidateFuncInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\Func;
use EasySwoole\HttpAnnotation\Validator\EqualWithColumn;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Runtime\ArgContext;
use EasySwoole\HttpAnnotation\Validator\IsList;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Required;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

class NestedControllerTest extends TestCase
{
    public function testJsonNestedValuesReachActionAndRequestsRemainIsolated(): void
    {
        foreach ([1, 2] as $id) {
            CoroutineRunner::run(function () use ($id): void {
                $request = new Request();
                $request->withMethod('POST');
                $request->getBody()->write(json_encode(['boxes' => [['id' => (string)$id]], 'flat' => '3']));
                $controller = new NestedJsonController($request, new Response(), 'collect');
                $controller->__hook();
                self::assertCount(1, $controller->received['boxes']);
                self::assertInstanceOf(ControllerBoxDto::class, $controller->received['boxes'][0]);
                self::assertSame($id, $controller->received['boxes'][0]->id);
                self::assertSame(3, $controller->received['flat']);
            });
        }
    }

    public function testNestedFailurePreventsActionAndKeepsControllerContext(): void
    {
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->getBody()->write('{"boxes":[{"id":"bad"}],"flat":"3"}');
            $controller = new NestedJsonController($request, new Response(), 'collect');
            try {
                $controller->__hook();
                self::fail('Expected nested input failure');
            } catch (ParamValidateFail $exception) {
                self::assertNull($controller->received);
                self::assertSame('boxes[0].id', $exception->getParamName());
                self::assertStringStartsWith('boxes[0].id 必须为整数', $exception->getMessage());
                self::assertStringContainsString(NestedJsonController::class, $exception->getMessage());
                self::assertStringContainsString('collect', $exception->getMessage());
            }
        });
    }

    public function testRootObjectParamBindsDtoDirectlyAndWorksWithPublicParams(): void
    {
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->withHeader('token', 'abc-123');
            $request->getBody()->write(json_encode(['boxes' => [['id' => '5']], 'flat' => '9']));
            $controller = new RootDtoController($request, new Response(), 'createOrder');
            $controller->__hook();

            self::assertInstanceOf(RootOrderDto::class, $controller->receivedOrder);
            self::assertSame(9, $controller->receivedOrder->flat);
            self::assertCount(1, $controller->receivedOrder->boxes);
            self::assertSame(5, $controller->receivedOrder->boxes[0]->id);
            self::assertSame('abc-123', $controller->receivedToken);
        });

        // GET 根 DTO：无查询参数时使用属性默认值
        $getRequest = new Request();
        $getRequest->withMethod('GET');
        $getController = new RootDtoController($getRequest, new Response(), 'listOrders');
        $getController->__hook();
        self::assertInstanceOf(RootPageQueryDto::class, $getController->receivedQuery);
        self::assertSame(1, $getController->receivedQuery->page);

        // 非法 JSON 触发根 IsObject 失败
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->withHeader('token', 'abc-123');
            $request->getBody()->write('{invalid');
            $controller = new RootDtoController($request, new Response(), 'createOrder');
            try {
                $controller->__hook();
                self::fail('Expected root object failure');
            } catch (ParamValidateFail $exception) {
                self::assertSame('body', $exception->getParamName());
                self::assertInstanceOf(IsObject::class, $exception->getFailRule());
            }
        });
    }

    public function testSiblingDtoOrderDoesNotChangeTheResultOrTheFirstError(): void
    {
        foreach (['forward', 'reverse'] as $action) {
            $request = new Request();
            $request->withMethod('GET');
            $request->withQueryParams(['a' => ['page' => '2'], 'b' => ['page' => '2']]);
            $controller = new ComparableDtoController($request, new Response(), $action);
            $controller->__hook();
            self::assertSame([2, 2], $controller->pages);
        }

        $request = new Request();
        $request->withMethod('GET');
        $request->withQueryParams(['a' => ['page' => 'bad'], 'b' => ['page' => '2']]);
        $controller = new ComparableDtoController($request, new Response(), 'forward');
        try {
            $controller->__hook();
            self::fail('Expected the first nested error');
        } catch (ParamValidateFail $error) {
            self::assertSame('a.page', $error->getParamName());
            self::assertNull($controller->pages);
        }
    }

    public function testMalformedRootBodyCannotBeTreatedAsEmptyOrSkipped(): void
    {
        foreach ([ParamFrom::XML, ParamFrom::JSON] as $source) {
            CoroutineRunner::run(function () use ($source): void {
                $request = new Request();
                $request->getBody()->write($source === ParamFrom::XML ? '<broken>' : '{invalid');
                if ($source === ParamFrom::XML) {
                    self::assertSame([], ArgContext::getInstance()->getXml($request));
                }
                foreach ([
                    new ObjectParam(from: $source, class: RootPageQueryDto::class, validate: [new IgnoreValidatorWhenEmpty()]),
                    new ListParam(from: $source, validate: [new IgnoreValidatorWhenEmpty()]),
                ] as $root) {
                    try {
                        $root->parseRootValue($request);
                        self::fail('Expected a malformed root body to be rejected');
                    } catch (ParamValidateFail $error) {
                        self::assertSame('body', $error->getParamName());
                        self::assertInstanceOf($root instanceof ListParam ? IsList::class : IsObject::class, $error->getFailRule());
                    }
                }
            });
        }
    }

    public function testEmptyXmlDocumentAndMissingBodyAreDistinct(): void
    {
        $root = new ListParam(from: ParamFrom::XML, validate: [new Optional()]);
        $request = new Request();
        self::assertNull($root->parseRootValue($request));
        self::assertFalse($root->hasSet());
        $root = clone $root;
        $request->getBody()->write('<root/>');
        self::assertSame([], $root->parseRootValue($request));
        self::assertTrue($root->hasSet());
    }

    public function testRootListParamSupportsTopLevelJsonArray(): void
    {
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->withHeader('token', 'abc-123');
            $request->getBody()->write(json_encode([['id' => '1'], ['id' => '2']]));
            $controller = new RootDtoController($request, new Response(), 'batchBoxes');
            $controller->__hook();

            self::assertCount(2, $controller->receivedBoxes);
            self::assertInstanceOf(ControllerBoxDto::class, $controller->receivedBoxes[0]);
            self::assertSame(2, $controller->receivedBoxes[1]->id);
        });

        // 顶层列表某元素校验失败时，路径为 [1].id
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->withHeader('token', 'abc-123');
            $request->getBody()->write(json_encode([['id' => '1'], ['id' => 'bad']]));
            $controller = new RootDtoController($request, new Response(), 'batchBoxes');
            try {
                $controller->__hook();
                self::fail('Expected root list item failure');
            } catch (ParamValidateFail $exception) {
                self::assertSame('[1].id', $exception->getParamName());
                self::assertInstanceOf(Integer::class, $exception->getFailRule());
            }
        });

        // 顶层传非列表对象触发 IsList 失败
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $request->withMethod('POST');
            $request->withHeader('token', 'abc-123');
            $request->getBody()->write('{"id":1}');
            $controller = new RootDtoController($request, new Response(), 'batchBoxes');
            try {
                $controller->__hook();
                self::fail('Expected root list failure');
            } catch (ParamValidateFail $exception) {
                self::assertSame('body', $exception->getParamName());
                self::assertInstanceOf(IsList::class, $exception->getFailRule());
            }
        });
    }

    public function testConcurrentCoroutinesDoNotPolluteDtoInstancesOrValidators(): void
    {
        $results = [];
        CoroutineRunner::run(function () use (&$results): void {
            foreach ([101, 202] as $id) {
                Coroutine::create(function () use ($id, &$results): void {
                    $request = new Request();
                    $request->withMethod('POST');
                    $request->getBody()->write(json_encode([
                        'boxes' => [['id' => (string)$id]],
                        'flat' => (string)$id,
                    ]));
                    $controller = new ConcurrentDtoController($request, new Response(), 'create');
                    $controller->__hook();
                    $results[$id] = $controller->received;
                });
            }
        });

        self::assertCount(2, $results);
        self::assertInstanceOf(ConcurrentOrderDto::class, $results[101]);
        self::assertInstanceOf(ConcurrentOrderDto::class, $results[202]);
        self::assertNotSame($results[101], $results[202]);
        self::assertNotSame($results[101]->boxes[0], $results[202]->boxes[0]);
        self::assertSame(101, $results[101]->flat);
        self::assertSame(101, $results[101]->boxes[0]->id);
        self::assertSame(202, $results[202]->flat);
        self::assertSame(202, $results[202]->boxes[0]->id);
    }
}

class CoroutineYieldValidator implements ValidateFuncInterface
{
    public int $calls = 0;

    public function execute(ValidateRequest $validateRequest): bool
    {
        $this->calls++;
        Coroutine::sleep(0.005);
        return $this->calls === 1;
    }

    public function functionName(): string
    {
        return 'coroutine_yield';
    }
}

class ConcurrentBoxDto
{
    #[Param(validate: [new Required(), new Integer(), new Func(new CoroutineYieldValidator())])]
    public int $id;
}

class ConcurrentOrderDto
{
    #[ListParam(itemClass: ConcurrentBoxDto::class, validate: [new NotEmpty()])]
    public array $boxes = [];

    #[Param(validate: [new Integer()])]
    public int $flat;
}

class ConcurrentDtoController extends AnnotationController
{
    public ?ConcurrentOrderDto $received = null;

    #[Api(allowMethod: HttpMethod::POST, requestParam: new ObjectParam(from: ParamFrom::JSON, class: ConcurrentOrderDto::class))]
    public function create(ConcurrentOrderDto $order): void
    {
        $this->received = $order;
    }

    protected function __getValidateRuleMapClass(): string { return ChineseMap::class; }
}

class RootOrderDto
{
    #[ListParam(itemClass: ControllerBoxDto::class, validate: [new NotEmpty()])]
    public array $boxes = [];

    #[Param(validate: [new Integer()])]
    public int $flat;
}

class RootPageQueryDto
{
    #[Param(validate: [new Integer(), new Min(1)])]
    public int $page = 1;
}

class RootDtoController extends AnnotationController
{
    public ?RootOrderDto $receivedOrder = null;
    public ?string $receivedToken = null;
    public ?array $receivedBoxes = null;
    public ?RootPageQueryDto $receivedQuery = null;

    #[Param('token', from: [ParamFrom::HEADER], ignoreAction: ['listOrders'])]
    public function onRequest(?string $action, ?array $data = null): ?bool
    {
        return true;
    }

    #[Api(allowMethod: HttpMethod::POST, requestParam: new ObjectParam(from: ParamFrom::JSON, class: RootOrderDto::class))]
    public function createOrder(RootOrderDto $order, ?string $token = null): void
    {
        $this->receivedOrder = $order;
        $this->receivedToken = $token;
    }

    #[Api(allowMethod: HttpMethod::POST, requestParam: new ListParam(from: ParamFrom::JSON, itemClass: ControllerBoxDto::class, validate: [new NotEmpty()]))]
    public function batchBoxes(array $boxes): void
    {
        $this->receivedBoxes = $boxes;
    }

    #[Api(allowMethod: HttpMethod::GET, requestParam: new ObjectParam(from: ParamFrom::GET, class: RootPageQueryDto::class))]
    public function listOrders(RootPageQueryDto $query): void
    {
        $this->receivedQuery = $query;
    }

    protected function __getValidateRuleMapClass(): string { return ChineseMap::class; }
}

class ControllerBoxDto
{
    #[Param(validate: [new Required(), new Integer(), new Min(1)])]
    public int $id;
}

class NestedJsonController extends AnnotationController
{
    public ?array $received = null;

    #[Api(allowMethod: HttpMethod::POST, requestParam: [
        new ListParam('boxes', from: [ParamFrom::JSON], itemClass: ControllerBoxDto::class),
        new Param('flat', from: [ParamFrom::JSON], type: ParamType::INT, validate: [new Integer()]),
    ])]
    public function collect(array $params): void { $this->received = $params; }

    protected function __getValidateRuleMapClass(): string { return ChineseMap::class; }
}

class ComparableDtoController extends AnnotationController
{
    public ?array $pages = null;

    #[Api(requestParam: [
        new ObjectParam('a', class: RootPageQueryDto::class),
        new ObjectParam('b', class: RootPageQueryDto::class, validate: [new EqualWithColumn('a', strict: true)]),
    ])]
    public function forward(RootPageQueryDto $a, RootPageQueryDto $b): void
    {
        $this->pages = [$a->page, $b->page];
    }

    #[Api(requestParam: [
        new ObjectParam('b', class: RootPageQueryDto::class, validate: [new EqualWithColumn('a', strict: true)]),
        new ObjectParam('a', class: RootPageQueryDto::class),
    ])]
    public function reverse(RootPageQueryDto $a, RootPageQueryDto $b): void
    {
        $this->pages = [$a->page, $b->page];
    }
}
