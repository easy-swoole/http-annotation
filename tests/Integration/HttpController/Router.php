<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Integration\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/orders/{id:\d+}', '/order/detail');
        $routes->post('/orders/{id:\d+}', '/order/update');
    }
}
