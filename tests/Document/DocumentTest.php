<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup, ApiResponse, ResponseField};
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Example\{FormResponseExample, JsonResponseExample, XmlResponseExample};
use EasySwoole\HttpAnnotation\Document\{Document, ResponseSchema};
use EasySwoole\HttpAnnotation\Enum\ResponseType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Language\ChineseMap;
use EasySwoole\HttpAnnotation\Tests\Document\Fixtures\Orders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[ApiGroup('Admin')]
class AdminLookup extends AnnotationController
{
    #[Api]
    public function detail(): void {}
}

final class UngroupedLookup extends AdminLookup {}

#[ApiGroup('Admin')]
final class EmptyAdmin extends AnnotationController {}

#[ApiGroup('admin')]
final class AdminSearch extends AnnotationController
{
    #[Api]
    public function search(): void {}
}

#[ApiGroup('Admin.User')]
final class UserLookup extends AdminLookup {}

final class ResponseTypes
{
    #[ResponseField(examples: [1, 2, 3])]
    public $untyped;

    #[ResponseField]
    public string $name;

    #[ResponseField(items: ResponseType::INT)]
    public ?array $ids;

    #[ResponseField(type: ResponseType::STRING)]
    public ?int $orderNo;

    #[ResponseField(description: '订单状态，0 待支付，1 已支付', examples: [0, 1])]
    public int $status;
}

final class DocumentTest extends TestCase
{
    private function document(): Document
    {
        return new Document(__DIR__ . '/Fixtures/Orders.php', __NAMESPACE__ . '\Fixtures');
    }

    public function testGroupsAreCaseSensitiveAndAllowSharedPrefixesAndEmptyControllers(): void
    {
        // The checker also counts UngroupedLookup and EmptyAdmin.
        self::assertSame(5, AnnotationChecker::check(__FILE__));
        $doc = new Document(__FILE__);
        $doc->getConfig()->setPathMap([
            AdminLookup::class => ['detail' => '/same'],
            AdminSearch::class => ['search' => '/same'],
            UserLookup::class => ['detail' => '/same'],
        ]);
        $groups = $doc->scan()->groups;
        self::assertSame([AdminLookup::class, AdminSearch::class, UserLookup::class], array_column($groups, 'controller'));
        self::assertSame(['Admin', 'admin', 'Admin.User'], array_column($groups, 'groupName'));
        $apis = array_merge(...array_column($groups, 'apis'));
        self::assertSame(['detail', 'search', 'detail'], array_column($apis, 'action'));
        self::assertSame(['/same', '/same', '/same'], array_column($apis, 'path'));
        self::assertEquals($groups, $doc->scan()->groups);
    }

    public function testUnmatchedRootKeepsFullNamespaceAndHonorsPathMap(): void
    {
        $doc = new Document(__DIR__ . '/Fixtures/Orders.php', 'App\HttpController');
        $doc->getConfig()->setPathMap([Orders::class => ['create' => '/orders/{id}']]);
        [$index, $create] = $doc->scan()->groups[0]->apis;
        self::assertSame('/easySwoole/httpAnnotation/tests/document/fixtures/orders/', $index->path);
        self::assertSame('/orders/{id}', $create->path);
    }

    public function testDocumentIncludesOnlyEffectiveOnRequestInputsInExecutionOrder(): void
    {
        $group = (new Document(__DIR__ . '/Fixtures/Accounts.php'))->scan()->groups[0];
        $apis = array_column($group->apis, null, 'action');
        $update = $apis['update']->request['fields'];
        self::assertSame(['checkTenant', 'checkLogin', 'update'], array_column($update, 'method'));
        self::assertSame(['X-Tenant', 'X-Token', 'name'], array_column($update, 'key'));
        self::assertSame('租户编号', $update[0]['description']);
        $login = $apis['login']->request['fields'];
        self::assertSame(['checkTenant', 'login'], array_column($login, 'method'));
        self::assertSame(['X-Tenant', 'account'], array_column($login, 'key'));
        self::assertSame([], $apis['ping']->request['fields']);
    }

    public function testHtmlRendersIndependentMarkdownAndPreservesExampleNumbers(): void
    {
        $doc = new Document(__DIR__ . '/Fixtures/Accounts.php');
        $doc->getConfig()->setProjectName('A & <B>');
        $doc->getConfig()->setDescription(new Markdown(__DIR__ . '/Fixtures/intro.md'));
        $project = $doc->scan();
        $group = $project->groups[0];
        $apis = array_column($group->apis, null, 'action');
        $request = $apis['update']->examples[0]['request'];
        self::assertSame(['id' => 9007199254740993], $request['route']);
        self::assertSame(['ids' => [9007199254740993], 'amount' => 1.0], $request['query']);
        self::assertNull($apis['login']->description);
        $html = $doc->renderHtml($project);
        self::assertSame($doc->scan2Html(), $html);
        self::assertSame($html, (new Document(__DIR__ . '/absent-dir'))->renderHtml($project));
        self::assertStringContainsString('<title>A &amp; &lt;B&gt;</title>', $html);
        self::assertSame(1, preg_match('~id="data">(.*?)</script>~s', $html, $match));
        $data = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        foreach ([[$project, '订单'], [$group, '账户管理'], [$apis['update'], '修改名称']] as [$node, $heading]) {
            self::assertTrue($node->isMarkdown);
            self::assertStringContainsString("<strong>$heading</strong>", $data['markdown'][$node->description]);
        }
        $params = $data['exampleParams'][$group->controller . '::update'][0];
        self::assertStringContainsString('9007199254740993', $params['route']);
        self::assertStringContainsString('9007199254740993', $params['query']);
        self::assertStringContainsString('"amount": 1.0', $params['query']);
    }

    public function testEmptyGroupsRenderAfterScanDirectoryIsRemoved(): void
    {
        $dir = sys_get_temp_dir() . '/annotation-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $doc = new Document($dir);
        try {
            $project = $doc->scan();
            self::assertSame([], $project->groups);
            $html = $doc->scan2Html();
        } finally {
            rmdir($dir);
        }
        self::assertStringContainsString('"groups":[]', $html);
        self::assertSame($html, $doc->renderHtml($project));
    }

    public function testRenderUsesScannedContentAfterConfigChangesAndSourceRemoval(): void
    {
        $dir = sys_get_temp_dir() . '/annotation-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $doc = new Document($dir);
        try {
            file_put_contents("$dir/Example.php", <<<'PHP'
<?php
namespace Demo\Rendering;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup};
use EasySwoole\HttpAnnotation\Bean\Description\Markdown;

#[ApiGroup('Demo', description: new Markdown(__DIR__ . '/group.md'))]
final class Example extends AnnotationController {
    #[Api] public function index(): void {}
}
PHP);
            require "$dir/Example.php";
            file_put_contents("$dir/group.md", '**Original group**');
            file_put_contents("$dir/project.md", '');
            $doc->getConfig()->setProjectName('Original');
            $doc->getConfig()->setDescription(new Markdown("$dir/project.md"));
            $project = $doc->scan();
            self::assertSame('', $project->description);
            self::assertSame('**Original group**', $project->groups[0]->description);
            $expected = $doc->scan2Html();
            $doc->getConfig()->setProjectName('Changed');
        } finally {
            foreach (glob("$dir/*") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        self::assertSame($expected, $doc->renderHtml($project));
    }

    public function testScanAndIsolation(): void
    {
        self::assertSame(1, AnnotationChecker::check(__DIR__ . '/Fixtures/Orders.php'));
        $doc = $this->document();
        $doc->getConfig()->setRuleDescriptions(ChineseMap::RULES, ['Min' => '至少 {min}']);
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
        self::assertSame('conditional', $fields[1]['required']);
        self::assertSame(['field' => 'order_type', 'value' => 2], $fields[1]['rules'][0]['params']);
        self::assertSame('conditional', $fields[2]['required']);
        self::assertSame('order_type', $fields[2]['rules'][0]['params']['field']);
        self::assertSame('Required', $fields[2]['rules'][0]['then']['rules'][0]['name']);
        self::assertSame('必须提交且不能为 null', $fields[2]['rules'][0]['then']['rules'][0]['description']);
        $quantity = $fields[3]['items']['fields'][0];
        self::assertSame('至少 1', $quantity['rules'][0]['description']);
        self::assertSame(['0', '0.0', '"0"', 'null'], array_column($quantity['examples'], 'text'));
        self::assertSame(0, $fields[4]['default']);
        self::assertSame([0, 1], array_column($fields[4]['enum'], 'value'));
        $data = json_encode($group, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('private message', $data);
        $again = $this->document()->scan()->groups[0]->apis;
        self::assertSame('/orders/create', $again[1]->path);
        self::assertSame('Must be at least 1', $again[0]->request['fields'][1]['rules'][0]['description']);
        $doc->getConfig()->setRuleDescriptions();
        self::assertSame($again[1]->request, $doc->scan()->groups[0]->apis[1]->request);
    }

    public function testResponseTypeOverridePreservesPhpNullability(): void
    {
        $schema = new ResponseSchema();
        $fields = array_column($schema->build(new ApiResponse(ResponseTypes::class))['fields'], null, 'name');
        self::assertSame(
            ['untyped' => null, 'name' => 'string', 'ids' => 'array', 'orderNo' => 'string', 'status' => 'int'],
            array_column($fields, 'type', 'name'),
        );
        self::assertSame(
            ['untyped' => null, 'name' => false, 'ids' => true, 'orderNo' => true, 'status' => false],
            array_column($fields, 'nullable', 'name'),
        );
        self::assertSame('int', $fields['ids']['items']['type']);
        self::assertArrayNotHasKey('nullable', $fields['ids']['items']);
        self::assertSame('订单状态，0 待支付，1 已支付', $fields['status']['description']);
        self::assertSame([0, 1], array_column($fields['status']['examples'], 'value'));
    }

    public function testInlineResponseExamplesDoNotDetermineFieldOrListTypes(): void
    {
        $response = (new ResponseSchema())->build(new ApiResponse([
            new ResponseField('note'),
            new ResponseField('unknown', examples: [1, 2, 3]),
            new ResponseField('status', type: ResponseType::INT, examples: [1, 2, 3]),
            new ResponseField('ids', items: ResponseType::INT, examples: [[1, 2, 3]]),
        ]));
        $fields = array_column($response['fields'], null, 'name');
        self::assertNull($fields['note']['type']);
        self::assertNull($fields['unknown']['type']);
        self::assertNull($fields['unknown']['items']);
        self::assertSame([1, 2, 3], array_column($fields['unknown']['examples'], 'value'));
        self::assertSame('int', $fields['status']['type']);
        self::assertNull($fields['status']['nullable']);
        self::assertSame($fields['unknown']['examples'], $fields['status']['examples']);
        self::assertSame('array', $fields['ids']['type']);
        self::assertSame('int', $fields['ids']['items']['type']);
        self::assertSame([[1, 2, 3]], array_column($fields['ids']['examples'], 'value'));
    }

    public function testResponseExamplesKeepValuesAndUseOnlyStringKeysAsLabels(): void
    {
        $response = (new ResponseSchema())->build(new ApiResponse([
            new ResponseField('status', type: ResponseType::INT, examples: [0 => '待支付', '已支付' => 1]),
            new ResponseField(
                'payWay',
                type: ResponseType::STRING,
                description: '微信支付用 wechat，支付宝用 alipay',
                examples: ['wechat', 'alipay'],
            ),
        ]));
        [$status, $payWay] = $response['fields'];
        self::assertSame([
            ['description' => null, 'value' => '待支付', 'text' => '"待支付"'],
            ['description' => '已支付', 'value' => 1, 'text' => '1'],
        ], $status['examples']);
        self::assertSame('微信支付用 wechat，支付宝用 alipay', $payWay['description']);
        self::assertSame(['wechat', 'alipay'], array_column($payWay['examples'], 'value'));
        self::assertSame([null, null], array_column($payWay['examples'], 'description'));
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
