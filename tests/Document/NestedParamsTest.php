<?php

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\ClassAttribute;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Validator\Each;
use EasySwoole\HttpAnnotation\Validator\Integer;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\ObjectShape;
use EasySwoole\HttpAnnotation\Validator\Required;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use PHPUnit\Framework\TestCase;

class NestedParamsTest extends TestCase
{
    public function testDocumentPreservesRootParametersAndIncludesNestedMetadata(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $api = new Api(allowMethod: HttpMethod::POST, acceptContentType: ContentType::JSON, requestParam: [
                    new Param('boxes', from: [ParamFrom::JSON], type: null, validate: [new Each([new ObjectShape([
                        new Param('id', type: ParamType::INT, deprecated: true, description: '箱号', value: 0, validate: [new Required()]),
                        new Param('detail', type: null, validate: [new ObjectShape([new Param('name')])]),
                    ])])]),
                    new Param('flat', from: [ParamFrom::JSON]),
                ]);
                $api->relateClass = __NAMESPACE__ . '\\Nested';
                $api->apiName = 'create';
                $info->apis['create'] = $api;
                return ['Nested' => ['apiGroup' => new ApiGroup('Nested'), 'classAttribute' => $info]];
            }
        };
        $document->getConfig()->setValidateMsgMap(ChineseMap::class);
        $params = $document->scan2ArrayMap()['Nested']['apiList']['create']['requestParams'];
        self::assertSame(['boxes', 'flat'], array_keys($params));
        self::assertSame('array', $params['boxes']['type']);
        self::assertSame('object', $params['boxes']['items']['type']);
        $id = $params['boxes']['items']['children']['id'];
        self::assertSame(['JSON'], $id['from']);
        self::assertSame(0, $id['defaultValue']);
        self::assertTrue($id['deprecated']);
        self::assertSame('箱号', $id['description']);
        self::assertSame('INT', $id['type']);
        self::assertStringContainsString('必须传入', $id['validateRules']['Required']['msg']);
        self::assertSame([], $params['boxes']['validateRules']);
        self::assertArrayHasKey('name', $params['boxes']['items']['children']['detail']['children']);
        self::assertStringContainsString('箱号', $document->scan2html());
        self::assertArrayNotHasKey('children', $params['flat']);
    }

    public function testNestedValidationMessagesUseFullParameterPath(): void
    {
        $document = new class(__FILE__, __NAMESPACE__) extends Document {
            public function scanAllApiGroup(): array
            {
                $info = new ClassAttribute();
                $api = new Api(allowMethod: HttpMethod::POST, acceptContentType: ContentType::JSON, requestParam: [
                    new Param('ids', from: [ParamFrom::JSON], type: null, validate: [
                        new Each([new Integer(), new Min(1)]),
                    ]),
                    new Param('matrix', from: [ParamFrom::JSON], type: null, validate: [
                        new Each([new Each([new Integer()])]),
                    ]),
                    new Param('boxes', from: [ParamFrom::JSON], type: null, validate: [
                        new Each([new ObjectShape([
                            new Param('id', type: ParamType::INT, validate: [new Required()]),
                            new Param('tags', type: null, validate: [new Each([new Integer()])]),
                        ])]),
                    ]),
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
    }
}
