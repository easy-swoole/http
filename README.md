# EasySwoole HTTP 4.x

运行环境为 PHP 8.2+ 和 Swoole 6.2.0+。安装依赖后运行 `vendor/bin/phpunit`。完整的迁移清单和示例见 [4.x RFC](rfc.md)。

## 从 3.x 迁移路由

将控制器返回路径的 Forward 逻辑改为显式路由映射。例如原来的 Action 返回 `'/order/index'`，现在直接注册别名。每个请求只分发一次，控制器的返回值会被忽略。

```php
namespace App\HttpController;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        $config->setGlobalMode(true);
        $routes->get('/orders', '/order/index');
        $routes->get('/orders/{id:\d+}', '/order/detail');
    }
}
```

在服务入口创建一次分发器，在每次请求内创建独立的消息对象。以下示例假定已初始化 `$server` 和 Composer 自动加载。

```php
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

$dispatcher = new Dispatcher(new DispatcherConfig(namespacePrefix: 'App\\HttpController'));
$server->on('request', static function ($incoming, $outgoing) use ($dispatcher): void {
    $request = new Request($incoming);
    $response = new Response($outgoing);
    $dispatcher->dispatch($request, $response);
    if (!$response->__response()) {
        error_log('HTTP response commit failed');
    }
});
```

- Router 在首次分发时同步注册。注册期间禁止协程切换和重入，完成后配置只读。需要随 Worker reload 生效的业务类在 Worker 中加载。
- `globalMode` 默认关闭，未命中时会尝试默认控制器。示例开启后只允许已注册的路由。方法不匹配默认返回 405 和 Allow。
- `pathInfoMode` 默认关闭，路由匹配保留扩展名。控制器定位始终去掉最后一个扩展名。原始 URI 保持不变，路径参数通过 `$this->request()->getRouteParam('id')` 读取。
- FastRoute 可能将 HEAD 匹配到 GET。业务应在执行副作用前处理 HEAD，只设置元数据。

## 大文件上传

Swoole Server 的 `http_parse_files` 设为 `false` 或 `true` 时，组件提供相同的上传文件访问方式。单文件字段返回 `UploadFile`，多文件和嵌套字段返回数组。

```php
$avatar = $request->getUploadedFile('avatar');
$docs = $request->getUploadedFile('docs'); // docs[]
$contract = $request->getUploadedFile('orders')[1]['contract'] ?? null;

if ($avatar instanceof \EasySwoole\Http\Message\UploadFile && $avatar->getError() === UPLOAD_ERR_OK) {
    $avatar->moveTo('/data/avatars/' . bin2hex(random_bytes(16)));
}
```

未选择文件的条目会被跳过，所有层级保留原键和空分组。零字节文件和其他上传错误会保留。如需连续下标，在对应列表上使用 `array_values()`。

`getUploadedFiles()` 只转换元数据。首次调用 `getStream()` 或保存时才打开源文件。保存前可读取文件头，请保持流有效。目标须位于已创建的本地目录，业务负责同名覆盖和并发协调。组件分块复制到同目录中间文件，关闭后原子替换目标。需要指定权限时，在保存成功后自行设置并检查结果。

成功后同一对象不能再次移动或取流，先前取得的读取流也会关闭。原生临时文件由 Swoole 在释放原生请求时清理。手动构造的源文件由调用方清理。异步任务应使用持久化路径。

## 正文与响应

- 具体 Request 首次 `getBody()` 时加载只读字符串流。也可以在首次访问前通过 `withBody()` 绑定自定义流。绑定后不能换流。解密结果可以存入请求属性。
- 消息释放时不会主动关闭外部仍持有的流。流游标由使用方管理，避免在请求和响应之间复用同一个流。
- `write()` 只写字符串。普通缓冲、`enableChunk()` 和 `sendFile()` 互斥。先设置状态和 Header，再发送首块。文件只能选择一次。`end()` 表示业务结束，服务入口只调用一次 `__response()`。
- 使用 `Utility::toString($request, withBody: false)` 导出首行和头。默认包含正文，上传时可能加载完整 multipart 数据。导出反映当前消息，文件路径、分块模式和提交结果需独立记录。日志系统负责脱敏。
