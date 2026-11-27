<?php

namespace EasySwoole\HttpAnnotation\Tests\ControllerExample\Api;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\Example\Array2Json;
use EasySwoole\HttpAnnotation\Bean\Example\ResParam;
use EasySwoole\HttpAnnotation\Bean\Example\ResParamType;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Tests\ControllerExample\Dto\ShipperAddressDto;
use EasySwoole\HttpAnnotation\Tests\ControllerExample\Dto\ShippingBoxDto;
use EasySwoole\HttpAnnotation\Validator\MsgMap\ChineseMap;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\Optional;

#[ApiGroup(
    groupName: 'Examples.Shipping',
    description: '嵌套参数示例：包裹列表、危险品详情和发件人地址。',
)]
class Shipping extends AnnotationController
{
    #[Api(
        allowMethod: HttpMethod::POST,
        description: '校验嵌套请求并返回转换后的参数，便于观察效果。尺寸与重量支持整数或最多三位小数；每个包裹开启保险时，申报金额必填。此示例不创建真实运单。',
        requestParam: [
            new Param('po_code', from: [ParamFrom::JSON], description: '客户订单号', validate: [new Optional()]),
            new ListParam(
                name: 'box_list',
                from: [ParamFrom::JSON],
                description: '包裹列表，至少一个包裹',
                validate: [new NotEmpty()],
                itemClass: ShippingBoxDto::class,
            ),
            new ObjectParam(
                name: 'shipper_address',
                from: [ParamFrom::JSON],
                description: '发件人信息',
                validate: [new NotEmpty()],
                class: ShipperAddressDto::class,
            ),
        ],
        requestExamples: [
            new Array2Json([
                'po_code' => 'PO-20261021-001',
                'box_list' => [
                    [
                        'box_length' => 11,
                        'box_width' => 12.125,
                        'box_height' => 10,
                        'box_actual_weight' => 9.875,
                        'customer_box_code' => 'BOX-CODE-001',
                        'insured' => true,
                        'box_declared_value' => 0,
                        'remark' => '包裹一',
                        'dangerous_detail' => [
                            'id' => 'UN3480',
                            'packing_instructions' => '965',
                            'proper_shipping_name' => 'Lithium ion batteries',
                            'op900_signature_name' => 'Signature Example',
                        ],
                    ],
                    [
                        'box_length' => 20,
                        'box_width' => 15,
                        'box_height' => 8,
                        'box_actual_weight' => 2.5,
                        'customer_box_code' => 'BOX-CODE-002',
                    ],
                ],
                'shipper_address' => [
                    'shipper_name' => 'Sender Name',
                    'shipper_company' => 'Company Name',
                    'shipper_telphone' => '88383748',
                    'shipper_country' => 'US',
                    'shipper_state_province' => 'CA',
                    'shipper_city' => 'LA',
                    'shipper_address1' => '1910 E Central Ave',
                    'shipper_address2' => '',
                    'shipper_postal_code' => '90001',
                ],
            ]),
        ],
        responseParam: [
            new ResParam('code', 200, ResParamType::int, '响应状态'),
            new ResParam('result', null, ResParamType::object, '校验和类型转换后的请求参数'),
            new ResParam('msg', '校验通过', ResParamType::string, '响应说明'),
        ],
        responseExamples: [
            new Array2Json(['code' => 200, 'result' => ['po_code' => 'PO-20261021-001'], 'msg' => '校验通过，完整参数见 result']),
        ],
    )]
    public function create(array $params): void
    {
        $this->writeJson(200, $params, '校验通过');
    }

    protected function __getValidateRuleMapClass(): string
    {
        return ChineseMap::class;
    }
}
