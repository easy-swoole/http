# EasySwoole HTTP 4.x 组件设计

组件尚未发布。本文定义运行条件、职责边界、接口行为和验收目标。第 9 节给出代码结构与调用示例。

## 1. 运行环境与使用约定

- [composer.json](composer.json) 要求 PHP `>=8.2`、Swoole `>=6.2.0`，`psr/http-message` `^1.1`、`easyswoole/spl` `^2.2.1`、FastRoute `^1.3`。HTTP/1.1 做真实报文验收，HTTP/2 沿用扩展能力，不主动禁用、降级或修补原生差异。
- 每个 Worker 复用 Dispatcher，每个请求独立创建 [Request](src/Request.php) 和 [Response](src/Response.php)。两者均为 `final`，消息对象可变。Controller、REST 和 Dispatcher 支持继承。
- `DispatcherConfig` 的 `namespacePrefix` 指定业务命名空间。可选的 `controllerDir` 指定对应的 PSR-4 目录，配置后使用 FileMap，省略时直接走 Composer 自动加载。见第 5.2 节。
- 在 Worker 启动时调用 `$dispatcher->initialize()` 可提前完成扫描和注册。省略时由首次 `dispatch()` 触发。服务入口及完整业务示例见第 9.8 节，快速使用说明见 [README](README.md)。

## 2. 责任边界

| 对象 | 组件负责 | 调用方负责 |
| --- | --- | --- |
| Message 的 Header | 按名称忽略大小写匹配，维护字段拼写、值列表和顺序 | 保证字段名和值合法，校验外部输入，决定字段能否重复及其业务含义 |
| Request | 包装已解析数据，独立持有路由参数，按需创建只读正文流和上传集合，检查一次性绑定 | 负责显式绑定流的可变性、资源管理和内容一致性，以及手动修改原生字段或 URI 的影响 |
| UploadFile | 按需打开读取流，完整保存一次并在成功后关闭流，清理自行创建的中间文件 | 在请求有效期内保存，预建目录、选择独立目标、协调并发、按需设置文件权限，管理手动提供的源文件 |
| Response | 约束输出模式，支持显式重置待提交的响应，保证元数据先于正文，报告缓冲写入失败，最终提交至多一次 | 负责正文编码、状态码和媒体类型，先完成普通业务再提交响应，决定写入失败后如何修复正文或停止提交，处理业务异常与流式输出中断，协调手动输出和分离后的接管 |
| Dispatcher | 按配置初始化 FileMap 和 Router、匹配请求、传递路由参数、创建控制器 | 初始化前确定命名空间和是否配置目录，注册返回前完成配置，避免重入，运行期不修改共享配置 |
| HEAD | 保留真实请求方法，沿用 FastRoute 匹配与普通响应提交 | 按资源决定处理策略，见第 5.5 节 |

**常驻缓存边界。** FileMap 只记录指定目录内 PHP 文件对应的候选类名。FastRoute 按注册规则编译，反射和 Action 元数据按已加载类的声明名缓存。三者的规模由项目文件、注册规则和实际使用的类决定。请求路径、参数、匹配结果和查找失败记录均不写入这些缓存。FileMap 未命中时不把请求拼成的候选类名交给自动加载器。未配置目录时跳过 FileMap，自动加载器可能自行缓存未命中的类名，见第 8 节。

**流的生命周期。** Message 持有已绑定的 Body 引用。替换或释放消息时不主动关闭流，也不在析构期间调用 `getBody()`。`Message\Stream` 的底层资源由 SplStream 在自身析构时关闭。`Message\StringStream` 只持有字符串和字节偏移量，无需析构清理。若 `$body = $request->getBody()` 后释放 Request，外部引用仍可使该流保持存活。自定义流的清理由其实现和调用方约定。UploadFile 的一次性保存规则见第 3.5 节。不支持 `$response->withBody($request->getBody())`、把上传流交给 Response 或多个对象共享底层资源。读写和字符串转换遵循流本身的游标语义。组件不跟踪共享关系或外部关闭，不恢复游标，也不强制追加。

**跨协程使用。** Request、Response、UploadFile 和正文流不保证并发修改安全。只读正文仍有共享游标。业务跨协程共享时负责操作顺序、资源有效期和收尾。例如多个子协程生成下载内容时，可用 Channel 汇总，由一个协程按序写入并在完成后提交响应。组件不跟踪协程身份，不为首次写入或文件保存加锁。

**底层操作。** 获取引用不选择输出模式。直接修改 Body、原生 Header、原生发送或分离都不回写组件状态。调用方自行协调后续动作。组件不根据 `Location`、3xx 或流内容推断用户调用过哪个方法。例如手动设置 `Location` 再 `sendFile()` 由业务负责，不触发重定向检测。

**Swoole 边界。** 请求解析、原生上传临时文件的创建和清理、字段名格式、自动补头、压缩、分块和分帧由扩展处理。组件只适配本次输入，决定允许的输出和调用顺序。不读取全局解析或压缩开关，不根据协议版本或客户端编码偏好模拟原生逻辑，不轮询 `isWritable()` 推测发送进度。出现报文差异时用相同输入和配置直接调用 Swoole 对照。接口选错、传参或次序错误、丢失原生失败结果由组件修复。纯原生可复现的问题记录版本和最小复现，交给上游。

**错误报告。** 源码和测试禁止使用 PHP 错误抑制运算符 `@`。组件不修改错误报告级别或接管应用的错误处理器。测试应显式验证预期警告。

**失败处理。** 组件报告本次操作的结果，原生异常直接传播。构造响应期间的本地写入失败不消耗提交机会。开始最终提交或向原生响应应用首块元数据后，按第 4.4 节维护提交与锁定状态，避免重复发送。原生调用成功不能证明客户端已完整接收。组件不探测断连、不自动重试、不补发错误响应。业务异常由调用方处理，组件不保存响应快照，也不自动回滚或重建输出。主动放弃待提交的响应见第 4.2 节。

**边界示例。** `redirect('/login')` 和手动设置重定向状态及 `Location` 都不选择正文模式。再调用 `sendFile('report.pdf')` 时，组件按文件模式处理，不推断业务意图。互相冲突的响应语义由调用方避免。

## 3. Request、URI 和上传

### 3.1 初始化与表单

1. 具体 `new Request()` 直接调用 `parent::__construct()` 并返回，沿用默认 GET。传入原生请求时按实际方法、Header、URI、协议及 server 调用父构造方法一次。两条路径都保留 Body 延迟加载。`Message\Request` 在构造时使用传入的 URI 或创建空 URI，`getUri()` 直接返回该实例。
2. 以 `$request->header ?? []` 为来源，沿用原生小写键和值顺序。按第 6.2 节统一写入 Message，标量转为单元素数组，不按逗号拆值。Cookie、GET、POST 和 files 缺省为空数组，不回写原生对象。 `getCookieParams()` 只读取原生 `cookie` 集合，消息头只来自 `header`。两者不互相推导，见第 6.3 节。
3. 方法、协议、路径和查询串分别来自 `request_method`、`server_protocol`、`path_info`、`query_string`。不重复解码，不从查询串重建 GET。具体路径规则见第 5 节。

**HTTP 方法区分大小写。** `Message\Request` 的构造函数与 `withMethod()` 原样保存方法名。具体 Request 使用 Swoole 已解析的 `request_method`。组件不校验方法名、不维护方法清单。FastRoute、REST 和 `Utility::toString()` 直接使用 `getMethod()` 的值。手动设置 `MiXeD` 时，导出的请求行以 `MiXeD` 开头。原生解析器接受哪些方法由 Swoole 决定。参见 [RFC 9110 §9.1](https://www.rfc-editor.org/rfc/rfc9110.html#section-9.1)。

**无参示例。** `new Request()` 的方法为 `GET`，URI 路径为 `''`，请求目标为 `/`，没有 Host。Header、Cookie、查询、表单、server 和上传集合均为 `[]`。请求文本首行为 `GET / HTTP/1.1`。原生 `POST /orders` 仍按 POST 分发。

[ServerRequest](src/Message/ServerRequest.php) 的 `addQueryParams()` 与 `addParsedBody()` 仅修改各自集合。数组用 `+` 保留数字键，新值优先。表单使用 `$data + ($this->parsedBody ?? [])`，只将整个表单的 `null` 当作空数组。 `getRequestParam(...$key)` 也由 ServerRequest 实现，只合并表单和查询参数，具体 Request 继承该方法。

`withParsedBody()` 保存原值，无参 `getParsedBody()` 原样返回。`getParsedBody($name)`、`getRequestParam()` 和 `addParsedBody()`只接受数组或 `null` 作为表单来源。传入 DTO 后再使用这些快捷操作属于调用错误。业务对象通过 Attribute 或 Context 传递，JSON、XML 不写入表单。

**参数来源。** 具体 Request 使用私有数组 `$routeParams` 保存 FastRoute 路径变量，默认 `[]`。`getRouteParams()` 返回整个数组，`getRouteParam($name, $default)` 只查该数组，缺失时返回默认值（省略时为 `null`）。`getRequestParam()` 只合并 POST 与 GET，无参返回并集，单键返回值，多键返回按键组织的数组。POST 中显式的 `null` 也覆盖同名 GET 值。

**同名参数示例。** 请求为 `POST /user/100?id=9&lang=zh`，路由为 `/user/{id}`，表单为 `id=200&name=Li`。下表的数字均为字符串。

| 调用 | 结果 |
| --- | --- |
| `getRouteParams()` | `['id' => '100']` |
| `getRouteParam('id')` | `'100'` |
| `getQueryParam('id')` | `'9'` |
| `getParsedBody('id')` | `'200'` |
| `getRequestParam('id')` | `'200'` |
| `getRequestParam()` | `['id' => '200', 'name' => 'Li', 'lang' => 'zh']` |
| `getRouteParam('lang', 'en')` | `'en'`，不回退查询串中的 `zh` |

若业务将表单中的 `id` 改成 `null`，`getRequestParam('id')` 返回 `null`，路径与查询参数仍分别为 `'100'` 和 `'9'`。

业务需要将路径变量另存至 Context 或主动合并到其他集合时，自行调用相应 API。组件不维护副本或同步关系。

### 3.2 请求正文默认只读，只绑定一次

**默认正文。** 具体 `EasySwoole\Http\Request` 未显式绑定流时，在首次 `getBody()` 中通过 [`$content = $this->request?->getContent() ?? ''`](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_request.cc#L896-L911) 取得正文并创建 `Message\StringStream`，不通过 fd、方法或长度头推断正文。只限制换流无法阻止中间件原地覆盖数据。默认流禁止写入，使签名验证、控制器解析与审计可以读取相同的字节。解密、转换后的数据单独传递。

**multipart 的正文边界。** 未显式绑定 Body 时，组件只使用 Swoole 提供的正文。普通上传可能包含全部文件字节。HTTP/1.1 启用 `upload_max_filesize` 且请求头与声明正文总长度超过 `package_max_length` 时，扩展可提前落盘并改写 multipart，正文可能包含临时路径。此时 `Content-Length` 仍可能是客户端声明值。组件不据此截断或补齐数据，不读取临时文件重建原文。业务通过 `getUploadedFiles()` 获取附件，阈值对照见第 8 节。

- `getBody()` 继续使用 `??=`。原生返回 `false` 时抛 `RuntimeException`，不缓存失败，下次显式访问可重新读取。空串及 `'0'` 均有效。无参请求遵循同一规则，首次读取创建只读空流。
- 具体 Request 按原签名重写 `withBody()`，只比较 `getInitializedBody()` 与传入实例。已有不同实例时抛 `LogicException`，相同实例幂等。首次显式绑定后不读取原生正文。自定义流按原实例保存，不检查 `isWritable()`，不包装只读代理。调用方仍可通过外部引用修改它，须自行保证内容一致性。
- 中间件读取后解密或转换，使用 `$request->withAttribute('decryptedBody', $plainJson)` 或当前协程的 Context 传递结果。Controller 的 JSON 和 XML 解析继续读取原绑定流。查看元数据、读取路由参数及析构均不加载正文。`Utility::toString($request)` 默认会读取正文，大文件请求应避免此操作。

**只读流的行为。** 只读约束正文内容，读取和定位仍会改变游标。以下规则仅适用于 `Message\StringStream`，不改变通用消息、Response、上传文件或自定义流的读写能力。

| 操作 | 结果 |
| --- | --- |
| `isWritable()`、`write()` | `isWritable()` 始终返回 `false`。`write()` 抛 `RuntimeException`，不改变内容或游标 |
| `read($length)`、`getContents()` | 从当前字节位置读取并前移。`read(0)` 返回空串，负数长度抛 `RuntimeException`。读完立即 `eof() === true`，无需再读一次 |
| `seek()`、`rewind()` | 支持 `SEEK_SET`、`SEEK_CUR`、`SEEK_END`，目标范围为 0 到正文长度（含末尾）。无效定位抛 `RuntimeException`，保留原位置 |
| `(string) $body` | 从任意位置返回完整字符串，游标移到末尾。再次转换仍返回全文 |
| `getMetadata()` | 无底层资源，不模拟文件流元数据。无参数返回 `[]`，按键查询返回 `null` |
| `close()`、`detach()` | 均释放字符串引用，重复调用安全。`detach()` 返回 `null`。Request 仍持有同一失效实例，不重新加载正文，也不能换流 |

关闭后不可读、不可定位，`eof()` 为 `true`，`getSize()` 为 `null`，字符串转换返回 `''`。读取、查询游标和定位抛 `RuntimeException`。

**内存边界。** 默认流直接持有 `getContent()` 返回的字符串，省去写入 `php://memory` 和转回完整字符串的副本。首次取原生正文、读取子串和解析 JSON、XML 仍可能分配内存。大附件通过上传集合访问。第 3.5 节的分块复制只约束文件保存过程。

| 场景 | 操作顺序 | 预期结果 |
| --- | --- | --- |
| 上传附件 | 读取表单、`getUploadedFiles()`，随后析构 | 组件调用原生 `getContent()` 0 次 |
| 原文签名 | 原文为 `{"id":7}`，中间件和控制器各调用一次 `getBody()` | 成功读取原生正文 1 次，两次取得同一流实例 |
| 部分读取 | 正文 `ABC`，先 `read(1)`，再转为字符串 | 依次得到 `A`、`ABC`，此时 `tell()` 为 3，`getContents()` 返回空串。`rewind()` 后可重读 |
| 无参请求 | 首次 `getBody()` 后尝试 `write('x')` | 初始长度为 0，已到末尾。写入抛 `RuntimeException`，正文仍为空 |
| 显式绑定 | 首次绑定流 A，再次绑定 A，然后绑定流 B | 前两次成功，第三次抛 `LogicException`，仍持有 A，未读取原生正文 |
| 自定义可写流 | 首次绑定 `new Stream('ABC')`，在位置 0 写入 `Z` | 原实例可写，结果为 `ZBC`。调用方负责与已解析数据的一致性 |
| 首次读取失败 | 原生返回 `false`，下一次显式读取返回 `'0'` | 首次抛 `RuntimeException`，第二次绑定内容为 `'0'` 的流 |

### 3.3 Host 与相对 URI

- 构造 URI 时从原生头读取 `host`。字符串直接使用，数组通过 `$host[array_key_first($host)] ?? ''` 取第一个值。字段缺失、值为空或分离端口后主机为空串时，URI 的主机和方案留空、端口为 `null`，保留路径、查询串和原始 Host 头。仅在解析出的主机非空时设置 `http` 方案、主机和端口。不借用 `server_port` 或 `127.0.0.1`，不猜测代理或 TLS 配置。
- `parseHost()` 仅在方括号 IPv6 的右括号之后或普通主机唯一的冒号处分离端口。空、非十进制或大于 65535 的端口返回 `null`。有效值转为整数，保留显式端口 0。无方括号且包含多个冒号时不猜端口。
- 手动构造 `Message\Request` 或 `Message\ServerRequest` 时先保存传入的 URI 和 Header。仅当 `hasHeader('Host')` 为 `false` 且 URI 有主机时，按 URI 主机和端口补 Host。显式字段优先，保留其拼写和值。无参请求及原生缺少 Host 的请求仍无 Host。
- `withUri()` 通过 `getHeader('Host')` 和 `withHeader('Host', ...)` 读写，沿用已有拼写，无需遍历字段。新 URI 无主机时不覆盖 Host。新 URI 有主机时，仅当 `preserveHost=true` 且原 Host 首项非空时保留原值，否则按新主机和端口更新。Message 已整理值列表，使用 `($this->getHeader('Host')[0] ?? '') !== ''` 判断，保留字符串 `'0'`。构造对外绝对地址时由业务提供真实来源。

**保留空路径。** [Uri](src/Message/Uri.php) 的字符串分量缺省为 `''`，端口缺省为 `null`。`new Uri()` 和解析缺少路径的引用均保留空路径。`?page=2` 和 `#tab` 转为字符串时保留原样，`appendQuery()` 只合并查询参数。

**合并查询参数。** `UrlParser::appendQuery()` 用 `parse_str()` 解析已有参数，按 `$args + $query` 合并，再由 `http_build_query($args + $query, '', '&')` 编码。即使 PHP 的 `arg_separator.output` 设为 `&amp;`，URL 中仍使用 `&`。相对引用仍为相对引用。重复标量键只保留最后一个值，键中的点和空格可能被转换为下划线，编码与顺序也可能改变。要求保留原始查询串的业务自行处理。

| 输入 | 新参数 | 结果 |
| --- | --- | --- |
| `/items?a=1` | `['b' => 2]` | `/items?b=2&a=1` |
| `?a=1` | `['b' => 2]` | `?b=2&a=1` |
| `https://example.com/items?a=1` | `['b' => 2]` | `https://example.com/items?b=2&a=1` |
| `/items?a=1` | `['a' => 2]` | `/items?a=2` |
| `/search?tag=a&tag=b` | `['page' => 2]` | `/search?page=2&tag=b` |
| `/items?a.b=1&a_b=2` | `['page' => 2]` | `/items?page=2&a_b=2` |

**用户信息。** 构造 URI 与 `withUserInfo()` 共用 `formatUserInfo()`。用户名为空时舍弃密码，`https://:pass@example.com/path` 输出为 `https://example.com/path`。用户名为 `'0'` 时正常保留。密码为 `null` 时只保留用户名，密码为空串时保留冒号，例如 `user:`。

**拼接地址。** `Uri` 面向 HTTP 请求和相对引用。`Uri::__toString()` 仅在 `getAuthority()` 非空时拼接 `'//' . $authority`，不为其他协议单独补分隔符。此时若路径非空且没有前导 `/`，就在路径前补一个 `/`。例如给 `reports/p1` 设置 `https` 和 `example.com` 后得到 `https://example.com/reports/p1`，`getPath()` 仍返回 `reports/p1`。`getAuthority()` 为空时，路径开头的多个 `/` 在输出时收为一个，避免被解释为主机。`//cdn.example/path` 自带主机，保留原样。参见 [RFC 3986 §5.4.1](https://www.rfc-editor.org/rfc/rfc3986.html#section-5.4.1) 和 [PSR-7 UriInterface](https://www.php-fig.org/psr/psr-7/)。

**普通 HTTP 路径。** [Dispatcher](src/Dispatcher.php) 取分发入口和 [Message\Request](src/Message/Request.php) 推导请求目标时共用一个内部路径处理方法。只读 `getPath()`，不改写 URI，不解析查询串或片段。显式目标和 `OPTIONS *` 分别见第 6.3 节和第 5.3 节。

| URI 路径 | 普通 HTTP 路径 |
| --- | --- |
| `null` 或 `''` | `/` |
| `reports/p1`、`'0'` | `/reports/p1`、`/0`，仅补缺少的前导斜杠 |
| `/orders`、`//orders`、`/a//b` | 原样保留为入口路径。匹配与控制器定位分别按第 5.3 节处理 |

本轮面向源站请求。代理使用的绝对形式请求目标不在自动转换范围内。组件不依据 `path_info` 中的 `://` 猜测地址类型，也不二次解析原始请求行。

| 输入 | 预期 URI 或 Header |
| --- | --- |
| 无 Host，监听端口 9501，路径 `/items` | URI 为 `/items`，主机为空，端口为 `null` |
| Host 为 `:8080`、`:` 或 `:abc`，请求目标为 `/items?q=1` | URI 和请求目标均为 `/items?q=1`，`getHeaderLine('Host')` 仍返回原值 |
| Host 为 `0:80`，路径 `/items` | 主机为字符串 `'0'`，URI 为 `http://0:80/items` |
| Host 为 `[::1]:8080`，路径 `/items` | 主机为 `[::1]`，端口为整数 `8080`，URI 为 `http://[::1]:8080/items` |
| 已有 `host: old.example`，新 URI 为 `https://new.example:8443/x` | `preserveHost=true` 保留原头，传 `false` 得到 `host: new.example:8443`。两者的 URI 均更新 |
| 手动构造 `new ServerRequest(uri: new Uri('https://example.com:8443/users'))` | 初始 `Host` 为 `example.com:8443` |
| 同一 URI，构造时传 `headers: ['host' => 'proxy.example']` | 保留 `host: proxy.example`，URI 不变 |

### 3.4 首次访问时转换上传集合

[ServerRequest](src/Message/ServerRequest.php) 用 `private ?array $uploadedFiles = null` 区分尚未加载和已加载的空集合。构造 Request 时不遍历原生 files。两个读取入口共用同一份结果。

```php
public function getUploadedFiles()
{
    return $this->uploadedFiles ??= $this->createUploadedFiles();
}

public function getUploadedFile($name)
{
    return $this->getUploadedFiles()[$name] ?? null;
}
```

基类的 `protected function createUploadedFiles(): array` 返回 `[]`。具体 Request 重写该方法，调用 `normalizeFiles($this->request?->files ?? [])`。首次访问任一键时转换整棵元数据树，后续读取复用同一批 UploadFile，不分字段缓存，不打开文件、不读取请求正文。显式 `withUploadedFiles($files)` 直接替换集合，允许多次设置，传入 `[]` 也不会回读原生数据。

**鉴权示例。** 请求带有 500 个附件，鉴权失败后直接返回 401，组件不创建 UploadFile。Swoole 在请求回调前完成的表单解析和临时文件写入仍然发生。若先设置 `withUploadedFiles([])`，即使原生包含附件，按键读取也返回 `null`。

| 配置 | 原生临时文件名示例 | 组件访问方式 |
| --- | --- | --- |
| `http_parse_files=false` | `$files['orders'][1]['contract']['tmp_name']` | `$request->getUploadedFile('orders')[1]['contract']` |
| `http_parse_files=true` | `$files['orders']['tmp_name'][1]['contract']` | 同上 |

每个顶层字段只判断一次结构。若 `tmp_name` 和 `error` 都是数组，沿同一条键路径检查叶子，分别为字符串和整数时按元数据列处理。这可以区分列结构与业务字段恰好同名的情况。按列存储时，每次只组合当前子项，随后与默认结构共用递归和文件构造逻辑。保留有效文件的错误状态和大小信息，不猜测缺失列、不重建原始表单。

**只访问元数据。** 构造上传集合、读取原生提供的大小或错误码时，不调用 `is_file()`、`is_readable()`、`filesize()` 或 `fopen()`。例如收到 100 个附件，仅列出文件名与声明大小时，组件打开文件 0 次。临时文件是否仍可读取由实际访问时的 `getStream()` 或 `moveTo()` 确认。

**按错误码区分上传结果。** 两种结构使用相同的叶子处理规则。

| 原生结果 | 组件行为 |
| --- | --- |
| `UPLOAD_ERR_NO_FILE` | 跳过未选择的文件，保留其所在分组 |
| `UPLOAD_ERR_OK` | `tmp_name` 为非空字符串时构造文件，包括声明大小为 0 的文件。缺少路径或路径为空串时跳过 |
| 其他明确的上传错误 | 即使 `tmp_name` 为空也按原键保留错误项，允许通过 `getError()` 读取错误码。`getStream()` 和 `moveTo()` 直接抛出 `FileException`，不打开文件、不触碰目标 |

**统一保留原键。** 每一层按原键写入非 `null` 的转换结果，保留空分组。不区分自动下标和显式下标。已被原生解析丢弃或覆盖的项不重建。同一路径混作文件和分组由提交方负责。

例如原生 `docs` 有键 0、1、2，第一项未选文件，结果保留 1、2。按原键与其他字段关联。纯列表展示需要连续索引时，调用方在具体列表上使用 `array_values($request->getUploadedFile('docs') ?? [])`。

[6.2.0](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_request.cc#L569-L579) 和 [6.3.2](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_request.cc#L765-L790) 生成的 `size` 和 `error` 都是整数。两种结构共用同一文件构造入口，直接传入 `tmp_name`、`size`、`error`、`name` 和 `type`，不对数字字符串做专门转换。独立构造 [UploadFile](src/Message/UploadFile.php) 后执行 `moveTo()` 也要求整数 `UPLOAD_ERR_OK`，大小为非负整数或 `null`。构造时对负数大小抛 `InvalidArgumentException`，不打开源文件。标量参数遵循 PHP 调用端的类型规则，不另做字符串兼容。

**订单附件示例。** 下表同样适用于两种 `http_parse_files` 配置。假设扩展已提供下列各项，业务读取 `$request->getUploadedFile('orders')`。

| 原生表单项 | 样例元数据 | 返回集合中的对应项 |
| --- | --- | --- |
| `orders[0][contract]` | `UPLOAD_ERR_NO_FILE` | `[0] => []`，保留订单分组 |
| `orders[1][contract]` | `UPLOAD_ERR_OK`，临时路径有效，大小为 0 | `[1]['contract']` 是 UploadFile，`getSize()` 返回整数 0 |
| `orders[2][contract]` | `UPLOAD_ERR_PARTIAL`，临时路径为空 | `[2]['contract']->getError()` 返回 `UPLOAD_ERR_PARTIAL`，不能打开或保存 |

### 3.5 上传文件的保存与生命周期

**区分源路径、读取流和目标文件。** 原生 Request 释放时，Swoole 按登记的路径清理上传临时文件。`Response::end()` 不决定清理时机。UploadFile 不持有原生 Request，不修改 `tmpfiles`，不提前打开流，也不删除或重命名源文件。仅保留 UploadFile 不能延长原生路径的有效期。异步任务应接收已经保存的目标路径。

手动构造 `UploadFile` 时，调用方继续管理源文件。组件对两种来源使用相同的保存流程，无需记录来源或提供删除开关。

**路径和已打开的流。** UploadFile 释放时只释放对读取流的引用，Request 不递归关闭上传集合。若外部仍持有 `$stream = $file->getStream()`，文件描述符可能在临时路径消失后继续存活。调用方应及时释放引用，不依赖跨请求读取。成功保存时按下文立即关闭读取流，包括外部引用指向的同一实例。

**调用方约定。** `moveTo()` 的目标必须是支持同目录独占创建和原子替换的本地文件路径。远程存储和对象存储由业务存储层处理，组件不探测协议或增加上传适配器。预建目标父目录，选择独立于源文件的持久化路径，不得使用源文件的别名或复用原生 Request 仍登记的临时路径。目录权限、并发初始化、同名覆盖和锁由业务负责。

**文件权限。** 新文件沿用运行环境的创建权限，组件不指定权限位、不调用 `chmod()`、不修改进程 `umask`。如需特定文件权限，请在 `moveTo()` 成功后自行设置并检查结果。若文件从创建起就必须限制访问，应提前配置目录和运行环境，避免保存后再收紧权限产生短暂暴露。

**一次保存的执行顺序。**

1. `assertAvailable()` 检查已移动状态和上传错误。
2. `validateTarget()` 检查目标路径参数和文件类型。非字符串或空串抛 `InvalidArgumentException`，允许文件名 `'0'`。目标只能是不存在的路径或普通文件。目录、符号链接（含悬空链接）和其他特殊文件抛 `FileException`。前两步失败不触碰源流或中间文件。
3. 在目标目录用 `fopen($temporary, 'xb')` 独占创建中间文件，不单独检查父目录是否存在或可写。创建操作返回 `false` 时抛 `FileException`，不打开或重新定位源流，也不删除创建失败的路径。创建成功后立即进入异常清理范围。
4. 取得或复用读取流，按 `$expected = $this->size ?? $stream->getSize()` 取得预期长度。有声明值时不再查询流大小。执行 `rewind()`，让部分读取过的文件也从头复制。不重开失效资源。`copyStream()` 对同一读取流的底层资源和中间文件资源分块复制，算法见第 9.3 节。
5. 成功关闭中间文件后，在同一目录内原子替换目标。不从旧文件复制权限、所有者、ACL 或扩展属性。
6. 替换成功即将私有布尔值 `$moved` 从 `false` 置为 `true`，不清空路径或元数据，关闭并释放组件打开的读取流。此后 `getStream()` 和 `moveTo()` 均抛 `FileException`，文件名、声明大小和原始错误码仍可读。需要多份副本时由业务复制持久化文件。

**复制上限与 EOF。** 每次 `stream_copy_to_stream()` 最多复制 1 MiB，已知长度时还受剩余字节数限制。由 PHP 在资源之间复制，避免在 PHP 变量中反复生成整块字符串。长度为零时直接进入完整性检查。剩余量归零且尚未确认 EOF 时，只读 1 字节探测，额外字节不写入目标。长度未知时分块复制到 EOF。

复制返回 `false`，或返回 0 且源未到 EOF 时抛 `FileException`。正数小于本次上限时按实际复制量推进，不能仅凭一次返回量判定失败。到达 EOF 时若已知长度仍有剩余，或探测时读到额外字节、读取失败、空读却未确认 EOF，也抛 `FileException`。未知长度只能根据复制结果和 EOF 判断，无法检测被底层表现为正常 EOF 的截断。

**替换前失败。** 从成功创建中间文件起，打开源流、回到开头、复制、关闭或替换失败时，关闭仍打开的中间文件并只清理本次创建的路径，保留原目标和原始异常。只有替换成功才标记已移动。重试从第 1 步开始，不恢复或重开被调用方关闭的流。

**与 [PSR-7 UploadedFileInterface](https://www.php-fig.org/psr/psr-7/#36-psrhttpmessageuploadedfileinterface) 的差异。** 接口要求移动完成时移除原文件或流。这里保证当前对象只能成功保存一次，源路径在返回后仍可能存在，不保证立即移除。保存结果以目标提交为准，源路径的后续清理不参与返回值或异常判断。

**异常契约。** 无效路径参数抛 `InvalidArgumentException`。上传错误、重复移动、长度不符及组件检测到的文件操作失败（例如 `fopen()` 返回 `false`）抛 [FileException](src/Exception/FileException.php)，它直接继承 `\RuntimeException`。组件不抑制 PHP Warning，也不替换错误处理器。调用方的错误处理器若先抛出 `ErrorException` 或其他异常，文件操作不会返回 `false`，组件清理已创建的中间文件后原样传播该异常。`catch (FileException)` 只处理组件报告的失败。

**复用读取流。** 调用方可在保存前读取文件头，无需自行回卷。若还要保存，须保持流有效。提前 `close()` 或 `detach()` 属于调用错误，组件不预检底层资源、不重新打开源文件，也不将流自身的异常包装成 `FileException`。即使此时 `rewind()` 抛错，组件仍负责清理自己的中间文件并原样传播异常。

**保存示例。** 每行从一份独立的上传文件开始，内容为 `ABCDEF`，默认声明大小为 6。

| 场景 | 操作 | 预期结果 |
| --- | --- | --- |
| 部分读取后移动 | 先读取 `AB`，再移动到已有目录下的 `/data/a.txt` | 目标为完整的 `ABCDEF`，组件读取流关闭，原生临时路径仍由 Swoole 管理 |
| 重复使用 | 成功移动后再获取流或移动到 `b.txt` | 两种操作均抛 `FileException`，不创建第二份文件，`getSize()` 仍为 6 |
| 保留上传对象 | 保存后仅保留 UploadFile，释放原生 Request | 正常清理后临时路径消失，持久化目标仍为 `ABCDEF` |
| 手动构造 | 以 `/data/source.txt` 为源，保存到 `/data/copy.txt` | 两份文件均存在，调用方决定何时删除源文件 |
| 父目录缺失 | 移动失败，业务建好目录后用仍有效的源重试 | 首次不打开源文件、不创建目录，第二次可成功 |
| 中间文件名冲突 | 独占创建失败 | 不调用 `discardTemporary()`，同名文件和原目标均不变 |
| 首次打开源失败 | 创建中间文件后 `fopen()` 返回 `false` | 抛 `FileException`，清理本次中间文件，旧目标不变，未标记已移动 |
| 错误处理器中断读取 | 打开源文件的 Warning 被转为 `ErrorException` 或业务异常 | 清理本次中间文件，保留旧目标，传出同一个异常对象。修复源文件后可重试 |
| 调用方使流失效 | 对 `getStream()` 返回的流执行 `close()` 或 `detach()` 后再 `moveTo()` | 复用原流，传播流异常，清理本次中间文件，旧目标和移动标记不变 |
| 复制中途失败 | 已复制 `ABC` 后写入失败，排除故障后重试 | 首次清理中间文件并保留旧目标，重试从头保存 `ABCDEF` |
| 声明大小为 -1 | 手动构造 | 构造即抛 `InvalidArgumentException`，不访问文件 |
| 声明为 0，源为空 | 尚未确认 EOF | 请求 1 字节，确认 EOF 后成功保存空文件 |
| 声明大小为 0 或 4 | 源为 `ABCDEF` | 分别复制 0 或 4 字节，探测到 `A` 或 `E` 后失败，清理中间文件，保留旧目标 |
| 声明为 6，源为 `ABCDEF` | 最多复制 6 字节 | 写满后若尚未确认 EOF，探测 1 字节确认结束，保存成功 |
| 声明为 1 MiB | 写满一块后尚未确认 EOF | 再请求 1 字节。确认 EOF 则成功，读到额外数据则失败并保留旧目标 |
| 声明大小为 8 | 尝试覆盖内容为 `OLD` 的文件 | 长度校验失败，目标仍为 `OLD` |
| 未声明大小 | 手动构造时传 `null` | 流大小为 6 时按 6 字节校验。流大小也未知时分块读到 EOF，要求每块完整写入 |
| 目标为符号链接 | 尝试覆盖链接 | 链接及其指向的文件均保持不变 |
| 已有只读文件 | 目录及系统允许替换只读普通文件 | 新文件沿用创建时的权限。若 `rename()` 返回 `false`，旧文件保持不变并抛 `FileException` |

## 4. Response 输出与失败处理

**普通响应先完成业务，再提交一次。** 先确定业务结果，再构造对应的响应。缓冲 `write()` 仅更新本地正文，`sendFile()` 检查并选择文件，`end()` 只结束业务写入。最终提交由 `send()` 完成。若业务在构造响应前失败，异常处理器可以根据异常构造本次响应。

**业务异常本身不会改变响应状态。** 业务最清楚异常发生时是否已经产生输出。组件无法从当前状态推断哪些内容可以丢弃，因此不自动构造 500 或重置输出模式。先写入再执行业务时，异常处理器仍面对同一个响应对象。已经写入的内容、选定的模式和提交进度继续有效。

**流式响应允许边执行边发送。** Chunk 从首个有效块开始应用元数据并尝试发送正文。后续业务失败时，调用方按应用协议决定停止输出或发送流内错误消息，组件不把已开始的流改成普通错误响应。

| 场景 | 操作 | 结果 |
| --- | --- | --- |
| 订单更新失败 | 更新抛错，尚未构造成功响应，异常处理器设置 409 并写入错误信息 | 最终只提交一次 409 响应 |
| 提前写入成功信息 | 默认缓冲先写 `success`，更新抛错，又写 `error` | 若提交，正文为 `successerror`。调用方应将成功写入移到更新完成后 |
| 提交后继续执行 | 响应已提交，后续操作抛错，再次调用 `send()` | 返回 `false`，不产生第二份响应 |
| SSE 中途失败 | 已发送两条事件，获取第三条时抛错 | 已发事件不可撤回，组件不自动生成错误事件或改发 500 |

### 4.1 用显式调用选择模式

**模式由组件入口决定。** 删除 `assertEmptyBody()` 及模式判断中的全部 `getSize()` 调用。首次绑定空流、非空流和大小未知的流都代表选择缓冲。切换前不读取正文、不检查游标、不推断调用方是否写过底层资源。

| 操作 | 可以执行时的行为 |
| --- | --- |
| `getBody()` | 只取得流，不锁定模式。直接改流后再选择 Chunk 或文件，组件只发送选定来源，不检查被绕过的缓冲内容 |
| `withBody($stream)` | 仅在未结束且处于初始或缓冲模式时允许绑定或替换。成功后选择缓冲，其他情形抛 `LogicException` |
| `write($data)` | 先检查生命周期，再检查文件冲突。空串成功且不选模式、不提交头。`'0'` 是有效正文。非空写入走已选 Chunk，否则选择缓冲。未绑定流时追加字符串，已有流时按当前游标写入 |
| `redirect()` | 允许修改元数据时设置状态码和 `Location`，保留当前输出模式和内容，不创建流、不立即结束响应 |
| `enableChunk(): void` | 选择 Chunk，可写期间重复启用幂等。启用本身不提交元数据，首块应用元数据前可以用 `reset()` 放弃整份响应 |
| `sendFile($path)` | 仅未结束的初始模式允许选择整份文件。已选文件时再次调用直接抛 `LogicException`，同一路径也不例外，不检查新路径、不改变原选择。首次空路径抛 `InvalidArgumentException`，非可读普通文件抛 `RuntimeException`。检查失败仍为初始模式 |

先检查生命周期，再判断模式。未重置时跨模式调用在切换前抛 `LogicException`。两种 Chunk 阶段属于同一输出模式，重复启用不会退回首块之前。`redirect()` 与 `setCookie()` 共用元数据可写判断，结束或首块锁定后按第 4.2 节返回 `false`。原生 [redirect()](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_response.cc#L1976-L1999) 会立即结束响应，组件不调用它。

**缓冲正文只保留一个来源。** 普通 JSON 响应通常只调用 `write()` 和 `send()`，直接使用字符串可省去创建内存流、写流和再读回字符串的开销。`getInitializedBody() === null` 时以 `$buffer` 为准，不另设存储模式。首次 `getBody()` 将当前内容写入新的可写 `Message\Stream`，成功后清空 `$buffer`，后续只读写同一流。`withBody()` 成功绑定后直接丢弃旧缓冲，不把旧内容拼进新流。模式互斥仍由 `outputMode` 决定，不能从缓冲长度或流是否存在推断。

**只读流可作为完整响应正文。** 绑定和提交都不要求流可写。需要写入时可换成可写流。组件不预查 `isWritable()`，也不自动复制正文。需要回显请求原文时，可用 `$response->write((string) $request->getBody())`，避免共享请求流。

**输出选择示例。** 每行从已绑定原生响应的新实例开始，冲突时只描述该次调用对响应对象的影响。

| 操作顺序 | 预期结果 |
| --- | --- |
| `getBody()` → `sendFile('a.pdf')` | 允许发送文件，单纯取流未选定缓冲模式 |
| `write('A')` → `write('0')` → `send()` | 直接发送 `A0`，不创建流。提交后首次 `getBody()` 仍可取得相同正文 |
| `write('ABC')` → `getBody()` → `write('Z')` | 首次取流时游标为 3，最终为 `ABCZ` |
| `write('ABC')` → `getBody()->rewind()` → `write('Z')` | 遵循当前游标，最终为 `ZBC` |
| `write('ABC')` → `withBody(new Stream('Q'))` | 只提交 `Q`，不创建旧缓冲对应的流 |
| `withBody(new StringStream('hello'))` → `send()` | 提交 `hello`，无需写入流 |
| `withBody(new StringStream('hello'))` → `write('!')` | 传播 `RuntimeException`，流仍为 `hello`，生命周期保持 `STATUS_NOT_END`。捕获后可用 `withBody(new Stream('world'))` 替换并提交 `world` |
| `withBody(new StringStream('hello'))` → `send()` 成功 → `write('!')` | 已提交 `hello`，写入直接返回 `false`，不再访问流 |
| `withBody(new StringStream('hello'))` → `withBody(new Stream(''))` → `write('world')` → `send()` | 写入前主动替换流，只提交 `world` |
| `withBody(new Stream('ABC'))` → `write('Z')` | 此 Stream 初始游标在 0，缓冲内容为 `ZBC`。需要追加时由调用者先定位到末尾 |
| `withBody(new Stream('ABC'))` → `(string) $response->getBody()` → `write('Z')` | 当前 SplStream 读完后游标在末尾，得到 `ABCZ`。自定义流以其实际行为为准 |
| `write('')` → `enableChunk()` → `write('0')` | 发送一个内容为 `0` 的有效块 |
| `withBody(空流)` → `enableChunk()` | 抛 `LogicException`，保留缓冲模式 |
| `write('A')` → `sendFile('a.pdf')` | 抛 `LogicException`，缓冲正文仍为 `A` |
| `sendFile('a.pdf')` → `redirect('/login')` | 文件模式保持不变，设置重定向状态与 `Location`。组件不替业务撤销下载 |
| `sendFile('a.pdf')` → `sendFile('b.pdf')` 或再次选择 `a.pdf` | 第一次成功后，第二次抛 `LogicException`。若调用方捕获后继续提交，选中的仍为 `a.pdf` |
| `sendFile('missing.pdf')` 失败，捕获后选择 `b.pdf` | 首次未选定文件，允许选择可读的 `b.pdf`。两次选择操作均未发送正文 |

### 4.2 输出模式与生命周期

只记录 `outputMode` 和 `lifecycle` 两个状态维度。`getSendFile()` 返回已选择的路径或 `null`，`isChunk()` 在两个 Chunk 阶段均返回 `true`。两者只读现有字段，不表示发送成功。

| `outputMode` | 含义 |
| --- | --- |
| `MODE_INITIAL` | 尚未选择输出方式 |
| `MODE_BUFFERED` | 提交缓冲正文 |
| `MODE_FILE` | 已选定唯一文件，未重置时不允许再次选择 |
| `MODE_CHUNK` | 已启用分块，尚未应用元数据 |
| `MODE_CHUNK_STARTED` | 首块元数据已应用，后续只写正文。即使原生首块写入失败也保持此模式 |

`isEndResponse()` 返回以下既有整数常量。只有 `STATUS_NOT_END` 允许业务写入。

| `lifecycle` | 含义 |
| --- | --- |
| `STATUS_NOT_END`（0） | 可以构造响应，也可以直接最终提交 |
| `STATUS_LOGICAL_END`（1） | 已调用组件 `end()`，停止构造，只允许最终提交，不再移交 |
| `STATUS_REAL_END`（2） | 组件已开始最终提交，或在首块 Chunk 应用元数据时失败。后续不允许再提交 |
| `STATUS_RESPONSE_DETACH`（3） | 已成功移交原生响应 |

- `end()` 仅将 0 推进到 1，重复调用不改变状态。结束后 `write()`、`redirect()`、`setCookie()` 返回 `false`，`withBody()`、`sendFile()`、`enableChunk()` 抛 `LogicException`。此时 `detach()` 返回 `null`。
- 已进入 `MODE_CHUNK_STARTED` 时，`redirect()`、`setCookie()` 也返回 `false`。业务应在结束或首块锁定前确定元数据。组件不重写所有继承的消息修改方法来冻结对象。逻辑结束后擅自修改仍可能影响待提交内容，已应用的元数据则不会重发。
- 原生响应引用使用 `?SwooleResponse`，保留 `getSwooleResponse()`。

**显式放弃待提交的响应。** `reset(): bool` 只在 `STATUS_NOT_END` 且首块元数据尚未应用时允许执行。成功后仍是同一对象、同一原生绑定，调用方持有的其他响应引用也能看到新状态。此操作不访问原生对象、不读取旧正文、不发送数据。无原生绑定时也可调用。

- 成功返回 `true`。恢复 `200 OK`、协议版本 `1.1` 和默认 `Server: EasySwoole`。清除所有旧 Header（包括 Cookie、CORS 和文件相关字段）、缓冲和文件选择，解除对旧流的引用，不主动关闭外部持有的流。输出模式回到 `MODE_INITIAL`，可重新选择正文来源。需要的业务字段由调用方重新设置。
- 拒绝返回 `false`，不改变任何属性。拒绝重置不会取消待提交的内容，也不会代替调用方执行 `end()` 或 `send()`。不要在未检查结果时追加替代正文。

| 操作 | 结果 |
| --- | --- |
| `write('A')` → `reset()` → `enableChunk()` | 丢弃 `A`，进入尚未发送的分块模式 |
| `sendFile('a.pdf')` → `reset()` → `sendFile('b.pdf')` | 假设文件均可读，最终仅选择 `b.pdf` |
| `enableChunk()` → `write('')` → `reset()` | 没有应用元数据，重置成功 |
| `sendFile('a.pdf')` → `end()` → `reset()` | 重置被拒绝，正常 `send()` 仍按原状态处理 `a.pdf` |
| 首块元数据已应用 → `reset()` | 即使原生首块写入失败也拒绝重置，`send()` 只负责结束分块 |
| 已消耗提交机会或已移交 → `reset()` | 返回 `false`，不能重新取得提交机会 |

**无原生响应。** `new Response()` 可构造和序列化缓冲消息。`sendFile()` 仍检查路径并记录选择，`enableChunk()` 仅选择模式。实际提交、首次有效 Chunk 写入和实际分离都通过同一个私有方法取得原生引用。缺失时抛 `LogicException`，不记为 I/O 失败，不改变生命周期。无需访问原生对象的短路规则优先。

**先加密，再写入。** 业务完成原文构造和加密后，只向响应写入密文。加密抛错时，本例还没有写入任何正文。

```php
$body = encrypt($raw);
$response->write($body);
$response->end();
```

此时再调用 `write('extra')` 返回 `false`，`withBody($stream)` 抛 `LogicException`。正常提交只发送 `$body`，组件不读取明文或提供结束后换流的特殊入口。

### 4.3 正文格式与元数据

**格式由写入方决定。** `Response::write(string $str)` 只处理已经生成的字符串。检查生命周期和文件冲突后，空串直接成功，其他数据按当前模式进入 `writeBuffer()` 或 `writeChunk()`。不解析数据、不推断媒体类型、不设置业务状态码。JSON、XML、CSV、SSE 和密文使用同一个入口。

**JSON 由 Controller 完成。** `writeJson()` 的实现示意见第 9.6 节。先检查响应是否结束，再编码，随后设置状态码与 `Content-Type`，最后返回 `Response::write()` 的结果。Chunk 首块按此时的响应状态码判断是否允许正文。编码失败直接传播 `JsonException`。

已选择文件后调用 `writeJson()` 属于调用错误。写入会因模式冲突被拒绝，先前设置的元数据不回滚。输出模式由 Response 统一约束，Controller 不重复检查文件或 Chunk 模式。调用方捕获此类错误后不能假设原响应仍适合提交。若首块已经发出，后续 `writeJson()` 可能改变消息对象的状态码，但不能改变已提交的 HTTP 状态。连续的 JSON 对象不会自动形成一份 JSON 文档。业务发送 NDJSON 等流式格式时，自行设置媒体类型、逐条编码并用 `write()` 写入分隔符。

**框架标识。** 具体 `EasySwoole\Http\Response` 构造时调用 `$this->withAddedHeader('Server', 'EasySwoole');`。通用 `Message\Response` 不添加该字段。业务可用 `withHeader()` 覆盖或 `withoutHeader()` 移除。移除后组件不补回，扩展仍可能添加自己的默认字段。

**元数据只应用一次。** 完成必要的正文准备后，先调用原生 `status($this->getStatusCode(), $this->getReasonPhrase())`，再按集合顺序提交各字段（含 `Set-Cookie` 和显式 `Content-Length`）。所有状态共用同一提交流程。失败即停止，不重排或回滚。

- `withStatus($code, $reasonPhrase)` 先将状态码赋给 `int` 属性，仅在短语为 `''` 时使用 `Status::getReasonPhrase($this->statusCode) ?? ''`。例如传入 `'0204'` 后，读取、正文判断与提交均使用整数 `204`，默认短语为 `No Content`。业务负责传入合法状态码，组件不额外校验范围。显式短语原样保留，包括 `'0'`。无已知短语时向扩展传空串，由扩展决定报文中的默认文本。无需标记短语来源。
- 每个字段只提交一次，调用 `$native->header((string) $name, count($values) === 1 ? $values[0] : $values)`。PHP 数组可能将纯数字字段名转为整数，传给扩展时转回字符串。空字符串和 `'0'` 均按原值提交。线上字段名格式化由扩展负责。
- 具体 Response 的 `setCookie()` 在元数据可写时立即用 [Swoole\\Http\\Cookie::toString()](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_cookie.cc#L375-L432) 生成单条字段值，追加至 `Set-Cookie`。返回 `false` 时不追加，异常直接传播。有效期相关的 Max-Age 在构造字段时确定，长任务应在接近提交时设置。
- [原生 Cookie 编码](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_cookie.cc#L177-L206) 将空值编码为删除指令，`'0'` 是有效值。删除客户端 Cookie 需匹配原 Path 和 Domain。`withoutHeader('Set-Cookie')` 只移除消息中的待发送字段。
- 手写 `set-cookie` 与 `setCookie()` 追加到同一字段。替换、追加、删除和审计共用 Header 集合。提交时[多值一次传数组](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_response.cc#L364-L372)，不重复调用原生 `cookie()`，不另存参数。

**JSON 示例。** 普通响应调用 `writeJson(201, ['id' => 7], 'created')`，预期状态为 201，类型为 `application/json;charset=utf-8`，正文为 `{"code":201,"result":{"id":7},"msg":"created"}`。若结果中含 `NAN`，编码抛出 `JsonException`，本次调用未设置 JSON 头或写入正文。

### 4.4 提交、分离与失败

**提交结果。** `send(): bool` 只报告本次最终提交。`true` 表示原生收尾调用成功，不能证明客户端已收到全部数据。`false` 表示原生操作返回失败，或当前响应已失去提交资格。组件不缓存上一次的结果，不预查原生 `isWritable()`，也不识别调用方绕过组件执行的原生操作。正文准备或原生调用抛出的异常原样传播。

**最终提交顺序。** `send()` 对 `STATUS_REAL_END` 和 `STATUS_RESPONSE_DETACH` 直接返回 `false`。其余情况先取得原生引用，随即进入 `STATUS_REAL_END`，再按模式准备正文并应用元数据。后续失败不恢复提交机会。

| 阶段 | 处理方式 |
| --- | --- |
| 初始或缓冲 | 允许正文时先取 `$body = $this->getInitializedBody()`，以 `$content = $body === null ? $this->buffer : (string) $body` 准备正文。应用元数据后调用 `end($content)`。不为提交创建流，不在提交后清空正文，以便审计 |
| 文件 | 允许正文时应用元数据并直接调用原生 `sendfile()`，不重复预检。零字节文件交给扩展。204、205、304 跳过文件发送 |
| Chunk | `MODE_CHUNK` 先应用元数据，成功后调用无参数 `end()`。`MODE_CHUNK_STARTED` 直接调用无参数 `end()`。不累计长度、不重建分块报文 |
| 已有流的缓冲写入 | `write()` 返回的字节数与 `strlen($data)` 不符时抛 `RuntimeException`，流抛出的异常原样传播。保持 `MODE_BUFFERED` 和 `STATUS_NOT_END`，不回滚流内容或游标 |
| 元数据应用 | 任一步返回 `false` 或抛错即停止。首次有效 Chunk 应用元数据失败时，先进入 `STATUS_REAL_END`，再返回 `false` 或传播原异常。最终提交时已经处于该状态 |
| 原生 `write()`、`end()`、`sendfile()` | 直接返回本次调用结果，异常原样传播。组件不追加发送、不自动改状态码、不补调 `end()` |

**缓冲写入失败后的处理。** 流可能已经写入部分数据。调用方捕获异常后，可以修复原流、用 `withBody()` 替换正文或放弃提交。若异常处理器正常返回，服务入口仍可能提交当前正文。组件不会自动丢弃或校验残留内容。

**分块写入与最终提交相互独立。** 元数据锁定后，即使原生 `write()` 返回 `false` 或抛错，也无法据此判断实际发送进度。调用方决定是否继续生产数据。后续显式写入或最终提交仍走正常流程，不重放元数据。`send()` 的返回值不汇总历次写入结果。

**自定义流的边界。** [PSR-7 StreamInterface](https://www.php-fig.org/psr/psr-7/) 约定 `__toString()` 不抛错。空字符串是有效结果。违反约定的实现如果抛错，直接传播。

**分离。** 仅 `STATUS_NOT_END` 且尚未进入 `MODE_CHUNK_STARTED` 时允许尝试 `detach()`。其他情况返回 `null`，不调用原生分离。原生拒绝时保留状态，成功时返回 fd 并进入 `STATUS_RESPONSE_DETACH`。成功分离表示调用方接管原生响应。原对象中未提交的状态码、Header（含 Cookie）、缓冲正文和文件选择均不自动发送或转交，调用方自行处置。

`Response::createFromFd($fd)` 仅在原生 `Swoole\Http\Response::create($fd)` 成功时构造独立响应。原生返回 `false` 时抛 `RuntimeException`，原生抛出的异常直接传播。不预查连接、不自动重试，创建成功也不保证后续写入成功。接管方按原请求的业务约定自行组织输出。组件不保存 fd 到请求的映射，不支持用新对象续写已经开始的分块报文。直接操作原生对象的责任见第 2 节。 `StreamInterface::detach()` 只分离流资源。

**原生析构边界。** “不重发”只约束组件发起的调用。[原生 Response 析构](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_response.cc#L110-L131) 可能自行结束未完成的响应。组件不依赖析构发送错误响应，也不为阻止析构而调用 `detach()`。

| 场景 | 样例输入 | 预期结果 |
| --- | --- | --- |
| 无原生对象 | `new Response()` 写入 `A` 后直接调用 `send()` | 抛 `LogicException`，未读取正文或消耗提交机会，仍可写入 `B` 并序列化 `AB` |
| 首次选择下载失败 | `sendFile()` 时文件不存在 | 当场抛 `RuntimeException`，未选择文件模式、未应用元数据，业务可捕获并设置 404 |
| 缓冲短写 | 自定义流只写入 `AB`，对 `write('ABC')` 返回 2 | 抛 `RuntimeException`。捕获后直接提交可能发送 `AB`。先用 `withBody(new Stream('ABC'))` 替换再提交则发送 `ABC` |
| 首次取流短写 | `write('ABC')` 后首次 `getBody()` 向新流只写入 2 字节 | 抛 `RuntimeException`，不绑定残缺的新流，原缓冲仍为 `ABC` |
| 首块元数据失败 | 原生状态设置成功，设置 Header 返回 `false` | 进入 `STATUS_REAL_END`，本次写入返回 `false`，未调用原生 `write()`。再次写入或提交均返回 `false`，不重放状态 |
| 首块正文失败 | 元数据应用成功，原生 `write('A')` 返回 `false` | 本次返回 `false`，元数据已锁定。若业务继续写 `B`，只调用原生 `write('B')` |
| 分块中途失败 | 第二块返回 `false`，业务停止生产数据，随后调用 `send()` | 正常调用一次原生 `end()`。若返回 `true`，仅表示本次结束调用成功 |
| 下载发送失败 | 文件选定后被删除，原生 `sendfile()` 返回 `false` | 提交返回 `false`，不再调用 `end()` 或重试下载 |
| 分离成功 | 缓冲 `hello` 后 `detach()` 返回 fd 42 | 原响应不再提交，接管方创建的新响应没有 `hello` |
| 接管失败 | 已成功分离，原生 `create($fd)` 返回 `false` | `createFromFd()` 抛 `RuntimeException`，不创建空响应，旧对象仍保持分离 |
| 分离被拒 | 已成功发送首个有效块后调用 `detach()` | 返回 `null`，原响应仍负责收尾 |
| 逻辑结束后分离 | `write('OK')` → `end()` → `detach()` | 返回 `null`，不调用原生分离，最终提交仍发送 `OK` |

### 4.5 无正文状态与 Chunk 锁定

**状态码判断。** `statusAllowsBody()` 只判断响应状态码。

```php
private function statusAllowsBody(): bool
{
    return !in_array($this->getStatusCode(), [204, 205, 304], true);
}
```

**缓冲和文件。** `sendFile()` 在初始模式下用 `is_file()` 和 `is_readable()` 检查可读普通文件，调用方可当场捕获异常。检查不保证文件持续有效。最终提交才按状态码决定是否读取缓冲流或调用原生 `sendfile()`。204、205、304 跳过正文，应用消息中的元数据后调用一次无参数 `end()`。

**下载范围。** `sendFile($path)` 只选择整份文件。组件不解析 `Range`、不自动生成 206 或 `Content-Range`。业务需要部分下载时自行处理范围及响应，直接操作原生响应时遵循第 2 节的接管约定。

**Chunk。** 通过第 4.1 节的可写检查后，按下列顺序处理。首次有效块指锁定前遇到的第一个非空且状态码允许正文的块，`'0'` 也是有效块。

1. 空串直接返回 `true`。锁定前遇到非空块且状态码为 204、205 或 304 时抛 `LogicException`，不调用原生方法、不消耗提交机会。
2. 首次有效块先取得原生引用，成功应用元数据后立即进入 `MODE_CHUNK_STARTED`，再调用原生 `write($data)`。元数据失败与正文发送失败分别按第 4.4 节处理。
3. 锁定后继续发送非空块，不再检查消息对象的状态码或重复应用元数据。最终按第 4.4 节收尾。

**无正文时的字段责任。** 状态码只控制正文。组件按第 4.3 节提交显式字段，不根据状态码删除、补写或修正 `Content-Length`、`Transfer-Encoding`。业务在确定最终状态后检查显式字段，例如改为 204 时移除先前设置的长度和传输编码，304 若指定长度则须与对应 200 响应一致。

组件不为计算长度而读取正文、打开文件或模拟压缩。原生补头限制见第 8 节。协议依据为 [RFC 9110 §8.6](https://www.rfc-editor.org/rfc/rfc9110.html#section-8.6)、[§15.3.6](https://www.rfc-editor.org/rfc/rfc9110.html#section-15.3.6) 和 [RFC 9112 §6.3](https://www.rfc-editor.org/rfc/rfc9112.html#section-6.3)。1xx 临时响应、协议升级和 CONNECT 隧道不纳入本轮最终响应流程。

**状态变化示例。** 以下均假设原生调用成功。

| 操作顺序 | 最终输出 |
| --- | --- |
| Chunk 写入 `A`，再将对象状态改为 204，继续写入 `B` | 状态 200，先后发送 `A`、`B` |
| Chunk 在 204 时写 `A` | 抛 `LogicException`，仍为 `MODE_CHUNK`，没有发送任何字段或正文 |
| Chunk 在 304 时写空串后提交 | 写入返回 `true`，提交时只应用消息中的元数据并调用无参数 `end()` |
| 缓冲模式在 204 时写 `A`，改为 200 后写 `B` 并提交 | 状态 200，发送 `AB`，提交时才判断是否发送正文 |
| 缓冲 `ABC` 后在提交前改为 204 | 状态 204，无正文 |
| 已设置 `Content-Length: 3`，后改为 204 | 业务在提交前调用 `withoutHeader('Content-Length')`。组件不提交该字段，不读正文。扩展仍可能自动补头 |
| 发送可读的 `report.pdf`，未手动指定类型，扩展识别为 PDF | `application/pdf`，发送文件 |
| 选择可读文件后改为 304 | 保留所选路径，提交时只发送消息中的元数据，不调用原生 `sendfile()` |
| 先设置 304 再调用 `sendFile('missing.pdf')` | 选择时仍检查路径，文件不存在则抛 `RuntimeException`，不进入文件模式 |

## 5. Dispatcher 路由与控制器

### 5.1 单次分发

**一次请求只分发一次。** 调用方为每次请求新建 Request 和 Response，复用 Dispatcher。同一 Request 不重复或递归调用 `dispatch()`。组件不设置已分发标记，不清空或恢复旧路由参数。

保留 `dispatch()`、`controllerExecutor()` 和 `onException()` 的签名、可见性及扩展方式。初始化入口见第 5.2 节。一次 `dispatch()` 最多进入一个控制器。

1. `dispatch()` 仅在 `$matcher === null` 时于请求异常捕获范围外调用 `initialize()`。就绪后解析路由，得到按第 5.3 节格式化的控制器路径或 `null`。仅 `null` 表示停止。
2. 按匹配结果的首项决定处理方式。缺少 Router 时直接使用 `[\FastRoute\Dispatcher::NOT_FOUND]`。仅在 `FOUND` 分支、执行回调或解析固定目标之前调用 `$request->setRouteParams($routeInfo[2])`。静态路由传入空数组，写入流程一致。
3. 若选中控制器路径，将第 5.3 节确定的格式化结果直接交给可重写的 `controllerExecutor()`，定位类和 Action，构造新实例，调用一次 `__hook()`。Dispatcher 不负责提交响应。

| 分发结果 | 处理方式 |
| --- | --- |
| `FOUND` | 先保存路由参数，再处理固定目标或调用回调。命中后不自动回退，`globalMode` 不参与判断 |
| `NOT_FOUND` | 已配置未命中回调时交给该回调。否则 `OPTIONS *` 返回 404，普通路径仅在 `globalMode=false` 时回退默认控制器，`globalMode=true` 时设置 404 并停止 |
| `METHOD_NOT_ALLOWED` | 已配置方法不匹配回调时交给该回调。否则设置 405 和 `Allow` 并停止。两种 `globalMode` 都禁止自动回退 |
| 控制器执行结束 | `__hook(): void` 不传回 Action 或 `actionNotFound()` 的结果，本次分发结束 |

**由注册入口决定字符串的含义。** 仅 FastRoute 的路由处理器先区分字符串与其他可调用形式。`DispatcherConfig` 的三个专用 Setter 保留原参数名，通过 `?callable` 类型声明约束传入值，内部以默认值为 `null` 的属性原样保存（PHPDoc 标注 `callable|null`）。不包装、不转换为 `\Closure`。Getter 原样返回，包括函数名、数组及原对象实例。执行时只判断是否为 `null`，有值即直接调用，不重复检查 `is_callable()`，不反射参数或根据返回值猜测是否已注册。

| 注册入口 | 接受的处理器 | 调用参数与返回值 |
| --- | --- | --- |
| FastRoute 的 `get()`、`post()` 等 | 非空字符串直接指定控制器。闭包、可调用数组或可调用对象作为回调 | 回调接收 `($request, $response)`，按下述返回规则处理 |
| `setRouterNotFoundCallBack(?callable $routerNotFoundCallBack)` | 路径未命中回调 | `($request, $response)`，同路由回调 |
| `setMethodNotAllowCallBack(?callable $call)` | 方法不匹配回调 | `($request, $response, $allowedMethods)`，同路由回调 |
| `setHttpExceptionHandler(?callable $handler)` | 异常处理器 | `($throwable, $request, $response)`，忽略返回值 |

**空固定目标。** 仅在 `FOUND` 时检查 `$handler === ''`，在补 `/` 和调用 `pathInfo()` 之前抛 `RouterError`，避免误执行首页。这是匹配后的分发异常，交给 `Dispatcher::onException()`。不预扫描路由表。非字符串处理器由调用方保证可调用，命中后直接调用，调用失败沿用分发异常处理，不增加 `is_callable()` 检查。

**分发异常。** 目录扫描、Router 发现、注册、编译和等待都属于初始化阶段，错误直接传播。路由匹配、业务回调和控制器构造或执行向外传播的异常才交给 `onException()`。默认 `Dispatcher::onException()` 在已注册处理器时调用它一次，忽略返回值。未注册时直接 `throw $throwable`，不修改响应状态、不输出异常消息或堆栈。处理器自身抛出的异常直接传播，不递归交给同一处理器。例如已选下载文件后 `afterAction()` 抛错且异常传播至 Dispatcher，未注册处理器时原异常继续传播，不会因追加错误正文再触发文件模式冲突。

**返回规则。** 路由、未命中和方法不匹配回调只有返回非空字符串时才选择控制器，包括 `'0'`。其他返回值均停止分发，包括布尔值、`null`、空字符串和无显式返回。首页用 `/`。回调返回的路径不再作为函数执行。三类回调执行后统一筛选返回值，选中的新目标按第 5.3 节格式化一次。固定路径、异常处理器和控制器返回值不参与筛选。

例如已有全局函数 `handleNotFound`，`$routes->get('/help', 'handleNotFound')` 将目标按 `/handleNotFound` 定位。注册 `$config->setRouterNotFoundCallBack('handleNotFound')` 后，未命中时调用该函数。若函数返回 `'/error/show'`，只执行一次控制器定位。若函数已写入错误响应且无返回值，则直接停止。

例如 `$config->setMethodNotAllowCallBack([$handler, 'deny'])` 后，`$config->getMethodNotAllowCallBack()` 返回 `[$handler, 'deny']`，其中对象仍是传入的 `$handler`。调用方需保证该方法在执行位置可公开调用。原本传入的闭包也保留同一实例。

**处理未命中。** 自定义未命中或方法不匹配回调接管对应结果，沿用上述返回约定。组件不在回调之后补默认状态或重新匹配路由。默认 404、405 只设置状态和必要的头，不生成错误页面，不提前提交响应。`globalMode` 仅决定没有自定义回调的 `NOT_FOUND` 如何处理。

**允许方法只整理一次。** 按 FastRoute 返回的允许方法列表保序去重，不要求与单条路由的声明顺序相同。默认处理器用逗号和空格连接该列表，设置 405 和 `Allow`。自定义方法不匹配回调收到同一份数组，自行决定响应，返回 405 时应提供 `Allow`。参见 [RFC 9110 §15.5.6](https://www.rfc-editor.org/rfc/rfc9110.html#section-15.5.6)。

例如依次注册 GET、POST、DELETE 到 `/user`，收到 `PUT /user`。回调取得 `['GET', 'POST', 'DELETE']`，可直接调用 `$response->withStatus(405)->withHeader('Allow', implode(', ', $allowedMethods))`，无需自行维护路由清单。

**方法限制的作用范围。** 假设只注册 `POST /user/delete`，存在普通控制器 `User::delete()`，关闭 `pathInfoMode`，未配置自定义回调。

| 请求 | FastRoute 结果 | `globalMode=false` | `globalMode=true` |
| --- | --- | --- | --- |
| `POST /user/delete` | FOUND | 注册处理器 | 注册处理器 |
| `GET /user/delete` | METHOD_NOT_ALLOWED | 405，`Allow: POST` | 405，`Allow: POST` |
| `GET /user/delete.html` 或 `GET /user/delete.php` | NOT_FOUND | 回退到 `User::delete()` | 404 |

即使开启路径格式化，如果只注册 `POST /orders/remove` 映射到 `/user/delete`，直接请求 `GET /user/delete` 仍可能走默认控制器入口。仅允许注册路径时启用 `globalMode` 并约束自定义回调。允许回退时，业务自行限制控制器的方法和权限。组件不反查映射、不重新匹配。

**路径映射。** 由 Router 指定固定控制器路径，或由路由回调根据请求返回路径。仅执行目标控制器的生命周期。Action 返回值不触发再次分发，多个入口需要共用的业务逻辑可放入服务类。

**一个处理方完成输出。** Action 返回路径不会转发。路由回调写入后应停止分发，例如 `return $response->write('OK');` 或省略返回值。已经输出又返回控制器路径属于调用错误，Dispatcher 不检查响应内容或撤销输出。

**分发示例。** 各行独立，未特别说明时未配置错误回调。

| 请求与配置 | 匹配或回调结果 | 最终行为 |
| --- | --- | --- |
| `GET /health` | 回调写入 `OK` 后返回 `true` 或省略返回值 | 正文为 `OK`，不创建控制器 |
| `GET /admin`，注册 `get('/admin', '')` | 命中空固定目标 | 抛 `RouterError`，不执行首页，也不回退 `/admin` |
| `GET /admin`，注册回调 | 回调设置 403 后返回 `''` | 保留 403 并停止，不抛路由异常 |
| `GET /home`，注册 `get('/home', '/')` | 显式指定首页 | 按 `/` 定位控制器 |
| `GET /zero` | 固定目标或回调返回 `'0'` | 按 `/0` 定位，不当作空串 |
| `GET /latest` | 回调返回 `/article/detail.html` | 定位 `Article::detail()`，不再匹配 `/article/detail` |
| `GET /missing`，开启 `globalMode` | 未命中 | 404，组件不生成错误页 |
| `GET /missing`，未命中回调返回 `/error/show` | 未命中，由回调明确选择控制器 | 执行 `Error::show()`，不额外覆盖其状态码 |
| `POST /orders`，仅注册 `GET /orders` | 方法不匹配 | 405，`Allow: GET`，不回退同名控制器 |
| `GET /legacy` 已执行 Action | Action 写入 `done` 并返回 `/article/detail` | 只保留 `done`，忽略 Action 返回的路径 |

### 5.2 FileMap 与 Router 统一初始化、配置和 Worker reload

**同一份配置。** `Dispatcher` 构造时只保存 `DispatcherConfig` 引用，未传时为本实例新建。`getConfig()` 和 `Router::initialize()` 取得同一个对象。业务可以先创建 Dispatcher，再于主动或自动初始化开始前完成配置。不同分发器需要独立策略时分别创建配置。

| 配置项 | 默认值 | 初始化开始前 | Router::initialize() 内 | 初始化完成后 |
| --- | --- | --- | --- | --- |
| `namespacePrefix`、`controllerDir` | 空串 | 可设 | 已确定加载方式和 Router 类名，不再修改 | 只读 |
| `maxDepth` | 5 | 可设 | 可设 | 只读 |
| `globalMode`、`pathInfoMode` | false | 可设 | 可设 | 只读 |
| `httpExceptionHandler`、`routerNotFoundCallBack`、`methodNotAllowCallBack` | null | 可设 | 可设 | 只读 |

**覆盖与清除。** 服务入口和 Router 共用配置，省略设置会保留入口已有的回调。三个 Setter 都允许显式传 `null`，对应 Getter 随即返回 `null`。这与初始未注册状态相同，无需额外的清除方法或启用标记。清除未命中回调后按 `globalMode` 与星号规则处理，清除方法不匹配回调后恢复默认 405 和 `Allow`，清除异常处理器后恢复向外抛出。清除和注册都只允许在表中可设的阶段进行。

同一项以最后一次合法设置为准。只读是使用约定，`readonly` 仅限制配置引用的重新赋值。组件不复制、冻结或检测变更。

**两个入口，同一次初始化。** 推荐在 WorkerStart 调用 `$dispatcher->initialize()`。也可以直接调用 `dispatch()`，首个请求承担初始化开销。两种入口复用同一实例的结果，成功后再次调用立即返回。每轮先在局部变量中按配置构建 FileMap 或跳过扫描，再注册和编译 Router，成功后依次写入 `$controllerMap` 和 `$matcher`。不分目录懒加载，不在请求期间增量维护索引。

**FileMap。** `controllerDir` 与 `namespacePrefix` 对应，例如目录 `app/HttpController` 和命名空间 `App\HttpController`。递归枚举普通 `.php` 文件，不跟随子目录符号链接。每个 Dispatcher 使用自己的索引。键是小写相对类名，值是带命名空间、保留文件拼写的完整类名。例如 `Admin/UserProfile.php` 生成 `admin\userprofile` → `App\HttpController\Admin\UserProfile`，根目录 `Index.php` 生成 `index` → `App\HttpController\Index`。按文件名建表，不执行文件、不扫描类声明、不解析注解。重复的小写相对类名会使初始化抛出 `RouterError`。`maxDepth` 只在定位控制器时生效。

**未配置目录与空目录。** 两种情况都允许注册 Router，区别只影响控制器查找。

| `controllerDir` | 初始化结果 | 控制器查找 |
| --- | --- | --- |
| 省略或 `''` | 跳过扫描，`$controllerMap = null` | 按第 5.4 节生成完整候选类名，用 `is_subclass_of()` 触发自动加载并检查继承关系 |
| 已指定但没有 PHP 文件 | 空索引 `[]` | 没有可用控制器，即使类已加载也返回 404 |
| 有 PHP 文件的目录 | 文件索引 | 仅对索引命中的候选类调用 `is_subclass_of()`，未命中不绕过索引 |
| 指定目录不存在或遍历失败 | 扫描异常直接传播 | 本次不执行分发 |

目录扫描不替代自动加载，文件路径、类名和 PSR-4 映射须一致。`Router.php`、基类等也可出现在表中，定位时再判断继承关系和可实例化性。

**目录约定。** 业务保证目录内的 PHP 文件按 PSR-4 声明对应的类、接口、Trait 或枚举。配置文件、独立脚本和加载时会执行业务操作的文件放在目录外。例如 `Support.php` 只返回配置数组时，访问 `/support` 可能反复触发自动加载并执行该文件。FileMap 不解析源码，也不另建失败缓存。

**Router。** 私有 `buildRouter()` 独立于文件索引，根据命名空间查找 `Router`，空前缀对应全局类 `Router`。已定义的业务类必须实现 `RouterInterface`，类型不符抛 `RouterError`。通过 `FastRoute\simpleDispatcher()` 创建局部 Collector，调用一次静态注册方法并编译规则。Dispatcher 直接持有匹配器，不构造业务 Router，也不保存 Collector、DataGenerator 或原始路由表。

**并发注册。** 文件扫描和 Router 注册允许发生协程切换。初始化期间其他协程调用同一实例的 `initialize()` 或 `dispatch()`，只等待当前 `$waitInit` 的关闭，不重复扫描或注册。注册代码须在返回前完成全部规则，不能依赖首个请求，也不能直接或间接重入同一实例的初始化或分发，否则会等待自身。调用方负责外部 I/O 超时和依赖关系，组件不维护协程 ID、互斥锁或轮询任务。

```php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/orders', '/order/index');
    }
}
```

**完成与失败。** 发起者在 `finally` 中先将 `$waitInit` 置为 `null`，再关闭本轮 Channel，唤醒全部等待者。Channel 只发送完成通知，不传递异常或业务数据。等待者持有本轮 Channel 的局部引用，正常关闭且当前 `$matcher !== null` 才继续。等待被取消或恢复时尚未就绪则抛 `RuntimeException`，不在等待分支自动重试。等待者取消不影响其他协程。

**注册期间的 I/O。** Router 负责检查自己发起的操作。等待被取消、超时或读取失败时，业务可使用默认配置继续注册，也可抛出异常终止本轮初始化。Dispatcher 以扫描、注册和编译正常返回为成功条件，不根据协程上一次操作的取消状态推断注册结果。

扫描、注册或编译抛出异常时，发起者收到原始异常。失败不发布 FileMap 或匹配器，下次独立调用重新初始化。注册代码应可重试，业务已经修改的配置及外部副作用不回滚。

等待者恢复时若另一次独立调用已成功完成初始化，可直接使用已发布的结果。等待者只关心当前是否就绪，Dispatcher 无需记录初始化批次或缓存上一轮异常。

| 私有 `$matcher` 的值 | `dispatch()` 的行为 |
| --- | --- |
| `null` | `$waitInit` 为空时开始新一轮初始化，有 Channel 时等待。两种情况都必须就绪后才能匹配 |
| `false` | 无业务 Router，不重复查类，统一进入 `NOT_FOUND`，包括自定义回调、全局模式和星号规则 |
| `\FastRoute\Dispatcher` | 后续请求直接复用匹配器。即使注册零条规则也按正常空表匹配 |

**无 Router 的例子。** 对 `GET /orders`，已设置未命中回调时由它接管。未设置时，`globalMode=true` 得到 404，`false` 才尝试默认控制器。要求仅放行已注册路由时，应在初始化前设置 `globalMode=true`，缺失的 Router 文件无法执行自己的配置。

**回调持有的引用。** 路由处理器和专用回调可能随 Worker 长期存活。不要捕获 `$routes` 或把它存入对象属性，否则注册期数据仍会被引用。静态注册方法中没有 `$this`，可用 `static function` 或显式传入业务对象的方法，组件不检查闭包捕获内容。

**Worker reload。** 需要热更新时，父进程只创建未初始化的 Dispatcher，不预加载业务 Router 和待更新的控制器。新 Worker 主动初始化或首次分发时按需扫描已配置的目录、加载 Router 并编译规则。旧实例的 `initialize()` 不会刷新索引。组件不在 Worker 之间共享 Channel。

| 修改位置 | 替换 Worker 后的预期 |
| --- | --- |
| 业务 Router 文件中将 `/orders` 从 `/order/index` 改到 `/order/detail`，同时修改匹配开关或回调 | 新 Worker 首次分发使用新映射与策略，后续复用。旧 Worker 退出前仍可能使用旧规则 |
| 新增或删除 `Admin/UserProfile.php` | 当前实例的 FileMap 不变。新 Worker 初始化后使用新文件集合，新增类须能被部署使用的自动加载器发现 |
| Worker 启动时重新读取的外部配置 | 新 Worker 使用重新读取的值，静态注册中的合法设置仍可覆盖 |
| 只在父进程执行的配置、父进程已加载的类或闭包定义 | 普通 Worker reload 不重新运行或加载这些代码，需重启相应进程 |

部署环境须能读取更新后的文件，包括自动加载映射与字节码缓存。HTTP 组件不识别进程角色，不监听 reload，不重置匹配器或按请求检查文件变化。

### 5.3 FastRoute 匹配与控制器路径

**入口路径。** 在业务回调前按第 3.3 节取得一次入口路径。空路径统一按 `/` 匹配，两种模式都只需注册根路由 `/`。URI 自身的空路径仍为 `''`。生成请求目标时保留查询串，路由匹配时忽略查询串。显式设置请求目标也不改变入口路径。

**匹配阶段。** `DispatcherConfig` 默认关闭 `pathInfoMode`，FastRoute 直接匹配入口路径，保留扩展名和末段 `index`。需要格式化匹配路径时，在 `initialize()` 中调用 `$config->setPathInfoMode(true)`，对入口调用一次 [UrlParser::pathInfo()](src/UrlParser.php) 后匹配。未命中时不切换模式重新匹配。调用方负责选择与业务路由一致的解析模式。

| URI 示例 | 自动生成的请求目标 | `pathInfoMode=true` 匹配值 | `pathInfoMode=false`（默认）匹配值 |
| --- | --- | --- | --- |
| `https://example.com` | `/` | `/` | `/` |
| `/` | `/` | `/` | `/` |
| `?a=1` 或 `/?a=1` | `/?a=1` | `/` | `/` |
| `/passage/news.doc` | `/passage/news.doc` | `/passage/news` | `/passage/news.doc` |
| `/a/b.v1.html?page=2` | `/a/b.v1.html?page=2` | `/a/b.v1` | `/a/b.v1.html` |
| `/user/index` | `/user/index` | `/user` | `/user/index` |
| `/user/Index` | `/user/Index` | `/user/Index` | `/user/Index` |
| `/download//report.pdf` | `/download//report.pdf` | `/download/report` | `/download//report.pdf` |
| `/user/detail` | `/user/detail` | `/user/detail` | `/user/detail` |
| `/0` | `/0` | `/0` | `/0` |

**路由参数示例。** 注册 `GET /download/{filename}`，请求 `/download/report.pdf?lang=zh`。两种模式均命中这条规则。开启时路由变量为 `['filename' => 'report']`，关闭时为 `['filename' => 'report.pdf']`。两者的 URI 路径都保留 `/download/report.pdf`。

**末段动态参数。** 开启 `pathInfoMode` 时，路径格式化先于参数提取。除以点开头的末段外，普通末段会去掉最后一个扩展名。需要完整保留邮箱、版本号等参数时关闭 `pathInfoMode`，组件不识别业务字段类型。

| 路由 | 请求路径 | 开启时 | 关闭时 |
| --- | --- | --- | --- |
| `/account/{email}` | `/account/user@example.com` | `user@example` | `user@example.com` |
| `/version/{version}` | `/version/1.2.3` | `1.2` | `1.2.3` |
| `/price/{amount}` | `/price/100.25` | `100` | `100.25` |

若同时注册 `GET /download` 和 `GET /download/{filename}`，末段 `index` 还可能改变命中的规则。

| 请求路径 | 开启时 | 关闭时 |
| --- | --- | --- |
| `/download/index` | 命中 `/download` | `filename=index` |
| `/download/index.pdf` | 命中 `/download` | `filename=index.pdf` |
| `/download/report.v1.pdf` | `filename=report.v1` | `filename=report.v1.pdf` |

**末段格式化规则。** `UrlParser::pathInfo()` 调用一次 PHP `pathinfo()`。若最后一个非空路径段以 `.` 开头，直接返回传入的完整路径，包括尾部斜杠，避免空文件名将请求指向上级入口。其他路径只去掉最后一个扩展名，去掉后文件名恰为小写 `index` 时取上级路径。以下为交给 FastRoute 的值。

| 入口 | 开启时 | 关闭时 |
| --- | --- | --- |
| `/.well-known` | `/.well-known` | `/.well-known` |
| `/download/.env` | `/download/.env` | `/download/.env` |
| `/download/.env.local` | `/download/.env.local` | `/download/.env.local` |
| `/user/.git/` | `/user/.git/` | `/user/.git/` |
| `/.well-known/app.json` | `/.well-known/app` | `/.well-known/app.json` |
| `/file.` | `/file` | `/file.` |

点开头的末段不触发拒绝逻辑。显式注册的 `/.well-known` 可以命中，`/download/{name}` 可取得完整的 `.env.local`。未命中的 `/user/.git` 若允许回退且存在 User 控制器，仍会进入 `onRequest('.git')`。放行后默认策略找不到该 Action，调用 `actionNotFound('.git')` 并设置 404，不执行 `User::index()`。业务若只允许显式路由，应开启 `globalMode` 并检查自定义未命中回调。

**控制器定位阶段。** `pathInfoMode` 的作用到匹配为止。只要进入控制器定位，就使用按上述规则格式化一次的控制器路径。因此在默认分发或允许回退时，`/a/b.html`、`/a/b.php` 和 `/a/b` 都按 `/a/b` 定位同一个 Action。显式映射时以业务指定的目标为准。

| 普通路径分发场景 | 交给 `controllerExecutor()` 的路径 |
| --- | --- |
| 无 Router，普通路径允许默认回退 | 跳过匹配，仅在定位控制器时对入口执行一次 `pathInfo()` |
| 开启模式，允许回退 | 直接复用传给 FastRoute 的格式化结果 |
| 关闭模式，允许回退 | 此时才对入口执行一次 `pathInfo()` |
| 固定映射或回调返回控制器路径 | 两种模式都对指定目标独立执行一次 `pathInfo()`，不再处理入口 |

**避免重复格式化。** 在本次分发的局部变量中保留入口和已计算的匹配路径，按上表直接选取结果。禁止将格式化结果再次传给 `pathInfo()`。例如 `/a/b.v1.html` 应得到 `/a/b.v1`，再次调用会误删 `.v1`。同理，`/api/index/index` 应保留为 `/api/index`。入口与业务指定的新目标是两个独立输入，无需在 Request 或 Dispatcher 属性中记录处理状态。第 5.1 节决定停止分发时，不再为控制器定位计算路径。

**`OPTIONS *`。** 原生请求的 `path_info` 为 `*` 时，保留星号。两种 `pathInfoMode` 都把 `*` 原样交给 FastRoute，跳过 `UrlParser::pathInfo()`，避免它变为 `./*`。星号本身没有默认控制器。命中、方法不匹配和自定义未命中回调按第 5.1 节处理，显式映射的普通目标照常定位。未命中（含无 Router）且没有对应回调时返回 404，与 `globalMode` 无关。组件不自动生成成功的 OPTIONS 响应。普通 `OPTIONS /orders` 仍按路径匹配。参见 [RFC 9112 §3.2.4](https://www.rfc-editor.org/rfc/rfc9112.html#section-3.2.4)。

**映射目标。** 仅第 5.1 节选定的非空目标进入格式化。固定目标和回调返回的路径共用同一入口。缺少前导 `/` 时先在局部补齐，例如 `show` 按 `/show` 处理，避免 `dirname('show')` 产生 `.`。映射目标不再进入 FastRoute。

例如固定目标 `time` 和回调返回的 `time` 都按 `/time` 格式化。需要调用同名函数时使用闭包显式调用。

**保留请求。** 路由映射与回退均使用局部路径，不调用 `withPath()` 或 `withUri()`。例如 `/passage/news.doc` 映射到 `/document/show` 时，控制器读取的 URI 路径仍是 `/passage/news.doc`。业务主动修改 URI 时不回滚，回退仍使用进入分发时取得的路径。

**从请求到 Action 的完整示例。** 假设存在普通控制器 `Index`、`A`、`Document`，没有同名的下级控制器。各行均为独立的 GET 请求，默认允许未命中回退。表中的 `A::b()` 表示创建控制器实例并调用其实例方法。“入口次数”和“目标次数”分别统计对请求路径和显式映射目标执行 `pathInfo()` 的次数。

| 请求路径与配置 | FastRoute 匹配值 | 路由结果 | 入口次数 | 目标次数 | 控制器路径与预期执行 |
| --- | --- | --- | ---: | ---: | --- |
| `/?a=1`，开启 | `/` | 未命中，复用根路径 | 1 | 0 | `/` → `Index::index()` |
| `/a/b.html`，开启 | `/a/b` | 未命中，复用匹配值 | 1 | 0 | `/a/b` → `A::b()` |
| `/a/b.php`，关闭 | `/a/b.php` | 未命中，回退时格式化 | 1 | 0 | `/a/b` → `A::b()` |
| `/a/b.php`，无 Router | 跳过匹配 | 默认分发 | 1 | 0 | `/a/b` → `A::b()` |
| `/a/b.v1.html`，开启 | `/a/b.v1` | 未命中，复用匹配值 | 1 | 0 | `/a/b.v1` → `actionNotFound('b.v1')`，不调用 `b()` |
| `/passage/news.doc`，开启 | `/passage/news` | 固定目标 `/document/show.php` | 1 | 1 | `/document/show` → `Document::show()` |
| `/passage/news.doc`，关闭 | `/passage/news.doc` | 回调返回 `/document/show.php` | 0 | 1 | `/document/show` → `Document::show()` |
| `/health`，关闭 | `/health` | 回调直接写入 `OK` | 0 | 0 | 不定位控制器 |

例如开启模式并命中固定映射时，第一次处理 `/passage/news.doc`，第二次处理 `/document/show.php`。不会把第一次的结果 `/passage/news` 再次传给 `pathInfo()`。

### 5.4 控制器定位、路由参数与生命周期

**空路径段。** 组件不专门校验或修正重复斜杠。FastRoute 按第 5.3 节匹配，PHP 的 `pathinfo()` 可能合并末段前的斜杠。定位控制器时忽略空段，保留 `'0'`，例如 `/admin//user/edit` 与 `/admin/user/edit` 定位相同。业务若要求严格区分或拒绝此类路径，应在分发前检查原始路径。

**完整消费控制器路径。** `controllerExecutor()` 只接收已格式化的路径，不再调用 `pathInfo()`。`maxDepth` 限制用作类路径的段数，不计 Action 或自动追加的 Index。剩余段数 N 大于 `maxDepth + 1` 时直接返回 404，不触发自动加载。否则按顺序检查以下两种划分，跳过超深的划分，不截断路径。路径只拆分一次，共用前 N−1 段的类名前缀，最后一段保留原值供 Action 查找。

1. 全部 N 段作为类路径，Action 为 `index`。
2. N 大于 0 时，前 N−1 段作为类路径，最后一段作为 Action。

**减少无效类查找。** 只对候选类路径检查 PHP 标识符格式，明显不合法的段不参与类加载，不限制最后一段作为 Action 的尝试。例如 `/user/0` 跳过 `User\0` 及其下的 Index，仍可在 `User` 上查找 Action `0`。此检查仅减少明显无效的查找，不枚举保留字，不查询文件系统或缓存未命中结果。`/article/iphone` 的末段仍是合法类名，动态参数应由显式路由提取。

**候选顺序。** 例如 `/admin/userProfile/detail` 依次尝试 `Admin\UserProfile\Detail`、`Admin\UserProfile\Detail\Index`、`Admin\UserProfile`、`Admin\UserProfile\Index`。前两项以 `index` 为 Action，后两项保留 `detail`。根路径只尝试 `Index`。以下两种模式共享这套顺序，`namespacePrefix` 为空时直接使用相对类名。

**自动加载与大小写。** FastRoute 路径和 Action 保留原始拼写。控制器类名按配置处理。

- 未配置目录时，将相对类名的每一段首字母转为大写，保留其余拼写，拼接 `namespacePrefix` 后交给 `is_subclass_of()`。例如 `/userProfile/detail` 可找到 `UserProfile`，`/USERPROFILE/detail` 在区分大小写的文件系统上首次加载时可能找不到。调用方应遵循项目的 PSR-4 拼写。
- 配置目录时用 `strtolower()` 查相对类名，命中后使用索引保存的完整类名，未命中直接尝试下一个候选。`/userProfile/detail` 与 `/USERPROFILE/detail` 都能在首次请求找到 `UserProfile::detail()`。

Dispatcher、Controller 和 REST 均区分空串和 `'0'`。不把额外路径段隐式丢弃或转成参数，动态参数交给显式路由。

**首个可实例化的控制器优先。** 默认入口、固定映射和回调返回的路径使用同一顺序。类不存在、未继承 `Controller` 或不可实例化时继续尝试下一个候选，所有候选都不符合时返回 404。普通工具类、路由注册类和抽象基类不会遮蔽后面的控制器。定位时不调用构造函数，也不检查 Action。Router 注册类本身的类型错误仍按第 5.2 节处理。

选定控制器后停止查找。缺失 Action 由该控制器的执行策略处理。构造或执行抛出的异常按第 5.1、6.1 节处理。两种情况均不再尝试其他控制器、不重新匹配路由。

**定位不写缓存。** `is_subclass_of()` 可按类名触发自动加载，无需先调用 `class_exists()`。只对 `Controller` 子类创建临时 `ReflectionClass`，检查可实例化性并取得声明名。Dispatcher 不缓存路径、候选类名、资格判断或查找失败结果。进入默认执行策略并通过前置检查后，才通过 `static::class` 查询第 6.1 节的类级缓存。

**参数跟随请求。** Router 只返回匹配结果。Dispatcher 将变量原样交给当前 Request，回调、控制器钩子和 Action 直接从同一个 Request 读取。回调返回控制器路径时不再次匹配，参数保持为入口路由的变量。变量不写入 GET、POST、Attribute 或协程 Context，也不自动展开为 Action 实参。

| 场景 | 读取结果 |
| --- | --- |
| `GET /user/0` 命中 `/user/{id}` | `getRouteParam('id', 'guest')` 得到字符串 `'0'` |
| `GET /health` 命中静态路由 | `getRouteParams()` 为 `[]`，`getRouteParam('id')` 为 `null` |
| 无 Router、未命中或方法不允许 | 本次请求没有匹配变量，默认控制器或错误回调读取到 `[]` |
| 同一协程先后处理两个独立 Request | 各自持有匹配结果，读取时不需要协程 ID 或清理回调 |

普通控制器的分发顺序为 `dispatch()` → 按需初始化 FileMap 和 Router → 匹配与参数传递 → 创建控制器 → `__hook()` → `__executeAction()` → `onRequest()` → Action → `afterAction()`。路由回调直接处理并停止时不创建控制器。Dispatcher 不提交响应，异常处理器的返回值不触发再次分发。

**定位示例。** 以下为普通 Controller。假设仅有 `Admin\User` 和 `Admin\Index` 两个控制器，另有已正确注册的 `Router` 类，查找深度足够。

| 已格式化的控制器路径 | 定位结果 |
| --- | --- |
| `/admin/user/edit` | `Admin\User::edit()` |
| `/admin/user` | `Admin\User::index()` |
| `/admin/report` | `Admin\Index::report()` |
| `/admin/user/0` | 尝试 Action `0`，未找到时调用 `actionNotFound('0')` |
| `/admin/user/edit/42` 或 `/admin/user/edit/42/abc`，默认入口 | 404，不截断到 `edit()` |
| `/router`，默认入口、固定映射或回调目标 | 跳过未继承 Controller 的 Router，示例中没有 `Router\Index` 或根 `Index`，返回 404 |
| `/a/b/c/d/e/f/g`，`maxDepth=5` | 两种划分均超深，返回 404，控制器类查找次数为 0 |

若 `GET /admin/user/edit/{id}` 映射到 `/admin/user/edit`，请求 `/admin/user/edit/42` 时执行 `Admin\User::edit()`。`onRequest()` 和 `edit()` 都可用 `$this->request()->getRouteParam('id')` 取得 `'42'`。Dispatcher 调用 `__hook()`，控制器依次调用 `onRequest('edit')`、`edit()`、`afterAction('edit')`。

**候选冲突。** 下面各行独立，Composer 和 FileMap 两种模式使用相同规则。

| 路径 | 已有类和方法 | 预期结果 |
| --- | --- | --- |
| `/base` | 抽象 `Base` 和具体 `Base\Index` | `Base\Index::index()` |
| `/router` | 普通 `Router`、`Index::router()`，无 `Router\Index` | `Index::router()` |
| `/hidden` | 构造方法私有的 `Hidden`、`Index::hidden()`，无 `Hidden\Index` | `Index::hidden()` |
| `/orderReport` | `OrderReport` 可实例化但缺少 `index()`，另有 `Index::orderReport()` | 由 `OrderReport` 处理缺失的 Action，默认 404 |
| `/broken` | `Broken` 构造函数抛异常 | 按分发异常处理，不尝试 `Index::broken()` |

**同名优先级。** 另设 `Admin` 与 `Admin\Index` 两个控制器同时存在。无论默认入口还是显式目标，`/admin/index` 均格式化为 `/admin`，优先执行 `Admin::index()`。只有 `Admin` 缺失或不符合控制器条件时才尝试 `Admin\Index::index()`。`/admin/index/index` 只去掉最后一个 `index`，与 `/admin/Index` 一样定位到 `Admin\Index::index()`。同理，根目录的 `/index/index` 定位到 `Index::index()`。使用 FileMap 时类名匹配忽略 ASCII 大小写，默认 Action 按方法名的实际拼写匹配。

**子控制器与 Action 同名。** 假设同时存在 `User\Detail::index()` 与 `User::detail()`。直接访问 `/user/detail` 和将 `/profile` 映射到 `/user/detail` 均优先执行 `User\Detail::index()`。映射字符串指定路径，遵循相同的类优先顺序。业务需要区分两个入口时，应避免路径重名。 例如后来新增 `User\Detail` 类，已有 `/profile` 映射也会转向该类。组件不记录曾经解析到的类或方法。

**构造时确定最终方法名。** Dispatcher 传入逻辑 Action，例如 `detail`。普通 Controller 直接保存该名称。REST 先根据真实请求方法生成 `GETDetail` 等名称，再传给父构造函数。父类只保存一份最终名称，`getActionName()` 直接返回该值。执行策略、默认 Action 查找和各钩子使用同一名称，不再拼接方法前缀。下表假设已选中 User 控制器。

| 请求 | 普通 Controller | REST |
| --- | --- | --- |
| `GET /user` | `index()` | `GETIndex()` |
| `POST /user` | `index()` | `POSTIndex()` |
| `GET /user/detail` | `detail()` | `GETDetail()` |
| `POST /user/detail` | `detail()` | `POSTDetail()` |
| 手动设置 `get /user/detail` | `detail()` | 尝试 `getDetail()`，若仅有 `GETDetail()` 则默认返回 404 |
| `GET /user/0` | `actionNotFound('0')` | 尝试 `GET0()`，未找到则调用 `actionNotFound('GET0')` |

若 `Admin\User::onRequest('edit')` 返回 `false`，则跳过 `edit()`，仍执行一次 `afterAction('edit')`。

上表假设已进入控制器。若路径只注册了 GET，手动传入 `get` 时 FastRoute 在匹配阶段就会报告方法不匹配，默认返回 405 和 `Allow: GET`，不会进入 REST。

对 REST 控制器发起 `GET /user/detail` 时，`onRequest('GETDetail')`、`GETDetail()` 和 `afterAction('GETDetail')` 内调用 `getActionName()` 均得到 `GETDetail`。若前置处理拒绝请求，跳过 Action，仍以 `GETDetail` 收尾。若放行但方法不存在，则调用 `actionNotFound('GETDetail')`，收尾名称不变。

**缺失 Action。** 已进入控制器且允许执行时，未找到可调用方法才进入 `actionNotFound($action)`。默认实现只调用 `$this->response()->withStatus(Status::CODE_NOT_FOUND)`，不生成正文、不清空已有输出、不提前提交。重写钩子时由业务决定响应，`afterAction()` 仍在 `finally` 中执行。已经提交的元数据无法改写。

**REST 默认入口。** 移除 [REST](src/AbstractInterface/REST.php) 的占位 `index()`。例如 `GET /user` 缺少 `GETIndex()` 时直接进入 `actionNotFound('GETIndex')`，不尝试普通 `index()`。普通 Controller 的首页规则保持不变。

### 5.5 HEAD 请求的业务处理

**HEAD 的责任边界。** 按 [RFC 9110 §9.3.2](https://www.rfc-editor.org/rfc/rfc9110.html#section-9.3.2)，HEAD 响应不得包含正文。业务应在副作用发生前决定是否执行查询、计数、文件生成等操作。支持 HEAD 时应尽量提供对应 GET 的元数据，无法确定长度时可省略显式长度。若资源拒绝 HEAD 并返回 405，应给出该资源实际允许的方法。

正常响应、未命中、异常处理及分离接管都须遵守无正文约定。业务只设置状态、Header 等元数据，不写正文、不发送文件。Response 不持有请求方法，不为 HEAD 过滤缓冲正文、模拟 Chunk 锁定或补文件类型。Swoole 负责实际报文发送，**不能假设它会丢弃业务传入的正文**。原生验证见第 8 节。

**HEAD 匹配与业务执行。** FastRoute 优先匹配显式 HEAD 规则，没有匹配时可回退到 GET。Request 方法仍为 HEAD。仅注册 GET、开启 `globalMode` 都不能阻止这一回退。 Dispatcher 不自动注册路由或替业务选择处理器。

| 请求与配置 | 执行结果与业务责任 |
| --- | --- |
| `HEAD /article/detail`，只有 GET 路由指向普通控制器 | 可能进入同一 `detail()`。若 GET 会增加浏览量，应提前分流，避免计数和正文生成 |
| 同一路径另注册 HEAD 专用入口 | 优先执行该入口，沿用业务鉴权，只设置元数据，不执行 GET 处理器 |
| `HEAD /order/detail` 回退匹配 GET，目标为 REST | 查找 `HEADDetail()`，不代调 `GETDetail()`。缺失时默认只设置 404。自定义 `actionNotFound()` 和后续钩子仍需遵守无正文约定 |
| `HEAD /report.pdf`，业务支持查询文件信息 | 业务判断文件是否可用并设置状态和媒体类型，不调用 `sendFile()` |

**独立示例。** 在仅允许已注册路径的业务 Router 中为文章详情显式注册两个入口。假设文章存在，鉴权层已按当前用户设置 `canReadArticle`。两个入口共用控制器的 `onRequest()` 鉴权，只有 GET 生成正文。

```php
$routes->get('/article/detail', '/article/detail');
$routes->head('/article/detail', '/article/metadata');
```

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;

final class Article extends Controller
{
    protected function onRequest(?string $action): ?bool
    {
        if ($this->request()->getAttribute('canReadArticle') !== true) {
            $this->response()->withStatus(403);
            return false;
        }
        return true;
    }

    public function detail(): void
    {
        $this->writeJson(200, ['title' => 'HTTP']);
    }

    public function metadata(): void
    {
        $this->response()->withHeader('Content-Type', 'application/json;charset=utf-8');
    }
}
```

| 请求 | 预期结果 |
| --- | --- |
| 已授权的 `GET /article/detail` | `detail()` 返回 200 和 JSON 正文 |
| 已授权的 `HEAD /article/detail` | `metadata()` 返回 200 和相同的媒体类型，无正文，不调用 `detail()` |
| 未授权的 `HEAD /article/detail` | `onRequest()` 设置 403，无正文，跳过 Action |
| `POST /article/detail` | 默认返回 405 和 `Allow: GET, HEAD` |

**拒绝 HEAD 与 Allow。** 只注册 GET 时，其他不匹配的方法（如 POST）触发默认 405，组件根据已注册方法给出 `Allow: GET`，不会因 FastRoute 的回退自动补 HEAD。FastRoute 会把显式注册的 HEAD 拒绝回调也视为 HEAD 路由。若业务对 HEAD 返回 `405` 和 `Allow: GET`，还应在 `setMethodNotAllowCallBack()` 中对同一资源使用相同的允许列表，否则 POST 可能收到包含 HEAD 的 `Allow`。组件不分析处理器意图、不额外维护方法黑名单。

## 6. 控制器与消息工具

### 6.1 类反射、默认 Action 缓存与执行策略

**类反射。** `ReflectionCache::getClassReflection($class)` 只负责复用类反射。调用方传入已加载类的声明名，例如 `static::class` 或 `Controller::class`。缓存直接使用该名称，不做大小写转换、哈希或路径解析，也不负责控制器准入判断。

**默认入口。** `ActionCache::getActions($class)` 按具体类名缓存 `方法原名 => true` 集合。首次查询复用 ReflectionCache 提供的类反射，扫描完成后一次写入。空集合同样复用，只对已生成的集合查找 Action，未命中的方法名不写入集合。

- 扫描 public 非 static 方法，包括继承方法。跳过有必填参数的方法，允许只有可选参数或可变参数的方法。统一跳过以 `__` 开头的方法，涵盖魔术方法和内部执行入口。
- `ActionCache` 通过 `ReflectionCache` 取得框架 `Controller` 基类的反射，使用 `$base->hasMethod($name)` 忽略大小写排除基类方法。子类将钩子或辅助方法改为 public、改变方法名大小写，仍不能将它们作为默认 Action。普通业务 Action 按方法原名存储和查找。
- 只以框架 `Controller` 为保留名称的来源。业务父类新增的公开方法仍按默认规则筛选。基类的 private 方法名也会被保留，新增框架内部辅助方法优先使用 `__` 前缀，避免占用业务名称。
- `ReflectionCache` 独立提供类反射，便于自定义策略复用而不引入默认 Action 规则。`ActionCache` 单独维护默认集合，避免将方法筛选耦合到控制器生命周期。两个静态缓存均只保存类级信息，不持有控制器实例、请求、响应、用户权限或执行结果。方法反射只在扫描时临时使用。无需按请求清理或监听 reload。

例如 `GET /orders/{id}` 映射到 `/order/detail`，依次访问 `/orders/1`、`/orders/2` 和 `/orders/999999`，三次分发各自读取当前 ID，共用 `Order::class` 对应的反射和默认 Action 集合。`Controller::class` 的基类反射由所有默认控制器共用。路由表只保存注册规则，三个实际路径都不作为缓存键。

**生命周期。** `final public function __hook(): void` 直接读取父类构造时保存的私有 `$actionName`，调用 `__executeAction($action)`，在 `finally` 中执行一次 `afterAction($action)`。`$actionName` 为 `readonly`，`final protected function getActionName(): ?string` 返回同一值。自定义命名在构造阶段完成，将最终名称传给父类即可。执行策略负责前置处理，基类不在 `__hook()` 中提前调用 `onRequest()`。

- 默认 `__executeAction()` 每次先执行 `onRequest($action)`。返回 `false` 时直接结束。放行后按实际方法名查询 `ActionCache`，命中则无参调用，名称为 `null` 或未命中则调用 `actionNotFound($action)`。REST 只改变实际方法名。
- 上述业务步骤抛出的异常交给 `Controller::onException()`。默认实现直接 `throw $throwable`。重写后正常返回表示该异常已处理，继续抛出则由 Dispatcher 按第 5.1 节处理。`afterAction()` 自身抛出的异常也交给控制器钩子，不递归处理钩子自身的异常。

**两次独立异常。** `__executeAction()` 和 `afterAction()` 分别捕获异常，收尾始终只执行一次。若 Action 抛出 A、收尾抛出 B，`onException()` 依次收到 A、B。默认都重新抛出时，Dispatcher 收到 B，原先传播中的 A 可通过异常链取得。若 A 已被处理，B 独立处理。组件不合并异常，不自动追加第二份错误响应。

**自定义入口。** `__executeAction()` 是替换 Action 执行策略的唯一入口。子类可自行筛选方法、准备上下文、安排鉴权和绑定参数。完全接管时无需调用父实现或查询 `ActionCache`。需要沿用 `onRequest()` 时显式调用一次并遵守 `false` 的中止语义，未命中时可调用 `actionNotFound()`。只执行明确允许的方法。基类统一处理向外传播的异常与收尾，子类不再手动调用 `afterAction()`。未匹配到控制器时不会进入这套生命周期。

**Action 示例。** 业务父类 `BaseUser` 提供 `public function profile(): void`。子类 `User` 声明公开实例方法 `detail()`、`__custom()` 和静态方法 `build()`，并将基类的 `json()` 重写为 `public function JSON(): array`。默认集合只包含 `profile` 和 `detail`。`/user/profile` 执行继承的业务方法，`/user/JSON` 和 `/user/__custom` 默认返回 404。

**业务方法示例。** `Workflow` 声明 `public function executeAction(): void`。按默认策略分发到该控制器且 `onRequest()` 放行时，`/workflow/executeAction` 通过 `__executeAction('executeAction')` 执行业务方法。`/workflow/__executeAction` 无法将执行策略本身作为 Action 调用，默认返回 404。

### 6.2 正文解析与集合操作

**XML 每次按本次参数解析。** `xml()` 用当前 `options`、`className` 和原绑定正文调用 `simplexml_load_string()`，不缓存参数、可变对象或失败结果，解析失败仍返回 `false`。需要共享同一对象时保存局部变量。JSON 沿用每个控制器一次解析的数组缓存，空值、标量和非法输入返回 `[]`。

语义等同于 `isset` 的单项查询可用 `?? null`。`getAttribute()` 和 `getRequestParam()` 仍区分键缺失与显式 `null`。`withoutAttribute()` 直接 `unset` 后返回当前对象。 `getRequestParam()` 在遍历前判断参数数量，单键和多键共用查找逻辑，按传入值取参数名，兼容 `getRequestParam(key: 2)`。

**Header 输入约定。** 构造消息、替换和追加字段时，调用方提供合法的字段名和字符串或非空字符串数组。外部输入中的非法换行等由调用方在写入前处理。组件信任 Swoole 已解析的请求头，不另设字段校验、清洗或去重逻辑。空数组不属于约定输入，不专门抛异常，也不赋予删除语义。删除请用 `withoutHeader()`。数值由调用方显式转为字符串，例如 `withHeader('Content-Length', (string) strlen($body))`。单值和列表元素遵守同一约定，不依赖 PHP 隐式转换。提交时不专门跳过空数组，避免给非法输入定义第二种删除行为。

**Header 值。** 新建或替换字段时用 `is_array($value) ? array_values($value) : [$value]` 整理为从 0 开始的列表。只移除值数组的键，不排序、不拆分、不转换值。追加已有字段直接按顺序逐项写入，不重新整理已有列表，保留重复值、空字符串和 `'0'`。读取不存在的字段仍返回 `[]`。

**Header 名称。** Message 统一负责字段名匹配。所有操作只对名称做 ASCII 小写比较，值保持原样。构造传入的字段按顺序使用追加语义。首次写入决定拼写和位置，`withHeader()` 替换全部值，`withAddedHeader()` 顺序追加，`withoutHeader()` 删除整组。删除后重新写入按新字段处理。

`$headers` 按原拼写保存值数组，`getHeaders()` 直接返回。仅在首次插入且字段名含大写字母时，才在 `$headerNames` 记录小写名到实际键的映射。原生小写请求头无需建立映射。查找时用 `$this->headerNames[$lower] ?? $lower` 定位，未命中不登记。替换或追加到已有字段时沿用原键，不按本次拼写新建映射。删除时同步清除映射。Request、Response、Controller 和 Utility 共用此规则。

**多值 Header。** [Message::getHeaderLine()](src/Message/Message.php) 复用 `getHeader()`，返回 `implode(', ', $this->getHeader($name))`，缺失时返回空字符串。字段值内的逗号可能属于引号内的文本或日期，组件不按逗号拆分。业务按具体字段的语义解析，逐条处理 `Set-Cookie` 时使用 `getHeader()`，文本序列化见第 6.3 节。

| 场景 | 输入与操作 | 预期结果 |
| --- | --- | --- |
| JSON 对象 | 正文 `{"id":7}`，调用 `json()` | `['id' => 7]` |
| JSON 标量 | 正文 `42`，调用 `json()` | `[]` |
| XML 解析 | 正文 `<user><name>Li</name></user>`，首次解析后把对象中的姓名改成 Wang，再次调用 `xml()` | 新对象仍读到 Li。改变 CDATA 选项时也按本次参数重新解析 |
| 原生请求头 | `host: a.test`，随后用 `withHeader('Host', 'b.test')` | `getHeader('HOST')` 返回 `['b.test']`，导出只有 `host: b.test` |
| 追加 Cookie | `withAddedHeader('set-cookie', 'a=1')` 后调用 `setCookie('b', '2')` | `getHeader('Set-Cookie')` 返回两个值，导出两行，原生只调用一次 `header()` |
| JSON 类型 | 已有 `content-type: text/plain`，再调用 `writeJson()` | 同一位置只保留一个 JSON 类型字段，键仍为 `content-type` |
| 框架标识 | 新响应调用 `withoutHeader('SERVER')->withHeader('server', 'App')` | 旧映射已删除，导出只有 `server: App` 这一条 Server 字段 |
| 关联键与稀疏下标 | `withHeader('X-Test', ['k' => 'a'])` 后调用 `withAddedHeader('x-test', ['k' => 'b', 7 => '0', 9 => ''])` | `getHeader('X-TEST')` 返回 `['a', 'b', '0', '']`，同名数组键不覆盖前值 |
| 构造合并 | 传入 `['X-Tag' => [3 => 'a'], 'x-tag' => 'a']` | `getHeaders()` 中仅有 `'X-Tag' => ['a', 'a']`，重复值保留 |
| 数字字段名 | `withHeader('123', 'value')` | `getHeader('123')` 返回 `['value']`，导出和提交的字段名均为 `123` |
| 多值头 | `withHeader('Allow', ['GET', 'POST'])` | `getHeaderLine('Allow')` 返回 `GET, POST`，`Utility::toString()` 输出两行 Allow |
| 属性默认值 | 设置 `token=null`，读取 `getAttribute('token', 'guest')`，移除后再读 | 先得到 `null`，移除后得到 `'guest'` |

### 6.3 RequestTarget 和文本序列化

[Message\Request::getRequestTarget()](src/Message/Request.php) 优先返回非 `null` 且非空串的显式目标，包括 `'*'` 和 `'0'`。否则直接从当前 `UriInterface` 推导。普通路径沿用第 3.3 节，仅在查询串非 `null` 且非空串时追加 `?` 和查询串，保留 `'0'`，忽略片段。`OPTIONS *` 的目标为 `*`。不复制或缓存 URI。参见 [RFC 9112 §3.2.1](https://www.rfc-editor.org/rfc/rfc9112.html#section-3.2.1)。

**显式导出当前消息。** Request、Response 及其消息父类不提供 `__toString()`，URI 和 Stream 保留字符串转换。统一使用 `Utility::toString(MessageInterface $message, bool $withBody = true): string`。接受 PSR 请求或响应，其他消息缺少首行信息，抛 `InvalidArgumentException`。

- 请求首行为 `方法 请求目标 HTTP/版本`，原样使用 `getRequestTarget()`，不做 `trim()`。响应首行为 `HTTP/版本 状态码 原因短语`。
- Host 由请求构造和 `withUri()` 维护。导出只读取现有 Header，即使 URI 带主机也不补回已删除的 Host。
- 遍历 `getHeaders()`，每个值输出一行 `名称: 值`，保留集合顺序、原键、空字符串和 `'0'`。每行以 `\r\n` 结束，头后再写一个 `\r\n`。不调用 `getHeaderLine()`，不拆分值内的逗号。
- `withBody: false` 到空行即返回，绝不调用 `getBody()`。默认追加 `(string) $message->getBody()`，不附加换行。默认请求流返回全文并将游标移到末尾。普通响应若仅持有字符串，此时才创建流。转为字符串可能改变流游标。对尚无 Body 的文件或分块响应，显式读取可能创建空流。上传正文的来源见第 3.2 节。

**审计边界。** 保留消息中已有的数据，不格式化正文、不推断类型、不脱敏。日志系统选择记录范围并保护凭据。原生路径可能已解码、头名可能已小写，不能保证恢复线上字节或用于原文签名。即使直接调用 HTTP/1.1 的 `getData()`，提前落盘时也可能取得改写后的数据。导出不校正长度，不拼接上传文件。

例如本机 Swoole 6.2.4 将 `/p%3Fq=3` 解析为路径 `/p?q=3`，没有查询参数。请求 `/p?q=3` 则得到路径 `/p` 和查询参数 `q=3`。两者都可能导出 `GET /p?q=3 HTTP/1.1`。需要区分时，日志系统可按第 9.8.8 节额外记录原生 `request_uri` 和 `query_string`，组件不新增路径副本。

| 场景 | 消息文本与额外信息 |
| --- | --- |
| 请求带 `Cookie: sid=a+b%2Bc`，开启 `http_parse_cookie` | 原生仅提供解析结果时，`getCookieParams()['sid']` 为 `a+b+c`，文本不补 Cookie |
| 同一请求关闭解析，原生保留头 | 文本含 `cookie: sid=a+b%2Bc`，Cookie 参数为空 |
| 响应调用 `setCookie()` | 即使关闭正文，仍输出每条已添加的 Set-Cookie |
| 缓冲 `ABC` 后设置 204 或 304 | `Utility::toString($response)` 仍含 `ABC`，最终提交按第 4.5 节跳过正文。导出只反映当前消息，不推断网络发送内容 |
| 下载或 Chunk | 只描述消息的缓冲 Body，不打开下载文件，不缓存或重放分块。路径、模式和提交结果独立记录，见第 9.8.8 节 |
| 直接操作原生 Response | 不追踪旁路输出，也不模拟原生自动补头、传输编码或压缩 |

`appendQuery()` 的合并规则和相对地址示例见第 3.3 节。底层资源的手动操作由调用方负责。

**请求文本示例。** `withUri()` 设置 `https://example.com:8443/a/b.html?view=1#top` 并生成 `Host: example.com:8443`。随后调用 `withoutHeader('Host')` 删除该字段，假设没有其他头，导出结果仅有以下请求行和结束空行。

```http
GET /a/b.html?view=1 HTTP/1.1

```

**响应文本示例。** 消息头 `Set-Cookie` 有两个值，第一个带到期日期。输出片段保留日期中的逗号，两条 Cookie 各占一行。

```http
Set-Cookie: a=1; Expires=Wed, 21 Oct 2037 07:28:00 GMT
Set-Cookie: b=2
```

## 7. 行为验收目标

| 范围 | 应满足的行为 |
| --- | --- |
| 请求与正文 | 无参请求默认 `GET /`，原生请求保留实际方法。读取参数、上传元数据和析构不触发正文加载。首次成功绑定后保留原流，转换结果与原文分开传递。路由、GET、POST 同名时各自保留原值，`getRequestParam()` 只合并 POST 和 GET，POST 优先 |
| 只读请求流 | 原生请求和无参请求默认使用 `StringStream`。验证空串、`'0'`、二进制字节、分段读取、三种定位、重复转字符串、写入拒绝和关闭后不再加载。自定义流直接绑定，既不改变可写性也不替换实例 |
| 上传 | 未访问时不创建上传集合，按键与完整读取共用结果，显式空集合阻止原生加载。两种结构仅转换元数据，跳过未选文件，保留原键、零字节文件和其他错误项。校验目标并独占创建中间文件后才取源流。新建和替换均不指定权限，业务可在保存成功后自行设置。错误处理器抛出的异常原样传播，替换前失败保留旧目标，源有效时可从头重试。部分读取后可完整保存一次，成功后关闭读取流，禁止再取流或移动。验证零字节、短源、超长源、整块边界和未知长度。写满已知长度仍未确认 EOF 时只请求 1 字节。单次原生复制不超过 1 MiB，复制失败或无进展时终止并清理，分块复制的内存占用不随文件大小线性增长 |
| 源文件生命周期 | 释放 UploadFile 不主动关闭外部仍持有的流，移动成功后立即关闭。调用方提前关闭或分离源流后再保存，组件只清理已创建的中间文件，传播原异常，不重开源流。组件不删除源文件。Swoole 释放原生 Request 时清理登记的临时路径，持久化目标保持完整。手动提供的源路径由调用方清理 |
| 业务与响应 | 普通响应只提交一次。状态码属性保存整数，默认短语、正文判断及提交共用同一个值。`withStatus(202, 'Queued')` 在 HTTP/1.1 下提交 `202 Queued`。业务异常不自动清空正文、重置元数据或触发第二次提交。流式输出中断不自动构造错误响应 |
| 响应缓冲 | 普通写入、仅导出头和提交均不创建流。首次取流保留完整正文并定位到末尾，后续遵从流游标。显式换流替换已有字符串。只读流可直接提交。提交前写入只读流或发生短写均抛错，保留缓冲模式和提交机会。捕获后替换正文可只提交新内容。提交后写入直接返回 `false`，仍能导出正文 |
| 输出 | `write()` 不识别业务格式。正文模式互斥，重定向只修改元数据。同一份响应未重置时文件仅允许成功选择一次，再选抛 `LogicException`。首次路径检查失败可修正后再选。缺少原生对象时不读取正文或消耗提交机会。加密在写入前完成，逻辑结束后禁止换流和分离。分离不转交未提交内容，接管失败不恢复旧响应 |
| 重置与提交 | 在无原生绑定、初始、普通缓冲、已绑定流、文件和未开始分块时验证 `reset()`。重置前后对象及原生绑定不变，旧流不读取、不主动关闭，旧状态和字段均清除。逻辑结束、首块锁定、已提交或已移交时重置失败，原状态完整保留。`send()` 失败或抛错后不再提交，未绑定原生对象的前置错误除外。重复提交及移交后调用返回 `false`，无额外原生操作 |
| 分离接管 | 分开验证创建失败与创建成功后发送失败。原生 `create()` 返回 `false` 时组件抛 `RuntimeException`，原生创建成功后 `end()` 返回 `false` 时提交结果为 `false`。触发条件见第 8 节 |
| Chunk | 首块锁定前可整份重置，首次有效块应用元数据失败进入 `STATUS_REAL_END`，不写正文，禁止再次提交。应用成功即锁定。原生写入失败不重放，后续写入仍可调用，最终提交独立返回结果。首块前 204、205、304 下写非空数据抛 `LogicException`，不锁定元数据 |
| HTTP 报文 | 组件按状态码抑制 204、205、304 正文。第 5.5 节示例中，已授权和未授权的 HEAD 请求都不执行 GET Action，均无正文。按业务约定正确处理后，同一连接的下一条响应可独立解析 |
| 统一初始化 | 主动初始化与自动分发并发进入同一实例时只初始化一次，未配置目录时不扫描。Router 挂起时等待者看不到半成品。无关操作被取消后仍可成功注册。Router 主动抛出异常时不发布初始化结果。扫描或注册失败后下一次独立调用可重试，取消等待者不影响其他请求。无 Router 时同样复用已建索引 |
| 路由匹配 | 每个 Request 只分发一次。初始化失败直接传播，后续独立请求可重试，成功后复用。无 Router 按未命中处理。组件保留编译后的匹配器，不保留注册期 Collector。命中后先将路由参数交给 Request，路由回调及其选中的控制器读取相同的值。无参数时返回空数组，独立请求之间互不影响。默认关闭 `pathInfoMode`，保留末段点号和 `index`。两种模式在 FastRoute 中可匹配不同路径，空路径均匹配 `/` |
| 配置与 reload | 构造参数、`getConfig()` 和静态注册共享配置。首个请求也使用注册完成后的策略。父进程未加载业务类时，新 Worker 初始化时按配置重建 FileMap 和匹配器 |
| 控制器路径 | 两种模式回退时均将 `/a/b.html` 和 `/a/b.php` 定位到 `/a/b`。多点路径 `/a/b.v1.html` 只去掉 `.html`。末段以点开头时保留原路径，验证显式路由、动态参数和默认回退均不误入上级入口。固定和回调映射各自按新目标格式化一次，不改写原 URI |
| 方法大小写 | 构造、修改与导出保留方法原值。手动设置的混合大小写方法能命中同名路由。`get` 不匹配 GET 路由，REST 的 `getDetail` 不匹配 `GETDetail` |
| 路由结果 | 专用回调保留传入形式和对象身份，初始化期间传 `null` 后恢复对应默认行为，同名字符串在 FastRoute 中作为路径。两种 `globalMode` 和 `pathInfoMode` 下，命中固定目标 `''` 均按分发异常处理，`'/'` 和 `'0'` 均有效。路由回调无返回值、返回空串或布尔值均停止分发。请求处理阶段有异常处理器时忽略其返回值，未注册时原样抛出异常，不自动写入错误响应。普通路径未命中按第 5.1 节处理，星号不回退控制器。方法不匹配时默认 405 携带 `Allow`，自定义回调收到相同方法列表并接管响应 |
| 控制器 | 两种加载模式均跳过非控制器、抽象类和不可实例化类。完整消费路径，所有入口找不到有效控制器时均返回 404。缺失 Action 默认只设 404，REST 缺少方法不回退普通入口。超深路径不触发控制器类加载，非法类名段不影响末段作为 Action。一次分发最多执行一个独立控制器实例。`__hook()` 为 `final` 且无参，默认策略无参调用 Action。REST 对相同逻辑名称按请求方法分别生成 `GETDetail` 和 `POSTDetail`。验证 `getActionName()` 为 `final`，其返回值与执行策略、钩子及缺失处理的名称一致，`'0'` 可定位 `GET0`。默认入口排除 `__` 前缀和生命周期钩子，Action 与 `afterAction()` 的异常分别交给 `onException()`，`__hook(): void` 不保留返回值，默认重新抛出业务异常 |
| 无目录自动加载 | 主动和首次分发初始化均可用。按命名空间逐段转换首字母，固定路由、回调返回路径及默认控制器均可定位。非法类名和超深路径不触发相应类查找 |
| FileMap 与常驻缓存 | 预热后改变订单 ID、访问同一控制器的不同大小写拼写、查询不存在的类和 Action，索引、反射键与 Action 集合均保持不变。未命中的候选不触发自动加载。空索引不允许已加载类绕过检查 |
| Action 缓存 | 默认策略下同一具体类复用方法名集合，父子类互不覆盖。基类方法改为公开或改变大小写后仍被排除，业务父类的合格方法仍可调用。空集合不重复扫描，未命中的任意方法名不写入缓存。REST 用实际方法名查表。即使已命中缓存，下一个请求仍先执行自己的 `onRequest()` |
| 自定义执行 | 覆盖 `__executeAction()` 后自行决定是否及何时调用 `onRequest()`，基类不重复调用。可直接调用有参方法。自定义策略未使用两个缓存时，分发过程不会为该类写入任何缓存项。提前返回、未命中或抛错时仍由基类执行一次收尾 |
| 消息构造 | 传入第三方 URI 和流后，`getUri()` 和 `getBody()` 分别返回传入的实例。构造时按 URI 补缺失的 Host，保留显式 Host。显式传流不触发 `createBody()`，未传时仍延迟创建 |
| 消息与工具 | Header 忽略大小写，关联键和稀疏下标按值顺序归一为列表。追加、替换、删除和重新写入后，导出与提交均从同一集合取值，显式字段不随状态码过滤。具体响应默认包含 `Server: EasySwoole`。相对 URI、显式请求目标、Host 和多条 Set-Cookie 保留各自语义。`appendQuery()` 保留相对引用，按 PHP 数组语义以新参数覆盖旧值。`getHeaderLine()` 用逗号和空格拼接，导出时逐值分行。XML 每次独立解析，JSON 保留数组缓存。元数据访问不隐式序列化正文 |
| 消息审计 | 关闭正文不创建流，不补 Host。上传时保留扩展提供的正文，不重建原文。两次设置 Cookie 后查询、文本、提交均保留两条，移除后均无该字段。验证第 6.3 节的请求行歧义和无正文状态下的消息导出。文件及分块模式不复制载荷 |

## 8. 设计依据与限制

以下为影响设计选择的局部观察，不能代表 4.x 已完成实现。

- **依赖加载。** 本机 Spl 2.2.4 搭配 `psr/http-message` 1.0.1 时，`SplStream::seek(int $offset, ...)` 与旧接口无类型参数冲突，加载 Stream 即失败。1.1 可正常加载，组件不重写流方法兼容 1.0.x。 Spl 用于 `Message\Stream` 的流实现，分发配置不依赖 Spl。
- **请求路径。** Swoole 6.2.4 将 `/a%2Fb+c%252F` 解析为 `/a/b c%2F`。Dispatcher 使用解析后的 `path_info`，关闭 `pathInfoMode` 也不会恢复原始编码。
- **上传索引。** 自动下标和显式连续下标在原生解析后可能完全相同，组件无法可靠区分。保留原键可维持附件与业务字段的关系。
- **注册期资源。** FastRoute 的 DataGenerator 在生成匹配数据后仍可持有注册记录。第 5.2 节缩短了组件持有这些对象的时间，实际节省量取决于路由表和业务引用，尚未测量。
- **原生临时文件。** [6.2.0](https://github.com/swoole/swoole-src/blob/v6.2.0/ext-src/swoole_http_request.cc#L185-L199)、[6.2.4](https://github.com/swoole/swoole-src/blob/v6.2.4/ext-src/swoole_http_request.cc#L211-L229) 和 [6.3.2](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_request.cc#L249-L276) 的源码均在原生 Request 释放时遍历临时路径并尝试删除。
- **上传生命周期实测。** PHP 8.4.27、Swoole 6.2.4 下以 multipart 上传 `ABCDEF`，两种 `http_parse_files` 配置结果一致。回调内执行 `end()` 后临时路径仍在。保留原生 Request 时下一次请求仍能看到该路径，释放后路径消失。仅保留 UploadFile 时路径未保留。使用当时的组件保存后，目标仍为 `ABCDEF`。这些观察验证了原生清理时机，未验证第 3.5 节新增的一次性使用约束。
- **控制器自动加载。** 未配置目录且允许任意路径回退时，Composer 可能随不同请求持续记录未命中的类名。可配置目录，或用显式路由和 `globalMode` 将动态参数与控制器路径分开。FileMap 将控制器自动加载限制在实际文件对应的有限候选集内。固定的 Router 类名仍按配置查找。组件不修改 Composer 的全局配置或私有缓存。使用权威类映射时，新增文件还需要更新类映射并确保 Worker 加载新映射。
- **大文件复制。** 开启 `SWOOLE_HOOK_FILE` 的本地对照中，文件由 8 MiB 增至 64 MiB 时，1 MiB 分块复制的进程峰值 RSS 约为 43 MiB，单次复制整个文件则由约 50 MiB 升至 106 MiB。保留分块复制，数值仅供说明。
- **复制方式对照。** PHP 8.4.27、Swoole 6.2.4 开启 `SWOOLE_HOOK_ALL`，同机 32 MiB 临时文件、每块 1 MiB。两轮 `fread()` 加 `fwrite()` 约 45–53 ms，分块 `stream_copy_to_stream()` 约 6.3 ms。仅比较本地复制，未包含上传解析、目录操作或并发负载。
- **普通响应缓冲对照。** 同机用预先生成的字符串模拟写入和读取提交内容。60 字节单次写入重复 20,000 轮，SplStream 约 28.5 ms，字符串约 2.9 ms。每轮连续写入 32 块 64 KiB，100 轮分别约 39.2 ms 和 18.9 ms。未计入编码和网络发送，不能据此推算请求吞吐量。
- **默认请求流对照。** 本机 PHP 8.4.27 预先生成 8 MiB 字符串，测量构造流并转回全文的 PHP 峰值内存增量。SplStream 约 16 MiB，只读 StringStream 原型约 80 字节。原型复用了已有字符串，未计入 Swoole 取得正文、分段读取或业务解析的开销。此数据仅说明省去的复制成本。
- **EOF 探测。** 本机 PHP 8.4.27 对空临时文件调用 `fread()`，请求 1 字节和 1 MiB 时测得的 PHP 峰值内存增量分别约为 8 KiB 和 1 MiB。两次均返回空串。该观察用于选择读取上限，不作为跨环境内存断言。
- **接管与发送。** 本机 Swoole 6.2.4 在运行中的 `SWOOLE_BASE` HTTP Server 请求回调内，对 `0`、`-1`、`999999` 三个不存在的 fd 调用 `Swoole\Http\Response::create()` 均得到响应对象，但 `end()` 均返回 `false`。在未启动 Server 的独立 CLI 进程中，相同输入均使 `create()` 返回 `false`。回归验证可在独立 CLI 进程中先确认原生返回值，再用同一输入验证组件异常。不能单凭 fd 非正或连接不存在断定创建失败，也不据此增加连接预检查。
- **响应提交。** 先发送首块再分离可能产生第二条状态行，因此首块应用元数据后禁止分离。选择下载时先检查路径，减少已知缺失文件造成的错误长度和 Cookie 残留。文件随后仍可能变化。部分元数据应用失败后，扩展析构仍可能发送已设置的字段。
- **状态短语对照。** 本机 PHP 8.4.27、Swoole 6.2.4、HTTP/1.1 下，原生 `status(202)` 输出 `202 Accepted`，传入自定义短语得到 `202 Queued`。
- **自动长度头。** 在 Swoole 6.2.4 上关闭压缩，以 HTTP/1.1 请求同一资源，GET 返回 3 字节，条件 GET 返回 304。另测一个 204 响应。后两者均调用无参数 `end()`，未指定长度，客户端仍收到 `Content-Length: 0`。204 禁止此字段，示例中的 304 只能省略或声明 3。该结果不符合 [RFC 9110 §8.6](https://www.rfc-editor.org/rfc/rfc9110.html#section-8.6)。组件不写入空值或空数组来影响原生补头。
- **原生 HEAD 对照。** HTTP/1.1、关闭压缩、直接读取 TCP 字节。在 PHP 8.4.27 的 6.2.4、6.3.0、6.3.1、6.3.2 上，HEAD 调用 `end('ABCDEF')` 或发送同内容文件均在头后留下 6 字节。`write('ABC')`、`write('DEF')`、`end()` 留下 21 字节（含分块编码）。仅调用空 `end()` 时为 0 字节。复用连接时多余字节出现在下一条 GET 状态行前，可能影响解析，见 [RFC 9112 §6.3](https://www.rfc-editor.org/rfc/rfc9112.html#section-6.3)。未验证 HTTP/2。
- **消息导出对照。** PHP 8.4.27、Swoole 6.2.4、本机 HTTP/1.1 关闭压缩。用临时导出器对照原生服务，原生依次调用 `header('set-cookie', 'a=1')`、`header('Set-Cookie', 'b=2')` 只保留 `b=2`，不同拼写的 `Content-Type` 同样被覆盖，一次传数组保留多行。六条 Cookie 的编码、过期和删除样例与原生输出一致。未触发提前落盘时，两种 `http_parse_files` 配置下，1 MiB 附件的 multipart 正文均为 1,048,753 字节，完整导出正文摘要与发送端一致，关闭正文时未读取。下载和分块的载荷均不在缓冲 Body 中。
- **上传阈值对照。** 同一环境下设置 `package_max_length = 65536` 和 `upload_max_filesize = 2097152`。参见 Swoole 6.2.0 的[阈值判断](https://github.com/swoole/swoole-src/blob/v6.2.0/src/server/port.cc#L563-L575)与[临时路径写入](https://github.com/swoole/swoole-src/blob/v6.2.0/src/protocol/http.cc#L238-L263)。下表单位为字节，报文长度随边界和路径变化。

| 文件大小 | Content-Length | getContent() | getData() | 正文含临时路径 | 临时文件大小 |
| --- | --- | --- | --- | --- | --- |
| 8,192 | 8,305 | 8,305 | 8,447 | 否 | 8,192 |
| 1,048,576 | 1,048,689 | 176 | 321 | 是 | 1,048,576 |

最低版本 PHP 8.2、Swoole 6.2.0 的扩展接口已按源码核对。以上运行结果仅覆盖列明的环境，发布前仍需验证最低版本组合。

## 9. 代码结构定义

本章定义 HTTP 4.x 的实现骨架。第 2 至 7 节规定行为，本章确定代码放在哪里、谁持有状态、对象之间如何调用。业务示例见第 9.8 节。

### 9.1 目录与依赖方向

根命名空间为 `EasySwoole\Http`。目录对应子命名空间，每个文件定义一个同名类。

```text
src/
├── Request.php                 Swoole 请求适配与路由参数读取
├── Response.php                Cookie 编码、输出选择、原生提交与分离
├── Dispatcher.php              FileMap 与 Router 统一初始化、路由匹配、控制器定位
├── DispatcherConfig.php        分发、路由策略及三个专用回调
├── ReflectionCache.php         仅缓存 ReflectionClass
├── ActionCache.php             默认控制器方法筛选与名称集合缓存
├── UrlParser.php               入口路径、控制器路径与查询参数
├── Utility.php                 PSR 消息显式导出与头字段解析
├── AbstractInterface/
│   ├── RouterInterface.php      业务静态注册契约
│   ├── Controller.php           请求生命周期与可替换的默认执行策略
│   └── REST.php                 按真实 HTTP 方法选择 Action
├── Message/
│   ├── Message.php              协议版本、Header、Body
│   ├── Request.php              方法、URI、请求目标
│   ├── ServerRequest.php        请求参数、属性、上传集合
│   ├── Response.php             状态码、原因短语
│   ├── Uri.php                  URI 分量与拼接
│   ├── Stream.php               基于 SplStream 的资源流
│   ├── StringStream.php         默认请求正文的只读字符串流
│   ├── UploadFile.php           单个上传文件的读取与保存
│   └── Status.php               HTTP 状态常量与原因短语
└── Exception/
    ├── Exception.php            组件基础异常
    ├── RouterError.php          Router 类型错误或命中空固定目标
    └── FileException.php        上传文件操作失败
```

| 持有范围 | 对象与数据 | 释放边界 |
| --- | --- | --- |
| 多次分发共享 | Dispatcher、DispatcherConfig、FileMap、编译后的匹配器、ReflectionCache、ActionCache | 初始化完成后配置、FileMap 与匹配器只读，类级缓存按已加载类的声明名惰性填充。请求对象、路由变量、控制器实例不写入共享属性 |
| 单次请求 | Request 及其路由参数、Response、控制器、已经创建的流与上传集合 | 默认请求流持有原始字符串和游标，普通响应在取流前持有字符串，绑定后只持有流引用，上传对象单独管理读取流，原生上传临时路径仍由 Swoole 管理 |
| 单次调用 | 匹配结果、候选类名、可实例化性检查使用的临时反射、复制用中间文件 | 用局部变量，不增加请求级状态 |

**运行依赖。** PHP 8.2 内置 JSON。`Message\Stream` 使用 `easyswoole/spl`，DispatcherConfig 使用普通 PHP 属性，初始化等待使用 Swoole 原生 Channel。

`Message` 层不依赖 Swoole、Router 或 Controller。根命名空间的 Request 和 Response 负责适配原生对象。Dispatcher 只分发，Controller 只构造业务响应。最终提交与分发是两个独立调用。

**签名记法。** 以下是类定义清单，省略 PHP 的 `function`、方法体和普通访问器对应的存储字段。未标注可见性的方法均为 public，未声明返回类型的方法不补类型。继承来的方法只在重写时列出。`@internal` 表示组件内部跨类调用，业务不依赖这些入口。PSR 接口均来自 `Psr\Http\Message`，`SwooleRequest` 和 `SwooleResponse` 分别指原生 `Swoole\Http\Request` 和 `Swoole\Http\Response`。除第 9.2 节的消息类外，独立出现的 Request、Response 指根命名空间的具体类。

### 9.2 消息、URI 与流

本节类名均相对于 `EasySwoole\Http\Message`。父类集中实现存取逻辑，子类只覆盖数据来源和允许的写入操作。

```text
class Message implements MessageInterface
    private array $headers = []
    private array $headerNames = []
    private ?StreamInterface $body = null

    __construct(?array $headers = null, ?StreamInterface $body = null, $protocolVersion = '1.1')
    getProtocolVersion()
    withProtocolVersion($version)
    getHeaders()
    hasHeader($name)
    getHeader($name)
    getHeaderLine($name)
    withHeader($name, $value)
    withAddedHeader($name, $value)
    withoutHeader($name)
    private storeHeader(string $name, string|array $value, bool $append): void
    getBody()
    withBody(StreamInterface $body)
    protected createBody(): StreamInterface
    protected getInitializedBody(): ?StreamInterface
    protected resetMessage(): void

class Request extends Message implements RequestInterface
    __construct($method = 'GET', ?UriInterface $uri = null, ?array $headers = null,
                ?StreamInterface $body = null, $protocolVersion = '1.1')
    getRequestTarget()
    withRequestTarget($requestTarget)
    getMethod()
    withMethod($method)
    getUri()
    withUri(UriInterface $uri, $preserveHost = false)
    private syncHost(UriInterface $uri): void

class ServerRequest extends Request implements ServerRequestInterface
    private ?array $uploadedFiles = null

    __construct($method = 'GET', ?UriInterface $uri = null, ?array $headers = null,
                ?StreamInterface $body = null, $protocolVersion = '1.1', $serverParams = [])
    getServerParams()
    getCookieParams($name = null)
    withCookieParams(array $cookies)
    addCookieParams(array $cookies)
    getQueryParams()
    getQueryParam($name)
    withQueryParams(array $query)
    addQueryParams(array $query)
    getRequestParam(...$key)
    getParsedBody($name = null)
    withParsedBody($data)
    addParsedBody(array $data)
    getAttributes()
    getAttribute($name, $default = null)
    withAttribute($name, $value)
    addAttributes(array $attributes)
    withoutAttribute($name)
    getUploadedFiles()
    getUploadedFile($name)
    withUploadedFiles(array $uploadedFiles)
    protected createUploadedFiles(): array

class Response extends Message implements ResponseInterface
    private int $statusCode = 200
    getStatusCode()
    withStatus($code, $reasonPhrase = '')
    getReasonPhrase(): string

class Uri implements UriInterface
    __construct($url = '')
    getScheme()
    getAuthority()
    getUserInfo()
    getHost()
    getPort()
    getPath()
    getQuery()
    getFragment()
    withScheme($scheme)
    withUserInfo($user, $password = null)
    withHost($host)
    withPort($port)
    withPath($path)
    withQuery($query)
    withFragment($fragment)
    __toString()
    private static formatUserInfo(string $user, ?string $password): string

class Stream extends \EasySwoole\Spl\SplStream implements StreamInterface
    继承流的构造、读写、定位、关闭和分离方法

class Status
    CODE_* 常量与状态短语表
    static getReasonPhrase($statusCode): ?string
```

`resetMessage()` 只清空 `$headers` 和 `$headerNames`，将 `$body` 设为 `null`、`$protocolVersion` 恢复为 `'1.1'`。该内部方法不触发正文工厂。具体 Response 通过 `withStatus(200)` 恢复状态码和短语，`Message\Response` 无需重写此方法。

`Message` 构造时逐项调用 `storeHeader((string) $name, $value, true)`。`withHeader()` 和 `withAddedHeader()` 分别传入 `false` 和 `true`。值列表只在 `storeHeader()` 内整理一次，名称匹配与追加规则见第 6.2 节。

```php
private function storeHeader(string $name, string|array $value, bool $append): void
{
    $lower = strtolower($name);
    $key = $this->headerNames[$lower] ?? $lower;

    if (!isset($this->headers[$key])) {
        $key = $name;
        if ($name !== $lower) {
            $this->headerNames[$lower] = $name;
        }
    } elseif ($append) {
        foreach ((array) $value as $item) {
            $this->headers[$key][] = $item;
        }
        return;
    }

    $this->headers[$key] = is_array($value) ? array_values($value) : [$value];
}
```

**构造与后续绑定共用接口。** 构造参数与 `withUri()`、`withBody()` 接受相同的 PSR-7 实现，避免业务先创建空消息再替换，也避免把第三方流转成字符串复制一份。未提供 URI 时仍创建组件的 `Uri`，通用 `Message::createBody()` 返回 `Stream`。只有具体 HTTP Request 的默认工厂返回 `StringStream`。具体 HTTP Response 继续按需创建可写 `Stream`，上传文件继续使用文件流。

`Message\Request` 的构造方法和 `withUri()` 各自按第 3.3 节判断是否需要同步 Host，共用私有 `syncHost()`。该方法在 URI 主机为空时直接返回，否则拼接主机和非 `null` 端口，调用 `withHeader('Host', $value)`。构造时不调用可被子类重写的 `withUri()`。

```php
use EasySwoole\Http\Message\ServerRequest;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

function makeRequest(UriInterface $uri, StreamInterface $body): ServerRequest
{
    return new ServerRequest(method: 'POST', uri: $uri, body: $body);
}
```

`getBody()` 和 `getUploadedFiles()` 分别使用各自字段的 `??=` 调用工厂。只有读取入口触发创建。具体响应以 `getInitializedBody()` 区分字符串缓冲和已绑定流，见第 9.4 节。消息类不定义析构方法。请求目标只在读取时从当前 URI 推导。

**只读请求流参考实现。** `null` 表示已关闭，空字符串仍是有效正文。所有偏移与长度按字节计算。

```php
<?php
namespace EasySwoole\Http\Message;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class StringStream implements StreamInterface
{
    private int $offset = 0;
    private ?string $content;

    public function __construct(string $content)
    {
        $this->content = $content;
    }

    private function bytes(): string
    {
        return $this->content ?? throw new RuntimeException('Closed');
    }

    public function close(): void
    {
        $this->content = null;
    }

    public function detach(): mixed
    {
        $this->close();
        return null;
    }

    public function getSize(): ?int
    {
        return $this->content === null ? null : strlen($this->content);
    }

    public function isReadable(): bool
    {
        return $this->content !== null;
    }

    public function isSeekable(): bool
    {
        return $this->content !== null;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Read-only');
    }

    public function tell(): int
    {
        $this->bytes();
        return $this->offset;
    }

    public function eof(): bool
    {
        return $this->content === null || $this->offset >= strlen($this->content);
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $size = strlen($this->bytes());
        $base = match ($whence) {
            SEEK_SET => 0, SEEK_CUR => $this->offset, SEEK_END => $size,
            default => throw new RuntimeException('Invalid whence'),
        };
        if ($offset < -$base || $offset > $size - $base) {
            throw new RuntimeException('Invalid offset');
        }
        $this->offset = $base + $offset;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException('Invalid length');
        }
        $part = substr($this->bytes(), $this->offset, $length);
        $this->offset += strlen($part);
        return $part;
    }

    public function getContents(): string
    {
        $bytes = $this->bytes();
        $part = $this->offset === 0 ? $bytes : substr($bytes, $this->offset);
        $this->offset = strlen($bytes);
        return $part;
    }

    public function __toString(): string
    {
        $bytes = $this->content ?? '';
        $this->offset = strlen($bytes);
        return $bytes;
    }
}
```

### 9.3 请求适配与上传

```text
final class Request extends Message\ServerRequest
    private ?SwooleRequest $request = null
    private array $routeParams = []

    __construct(?SwooleRequest $request = null)
    getSwooleRequest()
    getRouteParams(): array
    getRouteParam(string $name, mixed $default = null): mixed
    @internal setRouteParams(array $params): void
    withBody(StreamInterface $body)

    protected createBody(): StreamInterface
    protected createUploadedFiles(): array
    private createUri(array $server, array $headers): Message\Uri
    private parseHost(string $host): array
    private normalizeFiles(array $files): array
    private hasFileColumns(array $field): bool
    private normalizeUpload(array $node, bool $columns): Message\UploadFile|array|null
    private createUploadFile(array $file): ?Message\UploadFile

class Message\UploadFile implements UploadedFileInterface
    private const COPY_CHUNK_SIZE = 1048576
    private ?Message\Stream $stream = null
    private bool $moved = false

    __construct(string $tempName, ?int $size, int $errorStatus,
                ?string $clientFilename = null, ?string $clientMediaType = null)
    getTempName()
    getStream(): Message\Stream
    getSize()
    getError()
    getClientFilename()
    getClientMediaType()
    moveTo($targetPath)

    private assertAvailable(): void
    private validateTarget($targetPath): void
    private copyStream($source, $target, ?int $expected): void
    private discardTemporary($target, string $path): void
```

- 构造方法只映射原生字段。`createUri()` 从原生字段读取 Host 并组装 URI，原生 Header 集合交给父构造方法统一写入。`parseHost()` 返回 `[string $host, ?int $port]`。Cookie、GET、POST 直接交给父类集合方法。
- `setRouteParams()` 由 Dispatcher 调用，直接执行 `$this->routeParams = $params`。`getRouteParams()` 返回该数组，`getRouteParam()` 返回 `$this->routeParams[$name] ?? $default`。两种查询均无需加载 Body。
- `createUploadedFiles()` → `normalizeFiles()` → 每个顶层字段判断一次结构 → `normalizeUpload()` 按原键递归 → `createUploadFile()` 创建叶子或返回 `null`。单键访问复用整棵树。

**具体 Request 的正文工厂。** `getBody()` 由父类实现，显式绑定流后不会进入此方法。

```php
protected function createBody(): StreamInterface
{
    $content = $this->request?->getContent() ?? '';
    if ($content === false) {
        throw new \RuntimeException('Unable to read request body');
    }
    return new Message\StringStream($content);
}
```

**上传文件保存。**

- `getStream()` 与 `moveTo()` 共用 `assertAvailable()`。`moveTo()` 通过 `validateTarget()` 后在目标目录独占创建中间文件，再在清理范围内取得读取流，按第 3.5 节确定预期长度并回到开头。通过 `$stream->getStreamResource()` 将已定位的资源交给 `copyStream()`。即使业务此前未调用 `getStream()`，也沿用同一套开流、重试和关闭规则，不另开文件或 `detach()`。`moveTo()` 在复制和关闭中间文件均成功后执行替换，成功替换后标记 `$moved` 并关闭读取流。独占创建成功后、替换完成前捕获任意 `\Throwable`，调用 `discardTemporary()` 后原样抛出。已关闭的句柄不重复关闭，清理失败不覆盖原异常。

`$expected` 按值传递，表示剩余字节数，`null` 表示未知。复制上限始终为正数，只有长度已知且写满后才可能执行一次 `fread()`。源流定位、关闭中间文件和失败清理由 `moveTo()` 负责。

```php
private function copyStream($source, $target, ?int $expected): void
{
    while ($expected !== 0 && !feof($source)) {
        $limit = $expected === null
            ? self::COPY_CHUNK_SIZE
            : min(self::COPY_CHUNK_SIZE, $expected);

        $copied = stream_copy_to_stream($source, $target, $limit);
        if ($copied === false || ($copied === 0 && !feof($source))) {
            throw new FileException('Copy failed');
        }
        if ($expected !== null) {
            $expected -= $copied;
        }
    }

    if ($expected === null) {
        return;
    }
    if ($expected !== 0) {
        throw new FileException('Incomplete file');
    }
    if (!feof($source) && (fread($source, 1) !== '' || !feof($source))) {
        throw new FileException('Cannot confirm end of file');
    }
}
```

### 9.4 响应构造与提交

```text
final class Response extends Message\Response
    const STATUS_NOT_END = 0
    const STATUS_LOGICAL_END = 1
    const STATUS_REAL_END = 2
    const STATUS_RESPONSE_DETACH = 3
    private const MODE_INITIAL = 0
    private const MODE_BUFFERED = 1
    private const MODE_CHUNK = 2
    private const MODE_CHUNK_STARTED = 3
    private const MODE_FILE = 4

    private ?SwooleResponse $response = null
    private int $lifecycle = self::STATUS_NOT_END
    private int $outputMode = self::MODE_INITIAL
    private ?string $sendFile = null
    private string $buffer = ''

    __construct(?SwooleResponse $response = null)
    getSwooleResponse()
    withBody(StreamInterface $body)
    write(string $str)
    enableChunk(): void
    sendFile(string $sendFilePath)
    getSendFile(): ?string
    isChunk(): bool
    redirect($url, $status = Status::CODE_MOVED_TEMPORARILY): bool
    setCookie(string $name, string $value = '', int $expire = 0, string $path = '/',
              string $domain = '', bool $secure = false, bool $httponly = false,
              string $samesite = ''): bool
    end()
    isEndResponse()
    detach(): ?int
    static createFromFd(int $fd): Response

    reset(): bool
    send(): bool

    protected createBody(): StreamInterface
    private requireNative(): SwooleResponse
    private assertMode(int $mode): void
    private canModifyMetadata(): bool
    private statusAllowsBody(): bool
    private writeBuffer(string $data): bool
    private writeStream(StreamInterface $body, string $data): void
    private writeChunk(string $data): bool
    private applyHeaders(SwooleResponse $native): bool
```

`Status` 指 `Message\Status`。状态转移与失败行为以第 4 节为准。内部方法之间按以下顺序协作。

| 入口 | 调用关系 |
| --- | --- |
| `__construct()` | 初始化父消息，保存原生响应引用，追加默认 `Server: EasySwoole` |
| `reset()` | 先检查 `canModifyMetadata()`，拒绝时直接返回 `false`。通过后调用 `resetMessage()`、`withStatus(200)` 和 `withAddedHeader('Server', 'EasySwoole')`，清空 `$buffer`、移除 `$sendFile`、恢复 `MODE_INITIAL`。保留 `$lifecycle` 和原生绑定 |
| `write(string $str)` | 检查结束状态和文件冲突，跳过空串。两个 Chunk 阶段调用 `writeChunk()`，初始或缓冲模式调用 `writeBuffer()` |
| `withBody()` | 通过生命周期和 `assertMode(MODE_BUFFERED)` 检查后调用 `parent::withBody($body)`，无需检查流的可写性。绑定成功才清空 `$buffer` 并进入 `MODE_BUFFERED`，返回当前对象 |
| `enableChunk()` | `assertMode()` 检查模式兼容性，两个 Chunk 阶段视为同一模式 |
| `createBody()` | 仅在没有绑定流且首次取流时调用。由父类 `getBody()` 保存成功返回的流，创建本身不改变输出模式 |
| `sendFile()` | 检查生命周期后，`assertMode(MODE_FILE)` 仅接受 `MODE_INITIAL`。路径检查通过后才记录路径并进入 `MODE_FILE`。直接复用现有模式，不增加计数器 |
| `redirect()`、`setCookie()` | 先通过 `canModifyMetadata()` 判断是否还可设置元数据 |
| `applyHeaders()` | 先提交状态码与原因短语，再按第 4.3 节应用 Header。任一步失败即停止 |
| 首次有效 Chunk | `requireNative()` → `applyHeaders()` → 设置 `MODE_CHUNK_STARTED` → 原生 `write()`。后续块不再提交元数据 |
| `send()` | 取得原生引用后消耗提交机会。按第 4.4 节选择原生 `end()`、`end($content)` 或 `sendfile()`。已开始的 Chunk 跳过 `applyHeaders()` |
| `detach()` | 通过 `canModifyMetadata()` 检查后调用 `requireNative()` 并尝试分离，成功后移交 |

**普通缓冲。** `write()` 已完成生命周期、空串和输出模式检查。`writeBuffer()` 向已绑定的流写入数据，`createBody()` 将已有字符串迁移到新建的 `php://memory` 流。两者共用 `writeStream()` 检查写入字节数，短写时抛出异常，不自动重试。只有迁移完整成功才清空 `$buffer` 并返回新流，游标位于末尾。

```php
private function writeBuffer(string $data): bool
{
    $this->outputMode = self::MODE_BUFFERED;
    $body = $this->getInitializedBody();
    if ($body === null) {
        $this->buffer .= $data;
        return true;
    }

    $this->writeStream($body, $data);
    return true;
}

private function writeStream(StreamInterface $body, string $data): void
{
    if ($body->write($data) !== strlen($data)) {
        throw new \RuntimeException('Incomplete response write');
    }
}

protected function createBody(): StreamInterface
{
    $body = new Message\Stream('');
    if ($this->buffer !== '') {
        $this->writeStream($body, $this->buffer);
        $this->buffer = '';
    }
    return $body;
}
```

**统一应用元数据。** 字符串和流共用同一提交入口。

```php
private function applyHeaders(SwooleResponse $native): bool
{
    if (!$native->status($this->getStatusCode(), $this->getReasonPhrase())) {
        return false;
    }

    foreach ($this->getHeaders() as $name => $values) {
        $value = count($values) === 1 ? $values[0] : $values;
        if (!$native->header((string) $name, $value)) {
            return false;
        }
    }
    return true;
}
```

`setCookie()` 的方法体如下。原生编码器只在本次调用中存在。

```php
if (!$this->canModifyMetadata()) {
    return false;
}
$line = (new \Swoole\Http\Cookie())
    ->withName($name)->withValue($value)->withExpires($expire)
    ->withPath($path)->withDomain($domain)->withSecure($secure)
    ->withHttpOnly($httponly)->withSameSite($samesite)->toString();
if ($line === false) {
    return false;
}
$this->withAddedHeader('Set-Cookie', $line);
return true;
```

### 9.5 分发与 Router

```text
class Dispatcher
    private \FastRoute\Dispatcher|false|null $matcher = null
    private ?\Swoole\Coroutine\Channel $waitInit = null
    private ?array $controllerMap = null    // null 直接自动加载，数组按小写相对类名查完整类名
    private readonly DispatcherConfig $config

    __construct(DispatcherConfig $config = new DispatcherConfig())
    getConfig(): DispatcherConfig
    initialize(): void
    dispatch(Request $request, Response $response): void
    protected controllerExecutor(Request $request, Response $response, string $path)
    protected onException(\Throwable $throwable, Request $request, Response $response)

    private buildControllerMap(): ?array
    private buildRouter(): \FastRoute\Dispatcher|false
    private resolveRoute(Request $request, Response $response): ?string
    private resolveController(string $path): ?array
    private findControllerClass(string $relative): ?string
    private loadControllerClass(string $relative): ?string

final class DispatcherConfig
    private string $namespacePrefix = ''
    private string $controllerDir = ''
    private int $maxDepth = 5
    private bool $globalMode = false
    private bool $pathInfoMode = false
    private $httpExceptionHandler = null               // callable|null
    private $routerNotFoundCallBack = null             // callable|null
    private $methodNotAllowCallBack = null             // callable|null

    __construct(string $namespacePrefix = '', int $maxDepth = 5,
                bool $globalMode = false, bool $pathInfoMode = false,
                string $controllerDir = '')
    getNamespacePrefix(): string
    setNamespacePrefix(string $space): static
    getControllerDir(): string
    setControllerDir(string $controllerDir): static
    getMaxDepth(): int
    setMaxDepth(int $depth): static
    isGlobalMode(): bool
    setGlobalMode(bool $globalMode): static
    isPathInfoMode(): bool
    setPathInfoMode(bool $pathInfoMode): static
    getHttpExceptionHandler(): ?callable
    setHttpExceptionHandler(?callable $handler): static
    getRouterNotFoundCallBack(): ?callable
    setRouterNotFoundCallBack(?callable $routerNotFoundCallBack): static
    getMethodNotAllowCallBack(): ?callable
    setMethodNotAllowCallBack(?callable $call): static

interface AbstractInterface\RouterInterface
    public static initialize(\FastRoute\RouteCollector $routes, DispatcherConfig $config): void
```

`DispatcherConfig` 是普通 PHP 类，构造参数支持命名传入。构造和 `setNamespacePrefix()` 共用一次首尾反斜杠清理逻辑，读取时直接返回已整理的值。构造通过 `setMaxDepth()` 设置深度，负数抛 `InvalidArgumentException`。设为 0 时仅允许根 `Index`，例如 `/` 对应 `Index::index()`，`/hello` 尝试 `Index::hello()`，`/user/detail` 超深返回 404。三个回调通过各自的 `?callable` Setter 原样保存或清除，见第 5.2 节。所有 Setter 返回当前实例。调用方负责将配置来源转换为正确的参数类型。组件不提供数组灌入、反射映射或配置导出。

`initialize()` 统一控制两种入口。`buildControllerMap()` 按第 5.2 节返回索引，未配置目录时返回 `null`。`buildRouter()` 返回 `false` 或编译后的匹配器。两个方法都不直接更新 Dispatcher 的就绪状态。

```php
use Swoole\Coroutine\Channel;

public function initialize(): void
{
    if ($this->matcher !== null) {
        return;
    }

    if ($this->waitInit !== null) {
        $channel = $this->waitInit;
        $channel->pop();
        if ($channel->errCode !== SWOOLE_CHANNEL_CLOSED || $this->matcher === null) {
            throw new \RuntimeException('Dispatcher not initialized');
        }
        return;
    }

    $channel = $this->waitInit = new Channel(1);
    try {
        $map = $this->buildControllerMap();
        $matcher = $this->buildRouter();

        $this->controllerMap = $map;
        $this->matcher = $matcher;
    } finally {
        $this->waitInit = null;
        $channel->close();
    }
}
```

1. `dispatch()` 仅在 `$matcher === null` 时调用 `initialize()`，成功后才进入 `try`。`resolveRoute()` 返回 `null` 即停止，返回路径才调用 `controllerExecutor()`。
2. `resolveRoute()` 先取得入口路径。无 Router 时直接使用 `NOT_FOUND`，否则按配置计算匹配路径并调用 `$this->matcher->dispatch($request->getMethod(), $path)`。`FOUND` 分支见下方片段。三类路由回调共用一次返回值判断。返回给执行器的路径已按第 5.3 节格式化。
3. `resolveController()` 按第 5.4 节拆分候选路径，`findControllerClass()` 依次尝试同名类和目录下的 `Index`。`loadControllerClass()` 只返回可实例化的 `Controller` 子类声明名。`resolveController()` 返回 `[class-string<Controller>, string]` 或 `null`，后者由执行器设置 404。
4. 执行器创建一个控制器并调用 `__hook()`。初始化之后的分发异常交给 `onException()`，没有注册处理器时原样抛出。

`resolveRoute()` 的 `FOUND` 分支先检查注册值。固定路径直接进入路径格式化，只有回调的返回值参与第 5.1 节的停止判断。

```php
$request->setRouteParams($routeInfo[2]);
$handler = $routeInfo[1];
if ($handler === '') {
    throw new RouterError('Route target cannot be empty');
}
$target = is_string($handler) ? $handler : $handler($request, $response);
```

`loadControllerClass()` 在查找每个候选类时检查资格。返回 `null` 时由上层继续尝试，下列逻辑不读取 Action 缓存。

```php
private function loadControllerClass(string $relative): ?string
{
    if ($this->controllerMap === null) {
        $prefix = $this->config->getNamespacePrefix();
        $class = ($prefix === '' ? '' : $prefix . '\\') . ucwords($relative, '\\');
    } else {
        $class = $this->controllerMap[strtolower($relative)] ?? null;
    }

    if ($class === null || !is_subclass_of($class, Controller::class)) {
        return null;
    }
    $reflection = new \ReflectionClass($class);
    return $reflection->isInstantiable() ? $reflection->getName() : null;
}
```

### 9.6 控制器生命周期与两个静态缓存

```text
abstract class AbstractInterface\Controller
    private Request $request
    private Response $response
    private readonly ?string $actionName
    private ?array $json = null
    __construct(Request $request, Response $response, ?string $actionName)
    final public __hook(): void
    protected __executeAction(?string $action): void
    protected request(): Request
    protected response(): Response
    final protected getActionName(): ?string
    protected onRequest(?string $action): ?bool
    protected actionNotFound(?string $action)
    protected afterAction(?string $actionName): void
    protected onException(\Throwable $throwable): void
    protected writeJson($statusCode = 200, $result = null, $msg = null)
    protected json(): array
    protected xml($options = LIBXML_NOERROR | LIBXML_NOCDATA, string $className = 'SimpleXMLElement')

abstract class AbstractInterface\REST extends AbstractInterface\Controller
    __construct(Request $request, Response $response, ?string $actionName)

final class ReflectionCache
    private static array $classes = []    // array<class-string, \ReflectionClass>
    static getClassReflection(string $class): \ReflectionClass

final class ActionCache
    private static array $cache = []    // array<class-string, array<string, true>>
    static getActions(string $class): array
```

两个缓存的 `$class` 参数均遵循第 6.1 节的类名约定。Dispatcher 不调用这两个缓存。`ReflectionCache` 只按需创建并返回类反射。

```php
public static function getClassReflection(string $class): \ReflectionClass
{
    return self::$classes[$class] ??= new \ReflectionClass($class);
}
```

`ActionCache` 独立实现默认控制器的入口规则，导入 `EasySwoole\Http\AbstractInterface\Controller`。仅在具体类的 Action 集合未命中时取得两份类反射。`ReflectionCache` 保持通用，不依赖控制器类型。

```php
public static function getActions(string $class): array
{
    if (isset(self::$cache[$class])) {
        return self::$cache[$class];
    }

    $reflection = ReflectionCache::getClassReflection($class);
    $actions = [];
    $base = ReflectionCache::getClassReflection(Controller::class);
    foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        $name = $method->getName();
        if (
            $method->isStatic()
            || str_starts_with($name, '__')
            || $method->getNumberOfRequiredParameters() > 0
            || $base->hasMethod($name)
        ) {
            continue;
        }
        $actions[$name] = true;
    }
    return self::$cache[$class] = $actions;
}
```

**构造与取值。** 以下两个方法属于 Controller。控制器只保存最终方法名，`getActionName()` 不读取 Request 或重新计算名称。

```php
public function __construct(Request $request, Response $response, ?string $actionName)
{
    $this->request = $request;
    $this->response = $response;
    $this->actionName = $actionName;
}

final protected function getActionName(): ?string
{
    return $this->actionName;
}
```

**REST 构造。** 仅在传给父类前拼接一次。正常分发的默认入口由 Dispatcher 传入 `'index'`。手动构造传入 `null` 或空串时原样保留，按缺失 Action 处理。`'0'` 是有效名称。

```php
public function __construct(Request $request, Response $response, ?string $actionName)
{
    if ($actionName !== null && $actionName !== '') {
        $actionName = $request->getMethod() . ucfirst($actionName);
    }
    parent::__construct($request, $response, $actionName);
}
```

**统一执行。** Controller 导入 `EasySwoole\Http\ActionCache`。默认 `onException()` 直接重新抛出异常。REST 继承同一执行流程。

```php
final public function __hook(): void
{
    $action = $this->actionName;
    try {
        $this->__executeAction($action);
    } catch (\Throwable $error) {
        $this->onException($error);
    } finally {
        try {
            $this->afterAction($action);
        } catch (\Throwable $error) {
            $this->onException($error);
        }
    }
}

protected function __executeAction(?string $action): void
{
    if ($this->onRequest($action) === false) {
        return;
    }
    if ($action === null || !isset(ActionCache::getActions(static::class)[$action])) {
        $this->actionNotFound($action);
        return;
    }
    $this->{$action}();
}
```

以下为 Controller 内的 JSON 写入方法。

```php
protected function writeJson($statusCode = 200, $result = null, $msg = null)
{
    $response = $this->response();
    if ($response->isEndResponse()) {
        return false;
    }

    $json = json_encode(
        ['code' => $statusCode, 'result' => $result, 'msg' => $msg],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    $response->withStatus($statusCode);
    $response->withHeader('Content-Type', 'application/json;charset=utf-8');
    return $response->write($json);
}
```

### 9.7 通用工具与异常

```text
class UrlParser
    @internal static requestPath(?string $path): string
    static pathInfo($path)
    static appendQuery(string $url, array $args)

class Utility
    public static toString(MessageInterface $message, bool $withBody = true): string

class Exception\Exception extends \Exception
class Exception\RouterError extends Exception\Exception
class Exception\FileException extends \RuntimeException
```

`Message\Request::getRequestTarget()` 与 Dispatcher 共用 `UrlParser::requestPath()`，只补齐普通路径的前导斜杠。特殊目标 `*` 在调用前单独处理。该方法不调用 `pathInfo()`。异常类直接继承父类构造方法，使用场景见第 3.5、5.2 节。

`Utility` 使用 PSR 的 `MessageInterface`、`RequestInterface` 和 `ResponseInterface`。导出方法只读取接口，不访问原生对象或具体输出模式。

```php
public static function toString(MessageInterface $message, bool $withBody = true): string
{
    $version = $message->getProtocolVersion();
    if ($message instanceof RequestInterface) {
        $text = sprintf("%s %s HTTP/%s\r\n", $message->getMethod(), $message->getRequestTarget(), $version);
    } elseif ($message instanceof ResponseInterface) {
        $text = sprintf("HTTP/%s %d %s\r\n", $version, $message->getStatusCode(), $message->getReasonPhrase());
    } else {
        throw new \InvalidArgumentException('Unsupported HTTP message');
    }

    foreach ($message->getHeaders() as $name => $values) {
        foreach ($values as $value) {
            $text .= "{$name}: {$value}\r\n";
        }
    }
    $text .= "\r\n";
    if ($withBody) {
        $text .= (string) $message->getBody();
    }
    return $text;
}
```

### 9.8 实际调用样例

路由、订单、附件、商品和服务入口五个文件组成独立示例。假设 Composer 已将命名空间 `App` 映射到 `app/`，本机 PHP >= 8.2 且 Swoole >= 6.2.0，`/data/attachments/` 已建好并允许服务进程读写。示例只演示请求与响应，鉴权、大小限制、文件权限和持久化由业务负责。第 9.8.5 节为可选的加解密示例。第 9.8.9、9.8.10 节分别演示默认方法筛选和自定义有参调用。

本节只演示列出的请求方法。仅注册 GET 仍可能让 HEAD 执行查询、导出或下载。部署前请按第 5.5 节为各资源确定业务策略。

#### 9.8.1 注册路由 · `app/HttpController/Router.php`

仅允许注册路径。默认按完整路径匹配，路径变量保存在当前 Request。商品由 REST 根据真实请求方法选择 Action。服务入口在初始化前设置 `globalMode=true`，Router 沿用默认匹配模式并注册规则。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/orders/{id:\d+}', '/order/detail');

        $routes->post('/attachments', '/attachment/upload');
        $routes->get('/attachments/{key:[a-f0-9]{32}}', '/attachment/download');

        $routes->get('/export.csv', '/order/export');
        $routes->addRoute(['GET', 'POST'], '/products', '/product');
    }
}
```

**可选的路由回调。** 在上述静态方法内按需添加。这里为路径未命中加上业务标记，方法不匹配时保留 Allow。回调不捕获注册期对象。分发异常处理见第 9.8.6 节。

```php
$config->setRouterNotFoundCallBack(
    static function ($request, $response): void {
        $response->withStatus(404)->withHeader('X-Route', 'miss');
    }
);
$config->setMethodNotAllowCallBack(
    static function ($request, $response, array $allowedMethods): void {
        $response->withStatus(405)->withHeader('Allow', implode(', ', $allowedMethods));
    }
);
```

如果服务入口已设置回调，Router 希望全部恢复默认行为，可在 `initialize()` 中改用下例。只清除某一项时只调用对应的 Setter。例如清除第 9.8.6 节的异常处理器后，上传保存异常会直接传到服务入口的 `catch`。

```php
$config->setRouterNotFoundCallBack(null);
$config->setMethodNotAllowCallBack(null);
$config->setHttpExceptionHandler(null);
```

#### 9.8.2 查询与分块导出 · `app/HttpController/Order.php`

路径参数从当前 Request 读取，查询字符串中的同名字段不会替换订单 ID。导出时先设置元数据，再按行发送。原生写入失败时示例停止生产下一行。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;

final class Order extends Controller
{
    public function detail(): void
    {
        $id = $this->request()->getRouteParam('id');
        $this->writeJson(200, ['id' => $id], 'ok');
    }

    public function export(): void
    {
        $response = $this->response();
        $response->withHeader('Content-Type', 'text/csv;charset=utf-8');
        $response->enableChunk();
        foreach (["id,total\r\n", "42,100.25\r\n", "43,99.00\r\n"] as $row) {
            if (!$response->write($row)) {
                break;
            }
        }
    }
}
```

#### 9.8.3 上传与下载 · `app/HttpController/Attachment.php`

只接受单个 `attachment` 文件。保存时用服务端生成的键作为文件名，不读取整个请求正文。若业务需要指定权限，在 `moveTo()` 成功后自行设置。下载地址只接受 32 位小写十六进制键。本例将文件选择阶段的不可用统一映射为 404，实际发送结果由最终提交报告。`sendFile()` 已在选择时检查可读普通文件，控制器不再预查 `is_file()`。重复检查也无法保证提交时文件仍然存在。需要区分权限不足和资源缺失的业务应按自身授权和存储信息决定状态码。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;
use Psr\Http\Message\UploadedFileInterface;

final class Attachment extends Controller
{
    private const DIR = '/data/attachments/';

    public function upload(): void
    {
        $file = $this->request()->getUploadedFile('attachment');
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            $this->writeJson(400, null, 'Invalid attachment');
            return;
        }

        $key = bin2hex(random_bytes(16));
        // 如需检查文件头，可先调用 $file->getStream()->read(16)，保留流供 moveTo() 从头复制。
        $file->moveTo(self::DIR . $key);
        $this->writeJson(201, ['key' => $key], 'created');
    }

    public function download(): void
    {
        $path = self::DIR . $this->request()->getRouteParam('key');
        try {
            $this->response()->sendFile($path);
        } catch (\RuntimeException $e) {
            $this->response()->withStatus(404);
            return;
        }
        $this->response()->withHeader('Content-Type', 'application/octet-stream');
    }
}
```

#### 9.8.4 REST 商品接口 · `app/HttpController/Product.php`

外部地址 `GET /products` 和 `POST /products` 都映射到 `/product`。Dispatcher 传入 `index`，REST 分别将 `GETIndex` 和 `POSTIndex` 传给 Controller。示例只展示解析和回显，假定 POST 提交合法 JSON。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\REST;

final class Product extends REST
{
    public function GETIndex(): void
    {
        // $this->getActionName() === 'GETIndex'
        $this->writeJson(200, ['items' => []], 'ok');
    }

    public function POSTIndex(): void
    {
        // $this->getActionName() === 'POSTIndex'
        $this->writeJson(201, $this->json(), 'created');
    }
}
```

#### 9.8.5 可选的请求解密与响应加密 · `app/HttpController/Payment.php`

应用已有 `decrypt()`、`encrypt()` 和 `createPayment()` 时，在 Router 的 `initialize()` 内加一行 `$routes->post('/payments', '/payment/create');`。以下假设业务解密后得到 JSON，支付服务返回可序列化的结果，加密函数返回二进制字符串。业务函数由应用提供。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;

final class Payment extends Controller
{
    protected function onRequest(?string $action): ?bool
    {
        $raw = (string) $this->request()->getBody();
        $plain = decrypt($raw);
        $data = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        $this->request()->withAttribute('paymentData', $data);
        return true;
    }

    public function create(): void
    {
        $result = createPayment($this->request()->getAttribute('paymentData'));
        $raw = json_encode($result, JSON_THROW_ON_ERROR);
        $body = encrypt($raw);

        $response = $this->response();
        $response->withHeader('Content-Type', 'application/octet-stream');
        $response->write($body);
    }
}
```

请求正文仍绑定密文流，签名验证和审计仍可读取原文。Action 从 Attribute 取业务数据，先完成业务和加密，再写入密文。加密失败时没有写入成功正文。解密格式和数据键由业务约定。多个入口共享时可在业务层提取常量或辅助方法。组件不提供解密基类，也不替换原流或维护 JSON 缓存失效逻辑。

#### 9.8.6 原生请求入口 · `server.php`

每个请求新建 Request 和 Response，Dispatcher 复用已注册的路由。示例用第 9.8.3 节的上传保存失败说明如何注册业务异常处理器。本例约定 `FileException` 只来自写入响应之前的 `moveTo()`，因此可以记录错误并设置 500。错误处理器把 Warning 转换为 `ErrorException` 时，该异常也和其他非 `FileException` 异常一样继续向外传播，避免把已选择的下载或已开始的分块输出误当成可重写的响应。

在启动服务前创建 Dispatcher，示例传入与命名空间对应的控制器目录。省略 `controllerDir` 即可改用 Composer 直接自动加载，其他调用保持不变。示例在 HTTP Worker 启动时主动初始化。省略整个 `workerStart` 回调即可改用首次 `dispatch()` 自动初始化，两种方式共用同一份结果。

```php
<?php
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Exception\FileException;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

require __DIR__ . '/vendor/autoload.php';

$dispatcher = new Dispatcher(new DispatcherConfig(
    namespacePrefix: 'App\\HttpController',
    controllerDir: __DIR__ . '/app/HttpController',
    maxDepth: 5,
));
$dispatcher->getConfig()->setGlobalMode(true);
$dispatcher->getConfig()->setHttpExceptionHandler(
    static function (\Throwable $error, Request $request, Response $response): void {
        if (!$error instanceof FileException) {
            throw $error;
        }

        error_log((string) $error);
        $response->withStatus(500);
    }
);

$server = new Swoole\Http\Server('127.0.0.1', 9501);
$server->on('workerStart', static function (Swoole\Http\Server $server, int $workerId) use ($dispatcher): void {
    if (!$server->taskworker) {
        $dispatcher->initialize();
    }
});
$server->on('request', static function (
    Swoole\Http\Request $incoming,
    Swoole\Http\Response $outgoing
) use ($dispatcher): void {
    try {
        $request = new Request($incoming);
        $response = new Response($outgoing);
        $dispatcher->dispatch($request, $response);
        $accepted = $response->send();
        if (!$accepted) {
            error_log('HTTP response commit returned false');
        }
    } catch (\Throwable $error) {
        error_log((string) $error);
    }
});
$server->start();
```

只有 `dispatch()` 正常返回（包括业务处理器已处理异常）才执行一次提交。自动初始化错误、处理器继续抛出的异常、提交异常都由服务入口记录。此处仅示范记录，不保证这些路径返回 500。实际服务按自身策略处理连接和告警。提交返回 `false` 时也不重试。业务控制器无需调用 `send()`，入口不在 `finally` 中强制提交，因为异常发生时可能已经发送部分数据。

#### 9.8.7 请求与预期结果

**reload 对照场景。** 使用支持 Worker 重载的服务模式，先请求未注册的 `GET /recent-orders`，全局模式下返回 404。在业务 Router 的 `initialize()` 内新增 `$routes->get('/recent-orders', '/order/export');`。执行 Worker reload，满足第 5.2 节的加载条件且旧 Worker 退出后，GET 返回 CSV。两次请求使用相同的路径解析模式。

在示例项目根目录执行 `php server.php`，再从另一个终端发起请求。以下假设本地存在 `report.pdf`。

```sh
base=http://127.0.0.1:9501
curl -i "$base/orders/42?id=9"
curl -i "$base/orders/0?id=9"
curl -i -F 'attachment=@report.pdf' "$base/attachments"
curl -i --no-buffer "$base/export.csv"
curl -i -X POST "$base/export.csv"
curl -i "$base/products"
curl -i -H 'Content-Type: application/json' -d '{"id":7}' "$base/products"
curl -i -X DELETE "$base/products"
```

| 请求 | 执行路径 | 可观察结果 |
| --- | --- | --- |
| `GET /orders/42?id=9` | Router → Request → `Order::detail()` | 200，`{"code":200,"result":{"id":"42"},"msg":"ok"}` |
| `GET /orders/0?id=9` | `Order::detail()` | `result.id` 为字符串 `"0"`，查询参数 `id` 仍为 `"9"` |
| `POST /attachments`，文件字段为 `attachment` | `Attachment::upload()` → `moveTo()` | 201，`result.key` 为本次生成的文件键 |
| `POST /attachments`，有效上传但目标目录不可写且 `fopen()` 返回 `false` | `moveTo()` 抛 `FileException`，第 9.8.6 节的处理器记录并设置 500 | 处理器正常返回，服务入口提交一次 500，不写入成功结果 |
| 同一保存操作，业务错误处理器将 Warning 转为 `ErrorException` | 第 9.8.6 节的处理器原样抛出 | 服务入口记录异常，不执行正常提交，不保证返回 500 |
| `POST /attachments`，缺少文件 | 上传校验提前返回 | 400，不创建目标文件 |
| `GET /attachments/{key}`，用上传结果替换占位符 | `Attachment::download()` → 文件提交 | 200，正文与上传文件一致。格式合法但文件不存在时返回 404 |
| `GET /export.csv` | 精确匹配 → `Order::export()` | 200，依次收到表头和两行 CSV，每行以 CRLF 结尾 |
| `POST /export.csv` | 方法不匹配 | 405，`Allow: GET`，与注册方法一致 |
| `GET /export` | 路由未命中 | 404，未开启路径格式化，且不回退到控制器 |
| `GET /products` | `Product::GETIndex()` | 200，`result.items` 为 `[]` |
| `POST /products`，正文 `{"id":7}` | `Product::POSTIndex()` | 201，`result.id` 为 7 |
| `DELETE /products` | 方法不匹配 | 405，本例为 `Allow: POST, GET`，按 FastRoute 返回顺序保序去重 |
| 可选的 `POST /payments` | `Payment::onRequest()` → `Payment::create()` | 成功时返回二进制密文，原请求 Body 未被替换 |

#### 9.8.8 Cookie 与消息审计

**手动构造请求。** 本节的请求和响应代码块可分别运行。首次取流前绑定正文。以下请求使用只读字符串流，导出全文时读取完整内容，仅导出头时保持当前游标。

```php
use EasySwoole\Http\Message\StringStream;
use EasySwoole\Http\Request;
use EasySwoole\Http\Utility;

$request = new Request();
$request->withMethod('POST')->withBody(new StringStream('payload'));
$body = $request->getBody();
$first = $body->read(3);                         // pay
$headers = Utility::toString($request, false);    // tell() 仍为 3
$full = Utility::toString($request);              // $headers . 'payload'
$rest = $body->getContents();                     // 空串
```

如需自定义 HTTP/1.1 响应短语，将下例的状态设置改为 `$response->withStatus(202, 'Queued')`，导出首行为 `HTTP/1.1 202 Queued`。提交绑定原生响应的同一消息时也传递该短语。

下面的缓冲响应可以脱离服务器构造。两次调用均成功时，`getHeader('Set-Cookie')` 依次返回下面两条字段值。示例使用虚构凭据。

```php
use EasySwoole\Http\Response;
use EasySwoole\Http\Utility;

$response = new Response();
$response->withStatus(200, 'OK');
$response->setCookie('sid', 'a b+c', secure: true, httponly: true, samesite: 'Lax');
$response->setCookie('uid', '42', path: '/shop');
$response->withHeader('Content-Type', 'text/plain');
$response->write('OK');

$headers = Utility::toString($response, withBody: false);
$full = Utility::toString($response); // $headers . 'OK'
```

```http
HTTP/1.1 200 OK
Server: EasySwoole
Set-Cookie: sid=a+b%2Bc; path=/; secure; HttpOnly; SameSite=Lax
Set-Cookie: uid=42; path=/shop
Content-Type: text/plain

OK
```

另建一个响应，沿用上面的导入。第一条指示浏览器删除站点根路径下的 sid，第二条保存字符 0。

```php
$response = new Response();
$response->setCookie('sid');
$response->setCookie('counter', '0');
$lines = $response->getHeader('Set-Cookie');
// sid=deleted; expires=Thu, 01-Jan-1970 00:00:01 GMT; Max-Age=0; path=/
// counter=0; path=/
```

如需在第 9.8.6 节的服务入口采集审计信息，在文件顶部导入 `EasySwoole\Http\Utility`，在 `try` 内已有的 `$accepted = $response->send();` 之后插入以下记录代码，不再调用提交方法。示例展示正常返回路径，日志系统自行决定脱敏、存储和异常处理。

```php
$serverParams = $request->getServerParams();
$audit = [
    'request' => Utility::toString($request, withBody: false),
    'requestUri' => $serverParams['request_uri'] ?? null,
    'queryString' => $serverParams['query_string'] ?? null,
    'response' => Utility::toString($response, withBody: false),
    'selectedFile' => $response->getSendFile(),
    'chunkEnabled' => $response->isChunk(),
    'commitResult' => $accepted,
];
```

- `requestUri` 与 `queryString` 原样记录扩展提供的值，缺失时为 `null`。日志系统自行选择是否记录并处理敏感参数，不用它们重建完整原始报文。
- 上传时仅导出首行和头。开启正文可能记录完整文件字节，也可能暴露临时路径。
- 选择 `/data/attachments/report.pdf` 后，`selectedFile` 保留该路径。若提交前设置 304，组件跳过原生 `sendfile()`，`commitResult` 表示空响应的提交结果。允许正文时若原生 `sendfile()` 返回 `false`，提交结果为 `false`，不会重发。
- 调用 `enableChunk()` 后即使未写出任何块，`chunkEnabled` 仍为 `true`，`selectedFile` 为 `null`。最终提交成功不能证明每块写入成功或客户端已收齐数据。

#### 9.8.9 报表入口与请求权限 · `app/HttpController/Report.php`

在第 9.8.1 节的 `Router::initialize()` 内注册报表路由。`/reports/helper` 仅用于验证误映射时的处理，实际业务无需公开辅助方法的路径。

```php
$routes->get('/reports', '/report/summary');
$routes->get('/reports/helper', '/report/formatTitle');
```

假设业务鉴权层在分发前根据当前用户的权限设置 `$request->withAttribute('canReadReports', $allowed)`，其中 `$allowed` 为布尔值。未设置时拒绝访问。报表类的公开方法 `formatTitle(string $period)` 需要必填参数，默认策略会自动排除它。默认 Action 集合仅包含 `summary()`。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;

final class Report extends Controller
{
    protected function onRequest(?string $action): ?bool
    {
        if ($this->request()->getAttribute('canReadReports') !== true) {
            $this->response()->withStatus(403);
            return false;
        }
        return true;
    }

    public function summary(): void
    {
        $this->writeJson(200, ['title' => $this->formatTitle('Monthly')]);
    }

    public function formatTitle(string $period): string
    {
        return $period . ' report';
    }
}
```

同一 Worker 从尚未使用过 Report 的状态开始，按顺序处理独立的 GET 请求。每次都创建新的 Report 实例并执行 `onRequest()` 和 `afterAction()`。

| 请求 | 当前请求的权限 | 预期结果 |
| --- | --- | --- |
| `/reports` | 未设置 | 403，尚未扫描 Action |
| `/reports` | true | 首次生成 `['summary' => true]`，200，`result.title` 为 `Monthly report` |
| `/reports` | false | 403，先前的授权不会传给本次请求 |
| `/reports/helper` | true | 复用集合，`formatTitle` 未命中，进入默认 `actionNotFound()` 返回 404 |
| `/reports` | true | 复用集合并执行 `summary()`，返回 200 |

#### 9.8.10 自定义有参调用 · `app/HttpController/Invoice.php`

在第 9.8.1 节的静态注册方法中加入以下路由。

```php
$routes->get('/invoices/{id:\d+}', '/invoice/detail');
```

该控制器只接受 `detail`。本例在自定义策略中显式调用一次 `onRequest()`，拒绝时立即返回，避免绕过继承或自定义的鉴权规则。鉴权通过后从当前 Request 读取路径参数，直接调用有参方法。示例假设鉴权层按本次请求设置了布尔属性 `canReadInvoices`。基类仍负责异常处理和收尾。

```php
<?php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;

final class Invoice extends Controller
{
    protected function __executeAction(?string $action): void
    {
        if ($this->onRequest($action) === false) {
            return;
        }
        $id = $this->request()->getRouteParam('id');
        if ($action !== 'detail' || $id === null) {
            $this->actionNotFound($action);
            return;
        }
        $this->detail($id);
    }

    protected function onRequest(?string $action): ?bool
    {
        if ($this->request()->getAttribute('canReadInvoices') !== true) {
            $this->response()->withStatus(403);
            return false;
        }
        return true;
    }

    public function detail(string $id): void
    {
        $this->writeJson(200, ['id' => $id]);
    }
}
```

| 场景 | 预期结果 |
| --- | --- |
| 有权限，`GET /invoices/0?id=9` | 执行 `detail('0')`，返回 200，`result.id` 为字符串 `"0"` |
| 无权限，`GET /invoices/42` | 返回 403，跳过 `detail()`，仍执行一次 `afterAction()` |
| 有权限，其他映射指向未开放的方法 | 进入 `actionNotFound()`，默认 404 |
| `detail()` 抛出异常 | 交给 `onException()`，默认重新抛出，离开控制器前执行一次 `afterAction()` |
| `detail()` 与 `afterAction()` 先后抛出 A 和 B | 基类分别调用 `onException()`，默认向外传播 B，A 保留在异常链中 |

以上路径都不调用 `parent::__executeAction()`。Dispatcher 仅做临时反射检查，Invoice 不触发默认 `ActionCache` 或 `ReflectionCache` 写入。前置处理拒绝、参数缺失或 Action 抛错时，仍由基类负责一次收尾。

#### 9.8.11 放弃尚未提交的下载

订单报表原计划直接下载，业务决定改为返回异步任务编号。以下代码放在控制器方法中，假设 `$path` 是可读文件，`$jobId` 为已创建的任务编号或 `null`。实际业务能提前确定结果时，直接构造所需响应即可。

```php
$response = $this->response();
$response->withHeader('Content-Disposition', 'attachment; filename="orders.csv"');
$response->sendFile($path);

if ($jobId !== null && $response->reset()) {
    $this->writeJson(202, ['jobId' => $jobId], 'accepted');
}
```

`$jobId` 为 `null` 时保留下载。重置成功时，服务入口调用一次 `send()`，只发送 202 和 JSON，不带原下载头。若先前已经逻辑结束，重置被拒绝，原文件仍待提交。只有允许保留原响应时才能采用这种处理方式。
