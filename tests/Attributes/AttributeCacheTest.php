<?php
namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ExtendParam;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Attributes\Property\Di;
use EasySwoole\HttpAnnotation\Attributes\Property\Context;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Exception\RequestMethodNotAllow;
use EasySwoole\HttpAnnotation\Runtime\AttributeCache;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\Required;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AttributeCacheTest extends TestCase
{
    public function testStructuredPublicFieldsAppearInDocumentation(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = (new AttributeCache())->parseClass(StructuredPublicController::class);
                return ['Batch' => ['apiGroup' => new ApiGroup('Batch'), 'classAttribute' => $info]];
            }
        };
        $params = $document->scan2ArrayMap()['Batch']['onRequestParams'];
        self::assertSame(['JSON'], $params['account']['children']['id']['from']);
        self::assertArrayHasKey('Required', $params['account']['children']['id']['validateRules']);
        self::assertSame('INT', $params['ids']['items']['type']);
        self::assertSame(['preview'], $params['ids']['ignoreAction']);
    }

    public function testStructuredPublicParamsReachHookAndAction(): void
    {
        CoroutineRunner::run(function (): void {
            $request = (new Request())->withMethod('POST');
            $request->getBody()->write('{"account":{"id":"7"},"ids":["1","2"]}');
            $controller = new StructuredPublicController($request, new Response(), 'save');
            $controller->__hook();
            self::assertInstanceOf(PublicAccount::class, $controller->data['account']);
            self::assertSame(7, $controller->data['account']->id);
            self::assertSame([1, 2], $controller->data['ids']);
            self::assertSame($controller->data['account'], $controller->received);
        });
    }

    #[TestWith(['{"account":{},"ids":[]}', 'account.id'])]
    #[TestWith(['{"account":{"id":1},"ids":["bad"]}', 'ids[0]'])]
    public function testInvalidPublicStructureStopsBeforeHook(string $body, string $path): void
    {
        CoroutineRunner::run(function () use ($body, $path): void {
            $request = (new Request())->withMethod('POST');
            $request->getBody()->write($body);
            $controller = new StructuredPublicController($request, new Response(), 'save');
            try {
                $controller->__hook();
                self::fail('Expected a structured public parameter failure');
            } catch (ParamValidateFail $error) {
                self::assertSame($path, $error->getParamName());
                self::assertNull($controller->data);
                self::assertNull($controller->received);
            }
        });
    }

    public function testActionCanOverrideAndIgnoreStructuredPublicParams(): void
    {
        $request = (new Request())->withMethod('GET')->withQueryParams(['account' => 'guest']);
        $controller = new StructuredPublicController($request, new Response(), 'preview');
        $controller->__hook();
        self::assertSame(['account' => 'guest'], $controller->data);
        $apis = AttributeCache::getInstance()->parseClass(StructuredPublicController::class)->apis;
        self::assertSame(ContentType::JSON, $apis['save']->acceptContentType);
        self::assertNull($apis['preview']->acceptContentType);
    }

    #[TestWith([MissingPublicClass::class, 'must specify a DTO class'])]
    #[TestWith([UnnamedPublicList::class, 'name must not be empty'])]
    #[TestWith([DuplicatePublicList::class, 'define duplicate'])]
    public function testInvalidStructuredPublicParametersKeepTheirCause(string $class, string $message): void
    {
        try {
            (new AttributeCache())->parseClass($class);
            self::fail('Invalid public parameter definition accepted');
        } catch (Annotation $error) {
            self::assertStringContainsString($class . ' method onRequest', $error->getMessage());
            self::assertInstanceOf(Annotation::class, $error->getPrevious());
            self::assertStringContainsString($message, $error->getPrevious()->getMessage());
        }
    }

    #[TestWith([InvalidGlobalCallback::class])]
    #[TestWith([InvalidMethodCallback::class])]
    public function testPreCallKeepsConstructorError(string $class): void
    {
        try {
            (new AttributeCache())->parseClass($class);
            self::fail('Invalid callback accepted');
        } catch (Annotation $error) {
            self::assertInstanceOf(\TypeError::class, $error->getPrevious());
        }
    }

    #[TestWith(['get'])]
    #[TestWith([true])]
    public function testMethodMustMatchExactly(mixed $method): void
    {
        $request = new class extends Request {
            public mixed $rawMethod;
            public function getMethod() { return $this->rawMethod; }
        };
        $request->rawMethod = $method;
        $this->expectException(RequestMethodNotAllow::class);
        (new IgnoredController($request, new Response(), 'index'))->__hook();
    }

    #[TestWith([ConflictingController::class, 'GET', 'POST'])]
    #[TestWith([MixedSourceController::class, 'GET', 'POST'])]
    #[TestWith([HeadConflictController::class, 'HEAD', 'JSON'])]
    public function testConflictReportsContextAndNeverCachesPartialResult(string $class, string $method, string $source): void
    {
        $cache = new AttributeCache();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $cache->parseClass($class);
                $this->fail('Expected an incompatible onRequest parameter to be rejected');
            } catch (Annotation $error) {
                foreach ([$class, 'index', 'ticket', $method, $source] as $text) {
                    $this->assertStringContainsString($text, $error->getMessage());
                }
            }
        }
    }

    #[TestWith(['GET', 'index'])]
    #[TestWith(['HEAD', 'probe'])]
    public function testInheritedHeaderReachesOnRequest(string $method, string $action): void
    {
        $request = new Request();
        $request->withMethod($method);
        $request->withHeader('token', 'abc-123');
        $controller = new HeaderActionController($request, new Response(), $action);
        $controller->__hook();
        $this->assertSame('abc-123', $controller->token);
        $this->assertSame($action, $controller->executed);
    }

    public function testExtendParamResolvesOnlyInheritedFieldsBeforeCheckingActions(): void
    {
        $info = (new AttributeCache())->parseClass(InheritedGetController::class);
        $params = $info->onRequest->onRequestParams;
        self::assertSame(['ticket', 'locale'], array_keys($params));
        self::assertSame([ParamFrom::HEADER], $params['ticket']->from);
        self::assertNull($info->apis['index']->acceptContentType);
    }

    public function testOnlyEffectivePublicSourcesContributeToContentType(): void
    {
        $apis = (new AttributeCache())->parseClass(SharedBodyController::class)->apis;
        self::assertSame(ContentType::JSON, $apis['sharedOnly']->acceptContentType);
        self::assertSame(ContentType::JSON, $apis['same']->acceptContentType);
        self::assertSame(ContentType::FORM_URLENCODED, $apis['override']->acceptContentType);
        self::assertSame(ContentType::FORM_DATA, $apis['upload']->acceptContentType);
        self::assertNull($apis['ignored']->acceptContentType);
    }

    #[TestWith([MixedBodyController::class])]
    #[TestWith([RootBodyController::class])]
    public function testConflictingPublicBodyIsRejected(string $class): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage("class {$class}, action index: conflicting request body sources");
        (new AttributeCache())->parseClass($class);
    }

    public function testOnlyInjectedPropertiesAreCached(): void
    {
        $properties = (new AttributeCache())->parseClass(InjectedPropertyController::class)->propertyAttribute;
        self::assertSame(['service', 'user'], array_keys($properties));
    }

    public function testNonBodySourcesAndActionOverridesAreAllowed(): void
    {
        $apis = (new AttributeCache())->parseClass(CompatibleController::class)->apis;
        $this->assertArrayHasKey('index', $apis);
        $this->assertArrayHasKey('probe', $apis);
        $this->assertArrayHasKey('index', (new AttributeCache())->parseClass(OverrideController::class)->apis);
        $this->assertArrayHasKey('index', (new AttributeCache())->parseClass(IgnoredController::class)->apis);
    }
}

class PublicAccount
{
    #[Param(validate: [new Required()])]
    public int $id;
}

abstract class PublicObjectController extends AnnotationController
{
    #[ObjectParam('account', from: ParamFrom::JSON, class: PublicAccount::class)]
    public function onRequest(?string $action): ?bool { return true; }
}

class StructuredPublicController extends PublicObjectController
{
    public ?array $data = null;
    public ?PublicAccount $received = null;

    #[ExtendParam]
    #[ListParam('ids', from: ParamFrom::JSON, ignoreAction: ['preview'], itemType: ParamType::INT, itemValidate: [new Integer()])]
    public function onRequest(?string $action, ?array $data = null): ?bool
    {
        $this->data = $data;
        return true;
    }

    #[Api(HttpMethod::POST)]
    public function save(PublicAccount $account): void { $this->received = $account; }

    #[Api(requestParam: [new Param('account')])]
    public function preview(): void {}
}

class MissingPublicClass extends AnnotationController
{
    #[ObjectParam('account')]
    public function onRequest(?string $action): ?bool { return true; }
}

class UnnamedPublicList extends AnnotationController
{
    #[ListParam]
    public function onRequest(?string $action): ?bool { return true; }
}

class DuplicatePublicList extends AnnotationController
{
    #[Param('ids')]
    #[ListParam('ids')]
    public function onRequest(?string $action): ?bool { return true; }
}

#[PreCall(null)]
class InvalidGlobalCallback extends AnnotationController {}

class InvalidMethodCallback extends AnnotationController
{
    #[PreCall(null)]
    public function index(): void {}
}

class ConflictingController extends AnnotationController
{
    #[Param('ticket', from: [ParamFrom::POST])]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api]
    public function index() {}
}
class MixedSourceController extends AnnotationController
{
    #[Param('ticket', from: [ParamFrom::GET, ParamFrom::POST])]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api]
    public function index() {}
}
class HeadConflictController extends AnnotationController
{
    #[Param('ticket', from: ParamFrom::JSON)]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api(allowMethod: HttpMethod::HEAD)]
    public function index() {}
}
abstract class HeaderBaseController extends AnnotationController
{
    public ?string $token = null;

    #[Param('token', from: ParamFrom::HEADER)]
    public function onRequest(?string $action, ?array $data = null): ?bool
    {
        $this->token = $data['token'];
        return true;
    }
}
class HeaderActionController extends HeaderBaseController
{
    public ?string $executed = null;

    #[Api]
    public function index() { $this->executed = __FUNCTION__; }
    #[Api(allowMethod: HttpMethod::HEAD)]
    public function probe() { $this->executed = __FUNCTION__; }
}
class CompatibleController extends AnnotationController
{
    #[Param('query', from: ParamFrom::GET)]
    #[Param('session', from: ParamFrom::COOKIE)]
    #[Param('service', from: ParamFrom::DI)]
    #[Param('user', from: ParamFrom::CONTEXT)]
    #[Param('ticket', from: [ParamFrom::HEADER, ParamFrom::COOKIE])]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api]
    public function index() {}
    #[Api(allowMethod: HttpMethod::HEAD)]
    public function probe() {}
}
class OverrideController extends ConflictingController
{
    #[Api(requestParam: [new Param('ticket', from: ParamFrom::GET)])]
    public function index() {}
}
class IgnoredController extends AnnotationController
{
    #[Param('ticket', from: ParamFrom::POST, ignoreAction: ['index'])]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api]
    public function index() {}
}

abstract class PostBaseController extends AnnotationController
{
    #[Param('ticket', from: ParamFrom::POST)]
    #[Param('locale', from: ParamFrom::COOKIE)]
    #[Param('ignored', from: ParamFrom::POST)]
    public function onRequest(?string $action): ?bool { return true; }

    #[Api]
    abstract public function index();
}

abstract class ExtendedGetController extends PostBaseController
{
    #[ExtendParam(['ticket', 'locale'])]
    #[Param('ticket', from: ParamFrom::HEADER)]
    public function onRequest(?string $action): ?bool { return true; }
}

class InheritedGetController extends ExtendedGetController
{
    #[Api]
    public function index() {}
}

class SharedBodyController extends AnnotationController
{
    #[Param('ticket', from: ParamFrom::JSON, ignoreAction: ['upload', 'ignored'])]
    #[Param('file', from: ParamFrom::FILE, ignoreAction: ['sharedOnly', 'same', 'override', 'ignored'])]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api(HttpMethod::POST)]
    public function sharedOnly() {}
    #[Api(HttpMethod::POST, [new Param('id', ParamFrom::JSON)])]
    public function same() {}
    #[Api(HttpMethod::POST, [new Param('ticket', ParamFrom::POST)])]
    public function override() {}
    #[Api(HttpMethod::POST, [new Param('id', ParamFrom::POST)])]
    public function upload() {}
    #[Api(HttpMethod::POST)]
    public function ignored() {}
}

class MixedBodyController extends AnnotationController
{
    #[Param('ticket', from: ParamFrom::JSON)]
    public function onRequest(?string $action): ?bool { return true; }
    #[Api(HttpMethod::POST, [new Param('id', ParamFrom::POST)])]
    public function index() {}
}

class RootBodyController extends MixedBodyController
{
    #[Api(HttpMethod::POST, new ObjectParam('ticket', from: ParamFrom::XML, class: \stdClass::class))]
    public function index() {}
}

class InjectedPropertyController extends AnnotationController
{
    public string $unused;
    #[Di('service')]
    protected mixed $service;
    #[Context('user')]
    public mixed $user;
}
