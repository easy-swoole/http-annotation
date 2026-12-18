<?php

namespace EasySwoole\HttpAnnotation\Tests\Attributes;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Runtime\ArgContext;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Tests\Support\CoroutineRunner;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenEmpty;
use EasySwoole\HttpAnnotation\Validator\IgnoreValidatorWhenValueInArray;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine;
use WeakReference;

class ArgContextTest extends TestCase
{
    #[TestWith([ParamFrom::JSON, '{"id":"7"}'])]
    #[TestWith([ParamFrom::XML, '<root><id>7</id></root>'])]
    public function testRootReadsBodyOnceWithOrWithoutPublicField(ParamFrom $source, string $body): void
    {
        foreach ([false, true] as $withField) {
            CoroutineRunner::run(function () use ($source, $body, $withField): void {
                $stream = new ArgContextStream($body);
                $request = (new Request())->withBody($stream);
                if ($withField) {
                    self::assertSame('7', (new Param('id', from: $source))->parsedValue($request));
                }
                $root = new ObjectParam(from: $source, class: \stdClass::class);
                self::assertSame(['id' => '7'], $root->parseRootValue($request));
                self::assertSame(1, $stream->reads);
                if (!$withField) {
                    $this->assertCachesReleased();
                }
            });
            $this->assertCachesReleased();
        }
    }

    #[TestWith(['null', null])]
    #[TestWith(['0', 0])]
    #[TestWith(['false', false])]
    #[TestWith(['"ok"', 'ok'])]
    #[TestWith(['[]', []])]
    #[TestWith(['{}', []])]
    public function testCachedJsonPreservesRootValuesForSkipRules(string $body, mixed $expected): void
    {
        CoroutineRunner::run(function () use ($body, $expected): void {
            $stream = new ArgContextStream($body);
            $request = (new Request())->withBody($stream)->withQueryParams(['fallback']);
            self::assertSame([], ArgContext::getInstance()->getJson($request));
            $root = new ListParam(from: [ParamFrom::JSON, ParamFrom::GET], validate: [
                new IgnoreValidatorWhenEmpty(), new IgnoreValidatorWhenValueInArray([0, false, 'ok'], strict: true),
            ]);
            self::assertSame($expected, $root->parseRootValue($request));
            self::assertTrue($root->hasSet());
            self::assertFalse(AbstractValidator::validateParam(new ValidateRequest($root, $request)));
            self::assertSame(1, $stream->reads);
        });
        $this->assertCachesReleased();
    }

    #[TestWith([ParamFrom::JSON])]
    #[TestWith([ParamFrom::XML])]
    public function testBlankBodyStillAllowsFallback(ParamFrom $source): void
    {
        CoroutineRunner::run(function () use ($source): void {
            $stream = new ArgContextStream(" \r\n");
            $request = (new Request())->withBody($stream)->withQueryParams(['fallback']);
            self::assertNull((new Param('id', from: $source))->parsedValue($request));
            $root = new ListParam(from: [$source, ParamFrom::GET]);
            self::assertSame(['fallback'], $root->parseRootValue($request));
            self::assertSame(ParamFrom::GET, $root->hitSource());
            self::assertSame(1, $stream->reads);
        });
    }

    #[TestWith([ParamFrom::JSON, '{'])]
    #[TestWith([ParamFrom::XML, '<broken>'])]
    #[TestWith([ParamFrom::XML, '<!DOCTYPE root><root><id>7</id></root>'])]
    public function testCachedInvalidBodyFailsBeforeRootSkipAndFallback(ParamFrom $source, string $body): void
    {
        CoroutineRunner::run(function () use ($source, $body): void {
            $stream = new ArgContextStream($body);
            $request = (new Request())->withBody($stream)->withQueryParams(['fallback']);
            self::assertNull((new Param('id', from: $source))->parsedValue($request));
            $root = new ListParam(from: [$source, ParamFrom::GET], validate: [new IgnoreValidatorWhenEmpty()]);
            try {
                $root->parseRootValue($request);
                self::fail('Invalid root body must fail before validation');
            } catch (ParamValidateFail) {
                self::assertSame(1, $stream->reads);
            }
        });
        $this->assertCachesReleased();
    }

    public function testXmlKeepsCallerErrorsAndAllowsDoctypeText(): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            simplexml_load_string('<caller>');
            $errors = libxml_get_errors();
            $xml = '<root><!-- <!DOCTYPE root> --><text><![CDATA[<!DOCTYPE root>]]></text><id>7</id></root>';
            $request = (new Request())->withBody(new Stream($xml));
            self::assertSame('7', ArgContext::getInstance()->getXml($request)['id']);
            self::assertTrue(libxml_use_internal_errors());
            self::assertEquals($errors, libxml_get_errors());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    #[DataProvider('bodies')]
    public function testParamsShareDecodedBody(ParamFrom $source, string $body, array $expected): void
    {
        CoroutineRunner::run(function () use ($source, $body, $expected): void {
            $stream = new ArgContextStream($body);
            $request = new Request();
            $request->withBody($stream);
            foreach ($expected as $name => $value) {
                $param = new Param($name, from: $source, type: null);
                $this->assertSame($value, $param->parsedValue($request));
            }
            $this->assertSame(1, $stream->reads);
        });
        $this->assertCachesReleased();
    }

    public static function bodies(): array
    {
        return [
            [ParamFrom::JSON, '{"name":"alice","age":20}', ['name' => 'alice', 'age' => 20, 'missing' => null]],
            [ParamFrom::XML, '<root><name>alice</name><age>20</age></root>', ['name' => 'alice', 'age' => '20', 'missing' => null]],
            [ParamFrom::JSON, '', ['first' => null, 'second' => null]],
            [ParamFrom::JSON, '{invalid', ['first' => null, 'second' => null]],
            [ParamFrom::JSON, '"hello"', ['0' => null, 'name' => null]],
            [ParamFrom::JSON, '123', ['0' => null, 'name' => null]],
            [ParamFrom::JSON, 'true', ['0' => null, 'name' => null]],
            [ParamFrom::XML, '', ['first' => null, 'second' => null]],
            [ParamFrom::XML, '<broken', ['first' => null, 'second' => null]],
        ];
    }

    public function testScalarJsonAndInvalidXmlReturnEmptyArrayWithoutWarnings(): void
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = [$severity, $message];
            return true;
        });
        try {
            CoroutineRunner::run(function (): void {
                foreach (['"hello"', '123', '3.14', 'true', 'false', 'null'] as $scalar) {
                    $request = new Request();
                    $request->withBody(new Stream($scalar));
                    Coroutine::create(function () use ($request): void {
                        $this->assertSame([], ArgContext::getInstance()->getJson($request));
                    });
                }
                foreach (['', '   ', '<root><unclosed>'] as $invalidXml) {
                    $request = new Request();
                    $request->withBody(new Stream($invalidXml));
                    Coroutine::create(function () use ($request): void {
                        $this->assertSame([], ArgContext::getInstance()->getXml($request));
                    });
                }
            });
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertCachesReleased();
    }

    public function testOutsideCoroutineDoesNotCacheOrLeak(): void
    {
        $this->assertSame(-1, Coroutine::getCid());
        $cache = ArgContext::getInstance();

        $firstJson = new Request();
        $firstJson->withBody(new Stream('{"value":"first"}'));
        $secondJson = new Request();
        $secondJson->withBody(new Stream('{"value":"second"}'));
        $this->assertSame(['value' => 'first'], $cache->getJson($firstJson));
        $this->assertSame(['value' => 'second'], $cache->getJson($secondJson));

        $firstXml = new Request();
        $firstXml->withBody(new Stream('<root><value>first</value></root>'));
        $secondXml = new Request();
        $secondXml->withBody(new Stream('<root><value>second</value></root>'));
        $this->assertSame(['value' => 'first'], $cache->getXml($firstXml));
        $this->assertSame(['value' => 'second'], $cache->getXml($secondXml));

        $this->assertCachesReleased();
    }

    public function testConcurrentCoroutinesDoNotShareCachedValues(): void
    {
        $results = [];
        CoroutineRunner::run(function () use (&$results): void {
            foreach (['first', 'second'] as $value) {
                Coroutine::create(function () use ($value, &$results): void {
                    $stream = new ArgContextStream(json_encode(['value' => $value]));
                    $request = new Request();
                    $request->withBody($stream);
                    $first = (new Param('value', from: ParamFrom::JSON, type: null))->parsedValue($request);
                    Coroutine::sleep(0.001);
                    $second = (new Param('value', from: ParamFrom::JSON, type: null))->parsedValue($request);
                    $results[$value] = [$first, $second, $stream->reads];
                });
            }
        });
        $this->assertSame(['first', 'first', 1], $results['first']);
        $this->assertSame(['second', 'second', 1], $results['second']);
        $this->assertCachesReleased();
    }

    public function testFormatsAreSeparateAndOnlyOneCleanupIsRegistered(): void
    {
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $stream = new ArgContextStream('<root><value>xml</value></root>');
            $request->withBody($stream);
            $cache = ArgContext::getInstance();
            $this->assertSame([], $cache->getJson($request));
            $this->assertSame([], $cache->getJson($request));
            $this->assertSame(['value' => 'xml'], $cache->getXml($request));
            $this->assertSame(['value' => 'xml'], $cache->getXml($request));
            $this->assertSame(2, $stream->reads);
            $bodies = (new ReflectionProperty(ArgContext::class, 'decodedBodies'))->getValue($cache);
            $this->assertSame([Coroutine::getCid()], array_keys($bodies));
            $this->assertSame(['JSON', 'XML'], array_keys($bodies[Coroutine::getCid()]));
            $weak = WeakReference::create($request);
            unset($request);
            $this->assertNull($weak->get());
        });
        $this->assertCachesReleased();
    }

    public function testFailedXmlDecodeIsCachedForFieldsAndRootAndReleased(): void
    {
        CoroutineRunner::run(function (): void {
            $request = new Request();
            $stream = new ArgContextStream('<broken>');
            $request->withBody($stream);
            $cache = ArgContext::getInstance();
            self::assertSame([], $cache->getXml($request));
            self::assertNull($cache->getXmlOrNull($request));
            self::assertSame([], $cache->getXml($request));
            self::assertSame(1, $stream->reads);
        });
        $this->assertCachesReleased();
    }

    public function testCleanupRunsWhenRequestProcessingThrows(): void
    {
        try {
            CoroutineRunner::run(function (): void {
                $request = new Request();
                $request->withBody(new Stream('{"value":1}'));
                ArgContext::getInstance()->getJson($request);
                throw new RuntimeException('request failed');
            });
            $this->fail('Expected request failure');
        } catch (RuntimeException $error) {
            $this->assertSame('request failed', $error->getMessage());
        }
        $this->assertCachesReleased();
    }

    private function assertCachesReleased(): void
    {
        $this->assertSame([], (new ReflectionProperty(ArgContext::class, 'decodedBodies'))->getValue(ArgContext::getInstance()));
    }
}

class ArgContextStream extends Stream
{
    public int $reads = 0;

    public function __toString(): string
    {
        $this->reads++;
        return parent::__toString();
    }
}
