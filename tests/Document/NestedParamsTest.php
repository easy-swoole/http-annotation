<?php

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\MsgMap\DefaultMap;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\Required;
use PHPUnit\Framework\TestCase;

class NestedParamsTest extends TestCase
{
    public function testDocumentPreservesRootParametersAndIncludesNestedMetadata(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $api = new Api(allowMethod: HttpMethod::POST, requestParam: [
                    new ListParam('boxes', from: [ParamFrom::JSON], itemClass: DocBoxDto::class),
                    new Param('flat', from: [ParamFrom::JSON]),
                ]);
                $api->relateClass = __NAMESPACE__ . '\\Nested';
                $api->apiName = 'create';
                $info->apis['create'] = $api;
                return ['Nested' => ['apiGroup' => new ApiGroup('Nested'), 'classAttribute' => $info]];
            }
        };
        $document->getConfig()->setValidateMsgMap(ChineseMap::class);
        $api = $document->scan2ArrayMap()['Nested']['apiList']['create'];
        self::assertFalse($api['isRootParam']);
        $params = $api['requestParams'];
        self::assertSame(['boxes', 'flat'], array_keys($params));
        self::assertSame('array', $params['boxes']['type']);
        self::assertSame('object', $params['boxes']['items']['type']);
        $id = $params['boxes']['items']['children']['id'];
        self::assertSame(['JSON'], $id['from']);
        self::assertSame(0, $id['defaultValue']);
        self::assertTrue($id['deprecated']);
        self::assertSame('箱号', $id['description']);
        self::assertSame('INT', $id['type']);
        self::assertSame('boxes[].id 必须传入', $id['validateRules']['Required']['msg']);
        self::assertSame([], $params['boxes']['validateRules']);
        self::assertArrayHasKey('name', $params['boxes']['items']['children']['detail']['children']);
        self::assertStringContainsString('箱号', $document->scan2html());
        self::assertArrayNotHasKey('children', $params['flat']);
    }

    public function testNestedValidationMessagesAndCyclicDtoProtection(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $api = new Api(allowMethod: HttpMethod::POST, requestParam: [
                    new ListParam('ids', from: [ParamFrom::JSON], itemType: ParamType::INT, itemValidate: [new Integer(), new Min(1)]),
                    new ListParam('matrix', from: [ParamFrom::JSON], itemList: new ListParam(itemType: ParamType::INT, itemValidate: [new Integer()])),
                    new ListParam('boxes', from: [ParamFrom::JSON], itemClass: DocTaggedBoxDto::class),
                    new ObjectParam('menu', from: [ParamFrom::JSON], class: DocCyclicMenuDto::class),
                ]);
                $api->relateClass = __NAMESPACE__ . '\\Nested';
                $api->apiName = 'create';
                $info->apis['create'] = $api;
                return ['Nested' => ['apiGroup' => new ApiGroup('Nested'), 'classAttribute' => $info]];
            }
        };
        $document->getConfig()->setValidateMsgMap(ChineseMap::class);
        $params = $document->scan2ArrayMap()['Nested']['apiList']['create']['requestParams'];

        self::assertSame('ids[] 必须为整数', $params['ids']['items']['validateRules']['Integer']['msg']);
        self::assertSame('ids[] 不能小于 1', $params['ids']['items']['validateRules']['Min']['msg']);
        self::assertSame('matrix[][] 必须为整数', $params['matrix']['items']['items']['validateRules']['Integer']['msg']);
        self::assertSame('boxes[].id 必须传入', $params['boxes']['items']['children']['id']['validateRules']['Required']['msg']);
        self::assertSame('boxes[].tags[] 必须为整数', $params['boxes']['items']['children']['tags']['items']['validateRules']['Integer']['msg']);
        // 自引用 DTO 只展开一层，防止文档生成死循环
        self::assertArrayHasKey('children', $params['menu']['children']);
        self::assertArrayNotHasKey('children', $params['menu']['children']['children']['items']);
    }

    public function testDocumentExpandsRootObjectParamAndRootListParam(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $rootObj = new Api(allowMethod: HttpMethod::POST, requestParam: new ObjectParam(from: ParamFrom::JSON, class: DocBoxDto::class));
                $rootObj->relateClass = __NAMESPACE__ . '\\RootDoc';
                $rootObj->apiName = 'create';
                $info->apis['create'] = $rootObj;

                $rootList = new Api(allowMethod: HttpMethod::POST, requestParam: new ListParam(from: ParamFrom::JSON, itemClass: DocBoxDto::class));
                $rootList->relateClass = __NAMESPACE__ . '\\RootDoc';
                $rootList->apiName = 'batch';
                $info->apis['batch'] = $rootList;

                foreach ([
                    'dtoObject' => new ObjectParam(class: DocArrayOnlyDto::class),
                    'arrayObject' => new ObjectParam(class: DocArrayOnlyDto::class, asArray: true),
                    'arrayList' => new ListParam(itemClass: DocArrayOnlyDto::class, asArray: true),
                ] as $name => $param) {
                    $api = new Api(requestParam: $param);
                    $api->relateClass = __NAMESPACE__ . '\\RootDoc';
                    $api->apiName = $name;
                    $info->apis[$name] = $api;
                }

                return ['RootDoc' => ['apiGroup' => new ApiGroup('RootDoc'), 'classAttribute' => $info]];
            }
        };
        $document->getConfig()->setValidateMsgMap(ChineseMap::class);
        $apis = $document->scan2ArrayMap()['RootDoc']['apiList'];

        self::assertTrue($apis['create']['isRootParam']);
        self::assertSame('JSON', $apis['create']['acceptContentType']);
        self::assertSame(['id', 'detail'], array_keys($apis['create']['requestParams']));
        self::assertSame(['JSON'], $apis['create']['requestParams']['id']['from']);
        self::assertSame('id 必须传入', $apis['create']['requestParams']['id']['validateRules']['Required']['msg']);
        self::assertSame([], $apis['create']['requestParams']['detail']['defaultValue']);

        self::assertTrue($apis['batch']['isRootParam']);
        self::assertSame('JSON', $apis['batch']['acceptContentType']);
        self::assertSame('array', $apis['batch']['requestParams']['body']['type']);
        self::assertSame('object', $apis['batch']['requestParams']['body']['items']['type']);
        self::assertSame('body[].id 必须传入', $apis['batch']['requestParams']['body']['items']['children']['id']['validateRules']['Required']['msg']);
        $config = $apis['arrayObject']['requestParams']['config'];
        self::assertSame($config, $apis['dtoObject']['requestParams']['config']);
        self::assertNull($config['defaultValue']);
        self::assertArrayHasKey('name', $config['children']);
        self::assertArrayHasKey('config', $apis['arrayList']['requestParams']['body']['items']['children']);

        $document->getConfig()->setValidateMsgMap(DefaultMap::class);
        $next = $document->scan2ArrayMap()['RootDoc']['apiList'];
        self::assertSame('id is required', $next['create']['requestParams']['id']['validateRules']['Required']['msg']);
        self::assertSame('body[].id is required', $next['batch']['requestParams']['body']['items']['children']['id']['validateRules']['Required']['msg']);
    }
}

class DocArrayOnlyDto
{
    #[ObjectParam(class: DocDetailDto::class, asArray: true, validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public array $config;
}

class DocDetailDto
{
    #[Param]
    public string $name;
}

class DocBoxDto
{
    #[Param(deprecated: true, description: '箱号', validate: [new Required()])]
    public int $id = 0;

    #[ObjectParam]
    public DocDetailDto $detail;
}

class DocTaggedBoxDto
{
    #[Param(validate: [new Required()])]
    public int $id;

    #[ListParam(itemType: ParamType::INT, itemValidate: [new Integer()])]
    public array $tags = [];
}

class DocCyclicMenuDto
{
    #[Param(validate: [new Required()])]
    public string $title;

    #[ListParam(itemClass: DocCyclicMenuDto::class, validate: [new Optional()])]
    public array $children = [];
}
