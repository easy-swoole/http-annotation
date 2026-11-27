<?php

namespace EasySwoole\HttpAnnotation\Tests\ControllerExample\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Validator\InArray;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;

class DangerousDetailDto
{
    #[Param(description: '危险品标识', validate: [new NotEmpty(), new InArray(['UN3480', 'UN3481', 'UN3090', 'UN3091'])])]
    public string $id;

    #[Param(description: '包装说明编号', validate: [new NotEmpty()])]
    public string $packing_instructions;

    #[Param(description: '危险品正式运输名称', validate: [new NotEmpty()])]
    public string $proper_shipping_name;

    #[Param(description: 'OP-900 签名', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $op900_signature_name = null;
}
