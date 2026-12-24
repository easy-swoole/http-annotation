# DTO 构造、提交与导出

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

对比 HTTP 绑定、非 HTTP 校验和直接构造时，分别核对读取键、是否执行规则、哪些键算已提交。

[映射属性与递归边界](#fields) · [构造与初始化](#construction) · [提交记录与数组导出](#export) · [插入与更新](#write) · [嵌套对象局部更新](#partial) · [继承、重写与 Trait](#inheritance) · [PATCH 与部分更新](#patch) · [验收 · 混合更新](#updates) · [验收 · 字段权限](#permissions) · [验收 · 恢复与非 HTTP 校验](#recovery)

<a id="fields"></a>
## 映射属性与递归边界

**顶层请求 DTO、嵌套请求 DTO 和 `ListItems::$type` 指定的 DTO 均须直接或间接继承 `EasySwoole\HttpAnnotation\Bean\AbstractDto`。** 该基类独立实现 `JsonSerializable`，不继承 `SplBean`。扫描时拒绝不合规的声明并指出接口或字段路径。

该约束适用于框架需要构造的请求 DTO。`FILE`、`DI`、`CONTEXT` 直接提供的文件、服务等对象沿用各自类型。响应文档类的约束保持不变，见[响应文档](document.md#description)。

- 每个需要构造的请求 DTO 都必须是 `AbstractDto` 的非抽象子类。按[DTO 继承](#inheritance)取得最终生效的属性后，至少有一个映射字段。只继承父类字段或只使用 Trait 提供的字段也可以。
- 映射属性必须公开、非静态、具有受支持的 PHP 类型且可公开写入。扫描时拒绝 `readonly`、PHP 8.4 起的 `private(set)`、`protected(set)` 及任何带属性钩子（Property Hooks）的映射属性，避免读写时改变已校验的值。
- 只按 `#[Param]` 识别映射字段，`#[ListItems]` 只补充元素声明。HTTP 绑定、业务数组校验和直接构造共用字段定义与类型转换，不解析 SPL 的转换注解。未映射的辅助属性由业务维护。
- 支持可空字段，如 `?string`、`?OrderStatus`、`?AddressDto`、`?array`。不为 `array|int` 等联合类型或交叉类型推断转换策略。
- 字段以 PHP 属性名标识，外部读取键遵循[外部键](sources.md#keys)。
- 映射属性的默认值遵循[形参顺序与默认值](controller.md#defaults)，仅在字段有效缺失时使用。

**循环引用。** 首次读取 DTO 定义时（包括直接构造），沿嵌套 DTO 属性和 列表元素 DTO 展开。若同一个类在当前展开路径中再次出现，抛出 `Annotation` 并指出循环路径。可空属性和列表同样适用。只检查当前路径，退出该层后可再次使用同一个类。

| 请求 DTO 的字段关系 | 扫描结果 |
| --- | --- |
| `DepartmentDto::$parent` 的类型为 `?DepartmentDto` | 拒绝直接循环 |
| `OrderDto::$items` 的元素为 `ItemDto`，其 `$order` 又指向 `OrderDto` | 拒绝间接循环，指出 `OrderDto.items[].order` |
| `OrderDto::$shippingAddress` 和 `$billingAddress` 均为 `AddressDto` | 允许，两个字段分别绑定 |

该检查仅沿框架构造的请求 DTO 展开，不遍历注入的服务对象，也不改变响应文档的处理方式。

<a id="construction"></a>
## 构造与初始化

`AbstractDto` 统一使用构造器 `final public function __construct(array $data = [])`。根 DTO、嵌套 DTO 和列表元素都用 `new $class($data)`。子类不能重写构造器。业务调用 `new PageRequest()` 等价于 `new PageRequest([])`，所有字段按缺键处理，仍须满足下表的初始化要求。

| 入口 | 如何得到字段值 | 哪些字段算本层已提交 |
| --- | --- | --- |
| HTTP 绑定 | `ArgumentBinder` 按[外部键](sources.md#keys)的外部键取值，按[绑定顺序](binding.md#order)完成预处理、转换、校验和递归绑定。构造器直接使用交付值 | 采用绑定时的 `!fieldMissing`，包括显式清空。补入默认值或创建子对象不改变原状态 |
| `SomeDto::validate($data)` | `ArgumentBinder` 各层按 PHP 属性名取值，复用[绑定顺序](binding.md#order)的预处理、转换、规则和递归绑定，成功后返回已初始化的 DTO | 同 HTTP 绑定，按输入处理后的有效缺失状态登记 |
| 业务代码 `new SomeDto($data)` | 各层只按 PHP 属性名读取映射字段，忽略其他键。按下表恢复类型与结构 | 用 `array_key_exists($name, $data)` 判断。显式 `null`、`0`、`false`、空数组及与默认值相同的输入均算提供过 |

### 非 HTTP 业务数组校验

`final public static function validate(array $data, array $messages = []): static` 接收一份已解码的字段表，成功返回调用类的实例，输入失败直接抛 `ParamValidateFail`。业务可在队列消费、RPC 或逐行导入时使用，调用见[服务复用](examples.md#service)。无需创建请求、控制器或容器。可按[绑定错误](binding.md#errors)为本次调用传入消息模板，省略或传 `[]` 时沿用默认行为。

- 仅按当前层 PHP 属性名读值，使用 `array_key_exists` 区分缺键和显式 `null`。忽略额外键，不读取 `from` 指定的来源或 `key` 别名，不查找 DI、Context 或上传记录。调用方负责数据来源及权限。
- 标量和有值枚举统一按[类型转换](binding.md#conversion)转换。直接交付的服务、文件等对象由调用方提供兼容实例，按声明类型和显式规则检查，不从数组构造服务。显式 `from` 仍须与字段类型和预处理器兼容。无需解析方法默认来源、查重 HTTP 外部键或检查 HTTP 嵌套位置，见[声明检查](scanning.md#discovery)。
- 嵌套 DTO 和 DTO 列表元素递归校验对象数据，空数组的语义见[规则对照表](validation.md#rules)。拒绝用已有 DTO 实例替代待校验的子数据，即使类型完全相同也不复用或自动导出。缺键时自动创建的子对象同样执行子字段规则。

### 直接构造与恢复

**业务数组恢复。** 从数据库、队列或 Service 取得可信业务数组后可直接构造 DTO。调用方无需指定来源、字段定义或提交集合。构造过程不读取请求、DI 或 Context，不解析外部别名，不执行 `preHandler`、`treatAsMissing`、`treatAsNull`、`Param::$validate` 或 `ListItems::$validate`。业务负责将数据库列名映射为 PHP 属性名，将 JSON 文本解码为数组。

| 业务数组中的字段 | 恢复行为 |
| --- | --- |
| 缺键且声明了默认值 | 直接取扫描时已准备好的默认值，不重复转换，不登记为提交 |
| 缺键且没有默认值 | 可空属性显式赋 `null`。非可空嵌套 DTO 递归用 `[]` 构造。其余非可空字段缺失则失败，包括数组和列表 |
| 显式 `null` | 可空属性赋 `null`，非可空属性失败。不补默认值，不自动创建对象 |
| 标量、具体 `BackedEnum`、普通数组 | 标量和枚举按[类型转换](binding.md#conversion)转换。普通数组只检查数组类型，保留内容 |
| 嵌套 DTO | 用关联数组递归构造，允许 `[]` 表示空对象。传入实例时仅接受与声明的具体类完全一致的对象 |
| `ListItems` | 必须是从 0 开始的连续列表。标量和枚举列表逐项转换，DTO 列表逐项按嵌套 DTO 恢复。两者均拒绝 `null` 元素。未指定元素类型时保留原值 |
| 直接交付的文件、服务等对象 | 由调用方提供符合声明的实例，不从数组创建服务或查找容器 |

这里的 `[]` 由业务属性声明区分空对象与空列表。HTTP 输入仍按[规则对照表](validation.md#rules)区分对象与列表。缺键后仍无法赋值、结构不符或转换失败时直接抛出 `InvalidArgumentException`，PHP 自身的类型错误原样传播，不包装成 `ParamValidateFail`。声明错误仍按[失败边界](../../RFC.md#boundary)处理。

**直接恢复的错误位置。** 消息使用 `当前 DTO 完整类名.PHP 属性名 (错误键)`。当前字段的列表元素出错时，在属性名后追加原下标，含 `[0]`。列表本身结构错误时不加下标。进入子 DTO 后由该 DTO 定位自身字段，父层不追加路径。HTTP 和 `validate()` 仍按[绑定错误](binding.md#errors)报告完整路径。

**直接构造时复用已有实例。** 嵌套 DTO 属性和 DTO 列表元素共用同一条判断。传入对象时要求 `$value::class === $class`，其中 `$class` 为声明的具体类。子类可能新增或取消映射，按父类恢复时会丢失这些差异，因此传子类或其他类型实例抛 `InvalidArgumentException`。仍可继承 DTO 并直接声明使用该子类。文件和服务等直接交付的对象按 PHP 声明类型接收，允许兼容的子类或接口实现。

数组恢复和缺键自动创建各自产生独立实例。传入已有实例时保留对象身份和原提交记录，不克隆、不再次调用 `initialize()`。若两个父对象复用同一个子实例，修改该实例会对双方可见。父层只记录自己是否收到这个键。

**初始化顺序。** 每个新实例按映射定义写入所有属性，保存本层私有只读提交集合，最后调用一次 `initialize()`。此时可读取子对象、全部映射属性和本层 `hasProvided()`，用于计算派生数据。在 `initialize()` 中不得修改或 `unset` 映射属性。构造完成后，业务可修改属性值。`toArray()` 读取当前值，`hasProvided()` 仍反映构造时的提交记录。框架不保留快照，回调异常按[失败边界](../../RFC.md#boundary)原样传播。实现见[构造与交付](../../design.md#dto)。

`initialize()` 只表示当前实例已就绪。后续兄弟字段或列表元素仍可能失败，已执行的初始化不会回滚。建议只在此计算派生属性，写库、发消息等依赖整次请求成功的操作留给 action 或 Service。

```php
class PageRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $page = 1;

    public int $offset;
    public bool $pageProvided;

    protected function initialize(): void
    {
        $this->offset = ($this->page - 1) * 10;
        $this->pageProvided = $this->hasProvided('page');
    }
}
```

| 查询参数 | `page` | `offset` | `pageProvided` | `toArray()` | `toArray(AbstractDto::FILTER_PROVIDED)` |
| --- | --- | --- | --- | --- | --- |
| 缺键 | 1 | 0 | false | `['page' => 1]` | `[]` |
| `page=1` | 1 | 0 | true | `['page' => 1]` | `['page' => 1]` |
| `page=3&offset=999` | 3 | 20 | true | `['page' => 3]` | `['page' => 3]` |

`offset` 和 `pageProvided` 均未映射，外部输入和业务数组都不能覆盖它们，两者也不进入 JSON。`new PageRequest(['page' => '3', 'offset' => 999])` 得到相同的页码和偏移量。`new PageRequest(['page' => '0'])` 可以恢复整数 `0`，HTTP 请求 `page=0` 则会被 `Min(1)` 拒绝。

### 从业务数组恢复嵌套 DTO

例如读取商户配置后，将已整理的数组交给 DTO。Service 可以直接使用 `$dto->primary->enabled`，也可以只导出其中一个通道。

<details>
<summary>查看代码 · 从商户配置恢复通道对象和列表</summary>

```php
class ChannelConfig extends AbstractDto
{
    #[Param]
    public bool $enabled = true;

    #[Param(validate: [
        new WhenFieldIn(field: 'enabled', values: [true], then: [new Min(0)]),
    ])]
    public float $weight = 1.0;
}

class MerchantConfig extends AbstractDto
{
    #[Param(key: 'merchant_id', validate: [new Min(1)])]
    public int $merchantId;

    #[Param(preHandler: 'trim', treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = '默认备注';

    #[Param]
    public ChannelConfig $primary;

    /** @var ChannelConfig[] */
    #[Param]
    #[ListItems(ChannelConfig::class)]
    public array $backups = [];

    #[Param]
    #[ListItems(type: ParamType::INT)]
    public array $roleIds = ['1', '2'];
}

$data = [
    'merchantId' => '42',
    'remark' => null,
    'primary' => ['enabled' => 'false'],
    'backups' => [['weight' => '0.25']],
];
$dto = new MerchantConfig($data);

$dto->merchantId;                           // 42
$dto->primary->enabled;                     // false
$dto->backups[0]->weight;                   // 0.25
$dto->primary->toArray();                   // ['enabled' => false, 'weight' => 1.0]
$dto->primary->hasProvided('weight');       // false
$dto->hasProvided('remark');                // true
$dto->hasProvided('roleIds');               // false
$dto->toArray();
// ['merchantId' => 42, 'remark' => null,
//  'primary' => ['enabled' => false, 'weight' => 1.0],
//  'backups' => [['enabled' => true, 'weight' => 0.25]], 'roleIds' => [1, 2]]
```

</details>

只传 `['merchantId' => '42']` 时，`primary` 自动创建，`$dto->hasProvided('primary')` 为 `false`。再传 `'primary' => []`，得到相同的子属性值，父层改为 `true`。两次 `$dto->primary->toArray(AbstractDto::FILTER_PROVIDED)` 都是 `[]`。

同一份 `$data` 也可调用 `$checked = MerchantConfig::validate($data)`。此时 `remark` 的显式 `null` 命中 `treatAsMissing`，得到 `'默认备注'` 且未提交。上面的直接构造保留 `null` 且已提交。

下例中，第一个角色编号无法转换为整数。消息使用 `MerchantConfig::class` 的完整类名，保留首项下标。

```php
try {
    new MerchantConfig(['merchantId' => 42, 'roleIds' => ['bad']]);
    throw new \LogicException('应拒绝非法角色编号');
} catch (\InvalidArgumentException $e) {
    assert($e->getMessage() === MerchantConfig::class . '.roleIds[0] (type.int)');
}
```

例如 `$other = new MerchantConfig(['merchantId' => 43, 'primary' => $dto->primary]);`，此时 `$other->primary === $dto->primary`，两个父对象都提供了 `primary`，共享的子对象仍只提供了 `enabled`。

<a id="export"></a>
## 提交记录与数组导出

`AbstractDto` 提供 `final public function hasProvided(string $property): bool`，直接查询当前实例的提交集合，无需导出数组或递归序列化子对象。它和 `FILTER_PROVIDED` 共用[DTO 构造](#construction)的记录。记录描述本次构造时提供了哪些字段，不跟踪数据库变更。

- 使用本层 PHP 属性名。`#[Param(key: 'display_name')] public ?string $displayName;` 对应 `$dto->hasProvided('displayName')`。不解析点路径，未映射或不存在的属性返回 `false`。
- HTTP 的所有来源均参与，包括 `DI` 和 `CONTEXT`。显式清空保留提交记录。缺键、命中 `treatAsMissing`、仅靠默认值或自动创建补出的属性均无提交记录。
- 提交集合按实例隔离，从 `initialize()` 开始可查询。构造完成后业务修改属性值、重复查询或导出都不改变提交记录。

例如 `#[Param(treatAsMissing: [null], treatAsNull: [''])] public ?string $remark = '默认备注';` 的 HTTP 绑定结果如下。

| 输入 | `$dto->remark` | `$dto->hasProvided('remark')` | `isset($dto->remark)` |
| --- | --- | --- | --- |
| 缺键或原始 `null` | `'默认备注'` | false | true |
| `''` | `null` | true | false |
| `'新备注'` | `'新备注'` | true | true |

### `AbstractDto::toArray()`

`$filter` 是整数位掩码。省略或传 `0` 表示无过滤，`FILTER_PROVIDED = 1` 按提交记录选字段，`FILTER_NOT_NULL = 2` 按当前值排除 `null`。用按位或 `|` 组合时两个条件都须满足。含未知位的值（如 `4` 或 `-1`）抛出 `ValueError`，即使 `only: []` 也一样。

```php
/**
 * @param list<string>|null $only
 * @param list<string> $except
 */
public function toArray(
    int $filter = 0,
    ?array $only = null,
    array $except = [],
): array;
```

`AbstractDto::FILTER_PROVIDED` 按以上提交集合导出属性的**当前值**。写库时用 `only` 限定可写属性。若已经生成待写入的 `$changes`，字段授权直接检查 `array_key_exists('apiKey', $changes)`，让授权和写入使用同一份数据，见[字段权限验收](#permissions)。

| 调用 | 结果 |
| --- | --- |
| `$dto->toArray()` | 导出本层全部映射字段的当前值，包括默认值和 `null` |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 仅导出当前层有效提交的映射字段，包括可交付的 `null` |
| `$dto->toArray(AbstractDto::FILTER_NOT_NULL)` | 按值删除 `null`，保留未提交的非空默认值 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED \| AbstractDto::FILTER_NOT_NULL)` | 仅导出本层有效提交且当前值非 `null` 的字段 |
| `$dto->toArray(only: ['nickname', 'sort'])` | 只导出指定的映射属性，保留[DTO 继承](#inheritance)的映射顺序 |
| `$dto->toArray(except: ['id', 'token'])` | 排除指定属性 |
| `$dto->toArray(only: ['id', 'sort'], except: ['id'])` | 只保留 `sort`，排除优先 |
| `$dto->toArray(only: [])` | 返回空数组。省略 `only` 或传 `null` 才表示不限字段 |

**先选字段，再读取值。** 从本层映射定义开始，`FILTER_PROVIDED` 先与提交集合取交集，再按 `only` 取交集、按 `except` 排除。调用方提供 PHP 属性名列表，框架忽略未知键，不解析点路径，不逐项做类型补救。例如 `#[Param(key: 'display_name')] public string $displayName;` 使用 `'displayName'`。只读取入选属性。`FILTER_NOT_NULL` 在读取后仅排除 `null`，保留 `0`、`false`、空串和空数组。

| 入选字段 | 导出行为 |
| --- | --- |
| 声明的嵌套 DTO | 调用子 DTO 的无参 `toArray()` |
| DTO 列表 | 逐项调用无参 `toArray()`，保留下标 |
| 声明的 `BackedEnum` 单值或列表 | 当前成员导出 `->value`，列表按原下标逐项导出，`null` 仍按筛选条件处理 |
| 标量、`null`、普通数组、其他列表 | 保留当前值，不遍历普通数组寻找对象 |
| `FILE`、`DI`、`CONTEXT` 直接提供的其他对象 | 保留对象本身。数组导出不主动调用它的序列化方法 |

筛选只对本次调用的当前层生效。未选中子树不读取、不递归。子层局部更新见[嵌套对象局部更新](#partial)。未映射、已取消映射的属性和框架内部提交集合均不导出。

**导出后再构造。** [DTO 构造](#construction)的 `$copy = new MerchantConfig($dto->toArray())` 可以恢复相同的映射值。完整导出包含默认值，故 `$copy->hasProvided('roleIds')` 和 `$copy->primary->hasProvided('weight')` 都变为 `true`。`FILTER_PROVIDED` 只过滤当前层，不能保存整棵树的提交状态。Service 需要保留原记录时直接传递 DTO 实例。

`toArray()` 导出当前业务值。`validate()` 会重新执行预处理和输入匹配，导出结果不保证能再次通过校验。用 `new` 恢复可信数据时不会再次预处理，见[枚举绑定](binding.md#enum-cases)的 `ChannelNotice` 验收。

`jsonSerialize()` 返回无参 `toArray()` 的结果，之前的筛选不会影响 `json_encode($dto)`。PHP 编码时仍会处理结果中的对象。请求 DTO 可能包含密码、服务或文件，业务应显式选择可写入或可返回的字段。

<a id="write"></a>
## 插入与更新

```php
class UpdateProfileRequest extends AbstractDto
{
    private const IGNORE_EMPTY_INPUT = [null, ''];

    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT, validate: [new Optional(), new Length(32)])]
    public ?string $password = null;

    #[Param(treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = null;

    #[Param]
    public ?string $nickname = null;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT)]
    public int $sort = 100;

    #[Param(treatAsMissing: self::IGNORE_EMPTY_INPUT)]
    public bool $enabled = true;
}
```

例如 POST 接口从 JSON 绑定 `UpdateProfileRequest`。密码留空不修改，备注传 `null` 不修改、传空串清空，昵称允许直接传 `null` 清空。`IGNORE_EMPTY_INPUT` 是这个 DTO 自定义的常量，只匹配 `null` 和空串。空格、`0` 和 `false` 都会继续按字段声明处理。

下表省略每次均提交的 `"id":7`，假设其余字段未传。

| 提交的其他字段 | `FILTER_PROVIDED` 排除 `id` 后的结果 |
| --- | --- |
| `{}` | `[]`，`sort` 和 `enabled` 在 DTO 上仍为 `100` 和 `true` |
| `{"password":"","remark":null}` | `[]` |
| `{"password":null,"remark":"","nickname":null}` | `['remark' => null, 'nickname' => null]` |
| `{"sort":"","enabled":null,"remark":""}` | `['remark' => null]` |
| `{"sort":0,"enabled":false}` | `['sort' => 0, 'enabled' => false]` |
| `{"password":"abc"}` | 长度校验失败，不调用 action |
| `{"remark":false}` | 布尔值不能交付为字符串，不调用 action |

```php
// $request 为已校验的 UpdateProfileRequest，示例只允许写入资料字段。
$changes = $request->toArray(
    filter: AbstractDto::FILTER_PROVIDED,
    only: ['remark', 'nickname', 'sort', 'enabled'],
);
if ($changes !== []) {
    $repository->updateById($request->id, $changes);
}
```

更新条件 `id` 单独传递。`only` 限制可写属性，密码由业务代码另行处理。新增记录可调用创建 DTO 的 `toArray(only: [...])` 带上默认值。`FILTER_NOT_NULL` 会丢失清空意图，不适合需要清空字段的更新。数据库列名映射、嵌套数据存储及实际写入由业务层决定。同一请求内需要同时忽略、清空和写入不同字段时，见[更新验收](#updates)的商户更新示例。

例如按[插入与更新](#write)的 `UpdateProfileRequest` 提交 `{"id":7,"nickname":null,"enabled":false}`。限定 `only: ['nickname', 'sort', 'enabled']`，比较四种导出方式。

| `$filter` | 结果 |
| --- | --- |
| `0` | `['nickname' => null, 'sort' => 100, 'enabled' => false]` |
| `FILTER_PROVIDED` | `['nickname' => null, 'enabled' => false]` |
| `FILTER_NOT_NULL` | `['sort' => 100, 'enabled' => false]` |
| `FILTER_PROVIDED \| FILTER_NOT_NULL` | `['enabled' => false]` |

四次调用后 `hasProvided('nickname')` 仍为 `true`。组合过滤只影响本次输出，`treatAsMissing: [null]` 则在绑定阶段改变缺失状态、默认值和规则输入。

<a id="partial"></a>
## 嵌套对象局部更新

沿用[嵌套对象](binding.md#objects)的 `SettingsDto`，`language` 默认为 `'zh-CN'`，`notification` 默认为 `true`。假设更新接口允许显式清空整份设置。

```php
class UpdateUserRequest extends AbstractDto
{
    #[Param]
    public ?SettingsDto $settings = null;
}
```

提交 `{"settings":{"language":"en"}}` 时，父 DTO 的 `FILTER_PROVIDED` 选中 `settings`，递归导出得到 `['settings' => ['language' => 'en', 'notification' => true]]`。若直接覆盖已有设置，用户已关闭的通知可能被重新开启。

局部更新时，在父层用 `hasProvided()` 区分缺键与显式清空。提交了对象时，再从子 DTO 导出可写且已提交的字段。

```php
if ($request->hasProvided('settings')) {
    if ($request->settings === null) {
        $repository->clearSettings($userId);
    } else {
        $changes = $request->settings->toArray(
            AbstractDto::FILTER_PROVIDED,
            only: ['language', 'notification'],
        );
        if ($changes !== []) {
            $repository->updateSettings($userId, $changes);
        }
    }
}
```

| JSON 输入 | 本例的业务处理 |
| --- | --- |
| `{}` | 未提交设置，不写入 |
| `{"settings":null}` | 显式清空整份设置 |
| `{"settings":{}}` | 提交了对象，子层没有提交字段，不写入 |
| `{"settings":{"language":"en"}}` | 仅更新语言，保留原有通知设置 |
| `{"settings":{"notification":false}}` | 仅关闭通知，保留原有语言 |

**只更新子字段。** 如果缺键和显式 `null` 都表示不更新，可以直接使用可空 DTO 形参。以下方法写在控制器中，`id` 来自路由，`updateSettings` 由业务实现。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function updatePreferences(
    #[Param(from: ParamFrom::ROUTE, key: 'id')] int $userId,
    #[Param] ?SettingsDto $settings = null,
): void {
    $changes = $settings?->toArray(
        AbstractDto::FILTER_PROVIDED,
        only: ['language', 'notification'],
    ) ?? [];
    if ($changes !== []) {
        $this->updateSettings($userId, $changes);
    }
}
```

若改成 `#[Param] SettingsDto $settings`，缺键时自动创建，显式 `null` 则绑定失败。自动创建和提交 `{"settings":{}}` 得到的子对象均没有提交键。两者调用 `toArray()` 都会导出默认语言和通知设置，直接写库可能覆盖原值。上例只导出实际提交的子字段，空结果不写入。

<a id="inheritance"></a>
## 继承、重写与 Trait

通道查询和更新共用 `passageId`。如果客户端直接提交 `passageId`，可通过继承或 Trait 复用这个字段。如果客户端提交 `{"passage":{"passageId":123}}`，则用对象属性表达 `passage` 这一层。

| 写法 | 字段位置 | 来源与同级引用 |
| --- | --- | --- |
| `extends PassageInfo`，未重写属性 | 父类字段与子类新增字段同层 | 保留原字段注解。根 DTO 的字段可分别读取查询串和表单，也可互相引用 |
| 子类重新声明同名属性 | 该属性在当前层最多映射一次 | 只读最终声明。省略字段注解会移除该属性的请求映射 |
| `use HasPassageId` | Trait 字段与使用它的类的字段同层 | 按所在层确定来源，与同层其他字段共享引用范围 |
| `public PassageRef $passage` 或 `#[Param] #[ListItems(PassageRef::class)] public array $passages` | 对象或每个列表元素各有独立层级 | 子字段只读所属对象，禁止显式 `from`，同级引用限于该对象内部 |

### 查询和更新共用通道编号

<details>
<summary>查看代码 · 通道详情与更新如何继承编号字段</summary>

```php
class PassageInfo extends AbstractDto
{
    #[Param(from: ParamFrom::GET, validate: [new Min(1)])]
    public int $passageId;
}

class PassageDetail extends PassageInfo
{
    #[Param(from: ParamFrom::POST, validate: [new NotEmpty()])]
    public string $content;
}

#[ApiGroup('通道管理')]
class Passage extends AnnotationController
{
    #[Api]
    public function passageInfo(PassageInfo $request): void
    {
        $this->showPassage($request->passageId);
    }

    #[Api(allowMethod: HttpMethod::POST)]
    public function update(PassageDetail $request): void
    {
        $changes = $request->toArray(AbstractDto::FILTER_PROVIDED, only: ['content']);
        $this->updatePassage($request->passageId, $changes);
    }
}
```

</details>

`showPassage` 和 `updatePassage` 由业务实现。`GET /passage/passageInfo?passageId=123` 向 `passageInfo` 交付一个 `PassageInfo`，其中 `passageId` 为整数 `123`。`POST /passage/update?passageId=123` 携带表单 `content=hello` 时，更新方法收到一个 `PassageDetail`。两个字段的 `hasProvided()` 均为 `true`，业务调用为 `updatePassage(123, ['content' => 'hello'])`。编号单独用于定位记录。文档分别列出查询串的 `passageId` 和表单的 `content`，无需额外的 `passage` 键。

### 子类重新声明同名属性

```php
class FormPassageDetail extends PassageDetail
{
    #[Param(from: ParamFrom::POST, key: 'passage_id')]
    public int $passageId;
}

class ContentOnly extends PassageDetail
{
    public int $passageId = 0;
}
```

`FormPassageDetail` 只从表单读取 `passage_id`。父类的 `GET` 和 `Min(1)` 均不保留。业务仍要求正整数时须在新注解中写出 `validate: [new Min(1)]`。若重写时只写 `#[Param]`，则按[来源优先级](sources.md#priority)重新确定来源。默认值取 PHP 最终生效属性的默认值。

`ContentOnly` 只映射继承的 `content`。`passageId` 是普通属性，保持默认值 `0`，不参与请求读取、校验、请求文档或任何导出。其他规则若继续引用已取消映射的 `passageId`，按[规则组](validation.md#groups)报告声明错误。

### 复用字段或增加对象层级

<details>
<summary>查看代码 · Trait 复用与子对象的输入差异</summary>

```php
trait HasPassageId
{
    #[Param(validate: [new Min(1)])]
    public int $passageId;
}

class CopyPassage extends AbstractDto
{
    use HasPassageId;

    #[Param(validate: [new Min(1), new DifferentFromField('passageId', strict: true)])]
    public int $targetId;
}

class PassageRef extends AbstractDto
{
    use HasPassageId;
}

class NestedPassageDetail extends AbstractDto
{
    #[Param]
    public PassageRef $passage;

    #[Param(validate: [new NotEmpty()])]
    public string $content;
}
```

</details>

以下假设 `CopyPassage` 和 `NestedPassageDetail` 各自作为根 DTO，两个入口均使用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]`。`CopyPassage` 接收 `{"passageId":123,"targetId":456}`，可直接比较两个编号。`NestedPassageDetail` 接收 `{"passage":{"passageId":123},"content":"hello"}`，通过 `$request->passage->passageId` 取值。外层记录 `passage` 的提交状态，内层记录 `passageId` 的提交状态。

`HasPassageId` 省略 `from`，可同时用于这两种结构。若将 `$passage` 的类型改成上面的 `PassageInfo`，其 `passageId` 显式读取 `GET`，用于 HTTP 嵌套时扫描失败。该检查同样适用于从父类或 Trait 引入的字段。

**扫描与顺序。** 以具体 DTO 的 `ReflectionClass::getProperties()` 返回的最终属性为准。检查映射声明后，按反射结果中映射属性的相对顺序处理字段。框架不拼接父子字段表、不合并同名注解，也不额外安排父类、子类或 Trait 的优先级。属性重写与 Trait 组合须先满足 PHP 的声明规则。[绑定顺序](binding.md#order)按这个顺序准备字段，再执行同层规则。同一阶段有多个错误时报告先遇到的错误，业务不应依赖某一类的属性固定排在前面。

<a id="patch"></a>
## PATCH 与部分更新

**推荐使用 POST 定义更新接口。** 保留 `HttpMethod::PATCH`，与 POST 共用输入处理、校验和导出规则，不增加 PATCH 专属机制。

对于 `#[Param] public ?string $nickname = null;`，`{}` 和 `{"nickname":null}` 在 DTO 属性上都得到 `null`。通过 `toArray(AbstractDto::FILTER_PROVIDED)` 分别得到 `[]` 和 `['nickname' => null]`。如果显式 `null` 也应忽略，在该字段声明 `treatAsMissing: [null]`。需要区分顶层提交状态时使用根 DTO。若只处理已提交的子字段，可直接读取 DTO 形参的提交集合。详见[插入与更新](#write)、[嵌套对象局部更新](#partial)。

<a id="updates"></a>
## 验收 · 混合更新

### 同一请求中忽略、清空和写入不同字段

商户编号只定位记录，其余五个字段各自声明空值策略。以下接口接收 JSON，按[绑定顺序](binding.md#order)处理每个字段。业务用 `FILTER_PROVIDED` 和写入白名单生成一份更新数据，保留需要清空的 `null` 和需要写入的 `0`。

<details>
<summary>查看代码 · 商户更新中不同字段的空值策略</summary>

```php
class UpdateMerchant extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $merchantId;

    #[Param(treatAsMissing: [null], treatAsNull: [''])]
    public ?string $remark = null;

    #[Param(treatAsNull: [''], validate: [new Optional(), new Min(1)])]
    public ?int $proxyId = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new Length(32)],
    )]
    public ?string $password = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new InArray([0, 1])],
    )]
    public ?int $isEnable = null;

    #[Param(
        treatAsNull: [0, '0'],
        validate: [new Optional(), new Min(1)],
    )]
    public ?int $agentId = null;
}

class MerchantUpdates extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(UpdateMerchant $request): void
    {
        $changes = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED,
            only: ['remark', 'proxyId', 'password', 'isEnable', 'agentId'],
        );
        if ($changes !== []) {
            $this->updateMerchant($request->merchantId, $changes);
        }
        $this->writeJson(200);
    }
}
```

</details>

`updateMerchant` 由业务实现，负责授权、凭据处理及持久化。以下验收只记录传给该方法的参数与调用次数。`Length(32)` 仅演示该接口的输入长度约束。

```json
{"merchantId":100,"remark":null,"proxyId":"","password":"","isEnable":0,"agentId":0}
```

| 字段 | DTO 属性值 | `hasProvided()` | 业务处理 |
| --- | --- | --- | --- |
| `merchantId` | `100` | true | 单独作为更新条件，白名单排除该键 |
| `remark` | `null` | false | 原始 `null` 按缺键处理，保留原备注 |
| `proxyId` | `null` | true | 空串清空代理编号 |
| `password` | `null` | false | 空串按缺键处理，跳过长度检查，保留原凭据 |
| `isEnable` | `0` | true | 写入整数 `0`，关闭开关 |
| `agentId` | `null` | true | 整数 `0` 解除关联 |

只调用一次 `updateMerchant(100, ['proxyId' => null, 'isEnable' => 0, 'agentId' => null])`。若叠加 `FILTER_NOT_NULL`，两项清空都会丢失。检查 `$changes` 中是否含有某个清空操作时用 `array_key_exists`，`isset` 对值为 `null` 的键返回 `false`。

下表各行都另外提交 `"merchantId":100`。成功且有变更时调用一次 `updateMerchant`。不存在待更新字段时仍调用 action，跳过业务写入。

| 其余 JSON 字段 | `$changes` 或失败结果 |
| --- | --- |
| `{}` 或 `{"remark":null,"password":"","isEnable":null}` | `[]`，不写入 |
| `{"remark":"","proxyId":null,"password":null,"isEnable":"","agentId":"0"}` | `['remark' => null, 'proxyId' => null, 'agentId' => null]` |
| `{"remark":"0","proxyId":"7","isEnable":"0","agentId":12}` | `['remark' => '0', 'proxyId' => 7, 'isEnable' => 0, 'agentId' => 12]` |
| `{"password":"0123456789abcdef0123456789abcdef","isEnable":1}` | 只传入该 32 字节测试值和整数 `1`，键为 `password`、`isEnable` |
| `{"remark":"","proxyId":0}` | `proxyId` 的 `Min` 失败，不调用 action，备注保持原值 |
| `{"proxyId":"","password":"abc"}` | `password` 的 `Length` 失败，不调用 action，不清空代理编号 |
| `{"isEnable":0,"agentId":""}` | `agentId` 未声明空串策略，报 `type.int`，不调用 action，不关闭开关 |

**预处理。** 单独给 `remark` 增加 `preHandler: 'trim'`，提交 `{"merchantId":100,"remark":"   ","password":""}` 时只导出 `['remark' => null]`。若处理器直接返回 `null`，备注也会被忽略。

**嵌套更新。** 另测一个扩展示例，给 `UpdateMerchant` 增加 `#[Param] public ?SettingsDto $settings = null;`，并按[嵌套对象局部更新](#partial)在 action 中单独处理设置。父层白名单仍只选上面的五个字段。先检查 `hasProvided('settings')`，提交 `null` 时清空整份设置，提交对象时从子 DTO 单独导出。例如提交 `{"merchantId":100,"isEnable":0,"settings":{"language":"en"}}`，父层 `$changes` 为 `['isEnable' => 0]`，子层导出 `['language' => 'en']`，保留原有通知设置。

### 表单输入与有效提交

绑定从 HTTP 实际提供的数据开始。下表只看来源命中，后续 `preHandler`、空值匹配及默认值仍按[绑定顺序](binding.md#order)执行。

| 客户端实际发送 | 来源中的值 | 初始状态 |
| --- | --- | --- |
| 省略 `x` | 缺键 | 未命中 |
| 表单 `x=` | `''` | 命中 |
| 表单 `x=0`、`x=false` | 字符串 `'0'`、`'false'` | 命中 |
| JSON `{"x":null}`、`{"x":[]}` | `null`、`[]` | 命中 |

例如 `pay-admin` 的通用表单 `getForm()` 会在编码前删除 `null`、空串和纯空白字符串，直接调用 `qs.stringify({x: null})` 则发出 `x=`。前者未提交字段，后者可按声明清空。框架无法从缺键推断用户是否清空过输入框。

将上述 `UpdateMerchant` 单独用于 `paramFrom: ParamFrom::POST` 的表单接口。直接用 `qs.stringify` 编码时，`{remark: null, proxyId: '', password: ''}` 和 `{remark: '', proxyId: '', password: ''}` 都得到 `remark=&proxyId=&password=`。另附 `merchantId=100` 时，两次均导出 `['remark' => null, 'proxyId' => null]`。要保留原备注并清空代理编号，可只发送 `merchantId=100&proxyId=`。协议若需区分显式 `null` 与空串，可采用上面的 JSON 接口。

### 表单解除代理关联

以 `pay-admin` 支付宝商户直接提交 `proxyId` 取消代理为例，`qs.stringify` 使用当前默认配置。以下表格只列出变动字段，省略每次均提交的 `configId=7`。接口采用 `#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::POST)]`。

```php
class UpdateProxyRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $configId;

    #[Param(treatAsNull: [''], validate: [new Optional(), new Min(1)])]
    public ?int $proxyId = null;
}
```

| 客户端值 | 实际表单 | `toArray(AbstractDto::FILTER_PROVIDED, only: ['proxyId'])` |
| --- | --- | --- |
| 省略或 `undefined` | 无该键 | `[]`，保持关联 |
| `null` 或 `''` | `proxyId=` | `['proxyId' => null]`，解除关联 |
| `12` | `proxyId=12` | `['proxyId' => 12]` |
| `0` | `proxyId=0` | 转换成功，`Min` 失败 |
| 字符串 `'null'` | `proxyId=null` | 整数转换失败 |

若另一个接口约定 `proxyId=0` 表示取消关联，可用 `treatAsNull: [0, '0']` 将其交付为 `null`。若业务需要写入整数 `0`，则保留原值，允许下界为 `0`。这两种约定均独立于上例。要明确清空列表，可用 JSON 提交 `[]`，或将列表编码为表单内的 JSON 字符串并声明相应的 `preHandler`。[规则组](validation.md#groups)的 `UpdatePermissions` 收到 `{"mode":1,"permissions":[]}` 时允许清空，缺少 `permissions` 键时 `RequiredIf` 失败。

### 可选的整数开关

本例约定未传、原始 `null` 和空串表示不修改，整数 `0` 表示关闭，`1` 表示开启。接口从 JSON 读取字段。

```php
class UpdateAccessRule extends AbstractDto
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [new Optional(), new InArray([0, 1], strict: true)],
    )]
    public ?int $forbidForeign = null;
}
```

| JSON 输入 | 校验与属性值 | `FILTER_PROVIDED` |
| --- | --- | --- |
| `{}`、`{"forbidForeign":null}` 或 `{"forbidForeign":""}` | 通过，`null` | `[]` |
| `{"forbidForeign":"0"}` 或 `{"forbidForeign":0}` | 通过，整数 `0` | `['forbidForeign' => 0]` |
| `{"forbidForeign":1}` | 通过，整数 `1` | `['forbidForeign' => 1]` |
| `{"forbidForeign":2}` | 转换成功，`InArray` 失败 | 不交付 DTO |
| `{"forbidForeign":"abc"}` | 转换失败，不执行 `Optional` 和 `InArray` | 不交付 DTO |

若接口希望拒绝空串，将上例改为 `treatAsMissing: [null]`，其余声明不变。此时 `""` 无法转换为整数，不会执行 `InArray`。若业务允许清空，可声明 `treatAsMissing: [null], treatAsNull: ['']`，同一输入通过校验并导出 `['forbidForeign' => null]`。业务层须自行确认目标属性允许清空。

### 缺键放行与显式 null 拒绝

`treatAsMissing` 命中后改变提交状态，`Optional` 命中只跳过本组校验。以下三行分别替换同一 JSON 更新 DTO 的 `isEnable` 字段，均用 `FILTER_PROVIDED` 导出。各行都接受整数 `0`、`1` 及其字符串形式并导出整数，`2` 均在 `InArray` 失败。

| 业务约定与声明 | 缺键 | 显式 `null` | 空串 |
| --- | --- | --- | --- |
| 忽略空输入。`#[Param(treatAsMissing: [null, ''], validate: [new Optional(), new InArray([0, 1])])] public ?int $isEnable = null;` | 导出 `[]` | 导出 `[]` | 导出 `[]` |
| 允许清空。`#[Param(treatAsNull: [''], validate: [new Optional(), new InArray([0, 1])])] public ?int $isEnable = null;` | 导出 `[]` | 导出 `['isEnable' => null]` | 导出 `['isEnable' => null]` |
| 缺键时业务默认关闭。`#[Param(validate: [new InArray([0, 1])])] public int $isEnable = 0;` | 属性为 `0`，通过校验，导出 `[]` | `InArray` 失败 | `type.int` 失败 |

第三行只有在 `0` 确为业务默认值时才适用。改成默认值 `2` 后，即使缺键也会在 `InArray` 失败。若缺键时属性必须保留 `null`，同时要求拒绝显式 `null`，可用现有 `Func` 读取有效缺失状态。不要在同组添加 `Optional`，否则显式 `null` 也会跳过回调。

```php
final class SwitchRules
{
    public static function valid(ValidateRequest $request): bool
    {
        return $request->isMissing()
            || in_array($request->value(), [0, 1], true);
    }
}

class UpdateSwitch extends AbstractDto
{
    #[Param(validate: [new Func([SwitchRules::class, 'valid'])])]
    public ?int $isEnable = null;
}
```

验收 `UpdateSwitch` 时，缺键交付 `null` 且导出 `[]`。显式 `null` 和 `2` 均在 `Func` 失败，规则名为 `Func`。`"0"` 导出 `['isEnable' => 0]`。`""` 在转换阶段失败，回调调用次数为 0。

### 非客户端来源与写入范围

假设更新 DTO 映射了表单字段 `name`、`CONTEXT` 字段 `tenantId` 和 `DI` 字段 `service`。客户端只提交 `name=demo`，上下文提供整数 `7`，容器提供符合声明的服务实例。

| 调用 | 预期结果 |
| --- | --- |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED)` | 包含 `name`、`tenantId` 和 `service` 三个键，值沿用[提交与导出](#export)的导出规则 |
| `$dto->toArray(AbstractDto::FILTER_PROVIDED, only: ['name'])` | 仅得到 `['name' => 'demo']`，可作为业务允许写入的字段集合 |
| `$dto->hasProvided('tenantId')`、`$dto->hasProvided('service')` | 均为 `true`，只检查提交记录，不导出服务对象 |

本例的请求文档和在线调试只列出 `name`。表单中的同名字段不能给 `tenantId` 或 `service` 补值。以下各行独立测试，其他字段均合法。

| 注入字段与来源行为 | 绑定结果 |
| --- | --- |
| `int $tenantId` 无默认值，Context 返回 `null` 或字符串 `'7'` | 分别因缺失或类型不符抛出 `ParamValidateFail`，定位到 `CONTEXT.tenantId`。不将字符串转为整数 |
| `float $weight` 声明 `Equal(1.0)`，分别从 DI、Context 得到整数 `1` | 准备阶段得到 `1.0`，严格比较通过，最终交付 `float`。普通形参与 DTO 属性结果相同 |
| 同一字段从 DI、Context 得到字符串 `'1'` 或非有限浮点数 | 准备阶段抛 `ParamValidateFail`，消息键为 `type.float`，不执行 `Equal` |
| `int $tenantId` 声明 `Min(1)`，Context 返回整数 `0` | 已命中来源，`Min(1)` 失败，抛出 `ParamValidateFail` |
| `?int $tenantId = null` 无额外规则，Context 返回 `null` | 按缺键交付 `null`，`hasProvided('tenantId')` 为 `false` |
| `UserService $service` 无默认值，DI 返回 `null` 或不符合类型的对象 | 抛出 `ParamValidateFail`，定位到 `DI.service` |
| DI 工厂或 Context 读取过程抛出异常，即使字段可空或有默认值 | 直接中止绑定，`onException` 收到原异常对象，不用默认值替代 |

### 下游统计的条件约束

沿用[规则组](validation.md#groups)的 `successRate`，只检查方法能否进入，不访问数据库。

| 查询串或表单 | 预期结果 |
| --- | --- |
| 省略全部字段 | 统计范围为 `'merchant'`，两个编号均为 `null` |
| `statisticsScope=agent&cId=7` | 放行，通道编号为整数 `7` |
| `statisticsScope=agent`，再分别补 `cId=0`、`cId=-1` | 缺键报 `Required`，零报 `Different`，负数满足本例的非零条件 |
| `statisticsScope=agent&cId=7&merchantId=2` | `merchantId` 报 `Equal`。改成 `merchantId=` 时空串先报 `type.int` |
| 同一签名独立改用 JSON 来源，提交 `{"statisticsScope":"agent","cId":7,"merchantId":null}` | 显式 `null` 通过 `Equal(null)`。换成只允许缺键的回调后失败，省略该键则通过 |


### 其他更新与查询用例

下表各行独立验证。更新用例只检查相关字段的 `FILTER_PROVIDED` 结果。未特别指定时，使用 POST 接口和 JSON 来源。

| 业务意图与声明 | 输入与验收结果 |
| --- | --- |
| 密码留空、备注清空与显式清空昵称，按[插入与更新](#write)声明 | 携带有效 `id`，密码和备注传空串、昵称传 `null`，排除 `id` 后只导出 `['remark' => null, 'nickname' => null]`。密码改为 `'abc'` 时整次校验失败 |
| 解除关联，`?int $configId = null` 声明 `treatAsNull: [0, '0']` | 缺键导出 `[]`，原始 `0` 和 `'0'` 导出带键的 `null`，`'+0'` 转换为整数 `0` 后不再匹配。字符串标记可单独声明 `treatAsNull: ['none']` |
| 关闭频率限制，按[绑定顺序](binding.md#order) `LimitRequest` 声明 | `queryLimit='0'` 导出整数 `0`，`5` 失败。只提交限制值不会自动增加周期字段 |
| 金额上下限，按[规则组](validation.md#groups) `OrderLimits` 声明 | 两端均缺失或均为空串时导出 `[]`。仅提交一端有效值、`0/100`、`10/10`、`20/10` 均失败。`0/0`、`10/20` 导出两个整数。分别用表单字符串和 JSON 整数验证 |
| 新增时 `int $mode` 限制为 0、1，公钥和证书均为可空字符串，各用 `WhenFieldIn('mode', [0], then: [new Required(), new NotEmpty()], strict: true)` 和对应的 `[1]` 分支 | `mode=0` 要求公钥，`mode=1` 要求证书。选中字段缺键或为 `null` 时 `Required` 失败，空串时 `NotEmpty` 失败，非空通过。另一字段可省略 |
| 更新时只校验提交的凭据，两个字段均声明 `treatAsMissing: [null]` 和 `[new Optional(), new MinLength(1)]` | 只修改名称时无需凭据。显式提交空串时长度校验失败。已有凭据能否满足切换模式的要求由业务层判断 |
| 可选耗时，`?float $pageLoadTime = null` 声明 `treatAsMissing: [null]` | 原始 `null` 不导出，`"0"` 导出浮点数 `0.0`，空串无法交付。若接口还需忽略空串，可将其加入 `treatAsMissing` |
| 数值查询，`int $checkCount = 15` 限制为 1～1000，`float $checkAmount = 1.0` 限制为 0～99999999.99 | 缺键交付默认值，金额两端均通过，`'0'` 交付 `0.0`。次数为 `0` 或金额越界时失败 |

<a id="permissions"></a>
## 验收 · 字段权限

接口权限只依赖当前身份和目标 action，可以在 `#[OnRequest]` 中检查。字段权限依赖本次实际修改的内容，在 action 绑定后检查。以商户配置更新为例，`AdminBase` 已完成租户、会话和接口权限检查，子类再按提交的字段决定能否写入。

<details>
<summary>查看代码 · 按实际写入列检查凭据修改权限</summary>

```php
class UpdateMerchantRequest extends AbstractDto
{
    #[Param(validate: [new Min(1)])]
    public int $id;

    #[Param(validate: [new Optional(), new MinLength(1)])]
    public ?string $merchantName = null;

    #[Param]
    public ?string $apiKey = null;
}

class MerchantSettings extends AdminBase
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function update(UpdateMerchantRequest $request): void
    {
        $changes = $request->toArray(
            filter: AbstractDto::FILTER_PROVIDED,
            only: ['merchantName', 'apiKey'],
        );

        if (array_key_exists('apiKey', $changes)
            && !$this->canEditCredentials($this->who)) {
            $this->writeJson(403, null, '无权修改凭据');
            return;
        }

        if ($changes !== []) {
            $this->updateMerchant($this->who, $request->id, $changes);
        }
        $this->writeJson(200);
    }
}
```

</details>

本例允许清空凭据。`id` 只用作更新条件，字段授权和写入共用同一个 `$changes`。`canEditCredentials` 和 `updateMerchant` 由业务实现，后者还应按当前身份限定可更新的商户范围。

| 输入 | 验收结果 |
| --- | --- |
| `{"id":7,"merchantName":"新名称"}` | 只更新名称，无需凭据修改权限 |
| `{"id":7,"apiKey":null}` | 显式清空也要求凭据修改权限。无权限时响应 403，有权限时写入 `['apiKey' => null]` |
| `{"id":7,"merchantName":"新名称","apiKey":"new"}` 且无凭据修改权限 | 整次拒绝，名称也不写入 |
| `{"id":7}` | 没有待写字段，不发起更新 |

<a id="recovery"></a>
## 验收 · 恢复与非 HTTP 校验

使用[DTO 构造](#construction)的 `MerchantConfig`。下表业务数组通过直接 `new` 恢复，默认包含 `'merchantId' => '42'`，HTTP 对照组使用 JSON 对象且包含 `"merchant_id":"42"`。两组测试复用同一个 DTO 定义，分别交换首次构造和首次 HTTP 扫描的顺序。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 仅提供商户编号 | `merchantId === 42`，`remark` 为默认备注，`primary` 有独立默认设置，`backups === []`，`roleIds === [1, 2]`。两组都只有 `merchantId` 已提交 |
| 显式传 `roleIds = ['1', '2']` | 与缺键交付值相同，`hasProvided('roleIds')` 为 `true`。另测缺键时修改列表，下个实例仍使用原默认值 |
| `roleIds` 默认 `['1', '2']`，加上元素规则 `validate: [new Min(2)]`，两组均缺键 | 扫描时只转换元素，不执行规则。文档标为 `constrained`，即使元素规则改为 `Min(1)` 也不静态判定通过。使用 `Min(2)` 时 HTTP 在 `roleIds[0]` 报 `Min` 失败。直接构造得到 `[1, 2]` 且未提交。重复构造不再次转换默认值 |
| 对[列表与普通数组](binding.md#lists)的非法列表默认值分别先做 HTTP 扫描和直接构造，即使提供了合法列表 | 均在读取声明时抛 `Annotation`，不发布错误定义。另测合法声明下业务传非空 `backups` 可以恢复 |
| HTTP 只给 `merchantId` 或业务数组只给 `merchant_id` | HTTP 的 `merchant_id` 缺失，解析值 `null` 在 `Min` 失败。直接构造报 `MerchantConfig::class . '.merchantId (field.missing)'`。显式传 `merchantId = null` 则报 `field.null`，位置不变。另用[外部键](sources.md#keys)的可空 `channelId` 验证双键同时出现和显式 `null` |
| [外部键](sources.md#keys)的 `ImportOrderRequest`，分别通过 HTTP 和 `new` 提供订单及明细 | HTTP 逐层读 `line-items`、`product-id`，业务数组逐层读 `items`、`productId`。两者均以 PHP 名导出，按 PHP 名查询提交状态 |
| `channelId` 映射 `id`，同级 `id` 映射 `order_id`，HTTP 提交 `{"id":10,"order_id":20}` | 导出 `['channelId' => 10, 'id' => 20]`，用该数组重新构造仍分别得到 `10`、`20`。外部键与其他属性的 PHP 名同名不构成重复映射 |
| `remark` 依次传 `null`、`'  '` | 业务数组分别保留 `null`、两个空格，均已提供。HTTP 前者使用默认备注且未提交，后者经 `trim` 后清空为 `null` 且已提交 |
| `primary` 缺键、业务传 `[]` 或 HTTP 传 `{}` | 三者均得到 `ChannelConfig`，仅缺键时父层未提交。子层提交集合均为空。HTTP 传 `[]` 失败，两种入口显式传 `null` 都失败 |
| 按[DTO 构造](#construction)提供 `primary` 和 `backups` | 得到 `false` 和 `0.25`，子层分别只登记 `enabled`、`weight`。父层按提交过滤后，选中的子对象仍完整导出。根、子对象和每个列表元素各初始化一次 |
| 业务用上例的 `$dto->primary`、`$dto->backups` 再构造父对象 | 父层登记这两个键，子实例逐一用 `===` 比较相同，提交状态不变，子层初始化次数不增加 |
| 同一 `ChannelConfig` 实例同时传入 `primary` 和 `backups[0]` | 两处均为原实例，修改一处对另一处可见。对照组分别传入内容相同的数组，得到两个独立实例 |
| 分别给 `primary`、`backups[0]` 传入 `ChannelConfig` 子类实例 | 两次均抛 `InvalidArgumentException`。另测将声明改为该具体子类后可复用其同类实例。DI 服务接口仍接受实现类 |
| `primary` 或 `backups[0]` 的 `initialize()` 抛出预先创建的 `InvalidArgumentException` | HTTP 的 `onException` 和直接构造的调用方各自收到原异常实例，父对象不执行 `initialize()`。另测子字段类型错误仍按各自入口报告 |
| 直接恢复时，`primary` 的 `initialize()` 内执行 `new PaymentRequest([])`，捕获后原样重抛 | 外层收到同一异常实例，消息为 `PaymentRequest::class . '.amount (field.missing)'`，不带 `primary` 前缀。另测 `TypeError` 同样原样传播 |
| 业务传 `merchantId = '0'` 或将 `roleIds` 加上元素规则 `validate: [new Min(1)]` 后传 `roleIds = ['0']` | 分别得到 `0`、`[0]`，不执行字段或元素规则。HTTP 在对应规则失败。另测 `merchantId = '01'`、`enabled = 'yes'`、`weight = '1e999'`，两种入口均拒绝转换 |
| 直接恢复 `roleIds = ['bad']`、`['1', 'bad']`、`[null]`、`[1 => '7']` | 均抛 `InvalidArgumentException`，消息以 `MerchantConfig::class . '.'` 开头，依次接 `roleIds[0] (type.int)`、`roleIds[1] (type.int)`、`roleIds[0] (field.null)`、`roleIds (type.list)`。前两项的 `getPrevious()` 保留原 `ConversionFailure` 及下标 |
| 直接恢复 `backups = [null]`、`backups = [[], [1]]`，或把 JSON 文本交给 `primary` | 由 `MerchantConfig` 报 `type.object`，分别定位到 `backups[0]`、`backups[1]`、`primary`。不重排、解码或回退默认值 |
| 直接构造和 `validate()` 传 `backups = [['weight' => 1], ['weight' => 'bad']]`，HTTP 提交相同的对象列表 | 直接构造报 `ChannelConfig::class . '.weight (type.float)'`。两个校验入口仍抛 `ParamValidateFail`，路径均为 `backups[1].weight` |
| 将 `primary` 的子类型换成要求提供 `#[Param] public int $id` 的 DTO，再省略 `primary` | 子层缺少 `id` 时构造失败。另测可空且无默认值的 `?string $memo` 和 `?ChannelConfig $secondary`，缺键均已初始化为 `null` 且未提交 |
| 业务恢复带 DI 服务属性的 DTO | 传匹配实例时保留原对象，不查容器。非可空服务缺失或传数组均失败 |
| 全量导出再恢复，或将同一实例直接传给 Service | 重新构造后的字段值相同，各层导出的键均算提供过。直接传实例保留原提交记录 |
| HTTP 绑定后构造，分别测试自动创建和显式提交子对象 | 给父层增加 `Func`，断言它读取 `null` 或对象数据，构造后仍保留原缺失标记。构造器不再执行转换、规则或子 DTO 恢复。另测普通形参只交付最终值 |

### 非 HTTP 业务数组校验验收

除特别说明外，调用[DTO 构造](#construction)的 `MerchantConfig::validate($data)`，数组包含 `'merchantId' => '42'`。每行独立测试，不启动 HTTP 或初始化容器。字段、结构和交付失败均断言 `ParamValidateFail` 的 `getMethodName() === 'validate'`、`getSource() === null`。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 只给 `merchant_id`，再同时给 `merchant_id = 9` 和 `merchantId = '42'` | 前者缺少 `merchantId`，错误路径为 `merchantId`。后者只读取属性名，交付整数 `42`。额外键不导出 |
| [外部键](sources.md#keys) `ImportOrderRequest::validate(['orderType' => '2', 'items' => [['product-id' => 7]]])` | 先在 `reason` 报 `Required`。补入非空 `reason` 后报 `items[0].productId` 缺失，换用 `productId` 后通过。两次错误均不显示外部别名 |
| `remark` 依次给 `null`、`'  '`、`' A '`、`[]` | 依次为默认备注且未提交、`null` 且已提交、`'A'` 且已提交、`input.preHandler` 失败并保留原 `TypeError`。非空值各处理一次 |
| `merchantId = '0'`，`roleIds = ['1', 'bad']` | 先在 `roleIds[1]` 报 `type.int`，本层规则执行 0 次。修正列表后在 `merchantId` 报 `Min`。直接 `new` 可恢复编号 `0` |
| 给 `roleIds` 增加元素规则 `validate: [new Min(1)]`，传 `['1', '0']` | 元素先转整数，`roleIds[1]` 报 `Min`。另测缺键时使用已转换的默认列表，未提交 |
| `primary` 缺键、`[]`、`null`、`[1, 2]` | 前两者均得到默认子对象，父层依次未提交、已提交，子层均无提交键。后两者分别在 `primary` 报不可空和结构错误 |
| `primary = []`、`backups = [[]]`，分别测试结构规则，另测 `backups = []` | `primary` 的 `containerType()` 为 `'object'`，通过 `IsObject`、不通过 `IsList`，普通规则看到 `[]`。前一份列表创建一个默认元素，后一份为空列表。对照 HTTP 的 `{"primary":[]}` 仍为结构错误 |
| 给 `ChannelConfig` 增加 `#[Param(validate: [new Required()])] public string $code;`，`primary` 加 `SkipIfEmpty`，缺键或显式给 `[]` | 自动创建和显式空对象都执行子规则，在 `primary.code` 报 `Required`。父字段的跳过条件只结束本组 |
| `backups = [['weight' => '0.25'], ['weight' => -1]]` | 第二项的 `enabled` 默认真，命中 `WhenFieldIn`，路径为 `backups[1].weight`，规则为 `Min`，消息键为 `rule.Min`。改为 `'enabled' => 'false'` 后通过 |
| 分别向 `primary`、`backups[0]` 传入 `new ChannelConfig()` | 各自在对应路径报结构错误，不调用实例的 `toArray()`。直接 `new MerchantConfig($data)` 仍可复用同类实例 |
| [服务复用](examples.md#service)的 `CONTEXT` 标量和 `DI` 服务 | `'7'` 转整数 `7`，服务保留对象身份。缺少服务或用数组代替实例均失败。另用可空、有默认值的 Context 字段传 `null`，保留显式提交，不从 Context 取值 |
| [多来源示例](sources.md#mixed) `UploadRequest::validate(['title' => '附件', 'file' => $file])` | 调用方提供符合声明的 `UploadFile`，合法 PNG 通过，超出大小限制报 `IsFile`。路径字符串不能代替实例，不调用请求的上传读取方法 |
| `PaymentRequest::validate(['amount' => 0], messages: OrderMessages::EN)`，再将金额改为 `'bad'` | 前者保留显式文案“订单金额必须大于 0”。后者返回 `amount must be an integer`，键为 `type.int`。控制器消息回调、前置方法、`onException` 调用次数均为 0 |
| 沿用[服务复用](examples.md#service)的 `rule.Min` 模板，分别让 `primary.weight`、`backups[0].weight` 为负数，再单独传 `roleIds = ['bad']` | 前两次按 `rule.Min` 替换对应属性路径和下限 `0`。第三次未覆盖 `type.int`，得到“roleIds[0] 必须为整数” |
| 同一进程并发校验相同的非法 `merchantId = 'bad'`，分别传入两种语言的 `type.int` 模板。随后省略 `messages` 或传 `[]` | 前两次各用自己的文案，后两次均为“merchantId 必须为整数”。路径和消息键不变，不受 DTO 定义缓存命中顺序影响 |
| 先失败再成功，记录根和各子对象的 `initialize()` 次数 | 每个新实例只初始化一次，失败时不构造尚未完成绑定的父对象。独立调用不共享提交集合。子对象初始化主动抛出的异常原样传播 |
| DTO 列表第 0 项正常，第 1 项缺少必填子字段，第 2 项合法 | 仅第 0 项调用 `initialize()` 一次。第 1 项失败后停止，不构造父对象，不进入 action，也不回滚第 0 项 |
| POST 的非可空 `settings` 按 `[GET, JSON]` 读取，子字段 `language` 声明 `Required`。依次测试无查询参数且正文 `{}`、正文 `{"settings":{}}`、业务数组 `validate([])` | 三次均在 `settings.language` 失败。第一次 `getSource()` 为 `null`，默认消息按顺序列出 GET、JSON。第二次来源为 JSON。第三次来源为 `null` 且消息无 HTTP 来源 |
