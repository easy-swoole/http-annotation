<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Attributes\Xml;

use Attribute;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class XmlItem
{
    public function __construct(public string $name) {}
}
