<?php

namespace EasySwoole\Http;

use EasySwoole\Http\AbstractInterface\Controller;

final class ActionCache
{
    /** @var array<class-string, array<string, true>> */
    private static array $cache = [];

    /** @return array<string, true> */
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
}
