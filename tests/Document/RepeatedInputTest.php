<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\Http\Message\{Stream, Uri};
use EasySwoole\Http\{Dispatcher, DispatcherConfig, Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, OnRequest, Param};
use EasySwoole\HttpAnnotation\Attributes\Xml\XmlAttribute;
use EasySwoole\HttpAnnotation\Document\{Document, RequestSchema};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod as M, ParamFrom as F};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use PHPUnit\Framework\TestCase;

final class XmlInputs extends AnnotationController
{
    #[OnRequest]
    protected function sign(
        #[Param(F::RAW_POST)] string $signedBody,
        #[Param([F::GET, F::XML])] #[XmlAttribute] int $id,
        #[Param([F::GET, F::XML])] string $code,
    ): bool {
        return true;
    }

    #[Api(M::POST)]
    public function receive(
        #[Param([F::GET, F::XML])] int $id,
        #[Param([F::XML, F::GET])] string $code,
        #[Param(F::RAW_POST)] string $body,
    ): void {}
}

final class RepeatedInputTest extends TestCase
{
    public function testLastEffectiveDeclarationReplacesTheWholeField(): void
    {
        $group = (new Document(__DIR__ . '/Fixtures/Repeated.php'))->scan()->groups[0];
        $apis = array_column($group->apis, null, 'action');
        $fields = $apis['inspect']->request['fields'];
        self::assertSame(['id', 'codes', 'X-TOKEN'], array_column($fields, 'key'));
        self::assertSame(['inspect', 'inspect', 'inspect'], array_column($fields, 'method'));
        self::assertSame([false, false, false], array_column($fields, 'preHandler'));
        self::assertSame('int', $fields[0]['type']);
        self::assertSame('int', $fields[1]['items']['type']);
        $token = $fields[2];
        self::assertSame('optional', $token['required']);
        self::assertNull($token['description']);
        self::assertFalse($token['deprecated']);
        self::assertSame([], $token['examples']);
        self::assertSame([], $token['rules']);

        $login = $apis['bothGuards']->request['fields'];
        self::assertSame(['x-token', 'id', 'codes'], array_column($login, 'key'));
        self::assertSame('checkLogin', $login[0]['method']);
        self::assertSame('登录凭证', $login[0]['description']);
        self::assertSame('MinLength', $login[0]['rules'][0]['name']);
        $tenant = $apis['tenantOnly']->request['fields'];
        self::assertSame(['checkTenant'], array_column($tenant, 'method'));
        self::assertSame('租户凭证', $tenant[0]['description']);
        self::assertSame([], $apis['noGuards']->request['fields']);

        $partial = $apis['partialMatch']->request['fields'];
        $ids = array_filter($partial, static fn($field) => $field['key'] === 'id');
        self::assertSame([['JSON'], ['GET', 'JSON']], array_column($ids, 'sources'));
    }

    public function testIdentityIncludesSourceOrderAndXmlPositionButRawBodyHasNoKey(): void
    {
        $schema = ControllerSchema::get(XmlInputs::class);
        $fields = (new RequestSchema())->build($schema, $schema->actions['receive'])['fields'];
        self::assertSame(['id', 'code', 'id', 'code', 'body'], array_column($fields, 'key'));
        self::assertSame('attribute', $fields[0]['xml']['kind']);
        self::assertNull($fields[2]['xml']);
        self::assertSame(['GET', 'XML'], $fields[1]['sources']);
        self::assertSame(['XML', 'GET'], $fields[3]['sources']);
    }

    public function testDocumentGenerationDoesNotChangeBindingOrShortCircuiting(): void
    {
        $doc = new Document(__DIR__ . '/Fixtures/Repeated.php');
        $doc->scan2Html();
        $dispatcher = new Dispatcher(new DispatcherConfig(
            namespacePrefix: __NAMESPACE__ . '\Fixtures',
            controllerDir: __DIR__ . '/Fixtures',
        ));
        $request = (new Request())->withMethod('POST')->withUri(new Uri('/repeated/inspect'))
            ->withHeader('X-Token', 'abc')->withBody(new Stream('{"id":"7","codes":["1","2"]}'));
        $response = new Response();
        $dispatcher->dispatch($request, $response);
        self::assertSame([
            ['checkTenant', 'abc'],
            ['checkLogin', 'abc', '7', ['2', '1']],
            ['inspect', 'abc', 7, [1, 2]],
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['result']);

        // The optional token in the document must not weaken either hook.
        foreach ([
            [null, '{', 'checkTenant', 'rule.Required'],
            ['x', '{"id":"7","codes":[]}', 'checkLogin', 'rule.MinLength'],
        ] as [$token, $body, $method, $error]) {
            $request = (new Request())->withMethod('POST')->withUri(new Uri('/repeated/inspect'))
                ->withBody(new Stream($body));
            if ($token !== null) {
                $request->withHeader('X-Token', $token);
            }
            try {
                $dispatcher->dispatch($request, new Response());
                self::fail("Expected failure in $method");
            } catch (ParamValidateFail $e) {
                self::assertSame($method, $e->methodName);
                self::assertSame($error, $e->messageKey);
            }
        }
    }
}
