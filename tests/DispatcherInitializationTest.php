<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\Http\Tests\Fixtures\Concurrent\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class DispatcherInitializationTest extends TestCase
{
    private const PREFIX = __NAMESPACE__ . '\\Fixtures\\Concurrent';
    private const DIR = __DIR__ . '/Fixtures/Concurrent';

    private static function dispatch(Dispatcher $dispatcher, string $path): string
    {
        $request = new Request();
        $request->getUri()->withPath($path);
        $dispatcher->dispatch($request, $response = new Response());
        return $response->getStatusCode() . ':' . (string) $response->getBody();
    }

    public function testFileMapUsesRelativeKeysAndPreservesClassNames(): void
    {
        foreach ([self::PREFIX, ''] as $namespace) {
            $dispatcher = new Dispatcher(new DispatcherConfig($namespace, controllerDir: self::DIR));
            $dispatcher->initialize();
            $map = (new \ReflectionProperty($dispatcher, 'controllerMap'))->getValue($dispatcher);
            $prefix = $namespace === '' ? '' : $namespace . '\\';
            $this->assertSame($prefix . 'Router', $map['router']);
            $this->assertSame($prefix . 'Team\\Index', $map['team\\index']);
            if ($namespace !== '') {
                $this->assertArrayNotHasKey(strtolower($prefix . 'Team\\Index'), $map);
            }
        }
    }

    public function testExplicitInitializationAndDispatchShareOneMapAndMatcher(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: self::DIR));
        $before = Router::$registrations;
        $dispatcher->initialize();
        $this->assertSame($before + 1, Router::$registrations);
        $dispatcher->initialize();
        $this->assertSame('200:team', self::dispatch($dispatcher, '/ready.html'));
        $this->assertSame('200:team', self::dispatch($dispatcher, '/TEAM/show'));
        $this->assertSame('404:', self::dispatch($dispatcher, '/team/SHOW'));
        $this->assertSame($before + 1, Router::$registrations);
    }

    public function testNoRouterStillUsesIndexAndNeverAutoloadsUnknownCandidates(): void
    {
        $prefix = self::PREFIX . '\\Team';
        $dispatcher = new Dispatcher(new DispatcherConfig($prefix, controllerDir: self::DIR . '/Team'));
        $dispatcher->initialize();
        $this->assertSame('200:team', self::dispatch($dispatcher, '/show'));

        $lookups = [];
        $spy = static function (string $class) use (&$lookups, $prefix): void {
            if (str_starts_with($class, $prefix . '\\')) {
                $lookups[] = $class;
            }
        };
        spl_autoload_register($spy, true, true);
        try {
            for ($i = 0; $i < 100; $i++) {
                $this->assertSame('404:', self::dispatch($dispatcher, "/missing$i/detail"));
            }
            $this->assertSame([], $lookups);
        } finally {
            spl_autoload_unregister($spy);
        }
    }

    public function testOmittedDirectoryUsesAutoloadForRoutesAndDefaultControllers(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX));
        $this->assertSame('200:team', self::dispatch($dispatcher, '/ready'));
        $this->assertSame('200:team', self::dispatch($dispatcher, '/team/show'));
        $this->assertSame('404:', self::dispatch($dispatcher, '/team/SHOW'));
        $this->assertSame('404:', self::dispatch($dispatcher, '/router'));

        $dispatcher = new Dispatcher(new DispatcherConfig(__NAMESPACE__ . '\\Fixtures\\Dispatch'));
        $dispatcher->initialize();
        $this->assertSame('200:42', self::dispatch($dispatcher, '/orders/42'));
        $this->assertSame('200:default', self::dispatch($dispatcher, '/orderReport/detail'));
        $this->assertSame('200:index', self::dispatch($dispatcher, '/index'));
        $this->assertSame('200:router-action', self::dispatch($dispatcher, '/router'));
    }

    public function testAutoloadUsesClassSegmentsInOrderWithoutChangingTheAction(): void
    {
        $prefix = __NAMESPACE__ . '\\Fixtures\\Missing';
        $dispatcher = new Dispatcher(new DispatcherConfig($prefix, maxDepth: 3));
        $dispatcher->initialize();
        $lookups = [];
        $spy = static function (string $class) use (&$lookups, $prefix): void {
            if (str_starts_with($class, $prefix . '\\')) {
                $lookups[] = $class;
            }
        };
        spl_autoload_register($spy, true, true);
        try {
            $this->assertSame('404:', self::dispatch($dispatcher, '/admin/userProfile/show'));
            $this->assertSame([
                $prefix . '\\Admin\\UserProfile\\Show',
                $prefix . '\\Admin\\UserProfile\\Show\\Index',
                $prefix . '\\Admin\\UserProfile',
                $prefix . '\\Admin\\UserProfile\\Index',
            ], $lookups);

            $lookups = [];
            $this->assertSame('404:', self::dispatch($dispatcher, '/bad-name/show'));
            $this->assertSame('404:', self::dispatch($dispatcher, '/a/b/c/d/e'));
            $this->assertSame([], $lookups);
            $this->assertSame('404:', self::dispatch($dispatcher, '/'));
            $this->assertSame([$prefix . '\\Index'], $lookups);
        } finally {
            spl_autoload_unregister($spy);
        }
    }

    public function testScanFailureDoesNotRegisterRouterAndCanRetry(): void
    {
        $dir = sys_get_temp_dir() . '/http-map-' . bin2hex(random_bytes(8));
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: $dir));
        $before = Router::$registrations;
        try {
            $dispatcher->initialize();
            $this->fail('A missing controller directory must fail initialization');
        } catch (\UnexpectedValueException) {
            $this->assertSame($before, Router::$registrations);
        }

        mkdir($dir);
        try {
            $dispatcher->initialize();
            $this->assertSame('404:', self::dispatch($dispatcher, '/ready'));
            $this->assertSame($before + 1, Router::$registrations);
        } finally {
            rmdir($dir);
        }
    }

    public function testOnlyANewDispatcherSeesFilesAddedAfterInitialization(): void
    {
        $this->assertTrue(class_exists(Fixtures\Concurrent\Team\Index::class));
        $dir = sys_get_temp_dir() . '/http-map-' . bin2hex(random_bytes(8));
        mkdir($dir);
        try {
            $config = new DispatcherConfig(self::PREFIX . '\\Team', controllerDir: $dir);
            $dispatcher = new Dispatcher($config);
            $dispatcher->initialize();

            // The fixture's real class is loaded by Composer, not by the file scanner.
            touch($dir . '/Index.php');
            $dispatcher->initialize();
            $this->assertSame('404:', self::dispatch($dispatcher, '/show'));
            $this->assertSame('200:team', self::dispatch(new Dispatcher(clone $config), '/show'));
        } finally {
            unlink($dir . '/Index.php');
            rmdir($dir);
        }
    }

    public function testEarlierCanceledOperationDoesNotInvalidateSuccessfulRegistration(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX));
        $before = Router::$registrations;
        $result = null;
        Coroutine\run(static function () use ($dispatcher, &$result): void {
            $unrelated = new Channel(1);
            $id = Coroutine::create(static function () use ($dispatcher, $unrelated, &$result): void {
                $unrelated->pop(2);
                $result = $unrelated->errCode;
                try {
                    $dispatcher->initialize();
                } catch (\Throwable $e) {
                    $result = $e->getMessage();
                }
            });
            Coroutine::cancel($id);
        });
        $this->assertSame(SWOOLE_CHANNEL_CANCELED, $result);
        $dispatcher->initialize();
        $this->assertSame($before + 1, Router::$registrations);
    }

    public function testRouterCanRejectCanceledRegistrationAndRetry(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX));
        $error = null;
        try {
            Coroutine\run(static function () use ($dispatcher, &$error): void {
                Router::$gate = new Channel(1);
                $id = Coroutine::create(static function () use ($dispatcher, &$error): void {
                    try {
                        $dispatcher->initialize();
                    } catch (\Throwable $e) {
                        $error = $e;
                    }
                });
                Coroutine::cancel($id);
            });
        } finally {
            Router::$gate = null;
        }
        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertSame('Registration failed', $error->getMessage());
        $before = Router::$registrations;
        $dispatcher->initialize();
        $this->assertSame($before + 1, Router::$registrations);
    }

    public static function concurrentCases(): iterable
    {
        yield 'automatic' => [false, false, false];
        yield 'automatic without a directory' => [false, false, false, ''];
        yield 'explicit and automatic' => [true, false, false];
        yield 'registration failure' => [false, true, false];
        yield 'canceled waiter' => [false, false, true];
    }

    #[DataProvider('concurrentCases')]
    public function testConcurrentInitialization(
        bool $explicit,
        bool $fail,
        bool $cancel,
        string $directory = self::DIR
    ): void {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: $directory));
        $before = Router::$registrations;
        $results = [];
        try {
            Coroutine\run(static function () use ($dispatcher, $explicit, $fail, $cancel, &$results): void {
                // Pause during registration before the dispatcher is ready.
                Router::$gate = new Channel(1);
                $ids = [];
                for ($i = 0; $i < 8; $i++) {
                    $ids[] = Coroutine::create(static function () use ($dispatcher, $explicit, $i, &$results): void {
                        try {
                            if ($explicit && $i === 0) {
                                $dispatcher->initialize();
                            }
                            $results[$i] = self::dispatch($dispatcher, '/ready.html');
                        } catch (\Throwable $e) {
                            $results[$i] = $e->getMessage();
                        }
                    });
                }
                if ($cancel) {
                    Coroutine::cancel($ids[1]);
                }
                Router::$gate->push($fail ? 'fail' : 'success');
            });
        } finally {
            Router::$gate = null;
        }

        $expected = array_fill(0, 8, $fail ? 'Dispatcher not initialized' : '200:team');
        if ($fail) {
            $expected[0] = 'Registration failed';
            $this->assertNull((new \ReflectionProperty($dispatcher, 'controllerMap'))->getValue($dispatcher));
        }
        if ($cancel) {
            $expected[1] = 'Dispatcher not initialized';
        }
        ksort($results);
        $this->assertSame($expected, $results);
        $this->assertSame($before + 1, Router::$registrations);
        $this->assertSame('200:team', self::dispatch($dispatcher, '/ready.html'));
        $this->assertSame($before + ($fail ? 2 : 1), Router::$registrations);
    }
}
