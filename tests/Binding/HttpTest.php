<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\{Stream, UploadFile};
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ListItems, OnRequest, Param, PreCall};
use EasySwoole\HttpAnnotation\Attributes\Xml\{XmlItem, XmlAttribute, XmlText};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Document\RequestSchema;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod as M, ParamFrom as F, ParamType};
use EasySwoole\HttpAnnotation\Exception\{ParamValidateFail, RequestMethodNotAllow};
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Validator\{Required, RequiredIf, IsObject, IsList, MaxLength};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Item extends AbstractDto
{
    #[Param(key: 'id', validate: [new Required()])]
    #[XmlAttribute]
    public int $productId;

    #[Param]
    public int $quantity = 1;
}

final class Amount extends AbstractDto
{
    #[Param]
    #[XmlText]
    public string $value = '0';

    #[Param]
    #[XmlAttribute]
    public string $currency = 'CNY';
}

final class Order extends AbstractDto
{
    #[Param(validate: [new MaxLength(100)])]
    #[ListItems(Item::class)]
    #[XmlItem('product')]
    public array $products = [];

    #[Param]
    public Amount $amount;

    #[Param(validate: [new IsObject()])]
    public array $config;
}

final class OrderBatch extends AbstractDto
{
    #[Param(F::GET, 'tenant_id')]
    public int $tenant;

    #[Param(key: 'orders')]
    #[ListItems(Order::class)]
    public array $rows;
}

final class Attachment extends AbstractDto
{
    #[Param(F::FILE, 'file')]
    public UploadFile $attachment;
}

abstract class Guard extends AnnotationController
{
    public array $events = [];
    public ?\Throwable $error = null;
    public mixed $result = null;

    #[OnRequest(10)]
    protected function login(#[Param(F::HEADER)] string $token): bool
    {
        throw new \LogicException('overridden');
    }

    #[OnRequest(-1)]
    protected function tenant(): bool
    {
        $this->events[] = 'tenant';
        return true;
    }

    protected function onRequest(?string $action): ?bool
    {
        $this->events[] = 'native';
        return true;
    }

    protected function afterAction(?string $actionName): void
    {
        $this->events[] = 'after';
    }

    protected function onException(\Throwable $throwable): void
    {
        $this->error = $throwable;
    }
}

#[PreCall([Endpoints::class, 'before'])]
final class Endpoints extends Guard
{
    public static function before(string $action, Request $request, Response $response): bool
    {
        return !$request->hasHeader('abort');
    }

    public static function quota(Request $request, Response $response): bool
    {
        return !$request->hasHeader('quota');
    }

    #[OnRequest]
    protected function login(#[Param(F::HEADER)] string $token): bool
    {
        $this->events[] = $token;
        return $token === 'ok';
    }

    #[Api(M::POST, F::JSON)]
    #[PreCall([Endpoints::class, 'quota'])]
    public function save(#[Param] Order $body): void
    {
        $this->result = $body;
    }

    #[Api(M::POST, F::JSON, ignoreOnRequest: ['login'])]
    public function batch(#[Param] OrderBatch $batch): void
    {
        $this->result = $batch;
    }

    #[Api(M::POST, F::XML, ignoreOnRequest: ['LOGIN', 'login'])]
    public function xmlOrder(#[Param] Order $body): void
    {
        $this->result = $body;
    }

    #[Api(M::POST, F::XML, ignoreOnRequest: ['login'])]
    public function xmlAmount(#[Param] Amount $amount): void
    {
        $this->result = $amount;
    }

    #[Api(M::POST, ignoreOnRequest: ['login'])]
    public function xmlLookup(
        #[Param([F::XML, F::GET], 'id', validate: [new Required()])] #[XmlAttribute] int $merchantId,
        #[Param(F::GET, validate: [new RequiredIf('merchantId', 1)])] ?string $code = null,
    ): void {
        $this->result = $merchantId;
    }

    #[Api(M::POST, F::JSON, ignoreOnRequest: ['login'])]
    public function edit(
        #[Param(from: F::ROUTE)] int $id,
        #[Param([F::GET, F::JSON], 'a.b')] ?string $title,
        #[Param(key: 'item')] Item $item,
        #[Param(validate: [new IsList()])] array $tags,
        #[Param(F::RAW_POST)] string $raw,
        #[Param(F::COOKIE)] ?string $locale,
        #[Param] bool $publish,
        #[Param] #[ListItems(ParamType::BOOL)] array $enabled = [],
    ): void {
        $this->result = [$id, $title, $item->productId, $tags, $raw, $locale, $publish, $enabled];
    }

    #[Api(M::POST, ignoreOnRequest: ['login'])]
    public function upload(#[Param(F::FILE)] ?UploadFile $file): void
    {
        $this->result = $file;
    }

    #[Api(M::POST, ignoreOnRequest: ['login'])]
    public function attach(#[Param] Attachment $input): void
    {
        $this->result = $input;
    }

    #[Api(M::POST, ignoreOnRequest: ['login'])]
    public function fallback(#[Param([F::GET, F::JSON], 'x.y', validate: [new Required()])] int $x): void
    {
        $this->result = $x;
    }
}

final class HttpTest extends TestCase
{
    private function dispatch(string $action, string $body = '', ?Request $request = null): Endpoints
    {
        $request ??= (new Request())->withMethod('POST');
        $request = clone $request;
        $request->withBody(new Stream($body));
        $controller = new Endpoints($request, new Response(), $action);
        $controller->__hook();
        return $controller;
    }

    public function testLifecycleAndShortCircuit(): void
    {
        $request = (new Request())->withMethod('POST')->withHeader('TOKEN', ['no', 'ok']);
        $c = $this->dispatch('save', '{', $request);
        self::assertNull($c->error);
        self::assertSame(['tenant', 'no', 'after'], $c->events);
        $request->withHeader('token', 'ok')->withHeader('quota', '0');
        $c = $this->dispatch('save', '{', $request);
        self::assertSame(['tenant', 'ok', 'native', 'after'], $c->events);
        self::assertSame('parse.json', $c->error->messageKey);
        self::assertSame('[save] Invalid JSON format', $c->error->getMessage());
        self::assertSame('JSON 格式错误', $c->error->formatMessage(ChineseMap::MESSAGES));
        $c = $this->dispatch('save', '{"config":{}}', $request);
        self::assertNull($c->error);
        self::assertNull($c->result);
        $request->withoutHeader('quota');
        $c = $this->dispatch('save', '{"config":{"0":"x"}}', $request);
        self::assertNull($c->error);
        self::assertSame(['x'], $c->result->config);
        self::assertSame(['after'], $this->dispatch('Save')->events);
        self::assertInstanceOf(RequestMethodNotAllow::class, $this->dispatch('save', '', new Request())->error);
        $abort = $this->dispatch('save', '', (new Request())->withHeader('abort', '1'));
        self::assertSame(['after'], $abort->events);
        self::assertNull($abort->error);
        $s = ControllerSchema::get(Endpoints::class);
        self::assertSame($s, ControllerSchema::get(Endpoints::class));
        self::assertSame($s->actions['save']->onRequests[0], $s->actions['edit']->onRequests[0]);
    }

    public function testListLimitIsCheckedBeforeBindingChildDtos(): void
    {
        $request = (new Request())->withMethod('POST')->withHeader('token', 'ok');
        $products = array_fill(0, 101, ['id' => 'bad']);
        $body = static fn(array $items) => json_encode(['products' => $items, 'config' => new \stdClass()], JSON_THROW_ON_ERROR);
        $error = $this->dispatch('save', $body($products), $request)->error;
        self::assertSame('products', $error->fieldPath);
        self::assertSame('rule.MaxLength', $error->messageKey);

        array_pop($products);
        $error = $this->dispatch('save', $body($products), $request)->error;
        self::assertSame('products[0].id', $error->fieldPath);
        self::assertSame('type.int', $error->messageKey);
        self::assertSame('[save] JSON.products[0].id must be an integer', $error->getMessage());
        self::assertSame('products[0].id 必须为整数', $error->formatMessage(ChineseMap::MESSAGES));
    }

    public function testRootSourcesAndNestedObjectShapesSurviveListBinding(): void
    {
        $request = (new Request())->withMethod('POST')->withQueryParams(['tenant_id' => '7']);
        $body = <<<'JSON'
            {
                "tenant_id": 99,
                "value": "top",
                "orders": [
                    {"config": {}, "amount": {}, "products": [{"id": "8"}]},
                    {"config": {"0": "x"}}
                ]
            }
            JSON;
        $controller = $this->dispatch('batch', $body, $request);
        self::assertNull($controller->error);
        $batch = $controller->result;
        self::assertSame(7, $batch->tenant);
        self::assertSame(8, $batch->rows[0]->products[0]->productId);
        self::assertTrue($batch->rows[0]->hasProvided('amount'));
        self::assertFalse($batch->rows[1]->hasProvided('amount'));
        self::assertSame(['x'], $batch->rows[1]->config);
        self::assertSame('0', $batch->rows[1]->amount->value);

        $error = $this->dispatch('batch', '{"orders":[{"config":{}},{"config":{},"amount":[]}]}', $request)->error;
        self::assertInstanceOf(ParamValidateFail::class, $error);
        self::assertSame('type.object', $error->messageKey);
        self::assertSame('orders[1].amount', $error->fieldPath);
        self::assertSame(F::JSON, $error->source);
    }

    public function testBusinessArrayUsesPropertyNamesAtEveryLevel(): void
    {
        $batch = OrderBatch::validate([
            'tenant' => '7',
            'rows' => [['config' => ['ok' => true], 'products' => [['productId' => '8']]]],
        ]);
        self::assertSame(7, $batch->tenant);
        self::assertSame(8, $batch->rows[0]->products[0]->productId);
        self::assertFalse($batch->rows[0]->hasProvided('amount'));
    }

    public function testMixedParameters(): void
    {
        $req = (new Request())->withMethod('POST')->withQueryParams(['id' => 9, 'a.b' => null]);
        $req->withCookieParams(['locale' => 'zh']);
        $req->setRouteParams(['id' => '3']);
        $body = '{"a.b":"fallback","item":{"id":"8"},"tags":[],"publish":false,"enabled":["TRUE",0]}';
        $c = $this->dispatch('edit', $body, $req);
        self::assertNull($c->error);
        self::assertSame([3, null, 8, [], $body, 'zh', false, [true, false]], $c->result);
    }

    public function testLiteralKeyAndFirstHit(): void
    {
        $req = (new Request())->withMethod('POST')->withQueryParams(['x.y' => '2']);
        self::assertSame(2, $this->dispatch('fallback', '{', $req)->result);
        $error = $this->dispatch('fallback', '{}')->error;
        self::assertSame('["x.y"]', $error->fieldPath);
        self::assertNull($error->source);
        self::assertSame('[fallback] GET|JSON["x.y"] must be provided and cannot be null', $error->getMessage());
        self::assertSame('["x.y"] 必须提交且不能为 null', $error->formatMessage(ChineseMap::MESSAGES));
        self::assertSame(F::JSON, $this->dispatch('fallback', '{"x.y":null}')->error->source);
    }

    public function testUpload(): void
    {
        $req = (new Request())->withMethod('POST');
        $file = new UploadFile('', 0, UPLOAD_ERR_OK);
        self::assertSame($file, $this->dispatch('upload', '', $req->withUploadedFiles(['file' => $file]))->result);
        foreach ([[$file], [], new UploadFile('', 0, UPLOAD_ERR_PARTIAL)] as $bad) {
            $e = $this->dispatch('upload', '', $req->withUploadedFiles(['file' => $bad]))->error;
            self::assertSame('input.upload', $e->messageKey);
            self::assertSame(F::FILE, $e->source);
            self::assertSame('请重新上传 file', $e->formatMessage(['input.upload' => '请重新上传 {path}']));
        }
        $c = $this->dispatch('upload', '', $req->withUploadedFiles(['file' => new UploadFile('', 0, UPLOAD_ERR_NO_FILE)]));
        self::assertNull($c->error);
        self::assertNull($c->result);
    }

    public function testUploadDtoKeepsTheFileInstanceAndChecksItsType(): void
    {
        $file = new UploadFile('', 0, UPLOAD_ERR_OK);
        $req = (new Request())->withMethod('POST')->withUploadedFiles(['file' => $file]);
        $controller = $this->dispatch('attach', '', $req);
        self::assertNull($controller->error);
        self::assertSame($file, $controller->result->attachment);
        self::assertSame($file, Attachment::validate(['attachment' => $file])->attachment);
        self::assertSame($file, (new Attachment(['attachment' => $file]))->attachment);
        try {
            Attachment::validate(['attachment' => new \stdClass()]);
            self::fail('Expected an upload file');
        } catch (ParamValidateFail $error) {
            self::assertSame('attachment', $error->fieldPath);
            self::assertSame('type.object', $error->messageKey);
        }
        $this->expectException(\InvalidArgumentException::class);
        new Attachment(['attachment' => 'file.txt']);
    }

    public function testXml(): void
    {
        $c = $this->dispatch('xmlOrder', '<r><products count="5"><product id="3"/></products>'
            . '<amount currency="EUR">1<![CDATA[9.9]]>0</amount><config><ok>1</ok></config></r>');
        self::assertNull($c->error);
        self::assertSame(['tenant', 'native', 'after'], $c->events);
        self::assertSame(3, $c->result->products[0]->productId);
        self::assertSame(['value' => '19.90', 'currency' => 'EUR'], $c->result->amount->toArray());
        self::assertSame(['ok' => '1'], $c->result->config);
        $c = $this->dispatch('xmlOrder', '<r><products/><config/></r>');
        self::assertNull($c->error);
        self::assertTrue($c->result->hasProvided('products'));
        self::assertFalse($c->result->hasProvided('amount'));
        self::assertSame('0', $c->result->amount->value);
        $c = $this->dispatch('xmlOrder', '<r><amount/><config/></r>');
        self::assertSame('', $c->result->amount->value);
    }

    public function testXmlRootTextAllowsTextAndAttributeBindingsButNotChildFields(): void
    {
        $body = '<r id="2" currency="EUR"><![CDATA[19.90]]></r>';
        self::assertSame(2, $this->dispatch('xmlLookup', $body)->result);
        self::assertSame(['value' => '19.90', 'currency' => 'EUR'], $this->dispatch('xmlAmount', $body)->result->toArray());

        $error = $this->dispatch('xmlOrder', $body)->error;
        self::assertSame('parse.xml', $error->messageKey);
        self::assertNull($error->fieldPath);
        self::assertSame('[xmlOrder] Invalid XML format', $error->getMessage());
        self::assertSame('XML 格式错误', $error->formatMessage(ChineseMap::MESSAGES));
    }

    public function testXmlAttributeAndQueryUseSourceSpecificKeys(): void
    {
        $schema = ControllerSchema::get(Endpoints::class);
        $fields = (new RequestSchema())->build($schema, $schema->actions['xmlLookup'])['fields'];
        self::assertSame('XML.@id → GET.id', $fields[1]['rules'][0]['params']['field']);

        foreach ([
            ['<r id="bad"/>', ['id' => '3'], F::XML, '@id', 'type.int'],
            ['<r/>', ['id' => 'bad'], F::GET, 'id', 'type.int'],
            ['<r/>', [], null, 'id', 'rule.Required'],
        ] as [$body, $query, $source, $path, $key]) {
            $request = (new Request())->withMethod('POST')->withQueryParams($query);
            $error = $this->dispatch('xmlLookup', $body, $request)->error;
            self::assertInstanceOf(ParamValidateFail::class, $error);
            self::assertSame($source, $error->source);
            self::assertSame($path, $error->fieldPath);
            self::assertSame($key, $error->messageKey);
        }
    }

    public static function xmlErrorModes(): iterable
    {
        yield 'default' => [false];
        yield 'collect' => [true];
    }

    #[DataProvider('xmlErrorModes')]
    public function testXmlParserDoesNotChangeModeOrLeaveBufferedErrors(bool $collect): void
    {
        $previous = libxml_use_internal_errors($collect);
        try {
            libxml_clear_errors();
            foreach (['<r>', '<order>'] as $body) {
                $invalid = $this->dispatch('xmlOrder', $body);
                self::assertSame('parse.xml', $invalid->error->messageKey);
                self::assertSame($collect, libxml_use_internal_errors());
                self::assertFalse(libxml_get_last_error());
                self::assertSame([], libxml_get_errors());
            }
            $valid = $this->dispatch('xmlOrder', '<r><!-- <!DOCTYPE --><amount><![CDATA[<!DOCTYPE]]></amount><config/></r>');
            self::assertSame('<!DOCTYPE', $valid->result->amount->value);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function testXmlParserDoesNotClearCallerErrors(): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            (new \DOMDocument())->loadXML('<caller>');
            $callerError = libxml_get_errors()[0];
            $invalid = $this->dispatch('xmlOrder', '<order>');
            self::assertSame('parse.xml', $invalid->error->messageKey);
            self::assertTrue(libxml_use_internal_errors());
            self::assertEquals($callerError, libxml_get_errors()[0]);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function xmlErrors(): iterable
    {
        foreach (['', '<r>', '<!DOCTYPE r><r/>', '<r xmlns:x="urn:v"/>', '<r>mix<a/></r>'] as $doc) {
            yield [$doc, 'parse.xml', null];
        }
        yield ['<r><config><a/><a/></config></r>', 'input.xml', 'config.a'];
        yield ['<r><products><bad/></products></r>', 'type.list', 'products'];
        yield ['<r><products/><products/></r>', 'input.xml', 'products'];
        yield ['<r><amount>10<a/></amount></r>', 'input.xml', 'amount'];
        yield ['<r><config/><products><product id="bad"/></products></r>', 'type.int', 'products[0].@id'];
        yield ['<r><config/><products><product/></products></r>', 'rule.Required', 'products[0].@id'];
    }

    #[DataProvider('xmlErrors')]
    public function testXmlError(string $body, string $key, ?string $path): void
    {
        $e = $this->dispatch('xmlOrder', $body)->error;
        self::assertInstanceOf(ParamValidateFail::class, $e);
        self::assertSame('xmlOrder', $e->methodName);
        self::assertSame(F::XML, $e->source);
        self::assertSame($key, $e->messageKey);
        self::assertSame($path, $e->fieldPath);
        $map = ['parse.xml' => '请检查报文', 'input.xml' => '请检查 {path} 的结构'];
        if ($key === 'parse.xml') {
            self::assertSame('请检查报文', $e->formatMessage($map));
        } elseif ($key === 'input.xml') {
            self::assertSame("请检查 $path 的结构", $e->formatMessage($map));
        } else {
            self::assertSame($e->formatMessage(), $e->formatMessage($map));
        }
    }
}
