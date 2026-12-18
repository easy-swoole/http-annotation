<?php

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ResponseParamsTest extends TestCase
{
    private function document(array|string|ResParam $params): Document
    {
        return new class(__FILE__, $params) extends Document {
            public function __construct(string $path, private array|string|ResParam $params)
            {
                parent::__construct($path, __NAMESPACE__);
            }

            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $api = new Api(responseParam: $this->params);
                $api->relateClass = __NAMESPACE__ . '\\Example';
                $api->relateMethod = 'detail';
                $api->apiName = 'detail';
                $info->apis['detail'] = $api;
                return ['Example' => ['apiGroup' => new ApiGroup('Example'), 'classAttribute' => $info]];
            }
        };
    }

    public function testResponseFieldsPreserveOrderValuesTypesAndDescriptions(): void
    {
        $document = $this->document([
            new ResParam('code', 200, ResParamType::int, '响应码'),
            new ResParam('result', null, ResParamType::object),
            new ResParam('result.user.id', 0, ResParamType::int, new Text('用户 ID')),
            new ResParam('enabled', false, ResParamType::bool),
            new ResParam('msg', '', ResParamType::string),
            new ResParam('score', 1.25, ResParamType::float),
            new ResParam('result.items', [['id' => 1]], ResParamType::array, '列表'),
            new ResParam('result.items[].id', 1, ResParamType::int, '列表元素 ID'),
        ]);
        $params = $document->scan2ArrayMap()['Example']['apiList']['detail']['responseParams'];
        $this->assertSame(['code', 'result', 'result.user.id', 'enabled', 'msg', 'score', 'result.items', 'result.items[].id'], array_column($params, 'name'));
        $this->assertSame([200, null, 0, false, '', 1.25, [['id' => 1]], 1], array_column($params, 'exampleValue'));
        $this->assertSame(['int', 'object', 'int', 'bool', 'string', 'float', 'array', 'int'], array_column($params, 'type'));
        $this->assertSame('用户 ID', $params[2]['description']);
        $this->assertNull($params[1]['description']);
        $this->assertStringContainsString('result.user.id', $document->scan2html());
    }

    public function testEmptyDefinitions(): void
    {
        $this->assertSame([], $this->document([])->scan2ArrayMap()['Example']['apiList']['detail']['responseParams']);
    }

    public function testResponseDtoExpansionIsScopedToEachPathAndDoesNotExposeRequestFields(): void
    {
        $document = new Document(__DIR__ . '/Fixtures/ResponseController.php', __NAMESPACE__ . '\\Fixtures');
        $apis = $document->scan2ArrayMap()['Users']['apiList'];
        $rows = $apis['page']['responseParams'];
        self::assertSame([
            'code', 'owner', 'owner.user_id', 'owner.enabled', 'owner.label', 'owner.manager',
            'items', 'items[].user_id', 'items[].enabled', 'items[].label', 'items[].manager',
        ], array_column($rows, 'name'));
        self::assertSame(['int', 'object', 'int', 'bool', 'string', 'object', 'array', 'int', 'bool', 'string', 'object'],
            array_column($rows, 'type'));
        self::assertSame([200, null, 0, false, null, null, [], 0, false, null, null], array_column($rows, 'exampleValue'));
        self::assertSame('用户 ID', $rows[7]['description']);
        self::assertCount(1, $apis['page']['responseExamples']['success']);
        self::assertSame(['[].user_id', '[].enabled', '[].label', '[].manager'],
            array_column($apis['users']['responseParams'], 'name'));
        self::assertSame([
            'status', 'result', 'result.user_id', 'result.enabled', 'result.label', 'result.manager',
            'others', 'others[].user_id', 'others[].enabled', 'others[].label', 'others[].manager',
        ], array_column($apis['mixedFields']['responseParams'], 'name'));
        $html = $document->scan2html();
        self::assertStringContainsString('items[].user_id', $html);
        self::assertStringNotContainsString('hidden-value', $html);
        self::assertSame($apis, $document->scan2ArrayMap()['Users']['apiList']);
    }

    public function testResponseRelativeTypesAreCaseInsensitive(): void
    {
        $rows = $this->document(RelativeResponse::class)->scan2ArrayMap()['Example']['apiList']['detail']['responseParams'];
        $types = array_column($rows, 'type', 'name');
        self::assertSame('object', $types['next']);
        self::assertArrayNotHasKey('next.next', $types);
        self::assertSame('object', $types['base']);
        self::assertSame('int', $types['base.id']);
    }

    public function testPromotedDefaultsAndExplicitOverrides(): void
    {
        $rows = $this->document(PromotedResponse::class)->scan2ArrayMap()['Example']['apiList']['detail']['responseParams'];
        self::assertSame([42, null, false, null, null], array_column($rows, 'exampleValue'));
        self::assertSame(['int', 'string', 'bool', 'int', 'string'], array_column($rows, 'type'));
    }

    public function testDocumentNeverEvaluatesPromotedObjectAndListDefaults(): void
    {
        ResponseSettings::$constructed = 0;
        $document = $this->document(ResponseWithDefaults::class);
        $rows = $document->scan2ArrayMap()['Example']['apiList']['detail']['responseParams'];
        self::assertSame(['tags', 'page', 'settings', 'settings.theme', 'items', 'items[].theme', 'extra', 'label'],
            array_column($rows, 'name'));
        self::assertSame([['public'], 1, null, 'dark', null, 'dark', null, 'explicit'], array_column($rows, 'exampleValue'));
        self::assertStringNotContainsString('private-demo-value', $document->scan2html());
        self::assertSame(0, ResponseSettings::$constructed);
    }

    public function testExpandedPathsCannotCollideWithManualFields(): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('Example::detail: responseParam result.id define duplicate');
        $this->document([
            new ResParam('result', class: ResponseId::class),
            new ResParam('result.id', 2),
        ])->scan2ArrayMap();
    }

    #[TestWith([\stdClass::class, 'at least one public non-static'])]
    #[TestWith([InferredEnumResponse::class, '::$status: ' . ResponseStatus::class . ' cannot be expanded as a response DTO, specify paramType explicitly'])]
    #[TestWith([InferredTimeResponse::class, '::$time: DateTimeInterface cannot be expanded as a response DTO, specify paramType explicitly'])]
    #[TestWith([InvalidResponseField::class, 'at most one ResParam'])]
    #[TestWith([InvalidResponseType::class, 'paramType must be array'])]
    #[TestWith([ParentlessResponse::class, 'response DTO ' . ParentlessResponse::class . '::$base: parent type requires a parent class'])]
    public function testInvalidResponseDefinitionsReportContext(string $class, string $message): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage($message);
        $this->document($class)->scan2ArrayMap();
    }

    #[TestWith([MutableDateResponse::class, \DateTime::class])]
    #[TestWith([ImmutableDateResponse::class, \DateTimeImmutable::class])]
    #[TestWith([CustomDateResponse::class, UnannotatedDate::class])]
    public function testDatesWithoutResponseFieldsSuggestExplicitType(string $response, string $dateClass): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage("{$dateClass} cannot be expanded as a response DTO, specify paramType explicitly");
        $this->document($response)->scan2ArrayMap();
    }

    public function testExplicitScalarTypesAndCustomDateDtosArePreserved(): void
    {
        $rows = $this->document(TypedResponse::class)->scan2ArrayMap()['Example']['apiList']['detail']['responseParams'];
        self::assertSame(['status' => 'int', 'time' => 'string', 'date' => 'object', 'date.label' => 'string'],
            array_column($rows, 'type', 'name'));
    }
}

enum ResponseStatus: int
{
    case Active = 1;
}

class InferredEnumResponse
{
    #[ResParam] public ResponseStatus $status;
}

class InferredTimeResponse
{
    #[ResParam] public ?\DateTimeInterface $time;
}

class MutableDateResponse
{
    #[ResParam] public \DateTime $time;
}

class ImmutableDateResponse
{
    #[ResParam] public ?\DateTimeImmutable $time;
}

class UnannotatedDate extends \DateTimeImmutable {}

class CustomDateResponse
{
    #[ResParam] public UnannotatedDate $time;
}

class ResponseDate extends \DateTimeImmutable
{
    #[ResParam] public string $label;
}

class TypedResponse
{
    #[ResParam(paramType: ResParamType::int)] public ResponseStatus $status;
    #[ResParam(paramType: ResParamType::string)] public \DateTimeInterface $time;
    #[ResParam] public ResponseDate $date;
}

class ResponseId
{
    #[ResParam]
    public int $id;
}

class RelativeResponse extends ResponseId
{
    #[ResParam] public ?SELF $next;
    #[ResParam] public ?Parent $base;
}

trait ResponseParentField
{
    #[ResParam] public ?PARENT $base;
}

class ParentlessResponse
{
    use ResponseParentField;
}

class ResponseSettings
{
    public static int $constructed = 0;
    public string $internal = 'private-demo-value';
    #[ResParam] public string $theme = 'dark';
    public function __construct() { ++self::$constructed; }
}

class ResponseWithDefaults
{
    #[ResParam] public array $tags = ['public'];
    #[ResParam] public int $page = 1;

    public function __construct(
        #[ResParam] public readonly ResponseSettings $settings = new ResponseSettings(),
        #[ResParam(itemClass: ResponseSettings::class)] public array $items = [new ResponseSettings()],
        #[ResParam] public mixed $extra = new ResponseSettings(),
        #[ResParam(exampleValue: 'explicit')] public $label = new ResponseSettings(),
    ) {}
}

class InvalidResponseField
{
    #[ResParam]
    #[ResParam]
    public int $id;
}

class InvalidResponseType
{
    #[ResParam(paramType: ResParamType::string, itemClass: ResponseId::class)]
    public array $items;
}

class PromotedResponse
{
    public function __construct(
        #[ResParam] public int $stock = 42,
        #[ResParam('alias', null, ResParamType::string)] public int $hidden = 10,
        #[ResParam] public bool $enabled = false,
        #[ResParam(exampleValue: null)] public int $limit = 1,
        #[ResParam] public $untyped = 'default',
    ) {}
}
