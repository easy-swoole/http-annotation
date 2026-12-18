<?php

namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\Component\Context\ContextManager;
use EasySwoole\Component\Di;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\IsObject;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ParamSourceSemanticsTest extends TestCase
{
    public function testFieldSourcesKeepNullAndEmptyValueSemantics(): void
    {
        foreach ([ParamFrom::GET, ParamFrom::POST, ParamFrom::COOKIE, ParamFrom::JSON] as $source) {
            foreach ([null, '', false, 0, '0', [], 'text'] as $value) {
                CoroutineRunner::run(function () use ($source, $value): void {
                    $request = new Request();
                    $data = ['value' => $value];
                    switch ($source) {
                        case ParamFrom::GET:
                            $request->withQueryParams($data);
                            break;
                        case ParamFrom::POST:
                            $request->withParsedBody($data);
                            break;
                        case ParamFrom::COOKIE:
                            $request->withCookieParams($data);
                            break;
                        case ParamFrom::JSON:
                            $request->withBody(new Stream(json_encode($data)));
                            break;
                    }
                    $param = new Param('value', from: $source, type: null, value: 'default');
                    $this->assertSame($value === null ? 'default' : $value, $param->parsedValue($request));
                    $this->assertSame($value !== null, $param->hasSet());
                });
            }
        }
    }

    public function testEmptyInjectedValuesStillFallBackToNextSource(): void
    {
        $name = 'source-refactor-test';
        foreach ([ParamFrom::DI, ParamFrom::CONTEXT] as $source) {
            foreach ([null, '', false, 0, '0', [], 'injected'] as $value) {
                CoroutineRunner::run(function () use ($name, $source, $value): void {
                    $request = new Request();
                    $request->withQueryParams([$name => 'query']);
                    if ($source === ParamFrom::DI) {
                        Di::getInstance()->set($name, $value);
                    } else {
                        ContextManager::getInstance()->set($name, $value);
                    }
                    try {
                        $param = new Param($name, from: [$source, ParamFrom::GET], type: null);
                        $this->assertSame(empty($value) ? 'query' : $value, $param->parsedValue($request));
                        $this->assertTrue($param->hasSet());
                    } finally {
                        if ($source === ParamFrom::DI) {
                            Di::getInstance()->delete($name);
                        }
                    }
                });
            }
        }
    }

    #[TestWith([ParamFrom::DI])]
    #[TestWith([ParamFrom::CONTEXT])]
    public function testInjectedDtoCanOnlyPassThroughInObjectMode(ParamFrom $source): void
    {
        CoroutineRunner::run(static function () use ($source): void {
            $name = 'injected-dto';
            $dto = new \stdClass();
            $container = $source === ParamFrom::DI ? Di::getInstance() : ContextManager::getInstance();
            $container->set($name, $dto);
            try {
                $request = new Request();
                $object = new ObjectParam($name, from: $source, class: \stdClass::class);
                $object->parsedValue($request);
                AbstractValidator::validateParam(new ValidateRequest($object, $request));
                self::assertSame($dto, $object->parsedValue());

                $array = new ObjectParam($name, from: $source, class: \stdClass::class, asArray: true);
                $array->parsedValue($request);
                try {
                    AbstractValidator::validateParam(new ValidateRequest($array, $request));
                    self::fail('Expected array mode to reject an injected DTO');
                } catch (ParamValidateFail $error) {
                    self::assertSame($name, $error->getParamName());
                    self::assertInstanceOf(IsObject::class, $error->getFailRule());
                }
            } finally {
                if ($source === ParamFrom::DI) {
                    $container->delete($name);
                } else {
                    $container->unset($name);
                }
            }
        });
    }

    public function testHeaderAndRawBodyEmptyValuesAreStillSet(): void
    {
        $request = new Request();
        $request->withHeader('x-value', '');
        $header = new Param('X-Value', from: ParamFrom::HEADER, type: null, value: 'default');
        $this->assertSame('', $header->parsedValue($request));
        $this->assertTrue($header->hasSet());
        $raw = new Param('body', from: ParamFrom::RAW_POST, type: null, value: 'default');
        $this->assertSame('', $raw->parsedValue($request));
        $this->assertTrue($raw->hasSet());
    }
}
