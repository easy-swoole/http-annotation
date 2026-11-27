<?php

namespace EasySwoole\HttpAnnotation\Tests\ControllerExample\Dto;

use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Validator\IsBool;
use EasySwoole\HttpAnnotation\Validator\IsFloat;
use EasySwoole\HttpAnnotation\Validator\Min;
use EasySwoole\HttpAnnotation\Validator\MultipleOf;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\RequiredIf;

class ShippingBoxDto
{
    #[Param(description: '包裹长，最多三位小数', validate: [new IsFloat(), new Min(0.001), new MultipleOf(0.001)])]
    public float $box_length;

    #[Param(description: '包裹宽，最多三位小数', validate: [new IsFloat(), new Min(0.001), new MultipleOf(0.001)])]
    public float $box_width;

    #[Param(description: '包裹高，最多三位小数', validate: [new IsFloat(), new Min(0.001), new MultipleOf(0.001)])]
    public float $box_height;

    #[Param(description: '包裹重量，最多三位小数', validate: [new IsFloat(), new Min(0.001), new MultipleOf(0.001)])]
    public float $box_actual_weight;

    #[Param(description: '客户自定义箱号', validate: [new NotEmpty()])]
    public string $customer_box_code;

    #[Param(description: '是否为当前包裹开启保险', validate: [new IsBool()])]
    public bool $insured = false;

    #[Param(description: '申报金额；开启保险时必填，允许 0', validate: [new RequiredIf('insured', true, true)])]
    public ?float $box_declared_value = null;

    #[Param(description: '箱面单备注，仅适用于支持的渠道', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $remark = null;

    #[Param(description: '当前包裹的订单号', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?string $po_code = null;

    #[ObjectParam(description: '危险品详情；不涉及危险品时可不传', validate: [new Optional()], ignorePassArgWhenNotSet: true)]
    public ?DangerousDetailDto $dangerous_detail = null;
}
