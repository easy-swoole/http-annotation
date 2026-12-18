# 验证器使用指南

[返回 README](README.md)

所有内置规则位于 `EasySwoole\HttpAnnotation\Validator` 命名空间。本文按当前源码说明规则行为；每个规则都可在 `Param::validate` 数组中使用。

## 基本用法

```php
use EasySwoole\HttpAnnotation\Attributes\Api;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\Required;
use EasySwoole\HttpAnnotation\Validator\NotEmpty;
use EasySwoole\HttpAnnotation\Validator\MaxLength;

#[Api(requestParam: [
    new Param(name: 'account', from: [ParamFrom::GET], validate: [
        new Required(errorMsg: '必须传入账号'),
        new NotEmpty(errorMsg: '账号不能为空'),
        new MaxLength(maxLen: 20, errorMsg: '{#validateParam} 长度不能超过 {#maxLen}'),
    ]),
])]
public function login(array $data): void {}
```

仅实际取到的参数在规则执行前做类型转换；未取到时默认值原样保留。因此未传入、默认值为 null 的 Optional 参数即使定义 INT，也会正常跳过校验。转换采用“合法则转换，否则保留原值”，不因格式不符抛出异常；验证原始输入时使用 `type: null`。INT 不再将非法文本变为 0 或截断小数，BOOLEAN 将字符串 `'false'` 转为 false；不能用类型转换代替 Integer、IsBool 等合法性校验。具体接受的输入见 README 的类型转换表。

规则依次执行，首次失败抛出 `ParamValidateFail`，消息包含类和方法，可通过 `getFailRule()`、`getParamName()` 获取失败规则与参数。规则通过静态方法 `ValidatorClass::ruleName()` 获取名称并保存，同一参数重复定义同名规则时后者覆盖前者。自定义规则必须实现 `public static function ruleName(): string`，可直接通过类名调用，不需要创建实例。

所有规则的最后一个构造参数均为 `?string $errorMsg = null`，以下列出完整签名和示例。错误模板支持 `{#validateParam}` 以及规则参数占位符，例如 `{#min}`、`{#maxLen}`。占位符取决于规则属性名；DateFormat 使用 `{#format}`。未设置自定义消息时，基类统一通过 `MsgMap\DefaultMap` 获取模板；未知规则使用默认兜底消息。各验证器构造函数只接收自定义消息，不再内置默认文案。Decimal、Money 默认消息包含精度及模式说明；IsFile 包含大小和扩展名限制；严格比较规则包含 strict 配置。Func 默认消息不追加回调名称，需要时可传入自定义模板。

## 嵌套对象与列表（ObjectParam / ListParam & IsObject / IsList）

```php
IsObject(?string $errorMsg = null)
IsList(?string $errorMsg = null)
```

`IsObject` 校验值为关联数组（兼容空对象 `[]`）；`IsList` 校验值为连续列表（`array_is_list`）。

结构化的嵌套对象和列表使用继承自 `Param` 的 `ObjectParam` 与 `ListParam` 定义：

- `ObjectParam(name: ..., from: ..., class: AddressDto::class, validate: [...], asArray: false)`：校验对象结构及 DTO 属性，默认实例化为 DTO 对象。
- `ListParam(name: ..., from: ..., itemClass: BoxDto::class, validate: [...], asArray: false)`：校验对象列表 `list<Bean>`；标量列表使用 `itemType` + `itemValidate`，多维列表使用 `itemList`，三者互斥。
- 来源为 `ParamFrom::XML` 时，`ListParam` 会自动将 SimpleXML 退化的单元素归一化为单元素列表；最多嵌套 32 层，错误路径如 `boxes[0].id`。

请求 DTO 中的 `ObjectParam` 只接受 DTO 类、可空 DTO 类、`array` 和 `?array` 四种属性声明。数组属性必须指定 `class` 和 `asArray: true`。`ListParam` 属性只接受 `array` 或 `?array`，其 `asArray` 仅控制对象列表的元素类型。读取字段定义时即检查声明，`Optional` 等跳过规则不会放行 `array|int`、`mixed`、`iterable` 或未声明类型的列表属性。详见 [README 嵌套列表的缺省值](README.md#嵌套列表的缺省值)。

嵌套 `ObjectParam` 生成 DTO 对象时，非可空属性不能在字段外层使用实现 `SkipConditionInterface` 的规则，包括 `Optional`、`OptionalIfParamMiss` 和 `IgnoreValidatorWhenValueInArray`。解析 DTO 定义时会抛出 `Annotation`。需要跳过整个对象时，将属性声明为可空。

```php
#[ObjectParam(validate: [new IgnoreValidatorWhenEmpty()])]
public ?AddressDto $address = null;
```

上例中，省略 `address` 或传入空数组都会跳过结构校验，DTO 中的 `address` 为 `null`。外层返回数组时保留显式输入。`WhenColumnValueInArray` 分支内的跳过规则只影响该分支，外层仍会执行对象结构校验。

`ObjectParam(asArray: true)` 在结构校验阶段要求输入数组。DI 或 Context 提供的 DTO 实例只能在对象模式直接交付。`ObjectParam(asArray: true)` 和 `ListParam` 命中跳过规则后，实际写入 DTO 的 `array` 或 `?array` 属性仍需满足以下约束。

- 数组原样交付，不再检查数组形状、校验子字段或转换列表元素。`null` 仅可写入可空属性。
- 显式传入空字符串、`0` 等非数组且非 `null` 的值，抛出 `ParamValidateFail`。对象字段的失败规则为 `IsObject`，列表字段为 `IsList`，路径如 `users[0].tags`。
- 缺少键且默认值为上述非法值时抛出 `Annotation`。开启 `ignorePassArgWhenNotSet` 并实际省略赋值时，不检查该默认值的交付类型。

兄弟字段通过 `validationValue()` 比较结构转换前的输入，字段声明顺序不影响结果。

- 普通非可空 `ObjectParam` 缺少键时，若满足自动创建条件，校验输入为 `[]`。例如兄弟字段上的 `new WhenColumnValueInArray('settings', [[]], [new Required()], strict: true)` 会命中 `then` 分支，要求该兄弟字段必填。
- `ObjectParam(asArray: true)` 的非可空数组字段未声明默认值且存在外层跳过规则时，缺少键的校验输入为 `null`。命中跳过时交付 `[]`，未命中时按空对象校验子字段。兄弟字段读到的值始终为 `null`。

显式 `null` 与缺少键都不满足 `Required`，只有缺少键才应用默认值或触发 `ignorePassArgWhenNotSet`。外层返回 DTO 时，即使跳过结构校验，显式 `null` 也不能写入非可空的 `ObjectParam` 或 `ListParam` 属性，否则会抛出 `ParamValidateFail`。缺少键且跳过后没有合法交付值的配置会抛出 `Annotation`。详见 [README 嵌套字段的缺省与省略赋值](README.md#嵌套字段的缺省与省略赋值)。

## 倍数校验

### MultipleOf

```php
MultipleOf(int|float $multiple, string|null $errorMsg = null)
new MultipleOf(5);
new MultipleOf(0.25, '金额必须为 0.25 的整数倍');
```

要求数值或数值字符串为 `multiple` 的整数倍，支持负数、小数和科学计数法字符串。0 是任何合法基数的整数倍；基数必须为有限非零数，否则构造时抛出异常。非数值、布尔值、数组、null、INF、NAN 均不通过。

整数输入和整数基数使用精确取模；小数计算使用浮点数，并容许有限舍入误差（商的误差不超过 1e-9），因此 `0.3` 可通过 `MultipleOf(0.1)`。小数及超出 PHP 整数范围的数值受浮点精度限制，不适用于要求任意精度的计算。使用 `type: null` 保留原值，避免 INT 类型转换截断小数。

## 去重校验

这两个规则只检查重复项，不修改或去重输入。

### DistinctInString

```php
DistinctInString(string $separator = ',', string|null $errorMsg = null)
new DistinctInString();
new DistinctInString('|', 'ID 不能重复');
```

只接受字符串，按完整分隔符拆分并精确比较，区分大小写，不去除空白、不忽略空项。`1,1` 失败，`1,01` 和 `1, 1` 通过；`1,,` 因为空项重复而失败。空字符串作为单个空项通过，如需禁止空值请搭配 NotEmpty。分隔符不能为空，支持多字符分隔符。

### DistinctInArray

```php
DistinctInArray(bool $strict = false, string|null $errorMsg = null)
new DistinctInArray();
new DistinctInArray(true, 'ID 不能重复');
```

只接受由 int、string 元素组成的数组，比较数组值而不是键；其他元素类型直接校验失败。默认宽松比较，`[1, '1']` 失败；`strict: true` 时按值和类型比较，该输入通过。空数组通过，重复的空字符串失败。

严格模式及普通整数 ID、整数字符串使用 O(n) 哈希检查。宽松模式遇到小数、科学计数法、前导零或超大整数等特殊数值字符串时，回退到 PHP 宽松比较，保持原有行为，该路径仍为 O(n²)。

JSON 或 POST 数组参数必须配置 `type: null`，保留数组原值：

```php
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\DistinctInArray;
use EasySwoole\HttpAnnotation\Validator\DistinctInString;

new Param('ids', from: ParamFrom::JSON, type: null, validate: [new DistinctInArray()]);
new Param('ids', from: ParamFrom::POST, type: null, validate: [new DistinctInArray()]);
new Param('ids', from: ParamFrom::GET, validate: [new DistinctInString(',')]);
```

## 必填与可选

### RequiredIf / RequiredWith / RequiredWithout

```php
RequiredIf(string $paramName, mixed $value, bool $strict = false, string|null $errorMsg = null)
RequiredWith(array $paramNames, string|null $errorMsg = null)
RequiredWithout(array $paramNames, string|null $errorMsg = null)

new RequiredIf('type', 'company', errorMsg: '企业用户必须填写公司名称');
new RequiredWith(['password']);
new RequiredWithout(['email']);
```

`RequiredIf` 在关联参数已设置且解析值匹配目标值时触发，默认宽松比较，`strict: true` 时比较值与类型。`RequiredWith` 在列表中任意参数已设置且非空时触发；`RequiredWithout` 在列表中任意参数未设置或为空时触发。

触发后，当前参数必须实际传入且解析值非空，默认值不能代替实际传入。空值仅为 null、空字符串、空数组；0、`'0'`、false、空白字符串都属于有效值。条件不满足时仅本条规则通过，后续规则继续执行。Optional*（以及 IgnoreValidatorWhenEmpty）与 Required*、NotEmpty 互斥，同一 Param 定义中同时出现会直接抛出配置异常，错误信息包含参数名及冲突规则名。

关联字段从 `allDefineParams` 读取解析后的值；未定义的字段会抛出包含规则、当前参数、关联参数和调用位置的配置异常。字段列表不能为空，各字段名必须为非空字符串。关联字段可以来自 onRequest 公共参数或当前 action 参数，以控制器合并后的最终定义为准。

```php
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\RequiredIf;
use EasySwoole\HttpAnnotation\Validator\RequiredWith;
use EasySwoole\HttpAnnotation\Validator\RequiredWithout;

new Param('companyName', from: ParamFrom::JSON, validate: [new RequiredIf('type', 'company')]);
new Param('passwordConfirm', from: ParamFrom::JSON, validate: [new RequiredWith(['password'])]);
new Param('phone', from: ParamFrom::JSON, validate: [new RequiredWithout(['email'])]);
```

### Required

```php
Required(string|null $errorMsg = null)
new Required();
```

必须已设置参数；不检查内容是否为空。

### NotEmpty

```php
NotEmpty(string|null $errorMsg = null)
new NotEmpty();
```

拒绝空值（null、空字符串、空数组）；整数 0、浮点 0.0、字符串 `'0'`、false 和空白字符串均视为有效非空值，与 `IgnoreValidatorWhenEmpty`、`RequiredIf` 及 `NULL_WHILE_EMPTY` 的空值语义一致。

### Optional

```php
Optional(string|null $errorMsg = null)
new Optional();
```

未设置且转换后的值严格等于 null 时，跳过该参数的所有规则。建议 type: null。

### IgnoreValidatorWhenEmpty

```php
IgnoreValidatorWhenEmpty(string|null $errorMsg = null)
new IgnoreValidatorWhenEmpty();
```

未传入，或解析值为 null、空字符串、空数组时，跳过该参数全部规则，不受规则声明顺序影响。0、0.0、字符串 `'0'`、false、空白字符串仍执行校验。搭配 `NULL_WHILE_EMPTY` 时，空字符串和空数组先转换为 null；false 和零值保留。与 Required*、NotEmpty 互斥。

### WhenColumnValueInArray

在 `maxOrderAmount` 的 `validate` 中配置：

```php
new WhenColumnValueInArray(
    column: 'minOrderAmount',
    values: [0],
    then: [new Equal(0)],
    else: [new BigThanColumn('minOrderAmount')],
    strict: true,
)
```

用同层兄弟字段的解析值（含默认值）选分支，分支规则校验当前字段。上例假设最低金额声明为整数：为 0 时最高金额必须等于 0，否则最高金额必须大于最低金额。默认宽松比较，`strict: true` 同时比较类型；`else` 默认为空，空分支直接通过。未定义的兄弟字段会报配置错误。
每个分支单独检查可选与必填规则冲突，两个分支可以分别使用可选和必填规则。外层跳过规则优先；分支内的跳过规则仅影响选中的分支。失败时上报实际失败的子规则，保留字段路径和自定义错误消息。同一参数重复声明时仅最后一条生效。

### IgnoreValidatorWhenValueInArray

```php
new Param('amount', validate: [
    new IgnoreValidatorWhenValueInArray(['auto'], strict: true),
    new IsNumeric(),
]);
```

当前参数的解析值命中数组时，跳过该参数的全部校验；未命中则继续。未传入时按解析得到的默认值匹配。参数与 `InArray` 一致，默认宽松比较，`strict: true` 同时比较类型。与 Required*、NotEmpty 互斥。

### OptionalIfParamMiss

```php
OptionalIfParamMiss(string $paramName,string|null $errorMsg = null)
new OptionalIfParamMiss(paramName: "account");
```

当前参数未设置且目标参数未设置时跳过；目标没有定义也视为未设置。

### OptionalIfParamSet

```php
OptionalIfParamSet(string $paramName,string|null $errorMsg = null)
new OptionalIfParamSet(paramName: "account");
```

当前参数未设置且目标参数已设置时跳过。

### OptionalIfParamValInArray

```php
OptionalIfParamValInArray(string $paramName,array $inVal,string|null $errorMsg = null)
new OptionalIfParamValInArray(paramName: "mode", inVal: ["guest"]);
```

当前参数未设置，目标已设置且值在 inVal 中时跳过；使用宽松比较。

### OptionalIfParamValNoInArray

```php
OptionalIfParamValNoInArray(string $paramName,array $inVal,string|null $errorMsg = null)
new OptionalIfParamValNoInArray(paramName: "mode", inVal: ["member"]);
```

当前参数未设置且目标已设置、值不在 inVal 中时跳过；目标不存在或未设置也跳过。

## 数字与金额

### Integer

```php
Integer(string|null $errorMsg = null)
new Integer();
```

使用 FILTER_VALIDATE_INT 校验整数及合法整数字符串。

### IsFloat

```php
IsFloat(string|null $errorMsg = null)
new IsFloat();
```

使用 FILTER_VALIDATE_FLOAT 校验浮点表示，整数表示也可能通过。

### IsNumeric

```php
IsNumeric(string|null $errorMsg = null)
new IsNumeric();
```

使用 is_numeric 校验数字和数字字符串。

### IsBool

```php
IsBool(string|null $errorMsg = null)
new IsBool();
```

只允许 true、false、1、0、字符串 1 和 0；直接校验字符串 true/false 不通过。若 Param 声明 BOOLEAN，则字符串 `'true'`、`'false'` 会先转成布尔值再通过此规则。

### AllDigital

```php
AllDigital(string|null $errorMsg = null)
new AllDigital();
```

接收字符串或整数，必须全是数字字符，允许前导零，不允许正负号、小数点或末尾换行。

### Min

```php
Min(int|float $min,string|null $errorMsg = null)
new Min(min: 1);
```

要求 is_numeric，数值大于等于 min。

### Max

```php
Max(int|float $max,string|null $errorMsg = null)
new Max(max: 100);
```

要求 is_numeric，数值小于等于 max。

### Between

```php
Between(float|int $min,float|int $max,string|null $errorMsg = null)
new Between(min: 1, max: 100);
```

要求 is_numeric，数值介于 min 和 max 之间，两端包含。

### DateDiffWithColumn

```php
DateDiffWithColumn(string $compare, int $maxSeconds, ?string $errorMsg = null)

new DateDiffWithColumn(compare: 'start_time', maxSeconds: 7 * 86400);
new DateDiffWithColumn(compare: 'start_time', maxSeconds: 3 * 86400);
new DateDiffWithColumn(compare: 'start_time', maxSeconds: 36 * 3600);
```

放在结束时间字段上，要求 `0 <= 当前字段时间 - compare 字段时间 < maxSeconds`。允许相等，禁止结束时间早于开始时间；恰好达到上限不通过。需要严格晚于开始时间时，再搭配 `DateAfterColumn`。

两个字段均使用日期字符串，可包含小时、分钟、秒和时区偏移；不接收整数时间戳。默认按 PHP 当前时区解释未带时区的字符串，显式偏移按各自偏移解析。按实际秒数计算，7 天代表 168 小时，36 小时代表 129600 秒，不按自然日计数。小数秒参与边界比较。

空值、不支持的类型、无法解析或存在日期警告的值（例如 2 月 30 日）返回校验失败；引用字段未定义、compare 为空或 maxSeconds 不大于 0 时抛出配置异常。规则沿用日期解析器可识别的字符串语法；需要限定输入格式时，搭配 `DateFormat`。

可选的查询时间范围可以这样配置（示例使用已有的 `Param`、`ParamFrom`，补充导入以下验证器）：

```php
use EasySwoole\HttpAnnotation\Validator\DateDiffWithColumn;
use EasySwoole\HttpAnnotation\Validator\DateFormat;
use EasySwoole\HttpAnnotation\Validator\Optional;
use EasySwoole\HttpAnnotation\Validator\OptionalIfParamMiss;

$requestParam = [
    new Param(
        name: 'start_time',
        from: [ParamFrom::GET],
        validate: [
            new OptionalIfParamMiss('end_time'),
            new DateFormat('Y-m-d H:i:s'),
        ],
    ),
    new Param(
        name: 'end_time',
        from: [ParamFrom::GET],
        validate: [
            new Optional(),
            new DateFormat('Y-m-d H:i:s'),
            new DateDiffWithColumn('start_time', 36 * 3600),
        ],
    ),
];
```

该组合允许两个字段都未传或仅传开始时间；只传结束时间时开始时间的校验失败；两个字段都有值时检查格式及差值。空字符串不视为合法日期。默认值均为 null；如需在未传时省略 action 数组字段，可另加 `ignorePassArgWhenNotSet: true`。`RequiredWith` 条件不成立时仅自身通过，不会跳过后续日期规则，因此不要简单将它与日期规则拼接后当作“可选范围”。

支持 `ObjectParam` 对应的 DTO 内部兄弟字段比较，错误路径仍保留完整层级。错误模板可使用 `{#compare}`、`{#maxSeconds}` 和 `{#validateParam}`。

### Decimal

```php
Decimal(int|null $accuracy = null,string|null $errorMsg = null)
new Decimal(accuracy: 2);
```

accuracy=null 要求原值为 float；accuracy=0 要求 float 且能通过整数校验；正数精度允许 1 到 accuracy 位小数。

### Money

```php
Money(int|null $precision = null, string|null $errorMsg = null)
new Money(precision: 2);
```

precision=null 或 0 只允许整数文本；正数精度要求小数点后 1 到 precision 位。允许负数，不允许正号或多位整数前导零。

## 字符串、长度与格式

### Alpha

```php
Alpha(string|null $errorMsg = null)
new Alpha();
```

仅英文字母，不能为空。

### AlphaNum

```php
AlphaNum(string|null $errorMsg = null)
new AlphaNum();
```

仅英文字母和数字，不能为空。

### AlphaDash

```php
AlphaDash(string|null $errorMsg = null)
new AlphaDash();
```

仅英文字母、连字符和下划线；当前实现不允许数字。

### Regex

```php
Regex(string $rule,string|null $errorMsg = null)
new Regex(rule: "/^[A-Z]{2}[0-9]{4}$/");
```

对数字或字符串执行 preg_match，rule 必须包含正则分隔符。

### IsEmail

```php
IsEmail(string|null $errorMsg = null)
new IsEmail();
```

要求字符串并使用 FILTER_VALIDATE_EMAIL。

### IsUrl

```php
IsUrl(array|null $allowProtocols = null, string|null $errorMsg = null)
new IsUrl();
new IsUrl(['http', 'https']);
new IsUrl(['https'], '仅允许 HTTPS 地址');
```

要求字符串并使用 FILTER_VALIDATE_URL。`allowProtocols` 为允许的协议名称数组，不包含 `://`，匹配时忽略大小写。默认 `null` 不额外限制协议；空数组 `[]` 禁止所有协议。非法协议配置会抛出异常。

### IsIp

```php
IsIp(string $mode = 'ANY', string|null $errorMsg = null)
new IsIp();
new IsIp('IPV4');
new IsIp('IPV6', '请输入 IPv6 地址');
```

使用 FILTER_VALIDATE_IP。`mode` 支持 `ANY`（默认，允许 IPv4/IPv6）、`IPV4`、`IPV6`，忽略大小写；后两种分别使用 FILTER_FLAG_IPV4、FILTER_FLAG_IPV6。非法模式会抛出异常。

### IsDomain

```php
IsDomain(string|null $errorMsg = null)
new IsDomain();
```

校验含点号的域名，禁止空白并检查各段与顶级域，不接收完整 URL；不做 DNS 查询。

### IsPhoneNumber

```php
IsPhoneNumber(string|null $errorMsg = null)
new IsPhoneNumber();
```

接收字符串或整数，匹配 1 开头、第二位为 3–9 的 11 位中国大陆手机号，不允许末尾换行。

### Length

```php
Length(int $length,string|null $errorMsg = null)
new Length(length: 10);
```

字符串或数字的字节长度等于 length；数组比较元素数量。

### MinLength

```php
MinLength(int $minLen,string|null $errorMsg = null)
new MinLength(minLen: 10);
```

字符串或数字的字节长度大于等于 minLen；数组比较元素数量。

### MaxLength

```php
MaxLength(int $maxLen,string|null $errorMsg = null)
new MaxLength(maxLen: 10);
```

字符串或数字的字节长度小于等于 maxLen；数组比较元素数量。

### MbLength

```php
MbLength(int $length,string|null $errorMsg = null)
new MbLength(length: 10);
```

字符串或数字的字符长度等于 length；不接受数组。

### MinMbLength

```php
MinMbLength(int $minLen,string|null $errorMsg = null)
new MinMbLength(minLen: 10);
```

字符串或数字的字符长度大于等于 minLen；不接受数组。

### MaxMbLength

```php
MaxMbLength(int $maxLen,string|null $errorMsg = null)
new MaxMbLength(maxLen: 10);
```

字符串或数字的字符长度小于等于 maxLen；不接受数组。

### BetweenLen

```php
BetweenLen(int $minLen,int $maxLen,string|null $errorMsg = null)
new BetweenLen(minLen: 2, maxLen: 20);
```

字符串或数字的字节长度（数组为元素数量）介于 minLen 和 maxLen，含两端。使用 strlen 字节长度。

### BetweenMbLen

```php
BetweenMbLen(int $minLen,int $maxLen,string|null $errorMsg = null)
new BetweenMbLen(minLen: 2, maxLen: 20);
```

字符串或数字长度介于 minLen 和 maxLen，含两端；不接受数组。使用 mb_strlen 字符长度。

## 值与字段比较

### Equal

```php
Equal(string|int|null|float $compare,bool $strict = false,string|null $errorMsg = null)
new Equal(compare: "active", strict: true);
```

与 compare 相等；strict=false 使用 ==，true 使用 ===。

### Different

```php
Different(string|float|int $compare,bool $strict = false,string|null $errorMsg = null)
new Different(compare: "blocked", strict: true);
```

与 compare 不相等；strict=false 使用 !=，true 使用 !==。

### Enum

```php
Enum(string $enumClass, bool $strict = false, string|null $errorMsg = null)
```

校验 PHP 原生枚举。BackedEnum 按成员的 value 比较，默认宽松比较，兼容整数枚举的表单字符串值；`strict: true` 时同时比较类型。无值枚举按成员名称精确比较，区分大小写。也可接受目标枚举的实例，其他枚举的实例不通过；布尔值、浮点数、数组和 null 不通过。类名不是枚举时在构造阶段抛出配置异常。

```php
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Validator\Enum;

enum Status: int
{
    case Inactive = 0;
    case Active = 1;
}

new Enum(Status::class);
new Enum(Status::class, true, '状态值不合法');
new Param('status', from: ParamFrom::JSON, type: null, validate: [new Enum(Status::class, true)]);
```

类型转换先于校验，若希望严格检查请求值的原始类型，必须设置 `type: null`。默认 STRING 会将 JSON 整数转换为字符串；枚举实例同样需要 `type: null` 保留。

### InArray

```php
InArray(array $array,bool $strict = false,string|null $errorMsg = null)
new InArray(array: ["draft", "published"], strict: true);
```

值在 array 中；strict 控制 in_array 的严格模式。

### NotInArray

```php
NotInArray(array $array,bool $strict = false,string|null $errorMsg = null)
new NotInArray(array: ["admin"], strict: true);
```

值不在 array 中；strict 控制比较模式。

### EqualWithColumn

```php
EqualWithColumn(string $compare,bool $strict = false,string|null $errorMsg = null)
new EqualWithColumn(compare: "password", strict: true);
```

与 compare 指定的参数值相等，strict 控制严格比较。

### DifferentWithColumn

```php
DifferentWithColumn(string $compare,bool $strict = false,string|null $errorMsg = null)
new DifferentWithColumn(compare: "oldPassword", strict: true);
```

与 compare 指定的参数值不同，strict 控制严格比较。

### BigThanColumn

```php
BigThanColumn(string $paramName,string|null $errorMsg = null)
new BigThanColumn(paramName: "min");
```

要求当前值与 paramName 指定参数均为 is_numeric，且当前值严格大于目标参数。

### SmallThanColumn

```php
SmallThanColumn(string $paramName,string|null $errorMsg = null)
new SmallThanColumn(paramName: "max");
```

要求当前值与 paramName 指定参数均为 is_numeric，且当前值严格小于目标参数。

## 日期与时间戳

### Date

```php
Date(string $date,string|null $errorMsg = null)
new Date(date: "2026-01-01");
```

要求可被 strtotime 解析的字符串；与 date 比较 Y-m-d 日期，忽略时间部分。

### DateFormat

```php
DateFormat(string $dateFormat,string|null $errorMsg = null)
new DateFormat(dateFormat: "Y-m-d");
```

使用 DateTime::createFromFormat；同时检查解析错误和警告，拒绝溢出日期，例如 2026-02-31。

### DateAfter

```php
DateAfter(string $date,string|null $errorMsg = null)
new DateAfter(date: "2026-01-01");
```

当前值必须为日期字符串，解析后严格晚于 date；date 可为日期字符串或 10 位数字时间戳。

### DateBefore

```php
DateBefore(string $date,string|null $errorMsg = null)
new DateBefore(date: "2027-01-01");
```

当前日期字符串必须严格早于 date，不包含相等。

### DateAfterColumn

```php
DateAfterColumn(string $compare, string|null $errorMsg = null)
new DateAfterColumn(compare: "startTime");
```

当前日期字符串严格晚于 compare 指定字段；目标支持日期文本或 10 位时间戳。

### DateBeforeColumn

```php
DateBeforeColumn(string $compare, string|null $errorMsg = null)
new DateBeforeColumn(compare: "endTime");
```

当前日期字符串严格早于 compare 指定字段。

### Timestamp

```php
Timestamp(string|null $errorMsg = null)
new Timestamp();
```

要求数字，使用 date 与 strtotime 往返转换并比较整数时间戳；应提交秒级整数时间戳，受默认时区影响。

### TimestampAfter

```php
TimestampAfter(string $compare, string|null $errorMsg = null)
new TimestampAfter(compare: "2026-01-01");
```

当前数字时间戳严格大于 compare；compare 可为数字字符串或 strtotime 可解析的日期。

### TimestampBefore

```php
TimestampBefore(string $compare, string|null $errorMsg = null)
new TimestampBefore(compare: "2027-01-01");
```

当前数字时间戳严格小于 compare，不包含相等。

## 文件与自定义规则

### IsFile

```php
IsFile(int|null $maxSize = null,array|null $allowExt = null,string|null $errorMsg = null)
new IsFile(maxSize: 2097152, allowExt: ["jpg", "png"]);
```

要求 `UploadedFileInterface` 且上传状态为 `UPLOAD_ERR_OK`。`maxSize` 单位为字节，`null` 或 0 表示不限。配置 `allowExt` 后要求客户端文件名有扩展名，按小写严格比对。此规则不校验 MIME 或文件内容。

### Func

```php
Func(ValidateFuncInterface|callable $func,string|null $errorMsg = null)
new Func(func: [TicketValidator::class, "check"]);
```

接受 callable 或 ValidateFuncInterface，接收 ValidateRequest，返回真表示通过。

自定义跨字段规则使用 `$request->allDefineParams['items']->validationValue()` 读取同层解析值。以整数列表为例，输入 `["1"]` 时此方法始终返回 `["1"]`，`parsedValue()` 在元素校验和转换完成后返回 `[1]`。

`Func` 属于特殊规则：实现 `ValidateFuncInterface` 的回调对象会随参数克隆；普通 callable 对象、对象方法回调和闭包不会深拷贝，可能共享状态。有状态回调建议实现 `ValidateFuncInterface`，并自行处理内部对象引用的隔离，避免长期保存请求或 `ValidateRequest`。

`getRuleArgs()` 是用于消息和文档的缓存元数据，不应作为执行回调或读取请求状态的入口。如果原规则已经调用过 `getRuleArgs()`，克隆后的元数据可能仍引用原回调对象，而实际执行使用克隆后的回调。本次校验数据应通过传入的 `ValidateRequest` 获取。

## 可选参数的组合

```php
new Param(name: 'age', from: [ParamFrom::GET], type: null, validate: [
    new \EasySwoole\HttpAnnotation\Validator\Optional(),
    new \EasySwoole\HttpAnnotation\Validator\Integer(),
    new \EasySwoole\HttpAnnotation\Validator\Min(min: 18),
]);
```

未传且值为 null 时跳过全部校验；传空字符串仍执行 Integer 并失败。Optional* 与 Required*、NotEmpty 不能同时定义，构造 Param 时会直接抛出配置异常。

`IgnoreValidatorWhenEmpty` 只跳过未传入、null、空字符串和空数组，零值和 false 不会触发跳过。条件 Optional 仅在当前参数未设置时生效；多个条件标记同时配置时，按实现顺序处理：Miss、Set、ValInArray、ValNoInArray，而不是逻辑合取。未传参数不会做类型转换，Optional 是否跳过取决于默认值是否为 null。

`ignorePassArgWhenNotSet` 控制 action 数组中是否传递字段，不跳过校验；`NULL_WHILE_EMPTY` 转换值也不改变 hasSet。详见 [README 参数说明](README.md#未传参数与空值转换)。

## 跨字段规则与独立校验

字段比较和条件 Optional 需要 `ValidateRequest::allDefineParams`。目标应是已定义、已解析的 Param。比较规则在目标不存在时抛出 Annotation，条件 Optional 按各规则的缺失分支处理。

AnnotationController 在 onRequest 参数校验和 action 参数校验阶段均填充 `allDefineParams = $finalAllParams`。该集合已完成参数解析、action 同名覆盖以及 ignoreAction 过滤，可直接使用跨字段规则。独立调用验证器时仍需显式传入上下文，例如：

```php
use EasySwoole\Http\Request;
use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use EasySwoole\HttpAnnotation\Validator\EqualWithColumn;

$request = new Request();
$request->withQueryParams(['password' => 'secret', 'confirmation' => 'secret']);
$password = new Param(name: 'password', type: null);
$confirmation = new Param(name: 'confirmation', type: null, validate: [
    new EqualWithColumn(compare: 'password', strict: true),
]);
$password->parsedValue($request);
$confirmation->parsedValue($request);
AbstractValidator::validateParam(new ValidateRequest(
    validateParam: $confirmation,
    request: $request,
    allDefineParams: ['password' => $password, 'confirmation' => $confirmation],
    callClass: 'Example',
    callMethod: 'register',
));
```

严格比较基于转换后的类型。若两边都使用默认 STRING，原始整数 0 与字符串 '0' 都转成字符串，无法用 strict 区分；需要保留原值或指定适当类型。

## 文件校验组合

```php
new Param(name: 'avatar', from: [ParamFrom::FILE], type: \EasySwoole\HttpAnnotation\Enum\ParamType::FILE, validate: [
    new \EasySwoole\HttpAnnotation\Validator\Required(),
    new \EasySwoole\HttpAnnotation\Validator\IsFile(maxSize: 2 * 1024 * 1024, allowExt: ['jpg', 'png']),
]);
```

FILE 来源只能单独使用。Length/MinLength/MaxLength/BetweenLen 用于数组时需要 `type: null`；MbLength/MinMbLength/MaxMbLength/BetweenMbLen 只处理字符串或数字，不能用来限制数组数量。多字节长度取决于当前 mbstring 内部编码，日期规则使用服务器默认时区。

## 自定义验证函数

PHP Attribute 的参数需要常量表达式，使用 `[类名::class, '方法名']` 或实现 ValidateFuncInterface 的对象，不要在 Attribute 中传闭包。普通 PHP 代码创建 Func 时可以使用闭包。

```php
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

class TicketValidator
{
    public static function check(ValidateRequest $context): bool
    {
        $value = $context->validateParam->parsedValue();
        return is_string($value) && str_starts_with($value, 'ticket-');
    }
}

new Param(name: 'ticket', validate: [
    new \EasySwoole\HttpAnnotation\Validator\Func(
        func: [TicketValidator::class, 'check'],
        errorMsg: '无效的 ticket'
    ),
]);
```

也可以实现 `ValidateFuncInterface::execute(ValidateRequest $validateRequest)` 与 `functionName(): string`，再传 `new Func(func: new YourValidator())`。
