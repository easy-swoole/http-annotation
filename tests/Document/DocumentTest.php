<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Attributes\{ApiResponse, ResponseField};
use EasySwoole\HttpAnnotation\Bean\Example\{FormResponseExample, JsonResponseExample, XmlResponseExample};
use EasySwoole\HttpAnnotation\Document\{Document, ResponseSchema};
use EasySwoole\HttpAnnotation\Enum\ResponseType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Tests\Document\Fixtures\Orders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResponseTypes
{
    #[ResponseField]
    public $untyped;

    #[ResponseField]
    public string $name;

    #[ResponseField(items: ResponseType::INT)]
    public ?array $ids;
}

final class DocumentTest extends TestCase
{
    private function document(): Document
    {
        return new Document(__DIR__ . '/Fixtures', __NAMESPACE__ . '\Fixtures');
    }

    public function testUnmatchedRootKeepsFullNamespaceAndHonorsPathMap(): void
    {
        $doc = new Document(__DIR__ . '/Fixtures', 'App\HttpController');
        $doc->getConfig()->setPathMap([Orders::class => ['create' => '/orders/{id}']]);
        [$index, $create] = $doc->scan()->groups[0]->apis;
        self::assertSame('/easySwoole/httpAnnotation/tests/document/fixtures/orders/', $index->path);
        self::assertSame('/orders/{id}', $create->path);
    }

    public function testScanAndIsolation(): void
    {
        AnnotationChecker::check(__DIR__ . '/Fixtures/Orders.php');
        $doc = $this->document();
        $doc->getConfig()->setRuleDescriptions(['Min' => '至少 {min}']);
        $doc->getConfig()->setPathMap([Orders::class => ['create' => '/orders/{id}.html']]);
        $group = $doc->scan()->groups[0];
        self::assertSame('业务.订单', $group->groupName);
        self::assertTrue($group->isMarkdown);
        [$index, $create] = $group->apis;
        self::assertSame('/orders/', $index->path);
        self::assertSame('/orders/{id}.html', $create->path);
        self::assertSame(['X-Key', 'page'], array_column($index->request['fields'], 'key'));
        self::assertSame('会话', $index->request['fields'][0]['description']);
        self::assertSame('int', $index->responses[0]['items']['type']);
        self::assertSame('json', $create->request['bodyMode']);
        $fields = $create->request['fields'];
        self::assertSame(['order_type', 'note', 'reason', 'items', 'status'], array_column($fields, 'key'));
        self::assertSame('conditional', $fields[2]['required']);
        self::assertSame('order_type', $fields[2]['rules'][0]['params']['field']);
        self::assertSame('Required', $fields[2]['rules'][0]['then']['rules'][0]['name']);
        $quantity = $fields[3]['items']['fields'][0];
        self::assertSame('至少 1', $quantity['rules'][0]['description']);
        self::assertSame(['0', '0.0', '"0"', 'null'], array_column($quantity['examples'], 'text'));
        self::assertSame(0, $fields[4]['default']);
        self::assertSame([0, 1], array_column($fields[4]['enum'], 'value'));
        $data = json_encode($group, JSON_THROW_ON_ERROR);
        foreach (['internal', 'secret', '123456', 'private message'] as $secret) {
            self::assertStringNotContainsString($secret, $data);
        }
        $again = $this->document()->scan()->groups[0]->apis;
        self::assertSame('/orders/create', $again[1]->path);
        self::assertSame('最小值为 1', $again[0]->request['fields'][1]['rules'][0]['description']);
    }

    public function testResponseNullabilityRequiresADeclaredPhpType(): void
    {
        $schema = new ResponseSchema();
        $fields = $schema->build(new ApiResponse(ResponseTypes::class))['fields'];
        self::assertSame(['untyped' => null, 'name' => false, 'ids' => true], array_column($fields, 'nullable', 'name'));
        self::assertSame('string', $fields[0]['type']);
        self::assertArrayNotHasKey('nullable', $fields[2]['items']);
        $inline = $schema->build(new ApiResponse([new ResponseField('id', ResponseType::INT)]));
        self::assertSame([null], array_column($inline['fields'], 'nullable'));
    }

    public function testResponsesAndExamples(): void
    {
        $api = $this->document()->scan()->groups[0]->apis[1];
        self::assertCount(2, $api->responses);
        $fields = $api->responses[0]['items']['fields'];
        self::assertSame('int', $fields[0]['type']);
        self::assertSame(['type' => 'object', 'fields' => []], $fields[1]['items']);
        self::assertTrue($fields[2]['nullable']);
        self::assertSame($fields[0]['enum'], $fields[2]['items']['enum']);
        self::assertSame($fields[0]['enum'], $api->responses[1]['fields'][0]['enum']);
        self::assertSame(['content-TYPE' => 'vendor/type'], $api->examples[0]['request']['headers']);
        self::assertSame(['a=1', 'b=2'], $api->examples[0]['response']['headers']['Set-Cookie']);
        self::assertNull($api->examples[1]['response']['body']);
        self::assertSame('a=1&b=a+b', (new FormResponseExample(['a' => 1, 'b' => 'a b']))->getBody());
        self::assertStringContainsString('0.0', (new JsonResponseExample([0.0]))->getBody());
        $this->expectException(Annotation::class);
        (new XmlResponseExample([]))->getBody();
    }

    public static function invalidResponses(): iterable
    {
        yield [new ApiResponse(ResponseType::ARRAY, items: ResponseType::INT)];
        yield [new ApiResponse(items: ResponseType::OBJECT)];
        yield [new ApiResponse([new ResponseField()])];
        yield [new ApiResponse([new ResponseField('id'), new ResponseField('id')])];
        yield [new ApiResponse([new ResponseField('date', \DateTime::class)])];
        yield [new ApiResponse(items: 'MissingClass')];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidResponse(ApiResponse $response): void
    {
        $this->expectException(Annotation::class);
        (new ResponseSchema())->build($response);
    }

    public function testStandaloneHtml(): void
    {
        $html = $this->document()->scan2Html();
        self::assertStringContainsString('业务.订单', $html);
        self::assertStringNotContainsString('</script><b>sample', $html);
        self::assertStringNotContainsString('private message', $html);
        self::assertStringContainsString('fetch(', $html);
    }
}
