<?php

namespace EasySwoole\HttpAnnotation\Validator\Bean;

use EasySwoole\HttpAnnotation\Attributes\Param;
use Psr\Http\Message\ServerRequestInterface;

class ValidateRequest
{
    public const MAX_NESTING_DEPTH = 32;

    // 路径只用于错误定位，不修改 Param::name，保证跨字段规则按局部名称查找。
    public ?string $parameterPath = null;

    public int $depth = 0;

    public ?string $validateMsgMapClass = null;

    /** @internal 同一轮 validateParam() 复用跳过判定，避免逐条规则重复评估。 */
    public ?bool $skipValidationCache = null;

    function __construct(
        public Param $validateParam,
        public ServerRequestInterface|null $request = null,
        public array $allDefineParams = [],
        public string|null $callClass = null,
        public string|null $callMethod = null,
    )
    {}

    /** @internal 创建嵌套字段/元素校验上下文，继承请求与控制器信息并递增深度。 */
    public function forChild(Param $param, string $parameterPath, array $siblingParams = []): self
    {
        $child = new self(
            $param,
            $this->request,
            $siblingParams,
            $this->callClass,
            $this->callMethod
        );
        $child->parameterPath = $parameterPath;
        $child->depth = $this->depth + 1;
        return $child;
    }
}
