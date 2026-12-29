<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\{Request, Response};
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, OnRequest, Param, ParamDoc};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Binding\{ArgumentBinder, RequestInput};
use EasySwoole\HttpAnnotation\Document\RequestSchema;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod as M, ParamFrom as F};
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, DtoSchema};
use EasySwoole\HttpAnnotation\Validator\EqualToField;
use PHPUnit\Framework\TestCase;

final class PageInput extends AbstractDto
{
    #[Param]
    #[ParamDoc('页码')]
    public int $page = 1;

    #[Param(F::HEADER, 'X-Store')]
    public int $id;
}

final class FilterOptions extends AbstractDto
{
    #[Param(key: 'state')]
    public ?int $status = null;

    #[Param]
    public int $page = 1;
}

final class OrderInput extends AbstractDto
{
    #[Param(key: 'order_id')]
    public int $id;

    #[Param]
    public FilterOptions $options;
}

final class MixedArguments extends AnnotationController
{
    public array $received = [];

    #[OnRequest]
    protected function guard(#[Param(F::GET)] PageInput $page, #[Param(F::HEADER)] string $token): bool
    {
        $this->received[] = [$page->id, $token];
        return true;
    }

    #[Api(M::POST, F::JSON)]
    public function search(
        #[Param(key: 'num', validate: [new EqualToField('again')])] int $number,
        #[Param(F::GET)] PageInput $pagination,
        #[Param] OrderInput $order,
        #[Param(key: 'confirm')] int $again,
    ): void {
        $this->received[] = [$number, $pagination->page, $order->id, $order->options->status, $again];
    }

    #[Api(M::POST, F::JSON, ignoreOnRequest: ['guard'])]
    public function flat(#[Param([F::GET, F::JSON])] FilterOptions $filter): void {}

    #[Api(M::POST, F::JSON, ignoreOnRequest: ['guard'])]
    public function nested(#[Param([F::GET, F::JSON], key: 'filter')] FilterOptions $filter): void {}

    #[Api(M::POST, F::JSON, ignoreOnRequest: ['guard'])]
    public function separate(#[Param(F::GET)] FilterOptions $query, #[Param] FilterOptions $body): void {}
}

final class MixedArgumentsTest extends TestCase
{
    private function request(array $query, string $json): Request
    {
        return (new Request())->withMethod('POST')->withQueryParams($query)
            ->withHeader('X-Store', '23')->withHeader('token', 'session')->withBody(new Stream($json));
    }

    private function binder(array $query, string $json): ArgumentBinder
    {
        return new ArgumentBinder(new RequestInput($this->request($query, $json)));
    }

    public function testDispatchPassesMixedArgumentsToGuardAndAction(): void
    {
        $request = $this->request(['page' => '2'], '{"num":7,"confirm":7,"order_id":9,"options":{"state":0}}');
        $controller = new MixedArguments($request, new Response(), 'search');
        $controller->__hook();
        self::assertSame([[23, 'session'], [7, 2, 9, 0, 7]], $controller->received);
    }

    public function testInterleavedArgumentsKeepTheirOrderAndOwnFields(): void
    {
        $action = ControllerSchema::get(MixedArguments::class)->actions['search'];
        $binder = $this->binder(['page' => '2'], '{"page":90,"num":7,"confirm":7,"order_id":9,"options":{"state":1}}');
        [$guard, $token] = $binder->arguments($action->onRequests[0]);
        self::assertSame([2, 23, 'session'], [$guard->page, $guard->id, $token]);
        [$number, $page, $order, $again] = $binder->arguments($action->method);
        self::assertSame([7, 2, 23, 9, 1, 7], [$number, $page->page, $page->id, $order->id, $order->options->status, $again]);
        self::assertNotSame($guard, $page);
        self::assertNull(DtoSchema::get(PageInput::class)['page']->sources);
        self::assertSame([F::JSON], $action->bodySources);

        $this->expectException(ParamValidateFail::class);
        $this->expectExceptionMessage('JSON.num');
        $this->binder([], '{"num":7,"confirm":8,"order_id":9}')->arguments($action->method);
    }

    public function testRootCandidatesArePerFieldButNestedChoiceIsForWholeObject(): void
    {
        $actions = ControllerSchema::get(MixedArguments::class)->actions;
        [$flat] = $this->binder(['state' => '0'], '{"page":2,"filter":{"page":9}}')->arguments($actions['flat']->method);
        self::assertSame(['status' => 0, 'page' => 2], $flat->toArray(AbstractDto::FILTER_PROVIDED));
        [$nested] = $this->binder(['filter' => ['state' => '0']], '{"filter":{"page":2}}')->arguments($actions['nested']->method);
        self::assertSame(['status' => 0, 'page' => 1], $nested->toArray());
        self::assertFalse($nested->hasProvided('page'));
        [$json] = $this->binder([], '{"filter":{"page":2},"page":9}')->arguments($actions['nested']->method);
        self::assertSame(2, $json->page);
    }

    public function testSameDtoCanHaveTwoIndependentDefaultsAndSubmissionStates(): void
    {
        $method = ControllerSchema::get(MixedArguments::class)->actions['separate']->method;
        [$query, $body] = $this->binder(['page' => '4'], '{"state":null}')->arguments($method);
        self::assertSame(['page' => 4], $query->toArray(AbstractDto::FILTER_PROVIDED));
        self::assertSame(['status' => null], $body->toArray(AbstractDto::FILTER_PROVIDED));
        [$query, $body] = $this->binder([], '{"page":3}')->arguments($method);
        self::assertSame([], $query->toArray(AbstractDto::FILTER_PROVIDED));
        self::assertSame(3, $body->page);
        self::assertNull(DtoSchema::get(FilterOptions::class)['page']->sources);
    }

    public function testRequestDocumentExpandsRootsInSignatureOrderAndKeepsReferenceScope(): void
    {
        $schema = ControllerSchema::get(MixedArguments::class);
        $doc = new RequestSchema();
        $fields = $doc->build($schema, $schema->actions['search'])['fields'];
        self::assertSame(['token', 'num', 'page', 'X-Store', 'order_id', 'options', 'confirm'], array_column($fields, 'key'));
        self::assertSame('guard', $fields[0]['method']);
        self::assertSame('search', $fields[2]['method']);
        self::assertSame(['GET'], $fields[2]['sources']);
        self::assertSame('页码', $fields[2]['description']);
        self::assertSame(['field' => 'confirm'], $fields[1]['rules'][0]['params']);
        self::assertSame(['state', 'page'], array_column($fields[5]['fields'], 'key'));
        self::assertTrue($fields[5]['autoCreate']);
        $flat = $doc->build($schema, $schema->actions['flat']);
        self::assertSame(['state', 'page'], array_column($flat['fields'], 'key'));
        self::assertSame(['GET', 'JSON'], $flat['fields'][0]['sources']);
        self::assertSame('json', $flat['bodyMode']);
    }
}
