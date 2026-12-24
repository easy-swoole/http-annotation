<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\Property\{Context, Di};

final class GetterOnly extends AnnotationController
{
    #[Context('test-price')]
    public int $price { get => 0; }

    #[Api]
    public function read(): void {}
}

final class WritableHook extends AnnotationController
{
    public int $received = 0;

    #[Di('test-price')]
    public int $price {
        set { $this->received = $value; }
    }

    #[Api]
    public function read(): void {}
}
