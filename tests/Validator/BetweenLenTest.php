<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\BetweenLen;
use EasySwoole\Validate\tests\UploadFile;
use PHPUnit\Framework\TestCase;

class BetweenLenTest extends TestCase
{
    /*
    * 合法
    */
    public function testValidCase()
    {
        // 字符长度范围必须在min ~ max之间  汉字=3  字母=1
        $request = new Request();
        $request->withQueryParams([
            "name" => 5.56789
        ]);

        $param = new Param(type: null, name:"name");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 5, maxLen: 10);
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

        // 数字 英文 符号
        $request = new Request();
        $request->withQueryParams([
            "str" => 'asc-~+...9'
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 5, maxLen: 10);
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

        // 数组（按元素数量校验）
        $request = new Request();
        $request->withQueryParams([
            "items" => ['a', 'b', 'c']
        ]);

        $param = new Param(type: null, name:"items");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 2, maxLen: 3);
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

    }

    /*
     * 默认错误信息
     */
    public function testDefaultErrorMsgCase()
    {
        $request = new Request();
        $request->withQueryParams([
            "name" => 4.9876
        ]);

        $param = new Param(type: null, name:"name");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 2, maxLen: 5);
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals('name byte length (or array element count) must be between 2 and 5, inclusive', $rule->errorMsg($request->validateParam->name));

        // 一个汉字 3
        $request = new Request();
        $request->withQueryParams([
            "str" => '测试测试'
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 5, maxLen: 10);
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals('str byte length (or array element count) must be between 5 and 10, inclusive', $rule->errorMsg($request->validateParam->name));

        // 数组元素数量超出范围
        $request = new Request();
        $request->withQueryParams([
            "items" => ['a']
        ]);

        $param = new Param(type: null, name:"items");
        $param->parsedValue($request);

        $rule = new BetweenLen(minLen: 2, maxLen: 4);
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals('items byte length (or array element count) must be between 2 and 4, inclusive', $rule->errorMsg($request->validateParam->name));

        // testFuncCall
        $request = new Request();
        $request->withQueryParams([
            "name" => 5.56
        ]);

        $param = new Param(type: null, name:"name");
        $param->parsedValue($request);
    }

    /*
     * 自定义错误信息
     */
    public function testCustomErrorMsgCase()
    {
        $request = new Request();
        $request->withQueryParams([
            "str" => '测试' // 6
        ]);

        $param = new Param(
            type: null, name:"str"
        );
        $param->parsedValue($request);
        $request = new ValidateRequest($param);
        $rule = new BetweenLen(minLen: 5, maxLen: 10,errorMsg: "testCustomErrorMsgCase");
        $rule->execute( $request);

        $this->assertEquals("testCustomErrorMsgCase", $rule->errorMsg($request->validateParam->name));


    }
}
