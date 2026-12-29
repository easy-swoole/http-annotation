# 验证器与条件规则

[RFC-0001](../../RFC.md) · [按业务问题查阅](../../RFC.md#index) · [设计说明](../../design.md)

每个字段、列表元素和条件分支都有独立的规则组。按需查阅各规则的参数、通过样例和失败样例。

[同级引用与规则组](#groups) · [上下文与自定义规则](#extensions) · [必填与跳过](#presence) · [条件分支](#branches) · [业务组合验收](#cases) · [比较与跳过边界](#strict) · [内置验证器对照表](#rules) · [集合、枚举与相等](#sets) · [数值、精度与金额](#number) · [字符、格式与长度](#format) · [同级比较与日期时间](#dates) · [结构、去重、上传与自定义](#other)

<a id="groups"></a>
## 同级引用与规则组

**同级指同一方法的普通形参，或同一 DTO 实例的映射属性。** 普通形参之间可以隔着根 DTO 相互引用。每个根 DTO 独立校验，不能引用其他根 DTO 的属性或普通形参。 [DTO 继承](dto.md#inheritance)中通过父类或 Trait 引入的映射属性也计入。按最终属性集合检查引用，允许引用排列在后面的字段。字段来源可以不同。每个前置方法、action、嵌套对象和列表元素都有独立的引用范围。前置方法与 action 即使使用同名字段也不能相互引用。

所有声明式跨字段规则，包括分支内的规则，只能引用同层的**其他**映射字段，按 PHP 字段名查找。多目标规则逐个检查。任一目标引用自身、未声明、未映射或使用跨层路径时，扫描阶段抛出 `Annotation` 并指出方法或 DTO、当前字段、规则和目标。已声明但缺失的目标按规则自身语义处理。

```php
#[Api]
public function range(
    #[Param(key: 'min-price')] int $minPrice,
    #[Param(key: 'max-price', validate: [new GreaterThanField('minPrice')])] int $maxPrice,
): void {
}
```

上例允许引用 `minPrice`，拒绝 `min-price` 或其他方法的字段。

| 声明位置 | 允许 | 扫描时抛出 `Annotation` |
| --- | --- | --- |
| 字段 `amount` | `WhenIn` 检查本字段，`WhenFieldIn` 读取另一个同级字段 | `WhenFieldIn('amount', …)` 引用自身 |
| 标量或枚举列表 `amounts` 的 `ListItems::$validate` | `WhenIn` 检查当前元素 | `WhenFieldIn('mode', …)`、`GreaterThanField('min', …)` 等跨字段规则。标量元素没有同级命名字段 |
| DTO 列表 `items` 中的 `amount` 属性 | `WhenFieldIn('mode', …)` 读取当前元素的 `mode` | 引用外层 DTO 或另一元素的字段 |

以上检查也覆盖分支内部。列表字段自己的 `validate` 仍可引用该列表所在层的同级字段。

### 规则组的扫描与执行

字段的 `Param::$validate`、列表的 `ListItems::$validate`、每个 `WhenIn` 和 `WhenFieldIn` 的 `then`、`else` 各自成组。扫描时检查所有组，包括运行时可能永远不会命中的分支。规则重复或冲突时抛出 `Annotation`，指出字段及相关规则。

扫描通过后，按 `SkipConditionInterface` 将每组分成 `skipRules` 和 `rules`，各自保留声明顺序。分支节点保留在 `rules` 的原位置，`then`、`else` 分别构建自己的 `RuleGroup`。例如 `[Min(10), Optional(), Max(100), SkipIfIn([0], strict: true)]` 先检查 `Optional → SkipIfIn`，均未命中时才执行 `Min → Max`。不把分支内的跳过条件提到外层。

- **同组规则名唯一。** 同一组中每个 `ruleName()` 只能出现一次。两个 `Min` 或两个 `WhenFieldIn` 即使参数不同也会报错。`WhenIn` 和 `WhenFieldIn` 可各声明一次，分别判断。不同组可复用同名规则。
- **同组必填与跳过互斥。** `Required*`、`NotEmpty` 均不能与实现 `SkipConditionInterface` 的规则同组。即使调换顺序，`[new Optional(), new RequiredIf('mode', 1)]` 仍然报错。分支与外层分别检查。
- **先判断跳过条件（OR）。** 内置和自定义跳过规则均通过 `shouldSkip(ValidateRequest $request): bool` 表达判断结果。按声明顺序检查，任一返回 `true` 就结束本组。`false` 表示本条件未命中，继续检查下一条。未声明跳过规则或全部未命中时，进入普通校验。
- **再执行普通规则（AND）。** 按声明顺序依次执行，遇到分支时先完成选中的组，再继续外层。首条失败立即抛出 `ParamValidateFail`，报告实际失败的规则与字段路径。外层跳过时不进入分支，分支跳过时只结束该分支。[绑定顺序](binding.md#order)的结构与交付要求始终有效。

**验证器独立实现。** 每个验证器独立完成判断，不实例化或调用其他验证器，也不调用 `ValueConverter` 代替验证。允许判断逻辑重复。例如 `IsBool` 与 `bool` 转换分别实现，共用[类型转换](binding.md#conversion)的正反例，只有转换会改变值。规则组合和分支调度由 `RuleGroup` 负责。

**验证器状态。** 内置规则只保留配置，每次从当前上下文计算结果，失败时按[绑定错误](binding.md#errors)解析消息。供模板使用的普通数据配置声明为 `public readonly`，失败时会进入 `ruleParams`。自定义规则的敏感配置请使用非公开属性。例如 `TimestampBefore` 保存阈值表达式，每次执行重新求值。自定义验证器、跳过条件及 `Func` 回调允许有状态，同一缓存定义中的实例会跨请求复用。状态隔离由开发者负责，见[声明检查](scanning.md#discovery)。

<a id="extensions"></a>
## 上下文与自定义规则

### ValidateRequest 的只读查询

内置验证器、`Func` 和自定义跳过条件使用同一份 `ValidateRequest`。以下查询只读本次绑定中已准备的 `FieldValue`。带 `$field` 的方法省略 `$field` 或传 `null` 时查询当前字段，指定名称时只允许当前层已映射的 PHP 字段名。`length()` 和 `containerType()` 无参数，只查询当前字段或当前列表元素。

| 查询 | 结果 |
| --- | --- |
| `value(?string $field = null): mixed` | 解析值，含已补入的默认值。枚举返回底层值，枚举列表返回底层值列表。嵌套 DTO 和 DTO 列表按需返回当前输入容器的数组形式或 `null`，子字段尚未预处理、补默认值或转换类型 |
| `isMissing(?string $field = null): bool` | 有效缺失状态 `fieldMissing` |
| `hasSet(?string $field = null): bool` | 有效提交且解析值非 `null`。结果等价于 `!isMissing($field) && value($field) !== null`，无需调用 `value()` |
| `isEmpty(?string $field = null): bool` | 解析值为 `null`、`''` 或 `[]` 时返回 `true`，包含空对象 `{}`。`0`、`'0'` 和 `false` 均为非空 |
| `length(): ?int` | 数组和对象按顶层元素数计算，字符串按字节计算，整数和浮点数转为字符串后按字节计算，其他值返回 `null`。枚举按底层值计算 |
| `containerType(): ?string` | 当前有效容器为对象时返回 `'object'`，列表返回 `'list'`，其余值返回 `null`。不暴露内部容器或 `FieldValue` |

上述自引用限制只针对声明式跨字段规则。`Func` 等自定义回调仍可读取当前值，动态引用在执行时检查。查询按 PHP 名精确匹配，不解析外部别名或跨层路径。找不到定义时抛出 `InvalidArgumentException`，不当成缺键。列表的 `ListItems::$validate` 只能查询当前元素，元素下标始终存在，包括默认列表中的下标。元素的 `isMissing()` 始终为 `false`，`hasSet()` 只看该项是否非 `null`，不继承列表字段的缺失状态。上下文不提供原始输入、HTTP 请求、控制器、已构造的当前 DTO 或写入接口。

`NotEmpty`、`SkipIfEmpty`、`RequiredWith`、`RequiredWithout` 和四条普通长度规则只检查容器顶层。`Optional` 遇到已提交的非 `null` 值时直接继续校验，缺键时仍检查补入的默认值。对 DTO 列表执行这些检查时无需递归转换子项。例如在[整批导入](examples.md#service)中，101 条配置超过 `MaxLength(100)`，直接在 `items` 报错，子字段规则不会执行。

父层通过 `value()` 或 `value($field)` 读取嵌套容器时，数组保留当前入口的键名。HTTP 按外部键或 XML 位置组织，`validate()` 按 PHP 属性名组织。父层处理器若替换了容器，以返回的内容为准。父层读取只将容器转成数组，不重命名子键。需要依赖映射及转换结果的子字段规则应声明在子 DTO 上。

```php
final class OrderRules
{
    public static function valid(ValidateRequest $request): bool
    {
        $value = $request->value();
        return is_int($value) && $value > 0 && $value % 2 === 0;
    }

    public static function fitsLimit(ValidateRequest $request): bool
    {
        $quantity = $request->value();
        $limit = $request->value('limit');
        return is_int($quantity) && is_int($limit) && $quantity <= $limit;
    }
}

class QuantityRequest extends AbstractDto
{
    #[Param(validate: [new Func([OrderRules::class, 'fitsLimit'])])]
    public int $quantity = 1;

    #[Param(key: 'max_count')]
    public int $limit = 10;
}
```

| `QuantityRequest` 的输入 | 回调内对 `limit` 的 `value / isMissing / hasSet` | 结果 |
| --- | --- | --- |
| `{"quantity":9}` | `10 / true / false` | 通过，默认上限参与比较 |
| `{"quantity":1,"max_count":"0"}` | `0 / false / true` | `quantity` 的 `Func` 失败 |
| `{"quantity":1,"max_count":"bad"}` | 不调用 | `max_count` 转换失败 |

另用 `?int $limit = null` 单独验证查询。缺键为 `null / true / false`，显式 `null` 为 `null / false / false`。回调按自己的约定处理空值。

例如一个保存显示偏好的 JSON 接口，允许空对象或只包含布尔开关 `compact` 的对象。普通形参使用 `Func` 同时检查容器形态和字段内容。

```php
final class PreferenceRules
{
    public static function valid(ValidateRequest $request): bool
    {
        if ($request->containerType() !== 'object') {
            return false;
        }
        $value = $request->value();
        return $value === [] || (count($value) === 1 && is_bool($value['compact'] ?? null));
    }
}

class PreferencesController extends AnnotationController
{
    #[Api(allowMethod: HttpMethod::POST, paramFrom: ParamFrom::JSON)]
    public function save(
        #[Param(validate: [new Func([PreferenceRules::class, 'valid'])])]
        array $settings,
    ): void {
        $this->writeJson(200, $settings);
    }
}
```

提交 `{"settings":{}}` 或 `{"settings":{"compact":false}}` 时通过，分别交付 `[]` 和 `['compact' => false]`。提交 `{"settings":[]}` 时，`value()` 也返回 `[]`，但 `containerType()` 为 `'list'`，在 `settings` 报 `Func` 失败。只要求对象结构时直接用 `IsObject`。

<a id="custom-rules"></a>
### 自定义规则与跳过条件

只用一次的判断可直接使用上面的 `Func`。需要复用规则名或消息时，普通规则继承 `Validator\AbstractInterface\AbstractValidator`，跳过条件实现同目录的 `SkipConditionInterface`。`ValidateRequest` 位于 `Validator`，提供本节列出的只读查询。下面两个业务类不计入内置规则数量。

自定义规则名请避开内置规则名和[文档保留的 `@` 前缀](document.md#templates)。失败时，框架先筛选 `public readonly` 配置，再读取它们的值，不会为了构造异常而读取其他公开属性的 getter。

**错误消息和文档共用的参数。** [异常的 `ruleParams`](binding.md#errors) 只收录标量、`null` 和由这些值组成的数组，排除 `errorMsg`。数组中只要含有对象，整个配置项就会被排除。[文档说明](document.md#templates) 只读取模板引用的配置，可以展示有值枚举。两种模板共用同一参数时，请将枚举的 `->value` 保存为 `public readonly` 的 `int` 或 `string` 属性。

**自定义验证器的构造约定。** 没有额外配置时直接继承父类构造器。自行声明构造器时，开发者须调用 `parent::__construct($errorMsg)` 初始化消息属性，即使未提供文案也传入 `null`。与 `Func` 回调一样，扩展实现由开发者负责。框架不检查属性是否已初始化，不补写消息，也不把扩展实现错误转换为参数校验失败。

<details>
<summary>查看代码 · 自定义验证器与跳过条件的完整声明</summary>

```php
abstract class AbstractValidator
{
    public function __construct(public readonly ?string $errorMsg = null) {}

    abstract public static function ruleName(): string;
    abstract public function validate(ValidateRequest $request): bool;
}

interface SkipConditionInterface
{
    public static function ruleName(): string;
    public function shouldSkip(ValidateRequest $request): bool;
}

final class MerchantAccount extends AbstractValidator
{
    public function __construct(
        public readonly string $prefix = 'M',
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
    }

    public static function ruleName(): string { return 'MerchantAccount'; }

    public function validate(ValidateRequest $request): bool
    {
        $account = $request->value();
        return is_string($account)
            && str_starts_with($account, $this->prefix)
            && preg_match('/^[0-9]{6}$/D', substr($account, strlen($this->prefix))) === 1;
    }
}

final class SkipMissingAccount implements SkipConditionInterface
{
    public static function ruleName(): string { return 'SkipMissingAccount'; }

    public function shouldSkip(ValidateRequest $request): bool
    {
        return $request->isMissing();
    }
}

class MerchantAccountInput extends AbstractDto
{
    #[Param(validate: [
        new SkipMissingAccount(),
        new MerchantAccount(errorMsg: '商户账号应为 M 加六位数字'),
    ])]
    public ?string $account = null;
}
```

</details>

在商户资料更新接口中使用 `MerchantAccountInput`。不传 `account` 表示保留原账号，此时跳过本组，属性为 `null`，`hasProvided('account')` 返回 `false`。显式传 `null` 或 `"A1"` 均报告 `rule.MerchantAccount`，使用示例中的显式文案。`"M123456"` 通过。去掉显式文案时按[绑定错误](binding.md#errors)查模板。两种扩展均须满足同组规则名唯一的要求，跳过条件也参与互斥检查。执行骨架见[绑定器设计](../../design.md#binding)。

<a id="presence"></a>
## 必填与跳过

### 同组多个跳过条件

例如可空字段 `?int $value = null` 使用 `[new OptionalIfFieldUnset('a'), new OptionalIfFieldSet('b'), new Min(1)]`，`a`、`b` 均为已声明的可空整数，默认值为 `null`。

| 请求 | 第一条跳过条件 | 第二条跳过条件 | 本组结果 |
| --- | --- | --- | --- |
| `{}` | 命中 | 无需执行 | 跳过，交付 `null` |
| `{"a":1}` | 未命中 | 未命中 | `Min(1)` 失败 |
| `{"a":1,"b":1}` | 未命中 | 命中 | 跳过，交付 `null` |
| `{"a":1,"b":1,"value":0}` | 未命中 | 未命中 | 已设置 `value`，`Min(1)` 失败 |

### 必填、非空与可选条件

下表中的“已设置”指[绑定顺序](binding.md#order)的 `hasSet` 为真。“空”仅指 `null`、`''`、`[]`，不含 `0`、`'0'`、`false`。JSON 空对象 `{}` 作为业务数组时也是 `[]`，因此 `NotEmpty()` 失败，`SkipIfEmpty()` 命中。示例中的 `x` 是当前字段，其余为同级字段。各行独立，省略的字段默认值为 `null`。除特别说明外，输入已经过转换。

| 规则 | 场景与通过条件 | 通过输入 | 失败输入 |
| --- | --- | --- | --- |
| `Required()` | 必须实际设置开关或字段，允许空串和空列表 | `x=0`、`x=false`、`x=''`、`x=[]` | 缺键，即使有默认值，或 `x=null` |
| `NotEmpty()` | 名称等解析值必须非空，可用默认值 | `x='A'`、`x=0`、缺键且默认值为 `'A'` | `x=null`、`x=''`、`x=[]` |
| `RequiredIf('mode', 1)` | 已设置的模式匹配时要求提交当前字段 | `mode=0` 且缺 `x`，或 `mode=1, x=''` | `mode=1` 且缺 `x` 或 `x=null` |
| `RequiredWith(['a', 'b'])` | 任一目标已设置且非空时要求配套字段 | `a='', b=null` 且缺 `x` | `a=0` 且缺 `x` |
| `RequiredWithout(['a', 'b'])` | 任一目标未设置或为空时要求备用字段 | `a=0, b=1` 且缺 `x` | 仅传 `a=1`，或 `a=1, b=''` 且缺 `x` |

**四条必填规则对当前字段的要求相同。** `Required` 无条件检查，后三条按表中的目标条件触发。触发后只判断当前字段的 `hasSet`，即 `!fieldMissing && preparedValue !== null`。未触发时该条通过，后续规则仍执行。目标字段的触发条件保持独立，多目标按“任一”判断。例如 `a=1` 且缺 `b` 时，`RequiredWith` 和 `RequiredWithout` 都会触发。

| 当前字段状态 | `Required` 或已触发的条件必填规则 | `NotEmpty` |
| --- | --- | --- |
| 缺键或视为缺失，默认值为 `'A'` | 失败 | 通过 |
| 缺键且无默认值，或显式 `null` | 失败 | 失败 |
| 提交 `''` 或 `[]` | 通过 | 失败 |
| 提交 `0`、`'0'` 或 `false` | 通过 | 通过 |

表中各项均以输入处理和类型转换成功为前提。要求实际提交且非空时可同时声明 `Required` 和 `NotEmpty`。若非空要求只适用于某一模式，将两条规则放进同一选中分支。直接在 `RequiredIf` 后追加 `NotEmpty` 会让未触发的模式也执行非空检查。

| 规则 | 场景与跳过条件 | 命中，跳过本组 | 未命中，继续判断 |
| --- | --- | --- | --- |
| `Optional()` | 可选备注，解析值严格等于 `null` | 缺键且默认值为 `null`、`x=null` | `x=''`、`x=0`、缺键且默认值为 `0` |
| `OptionalIfFieldUnset('a')` | 区间两端可一起省略，当前和目标都未设置 | 都缺键，或 `a=null` 且缺 `x` | `a=0` 或 `x=0` |
| `OptionalIfFieldSet('a')` | 已有模板时允许省略配置，当前未设置且目标已设置 | `a=0` 且缺 `x` | 都缺键，或 `a=1, x=''` |
| `OptionalIfFieldIn('mode', [1, 2])` | 指定模式允许省略凭据，当前未设置且目标已设置并命中 | `mode=1` 且缺 `x` | 都缺键、`mode=3` 或 `mode=1, x=''` |
| `OptionalUnlessFieldIn('mode', [1, 2])` | 凭据未设置时，若模式未设置或不在集合内就跳过 | 都缺键，或 `mode=3` 且缺 `x` | `mode=1` 且缺 `x`，或 `mode=3, x=''` |
| `SkipIfEmpty()` | 只看解析值，和 `NotEmpty()` 的非空判断互补 | `null`、`''`、`[]`，包括补入的空默认值 | `0`、`'0'`、`false`、缺键但补入非空默认值 |
| `SkipIfIn([0], strict: true)` | `0` 表示不限，当前解析值命中集合，包含补入的默认值 | `x=0`、缺键且默认值为 `0` | `x=null`、`x=1`、解析值为字符串 `'0'` |

四条带同级条件的可选规则都要求当前字段未设置。即使目标满足条件，只要当前字段已设置，就要继续检查。未命中本身不会产生必填错误。`OptionalIfFieldIn` 和 `OptionalUnlessFieldIn` 的集合比较均支持 `strict`，默认 `true`。

**可选规则的组合。** `Optional()` 在解析值严格等于 `null` 时跳过本组，等价于 `SkipIfIn([null], strict: true)`。跳过不修改提交状态，显式清空仍可进入 `FILTER_PROVIDED`。

- 默认值为 `null` 或未声明默认值时，`Optional()` 已覆盖四条条件可选规则的跳过范围。例如 `?string $certificate = null` 上同时声明 `Optional()` 和 `OptionalIfFieldIn('mode', [1])`，缺键时任何模式都会跳过。若只允许指定模式跳过，应去掉 `Optional()` 并保留需要执行的业务规则。
- 有非空默认值时不能照搬上述简化。例如 `int $limit = 0` 缺键，`Optional()` 未命中，`OptionalIfFieldUnset('mode')` 在 `mode` 也未设置时仍可命中。
- `SkipIfEmpty()` 已覆盖 `Optional()` 的跳过范围。两者同组时可省略后者。

跳过条件的范围可以重叠。只要符合本节的唯一性与互斥要求，就按同组 OR 语义判断。

<a id="branches"></a>
## 条件分支

`WhenIn` 读取当前字段的解析值，`WhenFieldIn` 读取另一个同级字段的解析值。两者都允许补入的默认值参与判断，选中的规则始终校验被标注的当前字段。

```text
WhenIn(array $values, array $then = [], array $else = [], bool $strict = true)
WhenFieldIn(string $field, array $values, array $then = [], array $else = [], bool $strict = true)
```

- 按 `strict` 指定的比较方式判断解析值是否属于 `values`。命中选 `then`，未命中选 `else`。选择本身不会导致校验失败。选中的组为空时直接继续外层。
- 允许只写 `then` 或只写 `else`。两组都为空时扫描报错。只对集合外的值施加约束时，单独声明 `else`。
- 对于集合本身的准入或排除，使用 `InArray` 或 `NotInArray`。需要免除本组所有业务校验时使用 `SkipIfIn`。只有部分规则随条件变化时使用分支。

例如给金额上限 `max` 声明 `new WhenIn([0], then: [new EqualToField('min', strict: true)], strict: true)`，两个字段均为整数。只有 `max=0` 时才检查它与下限是否相等。`min=0, max=0` 通过，`min=10, max=0` 失败，`min=10, max=20` 未命中，继续外层校验。完整区间约束见下文的 `OrderLimits`。

下面的频率限制允许 `0` 表示不限。正数至少为 `10`，普通模式最多 `100`，白名单模式（`mode=1`）最多 `1000`。

```php
class RateLimitRequest extends AbstractDto
{
    #[Param(validate: [new InArray([0, 1], strict: true)])]
    public int $mode = 0;

    #[Param(validate: [
        new WhenIn(values: [0], else: [new Min(10)], strict: true),
        new WhenFieldIn(field: 'mode', values: [1], else: [new Max(100)], strict: true),
        new Max(1000),
    ])]
    public int $limit;
}
```

| 请求 | `WhenIn` 读取 `limit` | `WhenFieldIn` 读取 `mode` | 结果 |
| --- | --- | --- | --- |
| `{"limit":"0"}` | 转为 `0`，命中空 `then` | 默认 `0`，执行 `Max(100)` | 外层上限通过，交付 `0` |
| `{"limit":5,"mode":1}` | 执行 `Min(10)`，失败 | 未执行 | 拒绝 |
| `{"limit":101}` | `Min(10)` 通过 | 执行 `Max(100)`，失败 | 拒绝 |
| `{"limit":101,"mode":"1"}` | `Min(10)` 通过 | 转为 `1`，命中空 `then` | 外层上限通过 |
| `{"limit":1001,"mode":1}` | `Min(10)` 通过 | 命中空 `then` | 外层 `Max(1000)` 失败 |

要验证跳过的作用范围，可将 `limit` 的第二条规则换成下面的声明。

```php
new WhenFieldIn(
    field: 'mode',
    values: [1],
    then: [new SkipIfIn([1001], strict: true), new Max(500)],
    else: [new Max(100)],
    strict: true,
)
```

表中最后一行只跳过分支内的 `Max(500)`，仍会在外层 `Max(1000)` 失败。把同一条 `SkipIfIn` 移到最外层则会跳过整组。

下面的凭据示例分别声明两个分支，允许同名规则出现在不同组。模式 1 要求提交凭据并满足长度，其他模式允许不填，但主动提交的非 `null` 凭据仍需满足长度。

```php
class CredentialRequest extends AbstractDto
{
    #[Param]
    public int $mode;

    #[Param(validate: [
        new WhenFieldIn(
            field: 'mode',
            values: [1],
            then: [new Required(), new MinLength(10)],
            else: [new Optional(), new MinLength(10)],
            strict: true,
        ),
    ])]
    public ?string $certificate = null;
}
```

| `certificate` 输入 | `mode=1`，执行 `then` | `mode=0`，执行 `else` |
| --- | --- | --- |
| 缺键或显式 `null` | `Required` 失败 | `Optional` 跳过分支，交付 `null` |
| `""` | `Required` 通过，`MinLength` 失败 | `Optional` 未命中，`MinLength` 失败 |
| `"1234567890"` | 通过 | 通过 |

<a id="cases"></a>
## 业务组合验收

### 条件必填与格式校验

当多个字段共同决定是否必填时，先用 `RequiredWith` 或 `RequiredWithout` 判断提交要求，再用 `WhenIn` 只对非 `null` 值校验格式。例如提交了银行卡号或银行名称中的任一非空值，就必须同时提交至少 6 字节的凭据。两项都未填写时可省略凭据，主动填写仍要检查长度。

```php
class BankRequest extends AbstractDto
{
    #[Param]
    public ?string $bankCard = null;

    #[Param]
    public ?string $bankName = null;

    #[Param(validate: [
        new RequiredWith(['bankCard', 'bankName']),
        new WhenIn([null], else: [new MinLength(6)], strict: true),
    ])]
    public ?string $credential = null;
}
```

若业务规定只有银行卡号和银行名称都非空时才能省略凭据，将第一条规则换成 `new RequiredWithout(['bankCard', 'bankName'])`。下表两列分别使用这两种写法。

| 卡号和银行名称 | `credential` | `RequiredWith` 组合 | `RequiredWithout` 组合 |
| --- | --- | --- | --- |
| 两项都缺失 | 缺键或 `null` | 通过 | 必填失败 |
| 仅卡号有值 | 缺键或 `null` | 必填失败 | 必填失败 |
| 两项都有非空值 | 缺键或 `null` | 必填失败 | 通过 |
| 两项都缺失 | `''` | 长度失败 | 必填通过，长度失败 |
| 仅卡号有值 | `''` | 必填通过，长度失败 | 必填通过，长度失败 |
| 两项都有非空值 | `'abc'` | 长度失败 | 长度失败 |
| 任意组合 | `'abcdef'` | 通过 | 通过 |

`WhenIn` 只控制长度检查，不跳过同组的必填规则。这里显式写出默认值 `strict: true`，防止空串与 `null` 宽松匹配后漏掉长度检查。即使条件必填已触发，提交 `''` 也由 `MinLength` 报错。同组仍禁止将 `Optional()` 与 `Required*` 搭配。

### 条件必填与清空权限

```php
class UpdatePermissions extends AbstractDto
{
    #[Param(validate: [new InArray([0, 1], strict: true)])]
    public int $mode;

    #[Param(validate: [new RequiredIf('mode', 1, strict: true)])]
    #[ListItems(type: ParamType::INT)]
    public ?array $permissions = null;
}
```

| JSON 输入 | 结果 |
| --- | --- |
| `{"mode":0}` | 条件未触发，交付 `null`，`hasProvided('permissions')` 为 `false` |
| `{"mode":1}` 或 `{"mode":1,"permissions":null}` | `RequiredIf` 失败 |
| `{"mode":1,"permissions":[]}` | 通过，`toArray(AbstractDto::FILTER_PROVIDED, only: ['permissions'])` 返回 `['permissions' => []]`，业务可清空权限 |
| `{"mode":1,"permissions":["7"]}` | 通过，交付 `[7]` |
| `{"mode":1,"permissions":["x"]}` | 在 `permissions[0]` 转换失败，尚未执行 `RequiredIf` |

### 统计范围决定可用字段

下游统计要求通道编号非零，商户编号必须为空。下例用普通形参表达这两项条件，省略其他查询字段。分支只负责输入约束，模块权限和数据归属仍由业务检查。

```php
#[Api(allowMethod: HttpMethod::POST, paramFrom: [ParamFrom::GET, ParamFrom::POST])]
public function successRate(
    #[Param(validate: [new InArray(['merchant', 'agent'])])]
    string $statisticsScope = 'merchant',

    #[Param(validate: [new WhenFieldIn(
        field: 'statisticsScope', values: ['agent'],
        then: [new Required(), new Different(0)],
    )])]
    ?int $cId = null,

    #[Param(validate: [new WhenFieldIn(
        field: 'statisticsScope', values: ['agent'],
        then: [new Equal(null)],
    )])]
    ?int $merchantId = null,
): void {
    // 按统计范围检查权限和数据归属，再查询统计结果。
}
```

`Different(0)` 排除零，若要求正整数则改用 `Min(1)`。`Equal(null)` 限制解析值，允许缺键和显式 `null`。如果要求有效缺键，可改用 `Func` 查询 `isMissing()`。若必须先拒绝无权限的请求，再报告字段冲突，应把相应检查放在业务要求的执行阶段，参见[执行顺序](controller.md#dispatch)。


### 默认值与提交状态的对照

例如 `int $limit = 0` 同时声明 `Min(1)` 和下列一种跳过规则。同级 `mode` 已声明但未提交。

| 跳过规则 | 缺少 `limit`，默认值为 `0` | 显式提交 `limit=0` |
| --- | --- | --- |
| `Optional` | 解析值非 `null`，`Min(1)` 失败 | `Min(1)` 失败 |
| `SkipIfEmpty` | 默认值 `0` 非空，`Min(1)` 失败 | `0` 非空，`Min(1)` 失败 |
| `OptionalIfFieldUnset('mode')` | 两个字段均未设置，跳过并交付 `0` | 当前字段已设置，`Min(1)` 失败 |

只有最后一行在缺键时跳过，默认值 `0` 不进入 `FILTER_PROVIDED`。若改为 `int $limit = 5` 配合 `SkipIfEmpty()` 和 `Min(10)`，缺键和显式提交 `5` 均在 `Min` 失败。

例如 `#[Param] public ?int $mode = 0;` 与 `#[Param] public ?string $text = null;` 属于同一 DTO。对 `text` 分别单独使用以下两条规则，且请求均省略 `text`。

- 规则 A 为 `new RequiredIf('mode', 0, strict: true)`，要求客户端实际提交匹配值才触发。
- 规则 B 为 `new WhenFieldIn('mode', [0], then: [new Required()], strict: true)`，按生效值选择分支。

| 输入 | `mode` 解析值 | `mode.hasSet` | 规则 A | 规则 B |
| --- | --- | --- | --- | --- |
| `{}` | `0` | false | 通过 | 失败 |
| `{"mode":null}` | `null` | false | 通过 | 通过 |
| `{"mode":0}` 或 `{"mode":"0"}` | `0` | true | 失败 | 失败 |
| `{"mode":1}` | `1` | true | 通过 | 通过 |

若改为对 `text` 使用 `OptionalIfFieldUnset('mode')`，前两行都会跳过本组。两行的 `FILTER_PROVIDED` 结果分别为 `[]` 和 `['mode' => null]`。跳过判定看 `hasSet`，导出看 `!fieldMissing`。

### 同级金额区间

订单金额区间的两端都缺失时不更新，均为 `0` 时表示不限。启用限制时必须同时提交上下限，并满足 `0 < minOrderAmount < maxOrderAmount`。保留 `0` 参与分支判断。

多个支付渠道共用相同字段和校验时，用 PHP Trait 一起复用。字段作为使用该 Trait 的 DTO 自身属性参与扫描，无需额外的规则集合注解。

<details>
<summary>查看代码 · 用 Trait 复用同级金额区间规则</summary>

```php
trait HasOrderAmountLimit
{
    #[Param(
        treatAsMissing: [null, ''],
        validate: [new OptionalIfFieldUnset('maxOrderAmount'), new Min(0)],
    )]
    public ?int $minOrderAmount = null;

    #[Param(
        treatAsMissing: [null, ''],
        validate: [
            new OptionalIfFieldUnset('minOrderAmount'),
            new Min(0),
            new WhenFieldIn(
                field: 'minOrderAmount',
                values: [0],
                then: [new Equal(0, strict: true)],
                else: [new GreaterThanField('minOrderAmount')],
                strict: true,
            ),
        ],
    )]
    public ?int $maxOrderAmount = null;
}

class OrderLimits extends AbstractDto
{
    use HasOrderAmountLimit;
}

class UpdateMerchantLimits extends AbstractDto
{
    use HasOrderAmountLimit;

    #[Param(validate: [new Min(1)])]
    public int $merchantId;
}
```

</details>

本例将原始 `null` 和空串视为缺失。处理后两端都缺失时不更新，只有一端有值时校验失败。`'0'` 与 `0` 经过整数转换后组成合法的零值区间。`0 / 100` 和 `10 / 10` 均失败，`10 / 20` 通过。

`OrderLimits` 接收 `{"minOrderAmount":10,"maxOrderAmount":20}`，`UpdateMerchantLimits` 另传 `"merchantId":7`。两者都在各自的同级字段中查找上下限。第二个 DTO 更新时使用 `only: ['minOrderAmount', 'maxOrderAmount']` 排除定位字段，得到相同的两项更新值。

### 嵌套对象的同级边界

```php
class PriceRangeDto extends AbstractDto
{
    #[Param(key: 'min-price')]
    public int $minPrice;

    #[Param(key: 'max-price', validate: [new GreaterThanField('minPrice')])]
    public int $maxPrice;
}

class PriceRequest extends AbstractDto
{
    #[Param]
    public int $basePrice;

    #[Param]
    public PriceRangeDto $standard;

    #[Param]
    #[ListItems(PriceRangeDto::class)]
    public array $ranges;
}
```

| 规则所在字段 | 引用目标 | 结果 |
| --- | --- | --- |
| `standard.maxPrice` | `minPrice` | 允许，只读取 `standard.minPrice` |
| `ranges[1].maxPrice` | `minPrice` | 允许，只读取 `ranges[1].minPrice` |
| `standard.maxPrice` | `basePrice` | 拒绝，不能向上查找父对象字段 |
| `basePrice` | `standard.minPrice` | 拒绝，不能向下读取子对象字段 |
| `ranges[1].maxPrice` | `ranges[0].minPrice` | 拒绝，不能跨列表元素比较 |
| `ranges[1].maxPrice` | `min-price` | 拒绝，外部读取键不参与内部引用 |

表中路径用于说明字段位置。若第二个区间的上限不大于下限，`ParamValidateFail` 报告外部路径 `ranges[1].max-price`。该路径只用于定位错误，不能作为规则的引用目标。

<a id="strict"></a>
## 比较与跳过边界

| 已确定的行为 | 验收场景 |
| --- | --- |
| 支持 `strict` 的规则默认开启严格比较 | `?int $status = null` 仅声明 `InArray([0, 1])`，显式 `null` 失败。表单 `"0"` 转为整数后通过。仅将该条规则改为 `strict: false` 时，`null` 宽松命中 `0` |
| `SkipIfEmpty` 只判断解析值 | 仅 `null`、`''`、`[]` 命中。缺键补入 `5` 后仍执行 `Min(10)` 并失败 |
| 非可空嵌套 DTO 允许跳过规则 | `Optional`、`SkipIfEmpty` 及自定义跳过条件都只结束本组。缺键仍自动创建并检查子字段，显式 `null` 仍不能交付，非法容器在规则前失败 |

<a id="rules"></a>
## 内置验证器对照表

5.x 提供 **66 条内置规则**，其中[必填与跳过](#presence)包含 5 条必填与非空规则、7 条跳过规则，[条件分支](#branches)包含 2 条规则。其余 52 条按场景列在下方。

下表省略 `new`，每行单独执行。通过与失败列给出**验证器收到的解析值**，只表示该规则的结果。比如 `int` 字段原始输入 `"1"` 会先转成 `1`，`string` 字段的 `"1"` 仍是字符串。类型转换及最终交付见[类型转换](binding.md#conversion)。

<a id="configuration"></a>
### 验证器构造参数检查

验证器在构造时检查自身配置，错误抛出 `Annotation`。通过 `AnnotationChecker::check()` 扫描时，异常包含字段位置。运行时收到不合法的字段值仍按相应规则校验失败。独立规则之间不推断数值关系，例如 `Min(10)` 和 `Max(5)` 不做组合分析。

| 声明 | 允许 | 构造失败 |
| --- | --- | --- |
| `Regex` 对空串执行一次匹配，返回 0 或 1 均有效 | `Regex('/^a$/')`、`Regex('/^$/')` | `Regex('^[a-z]+$')`、`Regex('/[a-z/')` |
| `Min`、`Max`、`Between` 的边界必须有限，区间允许两端相等 | `Between(-10, -1)`、`Between(0, 0)` | `Min(-INF)`、`Max(NAN)`、`Between(10, 5)` |
| 字节数、元素数和字符数的长度配置均为非负整数，区间要求 `min <= max` | `Length(0)`、`BetweenMbLength(0, 0)` | `MinLength(-1)`、`MaxMbLength(-1)`、`BetweenLength(2, 1)` |
| `Date`、`DateAfter`、`DateBefore` 的目标经 PHP 解析后必须有年月日，且无错误和警告 | `Date('2024-02-29')` | `Date('2026-02-30')`、`DateAfter('invalid')`、`DateBefore('12:00:00')` |

<a id="sets"></a>
## 集合、枚举与相等

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `InArray([0, 1], strict: true)` | 状态必须属于白名单 | `0` | `2` |
| `NotInArray([0, -1], strict: true)` | 禁止保留编号 | `1` | `0` |
| `Equal(1, strict: true)` | 协议版本须完全相等 | `1` | `'1'` |
| `Different(0, strict: true)` | 排除一个特定值 | `1` | `0` |
| `Enum(OrderStatus::class, strict: true)` | 校验值枚举，[类型转换](binding.md#conversion)的 `OrderStatus` 包含整数值 `0`、`1`、`2` | `1` | `'1'` |

无值枚举按区分大小写的成员名匹配。`Enum` 只校验，不将标量转成枚举实例。希望交付标量时仍可写 `#[Param(validate: [new Enum(OrderStatus::class)])] int $status`。直接声明 `OrderStatus $status` 时无需重复此规则。

内置验证器的比较参数由业务按解析值的类型填写。例如 `WhenFieldIn('status', [OrderStatus::Paid->value], …)` 可以严格匹配整数 `1`，传 `[OrderStatus::Paid]` 则不能命中。直接 JSON 编码可能把两组参数都显示为 `[1]`，文档按[字段示例输出](document.md#output)区分展示。框架不递归改写比较参数，文档生成也不验证条件能否命中。

`Equal` 与 `Different` 的比较参数为 `string|int|float|bool|null $compare`，保留传入的类型。具名调用使用 `new Equal(compare: 1)`、`new Different(compare: null)`。两条规则的文档参数名为 `compare`，规则说明和错误消息模板均用 `{compare}`。例如 `Equal(true, strict: true)` 接受布尔值 `true`，拒绝整数 `1`。`Different(false, strict: true)` 拒绝布尔值 `false`，接受整数 `0`。`Different(null, strict: true)` 拒绝 `null`，接受空串。比较参数的类型与[类型转换](binding.md#conversion)的请求字段转换相互独立。

所有支持 `strict` 的规则默认 `true`。按转换后的类型严格比较，业务需要宽松比较时在对应规则显式写 `strict: false`。涉及 `InArray`、`NotInArray`、`Equal`、`Different`、`Enum`、`EqualToField`、`DifferentFromField`、`SkipIfIn`、`WhenIn`、`WhenFieldIn`、`RequiredIf`、`OptionalIfFieldIn`、`OptionalUnlessFieldIn`。这个开关不改变输入转换和 `treatAsMissing`、`treatAsNull` 的严格匹配。

以集合 `[0]` 为例，`InArray` 命中即通过，`NotInArray` 命中即失败，`SkipIfIn` 命中跳过本组，`WhenIn` 命中选 `then`。下表只比较值，涉及 `hasSet` 的规则还须满足[规则组](#groups)对应的前提。

| 字段声明 | 原始输入 | 解析值 | `strict: false` | `strict: true` |
| --- | --- | --- | --- | --- |
| `int $x = 0` | 缺键或 `"0"` | `0` | 命中 | 命中 |
| `string $x` | `"0"` | `'0'` | 命中 | 未命中 |
| `?int $x = null` | 显式 `null` | `null` | 命中 | 未命中 |
| `bool $x` | `false` | `false` | 命中 | 未命中 |
| `float $x` | `"0"` | `0.0` | 命中 | 未命中 |
| `string $x` | `"00"` | `'00'` | 命中 | 未命中 |
| `string $x` | `""` | `''` | 未命中 | 未命中 |

例如浮点字段比较零值使用 `Equal(0.0)`。编码字段用 `string` 保留前导零，白名单也写字符串。整数值枚举的 `Enum(OrderStatus::class)` 接受整型字段转换后的 `1`，不接受字符串字段的 `'1'`。

### 用枚举表示订单状态

沿用[类型转换](binding.md#conversion)的 `OrderStatus`。支付回调在已支付时要求提供流水号。`WhenFieldIn` 严格匹配整数 `1`，业务直接使用枚举成员。

```php
class PaymentNotice extends AbstractDto
{
    #[Param]
    public OrderStatus $status;

    #[Param(validate: [
        new WhenFieldIn(
            field: 'status',
            values: [OrderStatus::Paid->value],
            then: [new Required(), new NotEmpty()],
        ),
    ])]
    public ?string $transactionNo = null;
}

$notice = PaymentNotice::validate(['status' => '1', 'transactionNo' => 'T123']);
$notice->status;              // OrderStatus::Paid
$notice->toArray()['status']; // 1
```

`status='0'` 时可以省略流水号。`status='1'` 时，流水号缺失或为 `null` 触发 `Required`，空串触发 `NotEmpty`。`status=99` 在分支执行前报 `type.enum`。若改用上文的 `int` 加 `Enum`，同一输入报 `rule.Enum`。

<a id="number"></a>
## 数值、精度与金额

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Integer()` | 接受范围同[类型转换](binding.md#conversion)的 `int`，整数或通过 `FILTER_VALIDATE_INT` 的十进制整数字符串 | `'12'`、`0` | `'01'`、`1.5`、`true` |
| `IsFloat()` | 接受范围同[类型转换](binding.md#conversion)的 `float`，允许科学计数法，要求结果有限 | `'1.25'`、`'1e3'`、`0` | `'1e999'`、`INF`、`true` |
| `IsNumeric()` | 数字或数值字符串，允许科学计数法 | `'1e3'` | `'12元'` |
| `IsBool()` | 与[类型转换](binding.md#conversion)的 `bool` 接受范围一致，校验不改变值 | `false`、`1`、`'0'`、`'TRUE'`、`'false'` | `2`、`1.0`、`'yes'`、`' false '`、`''` |
| `AllDigital()` | 仅含数字的编码，保留前导零时用字符串 | `'0012'` | `'-12'` |
| `Min(10)` | 最低金额，含下界 | `10` | `9` |
| `Max(100)` | 单页条数，含上界 | `100` | `101` |
| `Between(1, 10)` | 闭区间内的数量 | `1` | `11` |
| `MultipleOf(5)` | 以正整数 5 为步长的整数数量 | `15`、`'15'`、`0`、`-5` | `16`、`1.5`、`true` |
| `Decimal(2)` | 金额或比率，最多两位小数，允许整数 | `'12.50'` | `'12.501'` |

**数值边界。** `Min`、`Max`、`Between` 在构造时检查固定边界，运行时检查当前值。`GreaterThanField` 和 `LessThanField` 同时检查当前值与关联字段。五条规则都按校验阶段收到的值判断，不改写字段。

- 整数和纯十进制整数字符串按整数精度比较。整数字符串允许正负号和前导零，数值必须在 `PHP_INT_MIN` 到 `PHP_INT_MAX` 之间。任一端越界时当前规则失败，即使只检查下限或上限。
- 涉及有限浮点数、带小数点或指数的数值字符串时，按 PHP 浮点精度比较。数值字符串仍须通过[有限数值检查](binding.md#conversion)。`null`、布尔值、非数值字符串、数组、对象、`INF` 和 `NAN` 均失败。

`Decimal` 只校验格式和小数位数。精确比较超大整数或高精度小数时，请用字符串保留原值，交给[自定义验证器](#custom-rules)处理。

`MultipleOf` 的步长必须是正整数，`0` 或负数在扫描时抛 `Annotation`。被检查的值按[类型转换](binding.md#conversion)的 `int` 规则判断，仅对通过的整数做取余，拒绝浮点数和小数字符串，不截断。以分为单位的金额可以使用 `MultipleOf(5)` 表达每 5 分一个步长。

| 场景 | 预期 |
| --- | --- |
| `Max(10)` 收到 `null`，`Min(0)` 收到 `'abc'`，`Between(0, 1)` 收到 `false` | 各自在该规则失败。可空字段希望放过 `null` 时显式加 `Optional` |
| `Between(0, 10)` 收到 `'1e1'`、`'1e999'` | 前者按 10 通过，后者失败 |
| 64 位 PHP 下，`string` 字段收到 `'9223372036854775808'` | `Min(0)`、`Max(PHP_INT_MAX)` 和 `Between(PHP_INT_MIN, PHP_INT_MAX)` 分别失败。改用 `int` 字段时，绑定阶段先报 `type.int` |
| 当前值或关联字段为 `'-9223372036854775809'`，另一端为 0 | `GreaterThanField`、`LessThanField` 均失败 |
| 64 位 PHP 下，`string` 字段分别传入 `'9007199254740992'` 和 `'9007199254740993'`，上界为整数 `9007199254740992` | 独立测试各规则。`Max(9007199254740992)` 和 `Between(0, 9007199254740992)` 只接受前者。`Min(9007199254740993)` 和 `GreaterThanField('base')`（`base` 为上界）只接受后者。两次解析值仍为字符串 |
| `MultipleOf(5)` 收到 `'15'`、`15.0`、`'15.5'` | 仅第一项通过。声明 `MultipleOf(0)` 或 `MultipleOf(-5)` 时不进入请求绑定 |

**金额与比率共用 `Decimal(int $precision)`。** `precision` 必填，表示最大小数位数，负数在扫描时拒绝。按规则收到的解析值判断，不舍入、不截断。

- `int` 直接通过。`string` 按十进制原文计数，保留末尾的零。允许负号，须有整数部分，小数点后至少有一位数字，禁止指数写法。
- 有限 `float` 按能还原该数值的十进制表示计算小数位数。格式化产生的指数按十进制移位计算，忽略格式化补出的零。此判断不依赖 PHP 的 `precision` 或 `serialize_precision` 设置。非有限浮点数和其他类型均失败。

| 解析值 | `Decimal(0)` | `Decimal(2)` |
| --- | --- | --- |
| `'100'`、`100`、`100.0` | 通过 | 通过 |
| `'100.0'`、`'100.00'`、`'-100.01'` | 失败 | 通过 |
| `'100.001'`、`'100.'`、`'1e3'` | 失败 | 失败 |
| 浮点数 `1.230000000000001` | 失败 | 失败 |

浮点数 `0.00001` 通过 `Decimal(5)`，在 `Decimal(4)` 失败。字符串 `'1e-5'` 在两者下均失败。若字段声明为 `float`，字符串 `'1e-5'` 会在执行规则前转换为浮点数 `0.00001`。

```php
class AmountRequest extends AbstractDto
{
    #[Param(validate: [new Decimal(2), new Min(0)])]
    public string $amount;
}
```

上例中 `'-100.01'` 通过精度检查，在 `Min(0)` 失败。JSON 布尔值 `true` 不能转成金额 `'1'`，转换阶段立即失败，不执行 `Decimal` 或 `Min`。需要保留输入格式时，客户端传字符串，字段也声明为 `string`。JSON 数字解码或 `float` 转换可能丢失末尾的零和原始指数写法。必须恰好两位小数时使用 `Regex`。若按最小货币单位传整数，可直接声明 `int` 并配合 `Min(0)`。

**金额要求精确到输入文本时**，仅声明 `string` 仍允许数值转换。JSON 浮点数可能在转换前已损失精度，`Decimal` 无法恢复原文。以下写法用[字段预处理](binding.md#handler)的严格调用限制解码后的输入类型，不改变通用转换规则。

```php
final class AmountInput
{
    public static function text(string $value): string
    {
        return $value;
    }
}

final class PaymentAmount extends AbstractDto
{
    #[Param(
        preHandler: [AmountInput::class, 'text'],
        validate: [new Required(), new Decimal(2), new Min(0)],
    )]
    public string $amount;
}
```

JSON `"19.90"` 和表单 `amount=19.90` 都保留 `'19.90'`。JSON 数字 `19.90`、`10.00000000000001` 和 `19` 在 `input.preHandler` 失败，字符串 `"19.901"` 在 `Decimal` 失败，显式 `null` 跳过处理器后在 `Required` 失败。处理器只看解码后的类型，超大整数字面量可能已按[JSON 容器形态](binding.md#json)解码为字符串。

**浮动金额的文本格式。** 商户配置若允许负数、用 `0` 关闭浮动，并要求整数部分 1～8 位、小数部分最多两位，可在 `string` 字段声明 `#[Param(validate: [new Regex('/^-?[0-9]{1,8}(?:\.[0-9]{1,2})?$/D')])]`。表单 `'0'`、`'-0.01'`、`'99999999.99'` 通过，`'1.234'`、`'1e2'` 和 `'000000001.00'` 失败。最后一项数值为 1，整数部分却有九位。`Decimal(2)` 约束小数位数，`Between` 约束数值范围，两者组合也不能表达整数部分的文本长度。

<a id="format"></a>
## 字符、格式与长度

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `Alpha()` | 纯英文字母 | `'Ab'` | `'A1'` |
| `AlphaNum()` | 英文字母或数字 | `'A1'` | `'A-1'` |
| `AlphaDash()` | 英文字母、短横线或下划线，排除数字 | `'a_b-c'` | `'a_1'` |
| `Regex('/^P[0-9]{3}$/D')` | 自定义订单编码 | `'P001'` | `'P01'` |
| `IsEmail()` | 通知邮箱 | `'a@example.com'` | `'a@'` |
| `IsUrl()` | 默认按 `FILTER_VALIDATE_URL` 校验，不另限协议。传 `['https']` 时仅允许 HTTPS，协议名忽略大小写 | 默认接受 `'http://example.com'`，限定后接受 `'https://example.com'` | 默认拒绝 `'example.com'`，限定后拒绝 `'http://example.com'` |
| `IsIp()` | 默认 `ANY` 接受 IPv4 和 IPv6，`'IPV4'`、`'IPV6'` 只接受相应版本 | 默认接受 `'192.0.2.1'`、`'::1'` | `IsIp('IPV4')` 拒绝 `'::1'`，`IsIp('IPV6')` 拒绝 `'192.0.2.1'` |
| `IsDomain()` | 域名及顶级域名格式 | `'example.com'` | `'localhost'` |
| `IsPhoneNumber()` | 11 位手机号，前两位为 13 至 19（`1[3-9]`） | `'13800138000'` | `'12800138000'` |
| `Length(3)` | 固定字节数或元素数 | `'中'` | `'中文'` |
| `MinLength(2)` | 至少两个元素 | `[1, 2]` | `[1]` |
| `MaxLength(2)` | 至多两个字节 | `'ab'` | `'中'` |
| `BetweenLength(2, 4)` | 字节数或元素数在闭区间内 | `'abcd'` | `'a'` |
| `MbLength(2)` | 固定字符数 | `'中文'` | `'中'` |
| `MinMbLength(2)` | 最少字符数 | `'中文'` | `'中'` |
| `MaxMbLength(2)` | 最多字符数 | `'中文'` | `'中文名'` |
| `BetweenMbLength(2, 4)` | 字符数在闭区间内 | `'中文名'` | `'中'` |

长度示例采用 UTF-8。普通长度规则对数组计算元素数，`Mb` 系列按字符计数。数字按其字符串形式计算长度。

两个边界共用一条错误消息时可写 `Between(1, 50)`，需要分别提示下限和上限时写 `Min(1)`、`Max(50)`。字节数和字符数的区间规则同理。

<a id="dates"></a>
## 同级比较与日期时间

数值和相等比较假定同级 `base=10`。日期示例统一使用 UTC，`start='2025-01-01 00:00:00'`，`end='2025-01-02 00:00:00'`。同级比较读取解析值，包含默认值。数值大小比较要求两端均为数值。

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `GreaterThanField('base')` | 上限严格大于下限 | `11` | `10` |
| `LessThanField('base')` | 下限严格小于上限 | `9` | `10` |
| `EqualToField('base', strict: true)` | 两次录入一致 | `10` | `'10'` |
| `DifferentFromField('base', strict: true)` | 新旧值必须不同 | `11` | `10` |
| `Date('2025-01-01')` | 按各自时区比较，年月日相同即通过 | `'2025-01-01 12:00:00'` | `'2025-01-02'` |
| `DateFormat('Y-m-d')` | 日期合法且文本完全符合格式 | `'2024-02-29'` | `'2025-02-29'`、`'2025-3-1'` |
| `DateAfter('2025-01-01')` | 晚于固定时间 | `'2025-01-02'` | `'2025-01-01'` |
| `DateBefore('2025-01-02')` | 早于固定时间 | `'2025-01-01'` | `'2025-01-02'` |
| `DateAfterField('start')` | 结束时间晚于起点 | `'2025-01-01 00:00:01'` | `'2025-01-01 00:00:00'` |
| `DateBeforeField('end')` | 起点早于结束时间 | `'2025-01-01'` | `'2025-01-02'` |
| `DateDiffWithField('start', 60)` | 查询跨度满足 `0 ≤ 当前时间 − start < 60 秒` | `'2025-01-01 00:00:59'` | `'2025-01-01 00:01:00'` |
| `Timestamp()` | 可按整数秒解析并往返的 Unix 时间戳 | `1700000000` | `'1700000000.5'` |
| `TimestampAfter('1700000000')` | 时间戳严格晚于阈值 | `1700000001` | `1700000000` |
| `TimestampBefore('1700000000')` | 时间戳严格早于阈值 | `1699999999` | `1700000000` |

**日期比较。** `Date`、`DateBefore`、`DateAfter` 及三条跨字段日期规则要求两端均为非空字符串，PHP 的 `date_parse()` 结果须有年、月、日，且无错误和警告。`'2025-02-29'` 在 `Date('2025-03-01')` 和 `DateAfter('2025-02-28')` 下均失败。PHP 可以补全缺省的日，也能解析带日期的相对表达式。例如 `'2025-01'` 和 `'2024-12-31 +1 day'` 都能通过 `Date('2025-01-01')`。比较只用于判断，交付时保留进入校验阶段的字符串。

**日期格式。** `DateFormat` 要求按指定格式解析时无错误和警告，重新格式化后与输入完全一致。`DateFormat('Y-m-d')` 接受 `'2025-01-01'`，拒绝上面两种写法。需要同时限制格式和先后顺序时，两个字段各自校验格式，再在结束字段上比较。见[订单查询示例](../guide/validation.md#dates)。

`Date` 按输入与目标各自时区的年月日比较，不先转到服务器时区。`DateAfter`、`DateBefore` 及对应的两条同级比较规则按实际时刻严格比较，保留小数秒精度（至微秒）。未指定时区时，使用校验时的 PHP 默认时区。规则保留目标原文，避免将首次扫描时的默认时区固化到缓存。

例如 `2026-12-24T01:30:00+08:00` 和 `2026-12-23T17:30:00Z` 表示同一时刻。无论服务器在 UTC 还是上海，只有前者通过 `Date('2026-12-24')`。以后者作目标，前者在 `DateAfter` 和 `DateBefore` 下均失败。

`DateDiffWithField` 的上限 `seconds` 必须是正整数。传入 `0` 或负数时，构造规则即抛出 `Annotation`。校验按实际经过时间比较，允许两个时刻相等，拒绝负间隔和达到上限的间隔。时区偏移或夏令时变化不改变这一约定。例如起点为 `00:00:00.900`、上限为 60 秒时，同日同一时区的 `00:00:00.100` 失败，`00:01:00.899999` 通过，`00:01:00.900` 失败。

**时间戳。** `Timestamp`、`TimestampAfter` 和 `TimestampBefore` 均要求合法的整数秒时间戳，支持整数及整数字符串。浮点数、小数文本、科学计数法和超出范围的值均失败。例如 `TimestampAfter('1700000000')` 接受 `1700000001`，拒绝 `1700000000.5`、`'1e11'` 和 `'1e999'`。使用时间戳比较规则时无需额外声明 `Timestamp()`。

**动态时间阈值。** `TimestampBefore` 和 `TimestampAfter` 的比较阈值可用固定整数秒，也可用以 `now` 开头、PHP `strtotime` 支持的相对时间表达式，例如 `'now +30sec'`、`'now +30 seconds'` 和 `'now -30 seconds'`。只有规则声明的阈值可以使用表达式，客户端字段仍须满足上面的整数秒约束。

```php
#[Param(
    from: ParamFrom::JSON,
    validate: [new TimestampBefore('now +30sec')],
)]
public int $timestamp;
```

上例用于请求签名的时间检查，只限制上界。若还要限制过早的请求，可同时声明 `new TimestampAfter('now -30 seconds')`。两个比较均不含边界。无效阈值属于声明错误，扫描时抛出 `Annotation`。动态阈值只缓存表达式，每次执行规则时相对于当时的时间求值，不缓存扫描时或上一次执行的结果。

| 同一份规则定义 | 验证时刻（Unix 秒） | 输入 `timestamp` | 预期 |
| --- | --- | --- | --- |
| `TimestampBefore('now +30sec')` | `1700000000` | `1700000029` / `1700000030` | 前者通过，后者等于上界，失败 |
| 复用上行定义 | `1700000001` | `1700000030` | 上界变为 `1700000031`，通过 |
| `TimestampAfter('now -30 seconds')` | `1700000000` | `1699999970` / `1699999971` | 前者等于下界，失败，后者通过 |
| `TimestampBefore('now +30sec')` | 任意 | `'now'` / `'1e3'` | 均不符合整数秒要求 |

<a id="other"></a>
## 结构、去重、上传与自定义

| 规则 | 使用场景与条件 | 通过 | 失败 |
| --- | --- | --- | --- |
| `IsObject()` | JSON 对象或非列表的 PHP 数组 | `['id' => 1]` | `[1, 2]` |
| `IsList()` | JSON 列表或从下标 0 开始的连续 PHP 列表 | `[1, 2]` | `['id' => 1]` |
| [`DistinctInArray()`](binding.md#distinct) | 数组元素只能是整数或字符串，转换后类型和值均相同才算重复 | `[1, '1']`、`['001', '1']` | `[1, 1]`、`['1', '1']`、`[null]`、`[false]` |
| `DistinctInString()` | 默认按英文逗号分隔，按原字符串比较，不裁剪。可指定非空分隔符 | `'a,b'`、`'a, a'` | `'a,a'`，指定分隔符 `'/'` 时 `'a/a'` 也失败 |
| `IsFile()` | 要求有效的上传文件对象且上传成功。`maxSize` 按字节计，`allowExt` 填写不带点的扩展名，构造时统一转小写，匹配文件名时忽略 ASCII 大小写。分别省略时不限制大小或扩展名 | 默认接受成功上传的 `a.jpg`。`IsFile(maxSize: 1024, allowExt: ['PnG'])` 接受 1024 字节的 `a.PNG` 和 `a.png` | 默认拒绝路径字符串。上述限制下拒绝 1025 字节的 `a.png` 或 512 字节的 `a.jpg` |
| `Func([OrderRules::class, 'valid'])` | 自定义校验，示例回调要求当前值为正偶数 | `2` | `3` |

**容器形态。** `IsObject` 与 `IsList` 分别以 `$request->containerType() === 'object'` 和 `$request->containerType() === 'list'` 判断。嵌套 DTO 和 `ListItems` 在准备输入时检查对应形态。当 JSON 输入未被替换时，按[JSON 容器形态](binding.md#json)区分对象和列表，包括空对象和只有数字键的对象。XML 按[XML 字段映射](sources.md#xml)映射，空对象与空包装列表分别为 `object` 和 `list`。处理器返回新值时，以返回值的形态为准。返回 `stdClass` 表示对象，返回 PHP 数组按下述数组规则判定。业务规则读取对象数据时仍使用 PHP 数组。若改用默认值或 `null`，按替换后的值判断，`null` 既非对象也非列表。仅有 PHP 数组时，默认把从下标 0 开始的连续整数键数组及空数组视为列表，其余数组按对象判断。

**业务数组校验的空对象。** `SomeDto::validate($data)` 在预处理和空值匹配后，若嵌套 DTO 属性或 DTO 列表中的单个元素仍为 `[]`，按空对象进入子层。嵌套 DTO 字段的 `IsObject()` 为真、`IsList()` 为假，普通规则仍看到 `[]`，`NotEmpty()` 仍失败。非空连续列表不能代替对象。普通 `array` 和整个 `ListItems` 的 `[]` 仍是空列表。HTTP 中未被输入处理替换的 JSON `[]` 始终按列表识别。

普通业务规则使用解析值。JSON 对象和列表在 `Func` 的校验上下文中均为 PHP 数组，普通长度规则按当前层的元素个数计算。标量、`null`、上传文件的 `containerType()` 均为 `null`，两条结构规则都失败。缺键且即将自动创建的子 DTO 在父层规则中仍为 `null`。下表以 `#[Param] public array $extra;` 为例，各规则独立执行。

| 字段输入 | `value()` | `containerType()` | `NotEmpty()` | `Length(1)` | `IsObject()` | `IsList()` |
| --- | --- | --- | --- | --- | --- | --- |
| JSON `{}` | `[]` | `'object'` | 失败 | 失败 | 通过 | 失败 |
| JSON `[]` | `[]` | `'list'` | 失败 | 失败 | 失败 | 通过 |
| JSON `{"a":1}` | `['a' => 1]` | `'object'` | 通过 | 通过 | 通过 | 失败 |
| JSON `{"0":"a"}` | `[0 => 'a']` | `'object'` | 通过 | 通过 | 通过 | 失败 |
| JSON `["a"]` | `[0 => 'a']` | `'list'` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `[]` | `[]` | `'list'` | 失败 | 失败 | 失败 | 通过 |
| 仅有 PHP 数组 `[0 => 'a']` | `[0 => 'a']` | `'list'` | 通过 | 通过 | 失败 | 通过 |
| 仅有 PHP 数组 `['id' => 1]` | `['id' => 1]` | `'object'` | 通过 | 通过 | 通过 | 失败 |

普通 `#[Param] array` 需要限制容器形态时才额外使用这两条规则。嵌套 DTO 和 `#[Param] #[ListItems]` 自带结构检查，无需重复声明。[字段声明](binding.md#attributes)的结构绑定要求始终有效。

`IsObject` 只检查输入形态。普通 `array` 字段接收 JSON `{}` 或 `{"0":"a"}` 后，PHP 数组再编码可能得到 `[]` 或 `["a"]`。`toArray()` 不附带输入形态。需要保留对象表示时由业务明确构造响应对象，需保留原文时使用 `RAW_POST`。

**嵌套数组访问。** 普通 `array` 及未指定元素类型的 `ListItems` 接收 JSON、XML 或预处理器产生的容器时，将其中的 `stdClass` 逐层转为 PHP 数组，保留键、下标和标量类型。首次读取校验值或交付时转换一次，后续复用结果。`IsObject`、`IsList` 仍依据当前字段或元素的准备值判断形态。比如 `{"permissions":{"order":{"create":true},"channels":[{"id":7}]}}` 可直接读取 `$dto->permissions['order']['create']` 和 `$dto->permissions['channels'][0]['id']`。此约定不改变[DTO](dto.md#fields)直接构造和导出的行为。

去重使用转换后的元素，声明 `ListItems(type: ParamType::INT)` 时输入 `[1, "1"]` 会先转为 `[1, 1]`。`Func` 可使用可调用对象或实例方法，回调接收[规则组](#groups)的 `ValidateRequest`，返回 `true` 通过，返回 `false` 触发当前字段校验失败。自定义业务逻辑同样遵守本组跳过和同级引用范围。
