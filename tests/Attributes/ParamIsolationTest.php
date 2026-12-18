<?php
namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Runtime\AttributeCache;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use PHPUnit\Framework\Attributes\TestWith;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\ValidateFuncInterface;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\Func;
use EasySwoole\HttpAnnotation\Validator\Required;
use PHPUnit\Framework\TestCase;
use stdClass;

class ParamIsolationTest extends TestCase
{
    public function testRequestCopiesLeaveTemplateAndRulesUntouched(): void
    {
        $template = new Param('id', type: null, validate: [new Required()]);
        $first = clone $template;
        $request = new Request();
        $request->withQueryParams(['id' => 'first']);
        $this->assertSame('first', $first->parsedValue($request));
        $second = clone $template;
        $this->assertNull($second->parsedValue(new Request()));
        $this->assertFalse($second->hasSet());
        $this->assertNull($template->value);
        $this->assertFalse($template->hasSet());
        $this->assertNotSame($first->validate['Required'], $template->validate['Required']);
        $this->assertNotSame($first->validate['Required'], $second->validate['Required']);
        $first->validate['Required']->errorMsgTpl('request-specific');
        $this->assertNotSame('request-specific', $template->validate['Required']->errorMsg('id'));
    }

    public function testStatefulInterfaceValidatorIsClonedPerRequest(): void
    {
        $callback = new StatefulIsolationValidator();
        $template = new Param('id', type: null, validate: [new Func($callback)]);
        for ($i = 0; $i < 3; $i++) {
            $copy = clone $template;
            $context = new ValidateRequest($copy);
            $this->assertTrue($copy->validate['Func']->execute($context));
            $this->assertFalse($copy->validate['Func']->execute($context));
        }
        $this->assertSame(0, $callback->calls);
    }

    #[TestWith([Param::class])]
    #[TestWith([ObjectParam::class])]
    #[TestWith([ListParam::class])]
    public function testObjectDefaultsAreRejectedBeforeCloning(string $class): void
    {
        foreach ([new stdClass(), [['nested' => [new stdClass()]]]] as $value) {
            try {
                new $class('config', value: $value);
                self::fail('Object default accepted');
            } catch (Annotation $exception) {
                self::assertStringContainsString('config default value', $exception->getMessage());
            }
        }
        $data = [['id' => 0, 'enabled' => false, 'description' => null]];
        $template = new $class('config', value: $data);
        $copy = clone $template;
        $copy->value[0]['id'] = 1;
        self::assertSame($data, $template->value);
    }

    public function testDefaultArraysCannotShareReferencesAcrossClones(): void
    {
        $name = 'original';
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('without references');
        new Param('user', value: ['profile' => ['name' => &$name]]);
    }

    public function testCloneClearsParsedState(): void
    {
        $parsed = new Param('id', type: null);
        $request = new Request();
        $request->withQueryParams(['id' => 'first']);
        $parsed->parsedValue($request);
        $copy = clone $parsed;
        $request->withQueryParams(['id' => 'second']);
        // 克隆时清除解析状态，副本可用于新请求，原实例的缓存保持不变。
        $this->assertFalse($copy->hasSet());
        $this->assertNull($copy->parsedValue());
        $this->assertSame('second', $copy->parsedValue($request));
        $this->assertSame('first', $parsed->parsedValue());
    }

    public function testParsedValueDoesNotOverwriteDefaultAndIsCached(): void
    {
        $param = new Param('id', type: ParamType::INT, value: '7');
        $this->assertSame('7', $param->parsedValue());
        $this->assertFalse($param->hasSet());
        $request = new Request();
        $request->withQueryParams(['id' => '12']);
        $this->assertSame(12, $param->parsedValue($request));
        $this->assertSame('7', $param->value);
        $this->assertTrue($param->hasSet());
        $request->withQueryParams(['id' => '99']);
        $this->assertSame(12, $param->parsedValue($request));
        $this->assertSame(12, $param->parsedValue());

        $copy = clone $param;
        $this->assertSame('7', $copy->value);
        $this->assertSame('7', $copy->parsedValue(new Request()));
        $this->assertFalse($copy->hasSet());
        $this->assertSame(12, $param->parsedValue());
    }

    public function testNullParsedResultsKeepTheirPresenceState(): void
    {
        $request = new Request();
        $request->withQueryParams(['id' => '']);
        $param = new Param('id', type: ParamType::NULL_WHILE_EMPTY, value: 'default');
        $this->assertNull($param->parsedValue($request));
        $this->assertNull($param->parsedValue());
        $this->assertSame('default', $param->value);
        $this->assertTrue($param->hasSet());
        $this->assertNull($param->parsedValue(new Request()));

        $missing = new Param('id', type: ParamType::INT);
        $this->assertNull($missing->parsedValue(new Request()));
        $this->assertFalse($missing->hasSet());
        $request->withQueryParams(['id' => '3']);
        $this->assertNull($missing->parsedValue($request));
        $copy = clone $missing;
        $this->assertSame(3, $copy->parsedValue($request));
        $this->assertFalse($missing->hasSet());
    }

    public function testUnsupportedStringInputIsPreservedWithoutChangingDefault(): void
    {
        $param = new Param('id', type: ParamType::STRING, value: 'default');
        $request = new Request();
        $input = new stdClass();
        $request->withQueryParams(['id' => $input]);
        $this->assertSame($input, $param->parsedValue($request));
        $this->assertSame('default', $param->value);
        $this->assertSame($input, $param->parsedValue());
        $this->assertTrue($param->hasSet());
        $request->withQueryParams(['id' => 'valid']);
        $copy = clone $param;
        $this->assertSame('valid', $copy->parsedValue($request));
        $this->assertTrue($param->hasSet());
    }

    public function testRepeatedControllerRequestsKeepCacheStableAndReleaseCopies(): void
    {
        $cache = AttributeCache::getInstance();
        $definition = $cache->parseClass(IsolationController::class);
        $template = $definition->apis['collect']->requestParam['id'];
        $run = static function (int $i): IsolationController {
            $request = new Request();
            $request->withMethod('GET');
            $request->withQueryParams(['id' => (string)$i]);
            $controller = new IsolationController($request, new Response(), 'collect');
            $controller->__hook();
            return $controller;
        };
        $warmup = $run(-1);
        unset($warmup);
        gc_collect_cycles();
        $baseline = memory_get_usage(false);
        for ($i = 0; $i < 1000; $i++) {
            $controller = $run($i);
            $this->assertSame(['id' => (string)$i], $controller->received);
            $weak = \WeakReference::create($controller);
            unset($controller);
        }
        gc_collect_cycles();
        $growth = memory_get_usage(false) - $baseline;
        $this->assertNull($weak->get());
        $this->assertSame($definition, $cache->parseClass(IsolationController::class));
        $this->assertNull($template->value);
        $this->assertFalse($template->hasSet());
        $this->assertLessThan(1024 * 1024, $growth, 'Retained memory should remain bounded after warmup');
    }
}

class StatefulIsolationValidator implements ValidateFuncInterface
{
    public int $calls = 0;
    public function execute(ValidateRequest $validateRequest): bool { return ++$this->calls === 1; }
    public function functionName(): string { return 'stateful-isolation'; }
}

class IsolationController extends AnnotationController
{
    public array $received = [];
    #[Api(requestParam: [new Param('id', type: null, validate: [new Required()])])]
    public function collect(array $data): void { $this->received = $data; }
}
