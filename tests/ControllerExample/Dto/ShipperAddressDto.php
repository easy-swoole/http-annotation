<?php

namespace EasySwoole\HttpAnnotation\Tests\ControllerExample\Dto;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Validator\Length;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;

class ShipperAddressDto
{
    #[Param(description: '发件人姓名', validate: [new NotEmpty()])]
    public string $shipper_name;

    #[Param(description: '发件人公司', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $shipper_company = null;

    #[Param(description: '发件人电话', validate: [new NotEmpty()])]
    public string $shipper_telphone;

    #[Param(description: '两位国家代码', validate: [new NotEmpty(), new Length(2)])]
    public string $shipper_country;

    #[Param(description: '州或省', validate: [new NotEmpty()])]
    public string $shipper_state_province;

    #[Param(description: '城市', validate: [new NotEmpty()])]
    public string $shipper_city;

    #[Param(description: '地址第一行', validate: [new NotEmpty()])]
    public string $shipper_address1;

    #[Param(description: '地址第二行', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $shipper_address2 = null;

    #[Param(description: '邮编', validate: [new NotEmpty()])]
    public string $shipper_postal_code;

    #[Param(description: '门牌号', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $shipper_doorplate = null;
}
