<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document\Fixtures;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiExample, ApiGroup, ApiResponse, ListItems, OnRequest, Param, ParamDoc, ResponseField};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Bean\Description\{Markdown, Text};
use EasySwoole\HttpAnnotation\Bean\Example\{JsonRequestExample, ResponseExample};
use EasySwoole\HttpAnnotation\Enum\{HttpMethod, ParamFrom, ResponseType};
use EasySwoole\HttpAnnotation\Validator\{Min, RequiredIf, Required, WhenFieldIn};

enum Status: int
{
    case Pending = 0;
    case Paid = 1;
}

final class Menu
{
    #[ResponseField]
    public Status $status;

    #[ResponseField(items: Menu::class)]
    public array $children;

    #[ResponseField(items: Status::class)]
    public ?array $flags;
}

final class Line extends AbstractDto
{
    #[Param(validate: [new Min(1, errorMsg: 'private message')])]
    #[ParamDoc('数量', examples: [0, 0.0, '0', null])]
    public int $quantity;
}

#[ApiGroup('业务.订单', description: new Markdown(__DIR__ . '/intro.md'))]
final class Orders extends AnnotationController
{
    #[OnRequest]
    protected function guard(
        #[Param(ParamFrom::HEADER, 'X-Key')]
        #[ParamDoc(new Text('会话'))] string $session,
    ): bool {
        return true;
    }

    #[Api]
    #[ApiResponse(items: ResponseType::INT)]
    public function index(#[Param(validate: [new Min(1)])] int $page): void {}

    #[Api(HttpMethod::POST, ParamFrom::JSON, ignoreOnRequest: ['guard'], description: '新建订单')]
    #[ApiResponse(items: Menu::class, statusCode: 200)]
    #[ApiResponse([new ResponseField('status', Status::class)], statusCode: 200)]
    #[ApiExample('成功', request: new JsonRequestExample(['order_type' => 1], headers: ['content-TYPE' => 'vendor/type']),
        response: new ResponseExample('</script><b>sample</b>', headers: ['Set-Cookie' => ['a=1', 'b=2']]))]
    #[ApiExample('无正文', response: new ResponseExample(statusCode: 204))]
    #[ApiExample('缺少收货地址', response: new ResponseExample(statusCode: 422))]
    #[ApiExample('服务暂不可用', response: new ResponseExample(statusCode: 503))]
    #[ApiExample('跳转到支付页', response: new ResponseExample(statusCode: 302))]
    #[ApiExample('业务失败', response: new ResponseExample('fail', statusCode: 200))]
    public function create(
        #[Param(ParamFrom::CONTEXT, 'secret')] int $internal,
        #[Param(key: 'order_type')] int $type,
        #[Param(validate: [new RequiredIf('internal', 123456)])] ?string $note,
        #[Param(validate: [new WhenFieldIn('type', [1], then: [new Required()])])] ?string $reason,
        #[Param] #[ListItems(Line::class)] array $items,
        #[Param] Status $status = Status::Pending,
    ): void {}
}
