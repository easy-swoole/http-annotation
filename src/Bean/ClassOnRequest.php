<?php

namespace EasySwoole\HttpAnnotation\Bean;

use EasySwoole\HttpAnnotation\Attributes\ExtendParam;
use EasySwoole\HttpAnnotation\Attributes\Param;

class ClassOnRequest
{
    public ExtendParam|null $extendParam = null;

    public array $onRequestParams = [];

    /**
     * @internal 合并生效的命名参数。action 同名定义优先，公共参数的声明顺序仍用于校验和传参。
     * @param array<string, Param> $actionParams
     * @return array<string, Param>
     */
    public function effectiveParams(string $actionName, array $actionParams): array
    {
        foreach ($this->onRequestParams as $name => $param) {
            if (!isset($actionParams[$name]) && !in_array($actionName, $param->ignoreAction, true)) {
                $actionParams[$name] = $param;
            }
        }
        return $actionParams;
    }
}
