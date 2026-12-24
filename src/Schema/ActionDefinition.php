<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\PreCall;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;

final readonly class ActionDefinition
{
    /**
     * @param list<MethodDefinition> $onRequests
     * @param list<ParamFrom> $bodySources
     */
    public function __construct(
        public Api $api,
        public MethodDefinition $method,
        public array $onRequests,
        public array $bodySources,
        public ?PreCall $preCall = null,
    ) {}
}
