<?php

namespace EasySwoole\HttpAnnotation\Tests\Document\Fixtures;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Bean\Description\Text;
use EasySwoole\HttpAnnotation\Bean\Example\Array2Json;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;

#[ApiGroup('Users')]
class ResponseController extends AnnotationController
{
    #[Api(responseParam: UserPage::class, responseExamples: [new Array2Json(['code' => 200])])]
    public function page() {}

    #[Api(responseParam: new ResParam(itemClass: UserInfo::class))]
    public function users() {}

    #[Api(responseParam: [
        new ResParam('status', 'ok'),
        new ResParam('result', class: UserInfo::class),
        new ResParam('others', itemClass: UserInfo::class),
    ])]
    public function mixedFields() {}
}

class UserPage extends AbstractDto
{
    #[ResParam(description: '响应码')]
    public int $code = 200;

    #[ResParam]
    public ?UserInfo $owner = null;

    #[ResParam(itemClass: UserInfo::class)]
    public array $items = [];
}

class UserInfo
{
    #[ResParam(name: 'user_id', exampleValue: 0, description: new Text('用户 ID'))]
    public int $id = 1;

    #[ResParam]
    public bool $enabled = false;

    #[ResParam('label', null, ResParamType::string)]
    public int $number = 123;

    #[ResParam]
    public ?self $manager;

    #[Param]
    public string $password = 'hidden-value';

    #[ResParam]
    public static string $internal;

    #[ResParam]
    private string $secret;

    public function __construct()
    {
        throw new \LogicException('Document must not instantiate the DTO');
    }
}
