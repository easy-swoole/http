# EasySwoole HTTP

**用原生 Swoole 启动服务，用 EasySwoole HTTP 组织你的 API。**

EasySwoole HTTP 把路由、控制器和文件上传带到 `Swoole\Http\Server` 里。它可以独立使用，已有的服务也能直接接入。

比如一个订单服务，最初只有查询接口。后来加了发票上传和对账单下载，打开路由表，仍然能一眼看清每个请求由谁处理。

```php
$routes->get('/orders/{id:\d+}',          '/order/detail');
$routes->post('/orders/{id:\d+}/invoice', '/order/uploadInvoice');
$routes->get('/reports/{month}',          '/report/download');
```

比如客户端请求 `GET /orders/42`，组件会找到 `Order` 控制器，调用 `detail()`。在这个方法里，用 `$this->request()->getRouteParam('id')` 就能拿到订单号 `42`。

以后加接口，只要注册新路由、写好对应的方法，Swoole 的 `request` 回调可以保持原样。

已经有自己的路由？也可以[只用 Request 和 Response](#接入已有服务)。

[跑通第一个接口](#跑通第一个接口) · [请求如何到达控制器](#请求如何到达控制器) · [路由与优先级](#路由与优先级) · [接收订单发票](#接收订单发票) · [项目结构](#项目结构)

## 跑通第一个接口

准备好 **PHP CLI 8.2+**、**Swoole 6.2.0+** 和 **Composer**。下面的例子只需要一个 PHP 文件，不依赖 EasySwoole 主框架或数据库。

```bash
mkdir http-demo
cd http-demo
composer require "easyswoole/http:^4.0"
composer check-platform-reqs
```

<details>
<summary>Composer 提示缺少 PHP 扩展？</summary>

用 `php -v`、`php --ini` 和 `php --ri swoole` 检查命令行环境。确认 Composer 和启动服务的 PHP 使用同一套配置，并启用了 Swoole、DOM、libxml、SimpleXML 和 JSON。

</details>

在 `composer.json` 旁边新建 `server.php`。先实现上面的订单查询，再加一个方便确认服务是否在线的 `/health`。这两个接口正好展示了两种写法，订单查询交给控制器，健康检查用一个回调就够了。

```php
<?php

use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use FastRoute\RouteCollector;
use Swoole\Http\Server;

require __DIR__ . '/vendor/autoload.php';

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $routes->get('/orders/{id:\d+}', '/order/detail');

        $routes->get('/health', static function (Request $request, Response $response): void {
            $response->withStatus(204);
        });
    }
}

final class Order extends Controller
{
    public function detail(): void
    {
        $id = $this->request()->getRouteParam('id');
        $orders = ['42' => 'shipped', '43' => 'paid'];

        if (!isset($orders[$id])) {
            $this->writeJson(404, null, 'Order not found');
            return;
        }

        $this->writeJson(200, ['id' => $id, 'status' => $orders[$id]]);
    }
}

$dispatcher = new Dispatcher(new DispatcherConfig(globalMode: true));

$server = new Server('127.0.0.1', 9501);
$server->on('request', static function ($incoming, $outgoing) use ($dispatcher): void {
    $request = new Request($incoming);
    $response = new Response($outgoing);

    $dispatcher->dispatch($request, $response);
    if (!$response->send()) {
        error_log('HTTP response commit failed');
    }
});
$server->start();
```

运行 `php server.php`，在另一个终端查一笔订单。

```bash
curl http://127.0.0.1:9501/orders/42
```

```json
{"code":200,"result":{"id":"42","status":"shipped"},"msg":null}
```

试着把 `42` 换成 `43`，就能看到另一笔已付款的订单。再试下面几个请求，用 `curl -i` 同时看状态码和响应头。

| 请求 | 你会看到 | 发生了什么 |
| --- | --- | --- |
| `GET /health` | 204，无正文 | 回调直接处理，连控制器都不用创建 |
| `GET /orders/99` | 404，JSON 中有 `Order not found` | 路由匹配成功，控制器查不到订单 |
| `GET /orders/abc` | 404，空正文 | `\d+` 只匹配数字，请求没有进入控制器 |
| `POST /orders/42` | 405，`Allow: GET` | 地址正确，HTTP 方法不匹配 |
| `GET /order/detail` | 404 | 示例用 `globalMode: true` 只开放已注册的地址 |

留意两种 404。给客户端返回“订单不存在”的是 `detail()`，所以排查时可以从订单数据入手。收到空的 404，则先检查 URL 和路由规则。

## 请求如何到达控制器

如果客户端发来 `GET /orders/42?id=99`，查的是 42 号订单，还是 99 号订单？

```mermaid
flowchart TD
    A["GET /orders/42?id=99"] --> B["Swoole 触发 request 回调"]
    B --> C["Dispatcher 匹配 GET /orders/42"]
    C --> D["内部路径 /order/detail"]
    C --> E["Request 保存路径参数 42 和查询参数 99"]
    D --> F["调用 Order 的 detail()"]
    E --> F
    F --> G["writeJson() 写入状态码、响应头和正文"]
    G --> H["入口调用 send()，由 Swoole 发送"]
```

答案仍是 **42**。订单号来自路径。查询串即使也传了 `id`，两者也不会互相覆盖。

```php
// GET /orders/42?id=99&include=tracking
$request = $this->request();

$request->getRouteParam('id');      // "42"
$request->getQueryParam('id');      // "99"
$request->getQueryParam('include'); // "tracking"
$request->getUri()->getPath();      // "/orders/42"
```

这里的 `/order/detail` 只用来找 PHP 方法，原始 URI 会保留。假如以后要给新版客户端开放 `/v2/orders/42`，在 `Router::initialize()` 里再加一条规则就可以复用原来的查询逻辑。

```php
$routes->get('/v2/orders/{id:\d+}', '/order/detail');
```

改完示例后，在运行服务的终端按 `Ctrl+C`，再执行 `php server.php`。两个地址现在都可以查询同一笔订单。

## 接入已有服务

如果你的服务已经有一套路由，可以只用消息对象。在现有 `request` 回调里，用原生请求与响应各创建一个对象就能开始。下面的例子也可以单独运行。

```php
<?php

use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use Swoole\Http\Server;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('127.0.0.1', 9502);
$server->on('request', static function ($incoming, $outgoing): void {
    $request = new Request($incoming);
    $response = new Response($outgoing);

    $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    $response->write("You requested " . $request->getUri()->getPath() . "\n");
    $response->send();
});
$server->start();
```

保存为 `minimal.php`，运行 `php minimal.php`。访问 `http://127.0.0.1:9502/hello` 会看到 `You requested /hello`。

两个例子里，**每个请求都创建独立的 Request 和 Response，由服务入口统一提交响应**。普通 `write()` 先把内容写入缓冲。业务处理完成后，入口调用一次 `send()` 提交，不要再对原生响应调用 `end()`。

## 路由与优先级

### 哪些地址可以访问

订单示例把对外地址写在 Router 里。对于只供内部使用的小工具，你也可以按目录和方法名直接访问控制器。这里有两个独立的选择。

- **是否允许直接访问控制器？** `globalMode` 默认为 `false`，路由未命中时会按请求路径找控制器。设为 `true`，就可以像订单示例一样，只开放注册的路由。
- **是否希望带后缀的地址也能匹配？** `pathInfoMode` 默认为 `false`，匹配时保留后缀。设为 `true`，`/orders/42.html` 也能匹配 `/orders/{id:\d+}`。

把 `server.php` 中创建分发器的那行改成下面这样，重启后试试 `curl http://127.0.0.1:9501/orders/42.html`。

```php
$dispatcher = new Dispatcher(new DispatcherConfig(globalMode: true, pathInfoMode: true));
```

| 请求 | 原订单示例 | 只开启 `pathInfoMode` | 只关闭 `globalMode` |
| --- | --- | --- | --- |
| `GET /orders/42` | 订单 42 | 订单 42 | 订单 42 |
| `GET /orders/42.html` | 404 | 订单 42 | 404 |
| `GET /orders/42/index.php` | 404 | 订单 42 | 404 |
| `GET /order/detail.php` | 路由 404 | 路由 404 | 执行 `detail()`，没有路径参数，返回订单不存在 |
| `POST /orders/42` | 405 | 405 | 405 |

只要路径匹配但方法不对，分发器就会走 405 处理流程，关闭 `globalMode` 也不会绕过去。

### 同时有几条规则，谁先匹配

FastRoute 先查当前 HTTP 方法的固定路径，再查变量路径。比如要做一个“最新订单”接口，可以把 `/orders/latest` 写在 `/orders/{id:\d+}` 前面。给变量加上数字约束，`latest` 就不会被当成订单号。先注册宽泛的 `/orders/{id}` 再添加同方法的 `/orders/latest`，可能在注册时产生冲突。

```mermaid
flowchart TD
    A["按 HTTP 方法和路径查路由"] --> B{"匹配结果"}
    B -->|命中| C{"目标"}
    C -->|控制器路径| D["查找控制器"]
    C -->|回调| E["执行回调"]
    B -->|方法不匹配| F["默认 405，附带 Allow"]
    B -->|未命中| G{"globalMode"}
    G -->|开启| H["默认 404"]
    G -->|关闭| D
    E -->|返回非空字符串| D
    E -->|其他返回值| I["交回服务入口提交响应"]
    D --> J["执行控制器方法或返回 404"]
    J --> I
    H --> I
    F --> I
```

图中展示了普通 URL 在默认回调下的处理流程。下面几个例子解释了怎样自定义错误响应，以及路由命中后如何确定具体执行哪个方法。

<details>
<summary>自定义 404、405 和 HEAD 请求</summary>

如果移动端需要用 JSON 区分“地址不存在”和“订单不存在”，可以统一路由错误的返回格式。把这段代码放进 `Router::initialize()`，再访问 `/orders/abc`，就能看到一条 JSON 错误消息。

```php
$config->setRouterNotFoundCallBack(static function (Request $request, Response $response): void {
    $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    $response->write('{"code":404,"msg":"Route not found"}');
});
```

| 情况 | 处理顺序 |
| --- | --- |
| 路径未命中，或没有 Router | 先调用 `setRouterNotFoundCallBack()` 注册的回调。没配置时才看 `globalMode`。`OPTIONS *` 不回退控制器 |
| 方法不匹配 | 优先调用 `setMethodNotAllowCallBack()` 注册的回调，接收 `($request, $response, $allowed)`。未配置时自动设置 405 和 `Allow` |
| HEAD | 先找 HEAD 路由，再尝试 GET。请求方法仍为 HEAD，GET 的业务逻辑也可能执行。若只需要元数据，可用 `$routes->head()` 单独注册，业务负责避免写正文 |
| 方法通配符 `*` | 当前方法及适用的 HEAD 回退都没命中时才尝试，优先于 405 和 404 |

路由处理回调、未命中回调和方法不允许回调都可以返回一个非空字符串，把请求交给对应的控制器。已经自行写好响应时，直接 `return;` 即可。控制器方法的返回值不会触发再次分发。已命中路由但找不到控制器时直接返回 404，不再调用路由未命中回调。

</details>

<details>
<summary>为什么新增一个类，会改变已有接口调用的方法？</summary>

以示例里的内部目标 `/order/detail` 为例。分发器先把整条路径当作控制器名，找不到才把末段当作方法名。下表按尝试顺序排列，省略业务命名空间。

| 顺序 | 控制器文件 | 调用的方法 |
| --- | --- | --- |
| 1 | `Order/Detail.php` | `index()` |
| 2 | `Order/Detail/Index.php` | `index()` |
| 3 | `Order.php` | `detail()` |
| 4 | `Order/Index.php` | `detail()` |

现在的例子命中第 3 项。如果后来增加了 `Order\Detail` 控制器，原来的 URL 就会优先进入第 1 项。

普通类、抽象类和不能实例化的类会被跳过。选定第一个可实例化的 `Controller` 子类后，缺失方法由该控制器处理，默认 404。构造失败会抛出异常，也不会接着试下一项。

控制器路径始终做一次格式化，与外部路由匹配的开关独立。末段去掉最后一个扩展名，文件名恰好为小写 `index` 时取上级路径，点开头的末段保持原样。

| 输入 | 控制器查找入口 |
| --- | --- |
| `/`、`/index.php` | 根控制器 `Index` 的 `index()` |
| `/order/index` | `/order`，先找 `Order`，再找 `Order\Index` |
| `/order/index/index` | `/order/index`，优先找 `Order\Index` |
| `/order/detail.html`、`/order/detail.php` | 都从 `/order/detail` 开始 |
| `/order/detail/42` | 不会把末段自动传给 `detail()`，请用路由变量提取订单号 |

`maxDepth` 默认是 5，只计用作类路径的段数，不计 Action 或自动补的 Index。设为 0 时只查根控制器。

</details>

<details>
<summary>哪些方法能够作为 Action？怎么统一做鉴权和收尾？</summary>

普通控制器默认按方法原名查找可公开访问的业务方法。方法需要是 public、非 static、没有必填参数，且不能以 `__` 开头或使用框架基类保留的方法名。`detail` 和 `Detail` 是两个不同的查找名称。辅助方法建议设为 `protected` 或 `private`。

- `onRequest($action)` 在 Action 执行前调用。可在这里检查权限、写入拒绝响应并返回 `false`。直接处理响应的路由回调不会运行控制器钩子。
- `actionNotFound($action)` 处理不存在的 Action，默认设置 404。
- `afterAction($action)` 负责收尾，即使前置检查拒绝或 Action 抛出异常也会运行。执行和收尾异常分别交给 `onException()`，默认向外抛出。
- 如果希望同一路径按 HTTP 方法区分操作，可继承 `EasySwoole\Http\AbstractInterface\REST`。内部目标 `/order/detail` 会分别查找 `GETDetail()`、`POSTDetail()` 等方法。记得同时放行对应的路由方法。

</details>

## 接收订单发票

用户给 42 号订单上传了一张发票。Swoole 已经把文件放进临时目录，你可以直接把它保存到订单系统里。`getUploadedFile()` 只读取元数据，不会把整个请求正文再读进 PHP 字符串。

在项目根目录执行 `mkdir -p invoices`。回到单文件示例，在 `Router::initialize()` 里加一条路由。

```php
$routes->post('/orders/{id:\d+}/invoice', '/order/uploadInvoice');
```

再把这个方法放进 `Order` 类。文件名由服务生成，避免不同订单上传的同名文件互相覆盖。

```php
public function uploadInvoice(): void
{
    $request = $this->request();
    $file = $request->getUploadedFile('invoice');
    if (!$file instanceof \EasySwoole\Http\Message\UploadFile || $file->getError() !== UPLOAD_ERR_OK) {
        $this->writeJson(400, null, 'Invoice required');
        return;
    }

    $key = bin2hex(random_bytes(16));
    $file->moveTo(__DIR__ . '/invoices/' . $key);
    $this->writeJson(201, ['orderId' => $request->getRouteParam('id'), 'file' => $key]);
}
```

重启后，在项目根目录用一个小文件试传。

```bash
echo 'Invoice for order 42' > invoice.txt
curl -F 'invoice=@invoice.txt' http://127.0.0.1:9501/orders/42/invoice
```

响应里的 `file` 就是 `invoices/` 下的新文件名。示例只演示存储。实际业务还需要检查订单归属、文件类型和大小，并把文件名关联到订单。

<details>
<summary>多文件、临时文件和大请求的内存占用</summary>

- 两种 `http_parse_files` 配置使用同一套接口。`docs[]` 对应 `getUploadedFile('docs')` 返回的数组，`orders[1][contract]` 对应 `getUploadedFile('orders')[1]['contract']`。未选择的文件会跳过，其余项保留原键。
- 首次 `getStream()` 或保存时才打开源文件。`moveTo()` 从头分块复制到目标目录的中间文件，再原子替换目标。成功后读取流关闭，同一对象不能重复移动。目标目录、权限和同名覆盖由应用管理。
- 原生临时文件由 Swoole 清理。需要后台处理时先保存，再把持久化路径交给任务。组件检测到的文件操作失败抛 `EasySwoole\Http\Exception\FileException`，错误处理器主动抛出的异常原样传播。
- `(string) $request->getBody()` 会读取正文。记录上传请求时，可用 `EasySwoole\Http\Utility::toString($request, withBody: false)` 只导出首行和头，日志系统负责脱敏。

</details>

## 项目结构

接口多起来以后，通常最先想拆出去的是路由表。可以保留原来的 URL 和业务方法，只把单文件示例里的两个类移到各自的文件。

```text
http-demo/
├── server.php
├── composer.json
└── app/HttpController/
    ├── Router.php
    └── Order.php
```

<details>
<summary>怎样把 Router 和 Order 移到独立文件？</summary>

在 `composer.json` 中加入 `autoload` 配置，保留已有的 `require`。执行 `mkdir -p app/HttpController` 和 `composer dump-autoload`。

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "app/"
        }
    }
}
```

**Router.php** 使用以下文件头，后面接上整个 `final class Router ...` 定义。

```php
<?php

namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use FastRoute\RouteCollector;
```

**Order.php** 使用以下文件头，后面接上整个 `final class Order ...` 定义。如果添加了发票上传方法，把其中的 `__DIR__` 改成 `dirname(__DIR__, 2)`，继续使用项目根目录的 `invoices/`。

```php
<?php

namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\Controller;
```

**server.php** 删除已经移走的两个类定义，保留自动加载和服务器代码。把创建分发器的那一行换成下面这段，再重启服务。

```php
$dispatcher = new Dispatcher(new DispatcherConfig(
    namespacePrefix: 'App\\HttpController',
    controllerDir: __DIR__ . '/app/HttpController',
    globalMode: true,
));
```

重新访问 `/orders/42`，应该得到和拆分前一样的结果。Dispatcher 会在指定的命名空间下查找 `Router` 并调用它的 `initialize()`。

</details>

<details>
<summary>什么时候需要配置 controllerDir？</summary>

两种方式都使用 Composer 加载业务类，区别在于如何确定要加载的类名。

| 配置 | 如何查找控制器 |
| --- | --- |
| 省略 `controllerDir` | 按路径逐段转换首字母，直接交给自动加载器。例如 `/userProfile/detail` 对应 `UserProfile`，要保留中间的 `P` |
| 指定 `controllerDir` | 初始化时扫描目录建立文件索引 FileMap，控制器类名忽略 ASCII 大小写，只加载索引命中的候选类 |

如果允许任意路径回退到控制器，Composer 可能积累未命中的类名，配置目录可限制查找范围。目录内只放符合 PSR-4 的类文件。空目录表示没有候选控制器，目录不存在则初始化失败。

</details>

<details>
<summary>每个请求都会扫描目录、注册路由吗？</summary>

同一个 Worker 复用 Dispatcher。首次 `dispatch()` 时自动初始化，并发进入的请求等待本轮完成。路由规则、可选的文件索引和按类生成的 Action 列表可以复用。每个请求的参数、控制器实例和响应内容都独立。

如果想把初始化放到 Worker 启动时，在 `$server->start()` 前加上这段代码。

```php
$server->on('workerStart', static function (Server $server, int $workerId) use ($dispatcher): void {
    if (!$server->taskworker) {
        $dispatcher->initialize();
    }
});
```

在初始化前设置好命名空间和目录，注册期间不要重入同一个分发器。初始化成功后配置只读，闭包里不要长期保存请求对象。要让路由更新随 Worker reload 生效，使用分文件的项目结构，并让 Worker 加载业务类。单文件示例直接重启服务即可。

</details>

## 写业务时常用的接口

在控制器里，`$request` 和 `$response` 分别来自 `$this->request()` 和 `$this->response()`。消息对象可以直接修改，`with...()` 会返回当前对象。

| 要做的事 | 写法 |
| --- | --- |
| 读取路径中的订单号 | `$request->getRouteParam('id')` |
| 读取查询参数、表单字段 | `$request->getQueryParam('page')`、`$request->getParsedBody('sku')` |
| 合并表单与查询参数 | `$request->getRequestParam('sku')`，表单优先，不含路径参数 |
| 读取 JSON 请求体 | `$this->json()['sku'] ?? null` |
| 在同一请求内传递业务数据 | `$request->withAttribute('userId', 7)`、`$request->getAttribute('userId')` |
| 读取请求头、Cookie | `$request->getHeaderLine('Content-Type')`、`$request->getCookieParams('sid')` |
| 输出 JSON | `$this->writeJson(200, $data)`，响应包含 `code`、`result`、`msg` |
| 输出文本 | `$response->withHeader('Content-Type', 'text/plain')->write('OK')` |
| 分块发送 | 先设置响应头，调用 `$response->enableChunk()`，再多次调用 `$response->write($chunk)` |
| 下载文件 | `$response->sendFile($absolutePath)`，由入口提交时发送 |
| 放弃待提交的响应 | `$response->reset()` 成功后可重新设置状态、响应头和正文 |
| 提交响应 | 由服务入口调用一次 `$response->send()`，返回值只反映这次提交 |

普通缓冲、分块和文件下载三选一。分块模式下，第一次非空写入就会发出响应头。`$response->end()` 只标记业务结束，退出当前方法要用 `return`。`send()` 成功返回 `true`，重复提交、移交后提交或原生调用返回失败时返回 `false`。提交失败时记录错误，不重复发送。

如果要放弃已选的下载文件，先检查 `$response->reset()` 的返回值。成功后恢复 `200 OK` 和默认 `Server: EasySwoole`，原来的正文、文件选择和所有业务响应头（含 Cookie）都会清除。调用 `end()`、分块已开始、已提交或已移交后，重置返回 `false`，原响应保持不变。

路由和控制器抛出的异常默认向外传递。需要统一处理时，在 `DispatcherConfig` 上用 `setHttpExceptionHandler()` 注册接收 `($throwable, $request, $response)` 的回调。初始化失败由服务入口处理。

更多示例和异常处理约定见 [4.x RFC](rfc.md)。参与组件开发时，在仓库根目录执行 `composer install` 和 `vendor/bin/phpunit`。
