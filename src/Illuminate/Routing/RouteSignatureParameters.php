<?php

namespace Illuminate\Routing;

use Illuminate\Support\Reflector;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionMethod;

use function count;
use function is_array;
use function is_string;

class RouteSignatureParameters
{
    /**
     * Verified controller methods that have no declared parameters.
     *
     * @var array<string, true>
     */
    private static array $emptyControllerSignatures = [];

    /**
     * Filtered signature parameters of controller methods, keyed by condition and action.
     *
     * @var array<string, array<int, \ReflectionParameter>>
     */
    private static array $controllerSignatures = [];

    /**
     * Extract the route action's signature parameters.
     *
     * @param  array  $conditions
     * @return array
     */
    public static function fromAction(array $action, $conditions = [])
    {
        // Controller method signatures never change, so the filtered parameters are kept per condition...
        if (static::class === self::class && is_string($uses = $action['uses'] ?? null) && is_array($conditions) &&
            array_diff_key($conditions, ['subClass' => true, 'backedEnum' => true]) === [] &&
            (empty($conditions['subClass']) || is_string($conditions['subClass'])) &&
            ! RouteAction::containsSerializedClosure($action)) {
            $key = match (true) {
                ! empty($conditions['subClass']) => 's:'.$conditions['subClass'],
                ! empty($conditions['backedEnum']) => 'e:',
                default => 'a:',
            }.$uses;

            if (isset(self::$controllerSignatures[$key])) {
                return self::$controllerSignatures[$key];
            }

            $parameters = self::fromActionUncached($action, $conditions);

            if (count(self::$controllerSignatures) < 512) {
                self::$controllerSignatures[$key] = $parameters;
            }

            return $parameters;
        }

        return self::fromActionUncached($action, $conditions);
    }

    /**
     * Extract the route action's signature parameters without consulting the cache.
     *
     * @param  array  $conditions
     * @return array
     */
    private static function fromActionUncached(array $action, $conditions = [])
    {
        $callback = RouteAction::containsSerializedClosure($action)
            ? unserialize($action['uses'], ['allowed_classes' => [
                \Laravel\SerializableClosure\SerializableClosure::class,
                \Laravel\SerializableClosure\UnsignedSerializableClosure::class,
                \Laravel\SerializableClosure\Serializers\Native::class,
                \Laravel\SerializableClosure\Serializers\Signed::class,
                \Laravel\SerializableClosure\Support\SelfReference::class,
            ]])->getClosure()
            : $action['uses'];

        $parameters = is_string($callback)
            ? static::fromClassMethodString($callback)
            : (new ReflectionFunction($callback))->getParameters();

        return match (true) {
            ! empty($conditions['subClass']) => array_filter($parameters, fn ($p) => Reflector::isParameterSubclassOf($p, $conditions['subClass'])),
            ! empty($conditions['backedEnum']) => array_filter($parameters, Reflector::isParameterBackedEnumWithStringBackingType(...)),
            default => $parameters,
        };
    }

    /**
     * Get the parameters for the given class / method by string.
     *
     * @param  string  $uses
     * @return array
     *
     * @throws \ReflectionException
     */
    protected static function fromClassMethodString($uses)
    {
        if (static::class === self::class && isset(self::$emptyControllerSignatures[$uses])) {
            return [];
        }

        [$class, $method] = Str::parseCallback($uses);

        if (! method_exists($class, $method) && Reflector::isCallable($class, $method)) {
            return [];
        }

        $parameters = (new ReflectionMethod($class, $method))->getParameters();

        if (static::class === self::class && $parameters === [] && count(self::$emptyControllerSignatures) < 256) {
            self::$emptyControllerSignatures[$uses] = true;
        }

        return $parameters;
    }

    /**
     * Determine if the given controller method is known to declare no parameters.
     *
     * @internal
     */
    public static function hasEmptyControllerSignature(string $class, string $method): bool
    {
        return isset(self::$emptyControllerSignatures[$class.'@'.$method]);
    }
}
