# 字段绑定、类型与异常

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

先决定字段的结构和目标类型，再核对输入处理顺序。业务规则及条件组合见[验证器](validation.md)。

[字段声明](#attributes) · [普通字段与嵌套对象](#objects) · [列表与普通数组](#lists) · [JSON 容器形态](#json) · [标量与 BackedEnum](#conversion) · [字段预处理](#handler) · [输入处理顺序](#order) · [交付保证与错误消息](#errors) · [验收 · 枚举绑定](#enum-cases)

<a id="attributes"></a>
## 字段声明

`#[Param]` 声明一个普通形参或 DTO 映射属性，负责来源、外部键、预处理、字段校验和空值策略。`#[ListItems]` 补充列表结构与元素约束。[XML 字段映射](sources.md#xml)的 XML 标记只指定读取位置。`#[ParamDoc]` 只提供文档信息。附加注解均不增加字段。

[Param](../../src/Attributes/Param.php) · [ListItems](../../src/Attributes/ListItems.php) · [ParamDoc](../../src/Attributes/ParamDoc.php)

运行时只从 `#[Param]` 建立字段，`#[ListItems]` 与 XML 标记缺少 `#[Param]` 时扫描报 `Annotation`。`#[ParamDoc]` 只在生成文档时读取，单独标在辅助属性上不会把它加入映射或文档，也不能补足形参缺少的 `#[Param]`。根 DTO 形参本身没有对应的字段，说明写在其映射属性上。5.x 移除公开的 `ObjectParam`、`Param::type`、`Param::value`、`ignoreAction` 和 `ignorePassArgWhenNotSet`。前置方法的豁免见[接口豁免](controller.md#exemptions)。

### 常用字段声明

| 声明 | 语义 |
| --- | --- |
| `#[Param] int $page = 1` | 普通形参，缺失时使用默认值 |
| `#[Param] public string $name` | 按[类型转换](#conversion)转换字符串，拒绝布尔值 |
| `#[Param(preHandler: 'trim')] string $name` | 命中非 `null` 值时先去除首尾空白，处理器的调用与失败见[字段预处理](#handler) |
| `#[Param] public array $extra` | 普通数组，允许关联数组 |
| `#[Param(key: 'address')] AddressDto $address` 或 `#[Param] public AddressDto $address` | 从 `address` 读取一个嵌套对象 |
| `#[Param] public ?AddressDto $address` | 可空嵌套 DTO |
| `#[Param] #[ListItems] public array $items` | 连续列表 |
| `#[Param] #[ListItems(UserDto::class)] public array $users` | DTO 列表 |
| `#[Param] #[ListItems(type: ParamType::INT)] public array $ids` | 整数列表 |

<a id="objects"></a>
## 普通字段与嵌套对象

HTTP 绑定时，普通形参和根 DTO 的 `#[Param]` 属性按[请求来源](sources.md#defaults)取值，按声明类型转换。两者共用以下交付规则。

1. `FILE` 字段直接接收上传文件实例，仍须满足声明类型和显式校验规则。缺失时不自动创建文件。
2. 其他来源的标量和普通数组按声明类型处理。具体 `BackedEnum` 按[类型转换](#conversion)作为单值转换，不展开子字段，也不在缺键时自动创建。带 `key` 的形参和映射属性声明为具体请求 DTO 时，从字段的外部键读取对象，按[DTO](dto.md#fields)递归绑定。`ListItems::$type` 指定的元素 DTO 逐项绑定。两种情况下子字段均不得显式指定 `from`。
3. 需要框架从外部输入构造对象时，接口（包括 `BackedEnum` 本身）、抽象类、无底层值的枚举、`DateTimeInterface` 及其实现类、没有有效请求字段的普通类均在扫描时抛出 `Annotation`，指出字段路径、目标类及原因。这些场景可先接收标量，再由业务代码映射。

```php
class SettingsDto extends AbstractDto
{
    #[Param]
    public string $language = 'zh-CN';

    #[Param]
    public bool $notification = true;
}

class CreateUserRequest extends AbstractDto
{
    #[Param(validate: [new NotEmpty()])]
    public string $name;

    #[Param]
    #[ParamDoc('用户设置')]
    public SettingsDto $settings;

    #[Param]
    public ?AddressDto $address = null;
}
```

### 自动创建与同级引用

上例只提交 `{"name":"张三"}` 时，`address` 保持 `null`。`settings` 在字段规则通过后按空对象绑定，生成独立的 `SettingsDto`，`language` 为 `'zh-CN'`。如另有 `Required`、`NotEmpty` 等拒绝缺失的约束，先报字段错误。子字段缺少必填值也会导致绑定失败。

下表中的 `settings` 既可为上例的属性，也可为 `#[Param(key: 'settings')] SettingsDto $settings` 形参。两者共用准备、同级引用、校验与交付流程。最后一列只适用于有父 DTO 的情形。

| 输入 | `fieldMissing` | `hasSet` | 同级规则读取的值 | 最终交付 | `FILTER_PROVIDED` |
| --- | --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | `null` | 自动创建 `SettingsDto` | 不含该键 |
| 显式 `null` 或命中 `treatAsNull` | false | false | `null` | 非可空，绑定失败 | 不交付 |
| 提交 `{"language":"en"}` | false | true | 提交的对象数据 | `SettingsDto` 实例 | 包含该键 |

缺键时，若同级的 `remark` 也未设置，`OptionalIfFieldUnset('settings')` 会跳过 `remark` 的规则组。若另一个字段的 `WhenFieldIn` 条件为 `field: 'settings', values: [null], strict: true`，则命中 `then`。构造出来的 DTO 只用于交付，不回写解析值或提交状态。交换字段声明顺序，结果相同。

### 自动创建、必填与非空

以下三列分别给同一个非可空 `settings` 字段配置规则，子字段沿用上例默认值。输入为 JSON 请求正文，其他字段均合法。对象结构在字段规则之前检查，自动创建发生在字段规则通过之后。

| 请求正文 | 无字段规则 | `Required()` | `NotEmpty()` |
| --- | --- | --- | --- |
| `{}` 或错误地提交 `{"notification":false}` | 缺少 `settings`，自动创建，通知仍为 `true` | 失败 | 失败 |
| `{"settings":null}` | 非可空，交付失败 | 失败 | 失败 |
| `{"settings":{}}` | 使用子字段默认值 | 通过 | 失败 |
| `{"settings":[]}` | 结构错误 | 结构错误 | 结构错误 |
| `{"settings":{"notification":false}}` | 关闭通知 | 通过 | 通过 |
| `{"settings":{"unknown":1}}` | 仅有未映射键，使用默认值 | 通过 | 通过 |

`Required` 要求实际提供非 `null` 的对象。`NotEmpty` 检查进入子层前的对象数据，未映射键也计入。若业务要求至少修改一个可写字段，由业务检查[嵌套对象局部更新](dto.md#partial)筛选后的结果。即使本层通过，子字段仍须通过各自的校验。

### 非可空对象与跳过规则

对象、列表和标量共用[规则组](validation.md#groups)的规则组语义。可空和非可空对象均可在最外层声明 `Optional`、`OptionalIf*`、`SkipIf*` 或自定义跳过条件。跳过只结束当前组，不能免除结构检查、自动创建、子字段校验或最终交付。与 `Required*`、`NotEmpty` 的同组互斥仍然生效。

```php
class SavePreferences extends AbstractDto
{
    #[Param(validate: [
        new SkipIfEmpty(),
        new Func([SettingsRules::class, 'check']),
    ])]
    public SettingsDto $settings;
}
```

假设业务的 `SettingsRules::check(ValidateRequest $request): bool` 对以下非空对象返回 `true`。沿用上例的 `SettingsDto`，另测将 `language` 加上 `Required`。

| `settings` 的 JSON 输入 | 父层 `Func` | 原声明的结果 | 子字段增加 `Required` 后 |
| --- | --- | --- | --- |
| 缺键 | 跳过 | 自动创建，未提交 `settings` | `settings.language` 必填失败 |
| `null` | 跳过 | `settings` 不允许 `null` | 同左，不构造子对象 |
| `{}` | 跳过 | 构造对象，已提交 `settings` | `settings.language` 必填失败 |
| `{"language":"en"}` | 执行一次 | 交付语言 `en` | 通过 |
| `[]` | 未进入规则组 | `settings` 结构错误 | 同左 |

单独使用 `Optional()` 不会使非可空字段允许交付 `null`。替换上例的 `SkipIfEmpty()` 为 `Optional()` 时，`{}` 也会执行 `Func`。若改为 `?SettingsDto $settings = null`，缺键和显式 `null` 在规则允许时均交付 `null`，仅在有父 DTO 时由它记录后者已提交。

`WhenIn` 和 `WhenFieldIn` 的分支独立成组，分支中的跳过规则不属于字段最外层。命中后只结束该分支，外层规则与子字段校验继续执行。详见[规则组](validation.md#groups)。

<a id="lists"></a>
## 列表与普通数组

普通 `#[Param] array` 允许关联数组。普通形参和 DTO 属性都可在 `array` 或 `?array` 上附加一次 `#[ListItems]`，其他类型在扫描时抛 `Annotation`。即使不传配置，`#[ListItems]` 也要求非 `null` 值为从下标 0 开始的连续列表。PHP 的 `array` 类型只约束容器，框架按以下声明保证每个元素的最终类型。PHPDoc 仅用于 IDE 提示。

普通形参和根 DTO 的列表来源遵循[方法默认来源](sources.md#defaults)，嵌套列表沿用所属对象的数据。

`Param::$validate` 校验整个列表，可以与任一合法的元素声明组合。`ListItems::$validate` 只校验当前元素。框架不从验证器或 PHPDoc 推断元素类型。下表各项均指 `ListItems` 的构造参数。

`ListItems` 的第一个参数 `type` 统一声明元素类型。可省略，或传入四种 `ParamType` 之一（`STRING`、`INT`、`FLOAT`、`BOOL`）、具体 `BackedEnum` 类名或具体请求 DTO 类名。字符串仅表示类名。`'int'`、无值枚举、接口和不符合[DTO](dto.md#fields)要求的类均在扫描时拒绝。`#[ListItems(OrderItemDto::class)]` 与 `#[ListItems(type: OrderItemDto::class)]` 等价。

| 元素声明 | 处理方式 |
| --- | --- |
| 全部省略 | 只检查列表结构及显式的列表规则 |
| 仅 `validate` | 按下标检查元素，不转换标量，输入容器按[规则对照表](validation.md#rules)提供数组值 |
| `type` 为标量类型或枚举类 | 准备阶段逐项转换非空值，交付时检查元素类型 |
| 上行同时配置 `validate` | 列表规则、同级引用和元素规则共用转换结果。枚举按底层值参与校验 |
| `type` 为请求 DTO 类 | 交付时逐项绑定，元素的字段规则由该 DTO 声明，列表整体仍可用 `Param::$validate` |
| 请求 DTO 元素同时配置非空 `ListItems::$validate` | 扫描时抛 `Annotation`，指出列表字段与冲突配置 |

例如 `#[ListItems(validate: [new Integer()])]` 收到 `["12"]` 时检查字符串格式，通过后仍交付 `["12"]`。加上 `type: ParamType::INT` 后检查并交付 `[12]`。DTO 列表若要限制每项的用户名，应在元素 DTO 的 `username` 属性上声明规则。

**列表默认值。** 可以不声明默认值。声明时按[形参顺序与默认值](controller.md#defaults)在扫描阶段检查，`?array` 可使用 `null`，非 `null` 默认值必须是连续列表。

| 列表声明 | 形参或属性默认值 | 扫描结果 |
| --- | --- | --- |
| `type: ParamType::INT` | `['1', '2']` | 缓存 `[1, 2]`，缺键时直接使用 |
| `type: ParamType::INT` | `['1', 'abc']`、`[1, null]` | 抛 `Annotation`，指出下标 `1` |
| `type: OrderStatus::class`（见[类型转换](#conversion)） | `[OrderStatus::Pending, '1']` | 缓存 `[OrderStatus::Pending, OrderStatus::Paid]`，默认列表的规则仍在绑定时执行 |
| `type: OrderStatus::class` | `[0, 99]` 或 `[0, null]` | 抛 `Annotation`，指出下标 `1` |
| 任意 `ListItems` | `[1 => 10]` | 列表下标不连续或未从 0 开始，抛 `Annotation` |
| `type: ChannelConfig::class` | `[]`，或可空字段的 `null` | 合法，不创建元素 |
| `type: ChannelConfig::class` | `[['enabled' => true]]` 等非空列表 | 抛 `Annotation` |
| 未指定 `type` | `['1', '2']` | 保留元素原值，即使声明了 `validate` 也不在扫描时执行 |

指定元素 DTO 时，非空列表限制只针对形参或属性声明的默认值。需要预置一组对象时，业务可像[DTO 构造](dto.md#construction)一样用 PHP 属性名向构造器传入非空列表。这样父层与元素各自记录实际提供的键。

**HTTP 运行时。** 使用默认值时仍执行适用的列表规则和元素规则。元素规则通过或跳过后仍需检查交付类型。可空的 `?array` 允许整个列表为 `null`，声明了标量类型、枚举或 DTO 类的元素仍不能为 `null`。请求输入不合法时抛出 `ParamValidateFail`，路径保留下标和子字段外部键。

HTTP 和 `Dto::validate()` 在同层转换与字段规则通过后才检查元素能否交付。没有元素规则的标量或枚举列表一次查找首个 `null`，保留下标 `0`，不把 `false`、`0` 或 `''` 当作 `null`。有元素规则时，逐项执行规则并检查当前项能否交付，再进入下一项。直接 `new` 跳过规则，仍按类型检查列表。

```php
class BatchUpdateRequest extends AbstractDto
{
    /** @var UserDto[] */
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(UserDto::class)]
    public array $users;

    /** @var int[] */
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    public array $ids;

    /** @var UserDto[]|null */
    #[Param]
    #[ListItems(UserDto::class)]
    public ?array $reviewers = null;

    #[Param]
    public array $extra = [];
}
```

上例 `reviewers` 缺键或显式为 `null` 时交付 `null`，传入 `[]` 时交付空列表，传入非空列表时逐项校验并构造 `UserDto`。无需为接受 `null` 额外声明 `Optional`。

<a id="distinct"></a>
### 普通形参的批量接口与列表去重

下例可直接写在控制器中。`OrderItemDto` 使用[订单响应示例](document.md#orders)的声明。两个方法都按字段名读取输入，无需为一个列表另建根 DTO。

```php
#[Api]
public function batchDetail(
    #[Param(validate: [new NotEmpty(), new DistinctInArray(errorMsg: '订单编号重复')])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    #[ParamDoc('订单编号', examples: [['1', '2']])]
    array $ids,
): void {
    // GET ?ids[]=1&ids[]=2 时，$ids 为 [1, 2]。
}

#[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
public function quote(
    #[Param(validate: [new NotEmpty()])]
    #[ListItems(OrderItemDto::class)]
    array $items,
): void {
    // {"items":[{"productId":7}]} 时，$items[0]->quantity 为 1。
}
```

将 `DistinctInArray()` 写在 `Param` 上，检查整个数组。上例传入 `?ids[]=1&ids[]=1` 时，两个编号都转换为整数 `1`，校验在 `ids` 失败，消息为“订单编号重复”。异常的 `messageKey` 为 `rule.DistinctInArray`，`ruleParams` 为空数组。

`#[OnRequest]` 普通形参沿用同一规则，可继承本方法的 `paramFrom`，也可以直接声明来源，例如 `#[Param(from: ParamFrom::GET)] #[ListItems(type: ParamType::INT)] array $ids`。各方法独立绑定，列表元素 DTO 只从本项读取字段。方法没有根提交集合，每个元素 DTO 仍独立记录提交状态。

### 元素转换与跳过规则

单独验证 `#[Param] #[ListItems(type: ParamType::INT)] public array $ids;`，不附加业务规则。

| `ids` 输入 | 交付或报错 |
| --- | --- |
| `["1", "2"]` | `[1, 2]`，每一项都是整数 |
| `[1, "abc"]` | 准备列表时在 `ids[1]` 转换失败，当前层的规则尚未执行 |
| `[1, null]` | `null` 不做标量转换，最终在 `ids[1]` 因元素不可空而失败 |
| `[1.25]` | 在 `ids[0]` 报错 |
| `[]` | 交付空列表 |

下面各行中，独立验证器放在 `Param` 的 `validate` 中，`ListItems(…)` 表示该行完整的元素声明。空值策略在字段预处理后、元素转换前匹配一次，业务规则统一读取转换后的值。

| 附加规则 | 原始 `ids` | 验收结果 |
| --- | --- | --- |
| `new DistinctInArray()`，`ListItems(ParamType::INT)` | `[1, "1"]` | 列表规则读到 `[1, 1]`，拒绝重复值 |
| `new DistinctInArray()`，`ListItems(ParamType::STRING)` | `[1, "1"]`、`["001", "1"]` | 前者转换为 `["1", "1"]`，拒绝重复值。后者保留前导零，通过 |
| `new DistinctInArray()`，`ListItems()` | `[1, "1"]` | 未指定元素类型，整数和字符串不同，通过 |
| 无元素规则，`ListItems(ParamType::INT)` | `[null, null]`、`[null, "abc"]` | 分别报 `ids[0]` 的 `field.null`、`ids[1]` 的 `type.int` |
| `MaxLength(2)`，`ListItems(ParamType::INT)` | `[null, 1, 2]` | 整个列表先报 `MaxLength`，尚未检查元素能否交付 |
| `new SkipIfIn([[0]], strict: true)` | `["0"]` | 命中并跳过列表这组规则，仍交付 `[0]` |
| 上行规则和 `ListItems(type: ParamType::INT, validate: [new Min(1)])` | `["0"]` | 仍检查元素，在 `ids[0]` 报错 |
| `ListItems(type: ParamType::INT, validate: [new Integer()])` | `["abc"]` | `ListItems::$type` 转换先失败，路径为 `ids[0]`，不执行 `Integer` |
| `ListItems(type: ParamType::INT, validate: [new Optional()])` | `[null]` | 元素规则跳过，仍不能交付 `null` 元素 |
| `ListItems(type: ParamType::INT, validate: [new Optional(), new Min(1)])` | `[null, 0]` | 先在 `ids[0]` 报 `field.null`，未执行 `ids[1]` 的 `Min` |
| 同上 | `[null, "abc"]` | 第 5 步先在 `ids[1]` 报 `type.int`，尚未执行任何元素规则 |
| 去掉 `ListItems::$type`，只保留 `ListItems(validate: [new Integer()])` | `["abc"]` | 元素不做转换，`Integer` 校验失败，路径仍为 `ids[0]` |

对枚举列表，`DistinctInArray()` 按成员的底层值判重。若两个字符串枚举成员的值分别为 `"001"` 和 `"1"`，它们可以同时出现。同一成员和它的底层值同时提交时，判为重复。

<a id="json"></a>
## JSON 容器形态

首阶段要求按字段映射的 JSON 请求体使用对象，暂缓顶层列表、`root: true` 和 `#[Root]`。批量接口优先采用下面的结构。

```json
{
    "users": [
        {"id": 1},
        {"id": 2}
    ]
}
```

例如普通形参 `#[Param] #[ListItems(UserDto::class)] array $users` 和同名 DTO 列表属性均读取 `users`，将来新增 `batchNo` 等字段时无需改变最外层结构。

按字段读取 JSON 时保留容器类型。`{}` 和 `{"0":"a"}` 是对象，`[]` 和 `["a"]` 是列表。只有实际选择 JSON 来源时才检查根节点。依赖顶层列表的协议可自行读取原文。预处理与匹配见[绑定顺序](#order)。

`RequestInput` 首次读取 JSON 时使用 `json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)`。仅将解码操作产生的 `JsonException` 按参数解析失败处理，正文读取异常原样传播。先保留对象和列表的形态，再按[字段绑定](#order)准备业务值。

超出 PHP 整数范围的 JSON 整数字面量解码为十进制字符串。未配置预处理时，[绑定顺序](#order)按解码后的类型匹配，此时同一串数字加引号和不加引号都会匹配字符串配置。浮点数和指数写法不受该标记保护。订单号等需要保留前导零或原始格式的字段应由客户端传字符串。

| 操作 | 输入正文 | 结果 |
| --- | --- | --- |
| JSON 映射 `int $page = 1` | `{}` | 合法空对象，字段缺失，交付 1 |
| 同一声明 | `{"page":null}` | 字段已提供，未声明空值处理时交付失败 |
| JSON 映射 `string $orderNo` | 分别提交 `{"orderNo":9223372036854775808}`、`{"orderNo":9223372036854775809}` | 分别交付 `'9223372036854775808'`、`'9223372036854775809'`，两者保持不同 |
| JSON 映射 `int $orderNo` | 上述两个正文 | 均超出 PHP 整数范围，抛出 `ParamValidateFail` |
| JSON 映射 `string $orderNo` | `{"orderNo":"000123"}` | 交付 `'000123'` |
| 任意 JSON 字段，包括 `Optional` 字段 | 空字节、仅空白、`{` | 无有效 JSON 文档，抛 `ParamValidateFail`，不补成 `{}` |
| 任意 JSON 字段 | `null`、`false`、`0`、`"text"`、`[]` | 根节点不是对象，抛 `ParamValidateFail`，不进入字段默认值或跳过规则 |
| 只读取 `RAW_POST` | 空字节或 `{` | 分别交付 `''` 或 `'{'`，不触发 JSON 解析 |
| 候选来源为 `[GET, JSON]`，所有字段都已在 GET 命中 | 空字节或非法 JSON | 本次未使用 JSON，不读取或检查正文 |

<a id="conversion"></a>
## 标量与 BackedEnum

`#[Param]` 从 PHP 形参或属性类型确定转换目标。`?T` 与 `T` 对非 `null` 输入使用相同规则。HTTP 普通请求数据与 `SomeDto::validate($data)` 的标量按[绑定顺序](#order)处理原始输入后应用下表。直接从业务数组恢复按[DTO 构造](dto.md#construction)处理缺键和 `null`，其余标量及有类型的列表元素沿用本节转换。枚举按下文的底层类型处理。

**文件字段。** HTTP 从 `FILE` 获取上传文件。`SomeDto::validate($data)` 只按 PHP 属性名读取业务数组，文件由调用方提供。两者均检查上传文件的声明类型和显式规则。

| PHP 类型 | 接受的输入 | 拒绝示例 |
| --- | --- | --- |
| `string` | 字符串原样保留，整数和有限浮点数按 PHP 的字符串转换规则处理 | `true`、`false`、数组、对象、非有限浮点数 |
| `int` | 原生整数，或通过 `FILTER_VALIDATE_INT` 的十进制整数字符串 | `true`、`1.0`、`"1.5"`、超出 PHP 整数范围的字符串 |
| `float` | 有限浮点数、整数、可转换为有限浮点数的十进制字符串，允许科学计数法 | `true`、`""`、`"1,25"`、`"NaN"`、`"INF"`、`"1e999"` |
| `bool` | 原生布尔值、整数 `0` / `1`、字符串 `"0"` / `"1"` / `"true"` / `"false"`，英文大小写不敏感 | `2`、`1.0`、`"yes"`、`"off"`、`" false "`、`""` |

**整数**　普通形参、DTO 字段和整数列表元素均按上表转换。未配置输入处理时，分别用下列字符串验收，失败时消息键为 `type.int`，列表还应保留元素下标。

| 解码后的字符串 | `int` 结果 |
| --- | --- |
| `'0'`、`'+0'`、`'-0'` | 整数 `0` |
| `'1'`、`'+1'`、`' 1 '` | 整数 `1` |
| `'01'`、`'00'` | 转换失败。需要保留前导零的编号用 `string` 接收 |
| `'1.0'`、`'1e2'` | 转换失败 |

**字符串**　普通形参、DTO 字段和 `ListItems(type: ParamType::STRING)` 的列表元素遵循同一规则。JSON 布尔值不能隐式转换为 `'1'` 或 `''`。例如[插入与更新](dto.md#write)的 `remark` 收到 `""` 时清空，收到 `false` 时校验失败。字符串 `"false"` 仍是原文。预处理和匹配顺序见[绑定顺序](#order)。有限浮点数转字符串受 PHP 的 `precision` 设置影响，字符串枚举也沿用这条规则。要求原始输入必须为字符串时，可在业务 `preHandler` 上声明 `string` 形参并原样返回。

**浮点数**　原生 `float` 通过 `is_finite()` 后保留原值，避免转成字符串再解析造成精度损失。整数转换为 `float`。字符串使用 `FILTER_VALIDATE_FLOAT`，结果必须严格不等于 `false` 且有限，确保 `"0"` 和 `"0.0"` 都交付 `0.0`。`"1.25e-3"` 交付 `0.00125`。需要十进制精确值的字段可用字符串配合业务校验，或使用最小单位的整数。

**布尔值**　对字符串做大小写归一化后按类型严格匹配。`false`、`0`、`"0"`、`"FALSE"` 交付 `false`，`true`、`1`、`"1"`、`"TRUE"` 交付 `true`。禁止直接用 `(bool)` 转换输入，也不将不认识的值当成 `false`。`false` 和 `0` 均算已传入。

`IsBool()` 对收到的解析值采用相同的接受范围，校验通过后保持原值。例如输入 `"FALSE"`，`bool` 字段交付 `false`，声明 `IsBool()` 的 `string` 字段仍交付 `'FALSE'`。仅设置 `ListItems(validate: [new IsBool()])` 的列表也保留原元素类型。

例如 `#[Param] #[ListItems(ParamType::BOOL)] array $flags` 收到 `["false", 1, "TRUE"]` 时交付 `[false, true, true]`。换成 `["false", "yes"]` 时在 `flags[1]` 报 `type.bool`。响应列表用 `#[ResponseField(items: ResponseType::BOOL)]` 描述。

```php
class UpdateMetricsRequest extends AbstractDto
{
    #[Param(validate: [new Min(0)])]
    public float $weight;

    #[Param]
    public bool $enabled = true;
}
```

表单 `weight=0.25&enabled=false` 和 JSON `{"weight":0.25,"enabled":false}` 交付相同的 `float(0.25)` 与 `bool(false)`。省略 `enabled` 使用默认值 `true`。显式传入 `"abc"` 触发字段错误。

**非 `null` 值转换失败立即停止当前操作。** 适用于标量和枚举的单值及列表元素。直接构造的错误见[DTO 构造](dto.md#construction)。HTTP 绑定和业务数组校验失败时抛出带字段路径的 `ParamValidateFail`，不把失败的原值传给规则、同级引用或 `Func`。例如 JSON 数字 `1e999` 可能被解码为 `INF`，转换到 `float` 时立即失败。直接提供的浮点值也须有限。非法默认值按[形参顺序与默认值](controller.md#defaults)在扫描时拒绝。

**可空类型、默认值和跳过规则各自独立。** `?string` 允许交付 `null`，`= null` 在缺键时提供默认值，`Optional()` 仅在解析值严格为 `null` 时跳过本组。框架不从类型或默认值推导 `Optional`。只有 `Optional` 而没有其他规则可跳过时，可以省略它。`?string $name = null` 仅声明 `MinLength(3)` 时，缺键仍会校验失败。加上 `Optional()` 才会跳过长度检查。两种写法都按[绑定顺序](#order)区分缺键和显式清空。

优先用 PHP 类型约束交付值。`int $page = 1` 只需 `Min(1)` 限制下界。`Integer`、`IsFloat`、`IsNumeric`、`IsBool` 和 `AllDigital` 可用于检查其他交付类型的格式，例如 `string` 配合 `AllDigital()` 保留编号 `'0012'` 的前导零。`string` 配合 `Integer()` 可验证整数字符串并保留字符串类型。框架不自动增删验证器，也不借用验证器消息报告转换错误。

### 原生 BackedEnum

普通形参（含 `#[OnRequest]`）和 DTO 属性直接声明具体的 `int` 或 `string` 枚举。列表用 `ListItems(type: OrderStatus::class)`。下例中订单可以退款，批量筛选只允许待支付和已支付两种状态。

```php
enum OrderStatus: int
{
    case Pending = 0;
    case Paid = 1;
    case Refund = 2;
}

enum PayChannel: string
{
    case Alipay = 'alipay';
    case Wechat = 'wechat';
}

class OrderSearch extends AbstractDto
{
    /** @var OrderStatus[] */
    #[Param(validate: [new MinLength(1), new DistinctInArray()])]
    #[ListItems(OrderStatus::class, validate: [
        new InArray([OrderStatus::Pending->value, OrderStatus::Paid->value]),
    ])]
    public array $statuses = [OrderStatus::Pending];
}

$query = OrderSearch::validate(['statuses' => ['0', '1']]);
$query->statuses;  // [OrderStatus::Pending, OrderStatus::Paid]
$query->toArray(); // ['statuses' => [0, 1]]
```

以下方法放在同一个控制器中。`channelAllowed` 和 `findOrders` 由业务实现。

```php
#[OnRequest]
protected function checkChannel(
    #[Param(key: 'x-channel', from: ParamFrom::HEADER)] PayChannel $channel,
): bool {
    return $this->channelAllowed($channel);
}

#[Api(allowMethod: HttpMethod::GET)]
public function search(
    #[Param] OrderStatus $status = OrderStatus::Pending,
): void {
    $this->findOrders($status);
}
```

- 普通输入先按[绑定顺序](#order)预处理、匹配空值并选取默认值。对仍需转换的非 `null` 值，已有目标成员直接使用，其他输入按本节的 `int` 或 `string` 规则转换，再调用目标类的 `tryFrom()`。其他枚举的成员直接报 `type.enum`，不取底层值重新匹配。底层转换失败报 `type.int` 或 `type.string`，没有对应成员报 `type.enum`。两者都在当前层规则执行前终止。
- 只匹配底层值。框架不尝试成员名、大小写变体、转换接口或未知值回退。字符串枚举允许 `''` 成为合法成员，除非预处理或空值策略先改变了输入。类型转换没有单独的 `strict` 开关。
- 当前字段、同级引用、列表规则、元素规则和 `Func` 统一读取底层值或底层值列表。比较参数由声明者提供底层值，见[规则对照表](validation.md#rules)。可空性、提交状态、默认值和跳过范围遵循[字段绑定](#order)。通过校验后，形参和属性得到枚举成员。
- `new OrderSearch(['statuses' => [2]])` 可恢复 `[OrderStatus::Refund]`，直接构造不执行接口的 `InArray`。同样数据交给 `validate()` 时在 `statuses[0]` 触发 `rule.InArray`。两种入口都拒绝 `statuses` 中的 `99`，具体异常见[枚举绑定验收](#enum-cases)。

<a id="handler"></a>
## 字段预处理

每个 `Param` 字段可指定一个 `preHandler`，默认 `null` 表示不处理。扫描时接受下列可调用形式，其他形式抛 `Annotation`。只检查声明形式和可调用性，不执行处理器或推断参数与返回类型。需要串联多个操作时，在一个业务函数中组合。

- 字符串须为已存在的函数名，如 `'trim'`。不接受 `'Class::method'` 字符串。
- `[类名::class, '方法名']` 须指向真实存在的公开、静态、非抽象方法。抽象类中已实现的公开静态方法可以使用。仅靠 `__callStatic` 响应的方法名无效，不能只用 `is_callable()` 判断。
- 可调用对象，例如 `new CountingTrim()`，或绑定到实例的公开方法，例如 `[new NameNormalizer(), 'normalize']`。实例由声明提供，框架不从容器解析，也不检查它是否持有状态。对象复用范围见[声明检查](scanning.md#discovery)。

绑定时遵循以下约定。

- 支持 action 和 `#[OnRequest]` 的普通形参、根 DTO 和子 DTO 的映射属性，包括数组、嵌套对象和列表。`RAW_POST`、`FILE` 禁止配置，扫描时拒绝。
- 每次绑定一个字段时最多调用一次，唯一实参为来源命中的非 `null` 值，严格调用，不预先强转或按函数名猜测参数类型。[XML 字段映射](sources.md#xml)的 XML 映射和[JSON 容器形态](#json)的 JSON 解码均以 `stdClass` 传入对象、以连续 PHP 数组传入列表。整份列表只调用一次，`ListItems::$validate` 不触发预处理。对象列表中每个 DTO 的子字段仍按各自声明处理。
- 回调只处理本字段，以返回值提供处理结果。为保证两个方法读取同一 JSON 或 XML 字段时都从原值开始，开发者应避免原地修改共享来源对象或按引用写回。处理器不接收控制器、请求或同级字段。
- 处理器返回的 `null`、`false`、`0`、空串、空数组均为有效处理结果，随后按[绑定顺序](#order)匹配和转换。返回值本身没有“失败”或“跳过校验”的含义。业务要拒绝非法输入时可抛出异常。

`trim` 适用于字符串输入。[类型转换](#conversion)允许把 JSON 整数转换为字符串，但预处理在转换之前执行。直接把整数交给 `trim` 会在 `input.preHandler` 阶段失败，见[绑定顺序](#order)的 `EditNote`。

### 第三方支付状态映射

支付平台提交字符串，业务使用[类型转换](#conversion)的整数枚举。处理器可直接返回目标成员。

```php
final class PaymentHandler
{
    public static function status(string $value): OrderStatus
    {
        return match ($value) {
            'SUCCESS' => OrderStatus::Paid,
            'WAITING' => OrderStatus::Pending,
        };
    }
}

class ChannelNotice extends AbstractDto
{
    #[Param(preHandler: [PaymentHandler::class, 'status'])]
    #[ParamDoc('支付状态，SUCCESS 已支付，WAITING 待支付', examples: ['SUCCESS', 'WAITING'])]
    public OrderStatus $status;
}

$notice = ChannelNotice::validate(['status' => 'SUCCESS']);
$notice->status;    // OrderStatus::Paid
$notice->toArray(); // ['status' => 1]
```

同一字段从 JSON 读取时，`"SUCCESS"` 原样传给处理器，规则读取整数 `1`。输入整数 `1` 时，处理器的 `string` 形参在严格调用下拒绝该值。输入 `"UNKNOWN"` 时没有对应分支。两种失败均在 `status` 报 `input.preHandler`，原因为 `TypeError` 和 `UnhandledMatchError`。直接 `new ChannelNotice(['status' => 1])` 恢复成员，不执行处理器。

### 表单查询与列表

业务可以按场景定义预处理方法。下例中，订单查询允许用户清空筛选框，批量操作则要求每个编号都有效。两者共用拆分逻辑，保留空元素和 `'0'`，让元素校验指出具体位置。

<details>
<summary>查看代码 · 表单关键字、编号列表和权限的处理器</summary>

```php
final class InputHandler
{
    public static function trimIfString(mixed $value): mixed
    {
        return is_string($value) ? trim($value) : $value;
    }

    public static function ids(string|array $value): array
    {
        return is_array($value) ? $value : explode(',', $value);
    }

    public static function optionalIds(string|array $value): ?array
    {
        return $value === '' ? null : self::ids($value);
    }

    public static function permissions(string $value): \stdClass
    {
        return json_decode($value, false, flags: JSON_THROW_ON_ERROR);
    }
}

class OrderFilter extends AbstractDto
{
    #[Param(preHandler: [InputHandler::class, 'trimIfString'], treatAsMissing: [null, ''])]
    public ?string $orderNo = null;

    #[Param(preHandler: [InputHandler::class, 'optionalIds'], treatAsMissing: [null])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    public ?array $ids = null;
}

class BatchIds extends AbstractDto
{
    #[Param(preHandler: [InputHandler::class, 'ids'])]
    #[ListItems(type: ParamType::INT, validate: [new Min(1)])]
    #[ParamDoc('批量编号', examples: ['逗号分隔' => '1,2', '数组' => ['1', '2']])]
    public array $ids;
}
```

</details>

```php
$filter = OrderFilter::validate(['orderNo' => 123, 'ids' => '']);
$filter->toArray(AbstractDto::FILTER_PROVIDED); // ['orderNo' => '123']

$filter = OrderFilter::validate(['orderNo' => '  ', 'ids' => '1,2']);
$filter->toArray(AbstractDto::FILTER_PROVIDED); // ['ids' => [1, 2]]
```

查询时，`ids=` 等同于未传。显式提供空数组 `[]` 仍是已提交的空列表。`ids[]=` 表示 `['']`，第一个元素无法转成整数。批量操作使用 `BatchIds`，空串也会拆成 `['']`，详见[来源验收](sources.md#cases)。

```php
class FileSearch extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: [ParamFrom::POST, ParamFrom::GET])]
    public function search(
        #[Param(
            preHandler: 'trim',
            treatAsMissing: [''],
            validate: [new Optional(), new MinLength(2)],
        )]
        ?string $keyword = null,
    ): void {
        $this->findFiles($keyword);
    }
}
```

`findFiles` 由业务实现。表单 `keyword=++` 解码为两个空格，裁剪后当作缺键，即使查询串含 `keyword=abc` 也交付 `null`。表单输入 `" a "` 时 `MinLength` 失败。输入数组使 `trim` 抛出 `TypeError`，本层 `Optional` 尚未执行。权限解析的验收见[来源验收](sources.md#cases)。

<a id="order"></a>
## 输入处理顺序

HTTP 绑定的普通形参、根 DTO 和各嵌套层使用同一流程。`SomeDto::validate($data)` 在第 1 步按[DTO 构造](dto.md#construction)从业务数组取值，第 2～7 步共用以下顺序。直接 `new` 不进入规则流程。`treatAsMissing` 和 `treatAsNull` 默认为空数组，按 `in_array($value, $values, true)` 严格匹配。两组配置含严格相同的值时扫描抛出 `Annotation`，指出字段与冲突值。

1. **读取字段。** HTTP 普通形参和根 DTO 按当前方法的[来源优先级](sources.md#priority)取值。子 DTO 和列表中的 DTO 只在当前对象内查找外部键，缺键时不回到请求顶层查找。业务数组校验在各层只查 PHP 属性名。只在需要对应来源时解析正文。[JSON 容器形态](#json)的 JSON 错误、[XML 字段映射](sources.md#xml)的 XML 解析或映射失败和上传错误立即抛出 `ParamValidateFail`，不能回退到其他来源，也不能用 `Optional` 跳过。
2. **预处理。** 缺键和显式 `null` 跳过处理器。其他值（含 `''`、`0`、`false`、数组和对象）若声明 `preHandler` 则调用一次，以返回值继续。未声明时原样继续。无论结果如何都不再查下一来源。
3. **只匹配一次。** 缺键不匹配。显式 `null` 和处理器返回的 `null` 在这里同样匹配。先检查 `treatAsMissing`，命中即视为缺键。否则检查 `treatAsNull`，命中则保留键并改为 `null`。这一步产生的 `null` 不再匹配 `treatAsMissing`。匹配使用处理后的实际值，按类型严格比较。目标枚举实例也先经过已声明的处理器和输入匹配，此时不自动取 `->value`。
4. **确定提交状态并补默认值。** 保留有效缺失标记 `fieldMissing`，DTO 构造时据此登记本层提交键。缺失时直接取[形参顺序与默认值](controller.md#defaults)缓存的默认值，无默认值取 `null`。不对默认值执行预处理、空值匹配或重复转换。形参即使缺失也保留参数位置。
5. **准备本层的值。** 缺键后仍无值或值为 `null` 时，保留 `fieldMissing` 并以 `null` 参加规则判断。已准备好的默认值不再转换。其余非 `null` 输入按[类型转换](#conversion)转换标量和枚举，或检查当前字段的容器形态。列表先确认结构，只有标量和枚举列表在这一步按原下标转换非 `null` 元素。每个值只转换一次。转换或结构错误立即抛出 `ParamValidateFail`，`ruleClass` 为 `null`。元素转换失败保留原下标，包括 `0`，例如 `ids[0]` 报 `type.int`。
6. **执行当前层规则。** 本层全部字段准备成功后，按本层字段顺序执行各字段的规则组。列表级规则及引用该列表的条件共用第 5 步的结果。枚举字段按底层值参加判断，枚举列表按底层值列表参加判断，默认值与显式输入相同。嵌套对象和 DTO 列表此时尚未构造。JSON 与 XML 映射的对象和列表的普通业务校验均使用 PHP 数组。读取时才按需生成数组，不提前绑定子字段。容器形态判断遵循[规则对照表](validation.md#rules)。
7. **递归绑定并交付。** 按本层字段顺序交付，检查可空性并递归绑定子 DTO。列表按下标顺序逐项处理，当前项成功后才处理下一项。标量、枚举及未指定类型的元素先执行声明的 `ListItems::$validate`，通过或跳过后检查元素交付类型。DTO 列表元素在此时检查对象形态并递归绑定该元素的全部字段。首个失败立即停止，不回写同级解析值。所有字段均可交付后，创建当前 DTO 或按位置传递形参。

步骤 1～5 按本层字段顺序逐个完成（普通形参按签名，DTO 按[DTO 继承](dto.md#inheritance)），列表元素按原顺序准备。首个失败终止绑定。已执行的预处理不重试，后续字段不再准备，本层任何跳过条件、普通规则、分支和 `Func` 都尚未执行。步骤 7 到达子 DTO 时才在该层重复流程，不提前读取后续方法。XML 在第 1 步提取当前字段所需的节点结构，见[XML 字段映射](sources.md#xml)。该步骤不执行子 DTO 绑定。

例如 `int $amount` 声明 `Min(10)`，后面的 `int $page` 没有规则。收到 `{"amount":1,"page":"abc"}` 时先报告 `page` 类型错误。改为 `{"amount":1,"page":2}` 后，才报告 `amount` 的 `Min` 失败。

### 空值策略只匹配一次

下面展示普通标量字段的第 3～5 步。`$fieldMissing` 初始表示来源缺键，`$value` 是第 2 步的结果，缺键时为 `null`。两组匹配值来自当前字段定义。`prepare()` 统一处理补值和本层类型准备。上传文件与容器形态的处理见[绑定器设计](../../design.md#binding)。

```php
if (!$fieldMissing) {
    if (in_array($value, $treatAsMissing, true)) {
        $fieldMissing = true;
    } elseif (in_array($value, $treatAsNull, true)) {
        $value = null;
    }
}

$preparedValue = $field->prepare($value, $fieldMissing);
```

每个字段独立执行上述步骤。DTO 只登记 `!$fieldMissing` 的键。命中 `treatAsNull` 时保留提交记录，命中 `treatAsMissing` 时原值被丢弃，即使补入非空默认值也不登记。普通标量直接复用准备值。枚举和容器如何准备规则读取的值见[绑定器设计](../../design.md#binding)。

### 显式 null、处理结果与默认值

```php
class EditNote extends AbstractDto
{
    #[Param(
        preHandler: 'trim',
        treatAsMissing: [null],
        treatAsNull: [''],
    )]
    public ?string $remark = '默认备注';
}
```

| JSON 输入 | `trim` 调用次数 | 属性或失败 | `FILTER_PROVIDED` |
| --- | --- | --- | --- |
| `{}` | 0 | `'默认备注'` | `[]` |
| `{"remark":null}` | 0 | 命中 `treatAsMissing`，补默认值 | `[]` |
| `{"remark":""}` 或 `{"remark":"   "}` | 1 | 命中 `treatAsNull`，不再匹配 | `['remark' => null]` |
| `{"remark":" 0 "}` | 1 | `'0'` | `['remark' => '0']` |
| `{"remark":" new "}` | 1 | `'new'` | `['remark' => 'new']` |
| `{"remark":[]}`、`{"remark":0}` 或 `{"remark":false}` | 1 | 严格调用 `trim` 抛 `TypeError`，消息键为 `input.preHandler` | 不交付 |

若改用自定义函数把 `'none'` 转成 `null`，上例会忽略该键。去掉 `treatAsMissing: [null]` 后，相同返回值导出 `['remark' => null]`。若需要对原始 `null` 和字符串标记执行不同操作，处理器应返回可区分的值。例如保留 `'none'` 并将它列入 `treatAsNull`。同理，需要“原始 `null` 忽略、空白清空”时可用 `trim` 保留空串，再由 `treatAsNull: ['']` 清空。若处理器提前把空白转成 `null`，两种输入都会命中 `treatAsMissing: [null]`。

<a id="values"></a>
### 同一输入在各阶段的值

`FieldValue` 只记录本次绑定状态。`preparedValue` 在准备结束时确定，`validationValue()` 对内提供规则和同级引用读取的值。[验证上下文](validation.md#extensions)调用 `isEmpty()` 和 `length()` 时只读取容器顶层，`value()` 仍按需返回完整校验值。标量转换、枚举匹配和当前层结构检查仍在第 5 步完成。`bindFields` 仅在 `deliverField` 成功后写入一次 `deliveredValue`。DTO 构造器读取交付值和缺失标记后不保留字段状态。普通形参只取交付值。

| 字段及输入 | `preparedValue` | `validationValue()`（读取时） | `deliveredValue`（交付通过后） |
| --- | --- | --- | --- |
| `int` 收到 `'1'` | `1` | `1` | `1` |
| `OrderStatus` 收到 `'1'` | `OrderStatus::Paid` | `1` | 同一成员 |
| 状态列表收到 `['0', 1]` | `[OrderStatus::Pending, OrderStatus::Paid]` | `[0, 1]` | 准备好的成员列表 |
| 普通 `array` 收到 JSON `{}` | 空 `stdClass` | `[]` | `[]` |
| 普通 `array` 收到 JSON `[]` | `[]` | `[]` | `[]` |
| `SettingsDto` 收到 JSON `{"language":"en"}` | 保留形态的对象 | `['language' => 'en']` | 绑定后的 `SettingsDto` |
| 缺键且自动创建的 `SettingsDto` | `null` | `null` | 以空输入绑定的独立实例 |
| 可空字段显式提交 `null`，无输入策略 | `null` | `null` | `null` |
| `FILE` 收到上传文件 | `UploadFile` 实例 | 同一实例 | 同一实例 |

枚举列表只做判空、计数或逐项校验时，无需构造完整的底层值列表。元素规则直接读取当前成员的底层值。列表规则或同级规则首次通过 `value()` 读取整列时才生成数组，本次绑定内复用。例如同级字段通过 `EqualToField('statuses')` 与上表状态列表严格比较时，`[0, 1]` 通过，`['0', '1']` 失败。`toArray()` 按 DTO 当前属性导出底层值。

### 预处理异常的边界

只捕获调用处理器时抛出的异常。`Swoole\Coroutine\CanceledException`、`Swoole\Coroutine\TimeoutException`、`Swoole\ExitException` 原样传播。其他 `Throwable`（包括参数类型错误、返回类型错误和函数体抛出的异常）统一包装为 `ParamValidateFail`。保留[绑定错误](#errors)定义的方法、来源和字段路径，`messageKey` 为 `input.preHandler`，`ruleClass` 为 `null`，`getPrevious()` 返回原异常。默认消息不拼入原异常文本。

`input.preHandler` 只标识失败阶段。建议用处理器做输入规范化、解码和转换。若处理器调用外部服务，服务异常也会被包装。业务在 `onException()` 中可根据原异常记录故障并决定响应，组件不指定 HTTP 状态码。

处理器正常返回后，按实际失败阶段定位。例如处理器为 `int $id` 返回 `'abc'` 时，消息键是 `type.int`。外层正文解码失败是 `parse.json`，表单字段内自行解码抛出的 `JsonException` 才属于 `input.preHandler`。来源读取、校验回调和 `initialize()` 自身抛出的异常仍按[失败边界](../../RFC.md#boundary)传播。

### 容器检查与错误顺序

经预处理和空值匹配后，第 5 步按[规则对照表](validation.md#rules)检查当前层非 `null` 输入的容器形态。普通数组只要求是数组，允许 JSON 对象和列表。嵌套 DTO 要求对象，`ListItems` 要求列表，不重排下标。下表为 HTTP 输入，业务数组校验对空数组的处理见[规则对照表](validation.md#rules)。

| 声明与输入 | 首个结果 |
| --- | --- |
| 普通形参或 DTO 的 `#[Param] array $ids` 收到 `"123"` | 准备阶段失败。当前层所有 `Func`、跳过条件和同级比较的调用次数均为 0 |
| 普通 `array $ids` 收到 JSON `{}`，显式声明 `IsList` | 准备成功，业务校验失败，`ruleClass` 为 `IsList::class` |
| `#[Param(validate: [new NotEmpty()])] #[ListItems]`，输入 `{}` 或 `{"0":"bad"}` | 在列表字段报告结构错误，不转换元素，不执行 `NotEmpty` |
| 同一字段输入 `[]` | 列表形态合法，`ruleClass` 为 `NotEmpty::class` |
| `#[Param(key: 'settings')] SettingsDto $settings` 收到 `[]` 或字符串 | 在 `settings` 报结构错误。若声明 `treatAsNull: [[]]` 且收到空列表，则先按显式 `null` 处理 |
| `#[Param(key: 'settings')] SettingsDto $settings` 收到 `{}` 或缺键 | 本层规则通过后才进入子字段。缺键时自动创建，提交空对象时 `fieldMissing` 为 `false`，仅父 DTO 登记 `settings` |
| `#[Param(key: 'settings', validate: [new Required()])] ?SettingsDto $settings` 显式提交 `null` | 保留 `null` 参加校验，报告 `Required` 失败 |
| `#[Param] #[ListItems(UserDto::class)] array $users` 收到 `[123]` | 本层列表合法，列表规则通过后在 `users[0]` 报元素结构错误 |

[批量订单验收](../../tests/Binding/HttpTest.php)使用同一个 `OrderBatch` 检查两个入口。HTTP 方法默认读 JSON，`tenant` 显式读 GET 的 `tenant_id`，`rows` 映射 `orders`，商品的 `productId` 映射 `id`。

| 输入 | 结果 |
| --- | --- |
| 查询串 `tenant_id=7`，JSON 顶层 `tenant_id` 为 `99`，首笔订单商品的 `id` 为 `"8"` | `tenant` 为 `7`，`rows[0].products[0].productId` 为整数 `8` |
| 两笔订单的 `config` 分别为 `{}` 和 `{"0":"x"}`。第一笔传 `"amount":{}`，第二笔缺键 | 两个 `config` 均通过对象检查。只有第一笔的 `hasProvided('amount')` 为 `true`。第二笔自动创建的 `amount.value` 取默认值 `'0'`，不读取顶层 `value` |
| 第二笔订单传 `"amount":[]` | 报 `type.object`，来源为 `JSON`，路径为 `orders[1].amount` |
| `OrderBatch::validate()` 传入 `tenant`、`rows`，商品按 `productId` 提供编号 | 各层按 PHP 属性名取值，执行相同的转换和校验。缺失的 `amount` 自动创建，保留未提交状态 |

### 提交状态与跳过规则

`hasSet` 表示字段有效提供且解析值非 `null`，按第 5 步的结果计算。补入默认值和自动创建对象都不会让缺失字段变为已设置。

| 输入处理结果 | `fieldMissing` | `hasSet` | 应用声明的默认值 | `hasProvided()` 为真且 `FILTER_PROVIDED` 选中 |
| --- | --- | --- | --- | --- |
| 缺键或命中 `treatAsMissing` | true | false | 是 | 否 |
| 显式 `null` 未被忽略，或命中 `treatAsNull` | false | false | 否 | 是 |
| 其他已提交值，包括 `0`、`false`、`''`、`[]` | false | true | 否 | 是 |

表中导出结果以校验通过且可交付为前提。默认值不能代替 `Required` 所要求的提交。各验证器对默认值的判断见[规则组](validation.md#groups)。

**跳过只结束当前业务规则组。** 跳过不会修改值、提交状态或导出集合，也不会免除结构绑定和类型检查。对象或列表的值只要不为 `null`，即使是 `{}` 或 `[]`，也要检查容器结构并按声明处理子字段或元素。可空字段的值为 `null` 时按[绑定错误](#errors)交付。

例如 HTTP 的 `?SettingsDto $settings` 收到空列表 `[]` 时，在执行 `SkipIfEmpty` 之前就会因结构错误失败。若业务要求清空，声明 `treatAsNull: [[]]`，导出带键的 `null`。若要求忽略，声明 `treatAsMissing: [[]]`，导出时排除该键。JSON 输入匹配须区分空列表 `[]` 与空对象 `{}`，上述配置不匹配 `{}`。

输入匹配与业务比较发生在不同阶段。例如 `#[Param] public array $extra;` 未配置原始值处理时，JSON `{}` 与 `[]` 的解析值均为 PHP 空数组，`WhenIn([[]], then: [new IsList()], strict: true)` 对二者都选中 `then`，其中只有 `[]` 能通过 `IsList()`。若配置 `treatAsMissing: [[]]`，只有 JSON `[]` 会在第 3 步被视为缺键。

### 更新字段的常用配置

下表假设字段可空、默认值为 `null`，没有预处理，且输入能通过后续转换与校验。用 `FILTER_PROVIDED` 导出时，缺键一律不更新。“忽略”表示不导出该键，“清空”表示导出带键的 `null`。有 `preHandler` 时按其返回值匹配。

| 业务需求 | `#[Param]` 的输入配置或校验 |
| --- | --- |
| 允许直接提交 `null` 清空，字符串字段保留空串 | `#[Param]` |
| 忽略 `null`，字符串字段保留空串 | `treatAsMissing: [null]` |
| 密码留空不改，有值时校验长度 | `treatAsMissing: [null, '']`，配合 `Optional` 和 `Length(32)` |
| `null` 和空串都清空 | `treatAsNull: ['']` |
| `null` 忽略，空串清空 | `treatAsMissing: [null], treatAsNull: ['']` |
| 空串忽略，`null` 清空 | `treatAsMissing: ['']` |
| 原始整数 `0` 或表单字符串 `'0'` 不改 | `treatAsMissing: [0, '0']` |
| 原始整数 `0` 或字符串 `'0'` 清空 | 可空字段声明 `treatAsNull: [0, '0']` |
| 频率限制为零表示不限，其余值至少为 10 | 保留 `0`，在整型转换后按下例校验 |

`Optional` 只让解析值为 `null` 的字段跳过本组校验，不改变提交记录。密码示例中的 `treatAsMissing` 负责排除更新键，`Optional` 负责跳过长度检查。同一 DTO 内不同配置的组合效果见[更新验收](dto.md#updates)。

```php
class LimitRequest extends AbstractDto
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [
            new Optional(),
            new SkipIfIn([0], strict: true),
            new Min(10),
        ],
    )]
    public ?int $queryLimit = null;
}
```

未配置 `preHandler` 时，`0`、`'0'`、`0.0` 和 `false` 是不同的原始值。`[0, '0']` 也不会匹配 `'+0'`、`'-0'` 或 `' 0 '`，即使它们随后可转换成整数 `0`。上例按转换后的整数判断，表单 `'0'` 和 JSON `0` 均导出 `['queryLimit' => 0]`，`5` 校验失败。不要用宽松比较或 `empty()` 合并这些输入。

<a id="errors"></a>
## 交付保证与错误消息

调用方法前，每个形参都必须有值，所有层级的 DTO 映射属性都必须已初始化。未映射属性由业务管理。下表均为 `#[Param]` 形参或映射属性（嵌套 DTO 形参显式指定 `key`），假设没有额外业务规则。根 DTO 自身不对应输入键。普通数组和列表共用缺键与可空规则，列表另须满足[列表与普通数组](#lists)的结构和元素约束。

| 字段声明 | 缺键 | 显式 `null` |
| --- | --- | --- |
| `string $name` 或 `array $items` | 参数异常 | 参数异常 |
| `?string $name` 或 `?array $items` | `null` | `null` |
| `string $name = 'abc'` 或 `array $items = []` | 声明的默认值 | 参数异常 |
| `?string $name = 'abc'` 或 `?array $items = []` | 声明的默认值 | `null` |
| `#[Param(key: 'settings')] SettingsDto $settings` | 按[嵌套对象](#objects)自动创建，子字段仍须合法 | 参数异常 |
| `#[Param(key: 'settings')] ?SettingsDto $settings` | `null` | `null` |

[绑定顺序](#order)准备成功后，先执行字段规则，再检查最终交付要求。可空对象或列表的值为 `null` 且字段规则允许时直接交付，无需展开。非可空声明不会隐式增加 `Required`。显式 `Required` 仍可拒绝有默认值或能自动创建的缺失字段。

`#[Param] ?string $name` 即使未声明 PHP 默认值，缺键时也显式传入 `null`。`#[Param(validate: [new Optional()])] string $name` 即使跳过本组校验，缺键时仍无合法交付值。

**统一绑定异常。** 所有参数来源共用同一条失败路径。缺键后无法交付、类型或结构不符、显式校验失败，均抛出 `ParamValidateFail`。HTTP 绑定失败不调用当前方法，按[外部键](sources.md#keys)标明方法、来源、外部字段路径和失败原因。读取来源或调用业务代码本身抛出的异常按[失败边界](../../RFC.md#boundary)原样传播。HTTP 状态码由业务决定。

只在发生类型转换或结构检查的具体步骤报告该步骤的错误。不得在整段递归绑定或 DTO 构造外统一捕获 `InvalidArgumentException` 或 `TypeError`。例如子 DTO 的 `initialize()` 抛出 `InvalidArgumentException`，三个入口都传播原异常。`preHandler` 的异常仍按[绑定顺序](#order)单独处理。

### 错误定位与消息

捕获 `EasySwoole\HttpAnnotation\Exception\ParamValidateFail` 后，用只读属性定位错误，用 `formatMessage()` 生成给调用方的提示。HTTP 和 `SomeDto::validate($data)` 使用同一个异常类。

| 公开只读属性 | 含义 |
| --- | --- |
| `string $methodName` | 前置方法或 action 的最终声明名，保留大小写。业务数组固定为 `validate`。递归时沿用入口方法名 |
| `?ParamFrom $source` | HTTP 实际命中或解析失败的来源。全部缺键时仅有一个候选则使用该来源，多候选或业务数组为 `null` |
| `?string $fieldPath` | HTTP 使用[外部键](sources.md#keys)，业务数组用 PHP 属性名。保留下标和 XML 位置，如 `items[1].amount`、`products[0].@id`、`amount.#text`，不含来源。整份正文解析失败为 `null` |
| `string $messageKey` | 与文案无关的失败原因，如 `rule.Min`、`type.int` |
| `?string $ruleClass` | 实际失败规则的完整类名。分支内报告具体规则，其他阶段失败为 `null` |
| `array $ruleParams` | 实际失败规则的参数快照，取自 `public readonly` 配置，内置跨字段规则的 [`field` 和 `fields`](#placeholders) 按本次绑定解析。只含标量、`null` 及由这些值组成的数组，不含 `errorMsg`、`Func` 回调或对象。非规则失败为 `[]` |

`ParamValidateFail` 继承 `RuntimeException`。绑定器调用 `__construct(string $methodName, array $sources, ?string $fieldPath, string|AbstractValidator $reason, ?Throwable $previous = null, array $references = [])`，传入消息键或失败规则。`$references` 仅用于生成 `ruleParams`，按规则声明顺序传入关联字段位置。`getPrevious()` 保留原异常，供后端排查。内置提示不回显密码、会话或报文等输入值。业务按需输出字段和提示，不要直接返回异常链或整份配置。

- `getMessage()` 提供默认英文诊断。HTTP 字段错误带方法和来源，正文解析失败只显示一次格式名。业务数组校验没有 HTTP 前缀。
- `formatMessage(array $map = []): string` 省略当前字段的方法和来源前缀，保留跨来源关联字段的来源。按消息键先查指定表，再查 `EnglishMap::MESSAGES`。两者都没有该键时，先用指定表的 `default`，再用英文 `default`。
- 规则显式声明的 `errorMsg` 在两种输出中均优先原样返回，不替换占位符或追加前缀。需要按请求切换语言时，省略该规则的 `errorMsg`。

假设 `pay` 方法从 JSON 绑定下列 DTO。

```php
class PaymentRequest extends AbstractDto
{
    #[ParamDoc('订单金额，单位为分')]
    #[Param(validate: [
        new Required(errorMsg: '请输入订单金额'),
        new Min(1, errorMsg: '订单金额必须大于 0'),
        new Max(10000, errorMsg: '订单金额不能超过 10000'),
    ])]
    public int $amount;
}
```

| JSON 输入 | `fieldPath` | `ruleClass` | `messageKey` | `getMessage()` |
| --- | --- | --- | --- | --- |
| `{}` 或 `{"amount":null}` | `amount` | `Required::class` | `rule.Required` | 请输入订单金额 |
| `{"amount":"abc"}` | `amount` | `null` | `type.int` | `[pay] JSON.amount must be an integer` |
| `{"amount":"0"}` | `amount` | `Min::class` | `rule.Min` | 订单金额必须大于 0 |
| `{"amount":10001}` | `amount` | `Max::class` | `rule.Max` | 订单金额不能超过 10000 |
| `{` | `null` | `null` | `parse.json` | `[pay] Invalid JSON format` |

金额为 `0` 时，`ruleParams` 是 `['min' => 1]`。去掉全部规则后，缺键和显式 `null` 均在交付时失败，`ruleClass` 为 `null`，消息键分别为 `field.missing` 和 `field.null`。

### 多来源字段的错误定位

HTTP 中显式 `null`、`treatAsMissing` 和 `treatAsNull` 均保留首次命中的来源。子字段与列表元素沿用根字段的来源，自动创建的子对象也一样。

| 根字段的读取结果 | 传给子层及列表元素的 `sources` | `source` | 默认诊断 |
| --- | --- | --- | --- |
| GET 缺键，JSON 命中 | `[JSON]` | `JSON` | 只标 JSON |
| 仅 XML，字段缺失 | `[XML]` | `XML` | 保留子字段的 XML 位置 |
| GET、JSON 都缺键 | `[GET, JSON]` | `null` | 按声明顺序列出候选，子字段用普通外部键 |
| `validate()` | `[]` | `null` | 仅有 PHP 属性路径，无 HTTP 来源 |

### 消息键与语言选择

```php
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Language\ChineseMap;

try {
    PaymentRequest::validate(['amount' => 'abc']);
} catch (ParamValidateFail $e) {
    echo $e->formatMessage(), PHP_EOL;                     // amount must be an integer
    echo $e->formatMessage(ChineseMap::MESSAGES), PHP_EOL; // amount 必须为整数
    $map = ['type.int' => '{path} 请填写整数'] + ChineseMap::MESSAGES;
    echo $e->formatMessage($map), PHP_EOL;                 // amount 请填写整数
}
```

同一异常可多次格式化，`getMessage()`、`getPrevious()` 和只读属性保持不变。语言表和格式化结果不写入 DTO 或扫描缓存。内置模板见 [EnglishMap](../../src/Language/EnglishMap.php) 和 [ChineseMap](../../src/Language/ChineseMap.php) 的 `MESSAGES`。

| 消息键 | 场景 |
| --- | --- |
| `rule.<ruleName>` | 显式规则失败，分支内使用实际失败规则的 `ruleName()` |
| `parse.json`、`parse.xml` | 正文无法解析或根结构不合法，含不支持的 XML DTD、命名空间及 `xsi:nil` |
| `input.xml`、`input.upload`、`input.preHandler` | XML 字段映射错误、文件上传失败、字段预处理失败 |
| `type.int`、`type.float`、`type.string`、`type.bool`、`type.enum` | 标量转换失败、枚举底层值无对应成员或传入其他枚举成员 |
| `type.array`、`type.list`、`type.object` | 数组、列表或对象的类型或形态错误 |
| `field.missing`、`field.null` | 缺失后无法交付、显式空值不允许 |

[XML 字段映射](sources.md#xml)中普通节点或包装节点重复、混合内容、标量含子元素报 `input.xml`。包装内元素名称或内容不符报 `type.list`。对象或普通数组仅收到不允许的纯文本时分别报 `type.object`、`type.array`。成功映射后按常规转换和校验规则报告错误。

<a id="placeholders"></a>
**错误消息与文档说明的占位符。** 以 `amount` 上的 `GreaterThanField('minAmount')` 为例，关联字段的外部键为 `min_amount`。错误消息可写 `{path} 必须大于 {field}`，文档说明可写 `必须大于 {field}`。

| 占位符 | 验证失败消息 | [规则说明模板](document.md#templates) |
| --- | --- | --- |
| `{path}` | 当前失败字段路径，如 `items[0].amount`。无路径时为空串 | 不使用 |
| `{field}` | `ruleParams['field']`，HTTP 为 `min_amount`，业务数组为 `minAmount` | 关联字段的外部位置，如 `min_amount` |
| `{fields}` | `ruleParams['fields']`，按声明顺序展示为 JSON 数组，单个元素也保留数组 | 多个关联字段的外部位置，按语言表的分隔符连接 |

内置跨字段规则按同级 PHP 名查值。HTTP 绑定只在规则失败时解析关联字段，使用[外部键和 XML 位置](sources.md#keys)，不重复父路径。关联字段与当前字段的来源不同时加来源前缀。多来源按实际命中项显示，全部缺键时按声明顺序列出候选项。自定义规则的同名配置原样保留。

| 验收场景 | 预期结果 |
| --- | --- |
| JSON 列表第二项命中分支，`GreaterThanField('minPrice')` 失败 | `fieldPath` 为 `items[1].price`，`field` 为 `min_price`。同一 DTO 调用 `validate()` 时 `field` 仍为 `minPrice` |
| GET 的 `id` 与路由 `id` 不相等 | `field` 为 `ROUTE.id`，中文提示为 `id 必须等于 ROUTE.id`，`strict` 配置保留 |
| POST 字段引用优先读 GET、其次读 POST 的 `user_name` | 先后命中 GET、POST 时，`fields` 中对应项分别为 `GET.user_name`、`user_name`。均缺键时为 `GET\|POST.user_name` |
| `RequiredIf` 引用 XML 属性 `currency` 并指定 `errorMsg` | `field` 为 `@currency`，比较值保留，提示原样返回 `errorMsg` |

其他配置按属性名引用，如 `{min}`、`{max}`。失败消息只格式化模板实际引用的配置。`{compare}` 和 `{value}` 表示比较值，按 JSON 展示，包括字符串。自定义规则使用这两个名字时也遵循此约定。其他字符串原样插入，如字段名、正则和日期格式。数字、布尔值、`null` 和数组按 JSON 展示，保留 `0` 与 `0.0` 的区别。

| 规则声明 | 中文提示 |
| --- | --- |
| `Equal('')` | `status 必须等于 ""` |
| `Equal('0')` 与 `Equal(0)` | 分别为 `status 必须等于 "0"` 和 `status 必须等于 0` |
| `RequiredIf('type', 'vip')` | `type 已设置且等于 "vip" 时，id 必填` |

编码失败时改用当前表的 `default`，缺少时使用英文通用提示。生成默认诊断时若没有更早的异常，`getPrevious()` 保留该 `JsonException`。捕获后再选模板不改变异常链。

文档使用独立的 `RULES`，修改 `errorMsg` 或 `MESSAGES` 均不改变规则说明。在线调试展示服务器实际返回的响应。

### 在同一控制器区分鉴权参数和业务参数

假设 `checkLogin` 用 `#[Param(from: ParamFrom::COOKIE, key: 'token', validate: [new Required()])] string $session` 检查会话，GET 接口 `detail` 用 `#[Param(validate: [new Required()])] string $token` 接收业务令牌。两处外部键和规则名相同。以下为该控制器的异常处理方法，401 和 422 由业务选择。

```php
protected function onException(\Throwable $throwable): void
{
    if ($throwable instanceof ParamValidateFail) {
        if ($throwable->methodName === 'checkLogin') {
            $this->writeJson(401, null, '请重新登录');
            return;
        }

        $this->writeJson(422, null, $throwable->formatMessage(ChineseMap::MESSAGES));
        return;
    }

    parent::onException($throwable);
}
```

| 输入 | `methodName` | `source` | `fieldPath` | `ruleClass` | 响应 |
| --- | --- | --- | --- | --- | --- |
| 缺少 Cookie，查询串有 `token` | `checkLogin` | `COOKIE` | `token` | `Required::class` | 401 |
| 会话有效，查询串缺少 `token` | `detail` | `GET` | `token` | `Required::class` | 422 |
| 会话有效，查询串传 `token[]=a` | `detail` | `GET` | `token` | `null` | 422 |

<a id="enum-cases"></a>
## 验收 · 枚举绑定

沿用[类型转换](#conversion)的控制器和 `OrderSearch`、[规则对照表](validation.md#rules)的 `PaymentNotice`。单值及列表分别覆盖普通形参和 DTO 属性，另用子 DTO 验证失败路径保留父级前缀。

| 输入或操作 | 应断言的结果 |
| --- | --- |
| 普通形参和 DTO 属性分别用 `ListItems(OrderStatus::class)`、`ListItems(type: OrderStatus::class)`，另以 `OrderItemDto::class` 和 `ParamType::INT` 重测 | 位置参数与具名参数得到相同的字段定义和交付结果。枚举与整数元素可加 `validate`。`type: 'int'`、无值枚举、`BackedEnum` 接口和普通非 DTO 类均在扫描时拒绝 |
| `x-channel: alipay`，查询 `status=1` 或省略 `status` | 前置方法收到 `PayChannel::Alipay`。放行后 action 分别收到 `Paid`、`Pending`。改为 `Alipay` 则前置绑定报 `type.enum`，两个方法都未调用 |
| 整数枚举输入 `' 1 '`、`'+1'`、`'01'`、`false`、`99` | 前两项得到 `Paid`，中间两项报 `type.int`，最后一项报 `type.enum`。失败时 `ruleClass` 为 `null`，本层 `Func` 调用次数为 0 |
| 字符串枚举成员值为 `'1'`、`''`，分别传整数 `1`、空串、`false` | 前两项匹配对应成员，最后一项报 `type.string`。空串若先命中 `treatAsMissing` 则走缺键流程 |
| 同一有限浮点数分别传给普通 `string` 字段和字符串枚举字段 | 枚举按普通字段转换得到的字符串匹配。测试使用当前 PHP `precision` 下的转换结果，不写死小数位数 |
| `?OrderStatus $status = null`，分别缺键、传 `null`、传 `'0'` | `FILTER_PROVIDED` 分别导出 `[]`、`['status' => null]`、`['status' => 0]`。若改为 `OrderStatus $status = OrderStatus::Pending`，缺键时同级规则读到 `0`，`hasSet()` 仍为 `false`。非可空且无默认值、无规则时，前两种分别报 `field.missing`、`field.null` |
| `?OrderStatus $status = null` 配置 `treatAsMissing: [0]`，用 `validate()` 分别传 `0`、`'0'`、`OrderStatus::Pending` | 仅整数 `0` 命中，未提交且交付 `null`。后两项均已提交，规则看到 `0`，属性得到 `Pending`。改用 `[0, '0']` 也不匹配成员实例 |
| [字段预处理](#handler) `ChannelNotice` 额外配置 `treatAsNull: [1]`，传 `'SUCCESS'` | 处理器返回成员，严格匹配整数 `1` 未命中。随后规则读取 `1`，交付 `Paid`。直接向 `validate()` 传 `Paid` 仍先调用处理器，在 `input.preHandler` 失败 |
| 枚举字段的处理器接受 `OrderStatus` 成员并返回底层整数，配置 `treatAsMissing: [0]` | `validate()` 传 `Pending` 时，处理结果 `0` 命中，`FILTER_PROVIDED` 排除此字段。换成只接受字符串的处理器后，传成员报 `input.preHandler` 并保留 `TypeError` |
| [字段预处理](#handler)的 `ChannelNotice` 用 `'SUCCESS'` 校验成功后，取 `$data = $notice->toArray()` | 导出 `['status' => 1]`。`new ChannelNotice($data)` 恢复 `Paid`，不执行处理器。`ChannelNotice::validate($data)` 再次调用处理器，整数 `1` 在 `status` 报 `input.preHandler` |
| `PaymentNotice` 传 `status='1'` 和流水号，再把 `status` 换为 `OrderStatus::Paid` 调用 `validate()` | 两次 `WhenFieldIn` 都命中，附加的 `Func` 读到整数 `1`。属性均为同一成员，`toArray()` 导出整数。其他枚举即使底层值相同也报 `type.enum`。把同一错误成员放在 `OrderSearch` 的列表首项时，定位到 `statuses[0]` |
| `OrderSearch` 缺少 `statuses`、传 `[]`、传 `[1, "1"]` | 缺键得到默认成员列表，`hasProvided('statuses')` 为 `false`。后两种分别触发 `MinLength`、`DistinctInArray`，去重时看到 `[1, 1]` |
| `OrderSearch` 的元素规则增加 `Required`，省略 `statuses` | 默认列表通过元素检查。字段 `isMissing()` 为 `true`，`hasProvided('statuses')` 为 `false`。第 0 项 `isMissing()` 为 `false`，`hasSet()` 为 `true`，校验值为 `0` |
| `statuses` 为 `[0, 2]`、`[0, 99]`、`[0, "bad"]` | 分别在 `statuses[1]` 报 `rule.InArray`、`type.enum`、`type.int`。另在列表级用 `SkipIfIn([[0, 2]])` 跳过本组，第一种仍触发元素规则 |
| 单独声明 `#[Param] #[ListItems(type: OrderStatus::class)] array $statuses`，传 `[null]`，再给元素添加 `validate: [new Optional()]` 重测 | 两次都在 `statuses[0]` 报 `field.null`。第二次只跳过元素规则，仍检查交付类型 |
| 保留 `OrderSearch` 的列表规则，给元素规则加 `Optional`，传 `[null]` | `statuses` 报 `rule.DistinctInArray`。列表级规则先失败，未执行任何元素规则 |
| 同上，传 `[null, 99]` | 准备阶段在 `statuses[1]` 报 `type.enum`，列表和元素规则均未执行 |
| 同一未知值分别用于声明列表默认值、HTTP、`validate()`、直接 `new` | 依次抛 `Annotation`、`ParamValidateFail`、`ParamValidateFail`、`InvalidArgumentException`，均保留出错下标。合法输入经 `new OrderSearch($query->toArray())` 恢复成员列表 |
