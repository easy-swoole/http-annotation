<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Integration\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\InArray;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\Optional;

final class OrderChange extends AbstractDto
{
    #[Param(from: ParamFrom::ROUTE, key: 'id', validate: [new Min(1)])]
    public int $orderId;

    #[Param(treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(
        treatAsMissing: [null],
        validate: [new Optional(), new InArray([0, 1], strict: true)],
    )]
    public ?int $status = null;
}
