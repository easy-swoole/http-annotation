<?php
namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class ApiTest extends TestCase
{
    public function testDefaultsWithoutBodyParamsAreNull(): void
    {
        $this->assertNull((new Api())->acceptContentType);
        $this->assertNull((new Api(allowMethod: HttpMethod::HEAD))->acceptContentType);
        $this->assertNull((new Api(allowMethod: HttpMethod::POST))->acceptContentType);
        $this->assertNull((new Api(allowMethod: HttpMethod::POST, requestParam: [
            new Param(name: 'token', from: ParamFrom::HEADER),
        ]))->acceptContentType);
    }

    public function testRootObjectAndListParamInfersContentType(): void
    {
        $objApi = new Api(allowMethod: HttpMethod::POST, requestParam: new ObjectParam(from: ParamFrom::JSON, class: stdClass::class));
        $this->assertSame(ContentType::JSON, $objApi->acceptContentType);

        $listApi = new Api(allowMethod: HttpMethod::POST, requestParam: new ListParam(from: ParamFrom::JSON));
        $this->assertSame(ContentType::JSON, $listApi->acceptContentType);

        $getObjApi = new Api(allowMethod: HttpMethod::GET, requestParam: new ObjectParam(from: ParamFrom::GET, class: stdClass::class));
        $this->assertNull($getObjApi->acceptContentType);

        $this->expectException(Annotation::class);
        new Api(allowMethod: HttpMethod::POST, requestParam: new ObjectParam(from: ParamFrom::JSON));
    }

    #[DataProvider('inferredCases')]
    public function testAcceptContentTypeIsInferredFromRequestParams(HttpMethod $method, array $params, ?ContentType $expected): void
    {
        $api = new Api(allowMethod: $method, requestParam: $params);
        $this->assertSame($expected, $api->acceptContentType);
    }

    public static function inferredCases(): array
    {
        return [
            'GET with query' => [HttpMethod::GET, [new Param('a', from: ParamFrom::GET)], null],
            'HEAD with header' => [HttpMethod::HEAD, [new Param('a', from: ParamFrom::HEADER)], null],
            'POST JSON' => [HttpMethod::POST, [new Param('a', from: ParamFrom::JSON)], ContentType::JSON],
            'PUT XML' => [HttpMethod::PUT, [new Param('a', from: ParamFrom::XML)], ContentType::XML],
            'POST RAW_POST' => [HttpMethod::POST, [new Param('a', from: ParamFrom::RAW_POST)], ContentType::RAW],
            'POST pure form' => [HttpMethod::POST, [new Param('a', from: ParamFrom::POST)], ContentType::FORM_URLENCODED],
            'POST file only' => [HttpMethod::POST, [new Param('a', from: ParamFrom::FILE)], ContentType::FORM_DATA],
            'POST form + file' => [HttpMethod::POST, [
                new Param('a', from: ParamFrom::POST),
                new Param('b', from: ParamFrom::FILE),
            ], ContentType::FORM_DATA],
            'POST file + form (reversed)' => [HttpMethod::POST, [
                new Param('b', from: ParamFrom::FILE),
                new Param('a', from: ParamFrom::POST),
            ], ContentType::FORM_DATA],
            'POST mixed GET + JSON' => [HttpMethod::POST, [new Param('a', from: [ParamFrom::GET, ParamFrom::JSON])], ContentType::JSON],
        ];
    }

    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionsThrowAnnotation(HttpMethod $method, array|ObjectParam|ListParam $params): void
    {
        $this->expectException(Annotation::class);
        new Api(allowMethod: $method, requestParam: $params);
    }

    public static function invalidDefinitions(): array
    {
        $cases = [];
        foreach ([HttpMethod::GET, HttpMethod::HEAD] as $method) {
            foreach ([ParamFrom::POST, ParamFrom::FILE, ParamFrom::JSON, ParamFrom::XML, ParamFrom::RAW_POST] as $source) {
                $cases["{$method->name} forbids {$source->name}"] = [$method, [new Param('input', from: $source)]];
                if ($source !== ParamFrom::FILE) {
                    $cases["{$method->name} forbids GET+{$source->name}"] = [$method, [new Param('input', from: [ParamFrom::GET, $source])]];
                }
            }
        }
        foreach ([ParamFrom::HEADER, ParamFrom::DI, ParamFrom::CONTEXT, ParamFrom::FILE, ParamFrom::RAW_POST] as $source) {
            $cases["unsupported root object {$source->name}"] = [HttpMethod::POST, new ObjectParam(from: $source, class: stdClass::class)];
            $cases["unsupported root list {$source->name}"] = [HttpMethod::POST, new ListParam(from: $source)];
        }
        $cases['POST conflicts JSON and POST'] = [HttpMethod::POST, [
            new Param('a', from: ParamFrom::JSON),
            new Param('b', from: ParamFrom::POST),
        ]];
        $cases['POST conflicts JSON and XML'] = [HttpMethod::POST, [
            new Param('a', from: ParamFrom::JSON),
            new Param('b', from: ParamFrom::XML),
        ]];
        $cases['POST conflicts FILE and JSON'] = [HttpMethod::POST, [
            new Param('a', from: ParamFrom::FILE),
            new Param('b', from: ParamFrom::JSON),
        ]];
        $cases['POST conflicts RAW_POST and POST'] = [HttpMethod::POST, [
            new Param('a', from: ParamFrom::RAW_POST),
            new Param('b', from: ParamFrom::POST),
        ]];
        return $cases;
    }
}
