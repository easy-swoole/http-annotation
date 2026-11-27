<?php

namespace EasySwoole\HttpAnnotation\Tests\Validator;

use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use PHPUnit\Framework\TestCase;

class NotEmptyTest extends TestCase
{
    /*
    * 合法
    */
    public function testValidCase()
    {
        // 不为空字符串
        $request = new Request();
        $request->withQueryParams([
            "str" => "easyswoole",
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

        // 数值0
        $request = new Request();
        $request->withQueryParams([
            "str" => 0,
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

        // 字符0
        $request = new Request();
        $request->withQueryParams([
            "str" => "0",
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(true, $rule->execute( $request));

        // 浮点 0.0 与布尔 false 均属于有效非空值
        foreach ([0.0, false, ' '] as $validValue) {
            $request = new Request();
            $request->withQueryParams(["val" => $validValue]);
            $param = new Param(type: null, name: "val");
            $param->parsedValue($request);
            $this->assertTrue((new NotEmpty())->execute(new ValidateRequest($param)));
        }

    }

    /*
     * 默认错误信息
     */
    public function testDefaultErrorMsgCase()
    {
        // 空字符串
        $request = new Request();
        $request->withQueryParams([
            "str" => "",
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals('str must not be empty',$rule->errorMsg($request->validateParam->name));

        // null
        $request = new Request();
        $request->withQueryParams([
            "str" => null,
        ]);

        $param = new Param(type: null, name:"str");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals('str must not be empty',$rule->errorMsg($request->validateParam->name));

        // 空数组
        $request = new Request();
        $request->withQueryParams([
            "items" => [],
        ]);

        $param = new Param(type: null, name:"items");
        $param->parsedValue($request);

        $rule = new NotEmpty();
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute($request));
        $this->assertEquals('items must not be empty', $rule->errorMsg($request->validateParam->name));
    }

    /*
     * 自定义错误信息
     */
    public function testCustomErrorMsgCase()
    {
        $request = new Request();
        $request->withQueryParams([
            "name" => "",
        ]);

        $param = new Param(type: null, name:"name");
        $param->parsedValue($request);

        $rule = new NotEmpty(errorMsg: '名字必填');
        $request = new ValidateRequest($param);
        $this->assertEquals(false, $rule->execute( $request));
        $this->assertEquals("名字必填",$rule->errorMsg($request->validateParam->name));
    }
}
