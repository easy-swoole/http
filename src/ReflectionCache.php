<?php

namespace EasySwoole\Http;

final class ReflectionCache
{
    /** @var array<class-string, \ReflectionClass> */
    private static array $classes = [];

    /** @param class-string $class Declaration name of an already loaded class. */
    public static function getClassReflection(string $class): \ReflectionClass
    {
        return self::$classes[$class] ??= new \ReflectionClass($class);
    }
}
