<?php

namespace Illuminate\Routing;

use Illuminate\Container\Util;
use Illuminate\Support\Arr;
use Illuminate\Support\Reflector;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use stdClass;

use function count;
use function is_null;
use function is_object;
use function is_string;

trait ResolvesRouteDependencies
{
    /**
     * Resolve the object method's type-hinted dependencies.
     *
     * @param  object  $instance
     * @param  string  $method
     * @return array
     */
    protected function resolveClassMethodDependencies(array $parameters, $instance, $method)
    {
        if (static::class === ControllerDispatcher::class && is_object($instance) && is_string($method)) {
            if (RouteSignatureParameters::hasEmptyControllerSignature($instance::class, $method)) {
                return $parameters;
            }

            if (($plan = $this->controllerParameterPlan($instance, $method)) !== null) {
                return $this->resolvePlannedDependencies($parameters, $plan);
            }
        }

        if (! method_exists($instance, $method)) {
            return $parameters;
        }

        return $this->resolveMethodDependencies(
            $parameters, new ReflectionMethod($instance, $method)
        );
    }

    /**
     * Get the reflected parameter details of a controller method, which never change between calls.
     *
     * @return list<array{\ReflectionParameter, \ReflectionAttribute|null, string|null, bool, array}>|null
     */
    private function controllerParameterPlan(object $instance, string $method): ?array
    {
        static $plans = [];

        $key = $instance::class.'@'.$method;

        if (isset($plans[$key])) {
            return $plans[$key];
        }

        if (count($plans) >= 256 || ! method_exists($instance, $method)) {
            return null;
        }

        $plan = [];

        foreach ((new ReflectionMethod($instance, $method))->getParameters() as $parameter) {
            $plan[] = [
                $parameter,
                Util::getContextualAttributeFromDependency($parameter),
                Reflector::getParameterClassName($parameter),
                $parameter->isDefaultValueAvailable(),
                $parameter->getAttributes(),
            ];
        }

        return $plans[$key] = $plan;
    }

    /**
     * Resolve a controller method's dependencies from its cached parameter details.
     *
     * This mirrors resolveMethodDependencies() and transformDependency() step for step.
     *
     * @param  list<array{\ReflectionParameter, \ReflectionAttribute|null, string|null, bool, array}>  $plan
     */
    private function resolvePlannedDependencies(array $parameters, array $plan): array
    {
        static $enums = [];

        $instanceCount = 0;

        $values = array_values($parameters);

        $skippableValue = new stdClass;

        foreach ($plan as $key => [$parameter, $attribute, $className, $hasDefault, $attributes]) {
            if ($attribute) {
                $instance = $this->container->resolveFromAttribute($attribute, $parameter);
            } elseif ($className && ! $this->alreadyInParameters($className, $parameters)) {
                // Default values are read on every call, as they may construct new objects...
                $isEnum = $enums[$className] ??= (new ReflectionClass($className))->isEnum();

                $instance = $hasDefault
                    ? ($isEnum ? $parameter->getDefaultValue() : null)
                    : $this->container->make($className);
            } else {
                $instance = $skippableValue;
            }

            if ($instance !== $skippableValue) {
                $instanceCount++;

                $this->spliceIntoParameters($parameters, $key, $instance);
            } elseif (! isset($values[$key - $instanceCount]) && $hasDefault) {
                $this->spliceIntoParameters($parameters, $key, $parameter->getDefaultValue());
            }

            $this->container->fireAfterResolvingAttributeCallbacks($attributes, $instance);
        }

        return $parameters;
    }

    /**
     * Resolve the given method's type-hinted dependencies.
     *
     * @return array
     */
    public function resolveMethodDependencies(array $parameters, ReflectionFunctionAbstract $reflector)
    {
        $instanceCount = 0;

        $values = array_values($parameters);

        $skippableValue = new stdClass;

        foreach ($reflector->getParameters() as $key => $parameter) {
            $instance = $this->transformDependency($parameter, $parameters, $skippableValue);

            if ($instance !== $skippableValue) {
                $instanceCount++;

                $this->spliceIntoParameters($parameters, $key, $instance);
            } elseif (! isset($values[$key - $instanceCount]) &&
                      $parameter->isDefaultValueAvailable()) {
                $this->spliceIntoParameters($parameters, $key, $parameter->getDefaultValue());
            }

            $this->container->fireAfterResolvingAttributeCallbacks($parameter->getAttributes(), $instance);
        }

        return $parameters;
    }

    /**
     * Attempt to transform the given parameter into a class instance.
     *
     * @param  array  $parameters
     * @param  object  $skippableValue
     * @return mixed
     */
    protected function transformDependency(ReflectionParameter $parameter, $parameters, $skippableValue)
    {
        if ($attribute = Util::getContextualAttributeFromDependency($parameter)) {
            return $this->container->resolveFromAttribute($attribute, $parameter);
        }

        $className = Reflector::getParameterClassName($parameter);

        // If the parameter has a type-hinted class, we will check to see if it is already in
        // the list of parameters. If it is we will just skip it as it is probably a model
        // binding and we do not want to mess with those; otherwise, we resolve it here.
        if ($className && ! $this->alreadyInParameters($className, $parameters)) {
            $isEnum = (new ReflectionClass($className))->isEnum();

            return $parameter->isDefaultValueAvailable()
                ? ($isEnum ? $parameter->getDefaultValue() : null)
                : $this->container->make($className);
        }

        return $skippableValue;
    }

    /**
     * Determine if an object of the given class is in a list of parameters.
     *
     * @param  string  $class
     * @return bool
     */
    protected function alreadyInParameters($class, array $parameters)
    {
        return ! is_null(Arr::first($parameters, fn ($value): bool => $value instanceof $class));
    }

    /**
     * Splice the given value into the parameter list.
     *
     * @param  string  $offset
     * @param  mixed  $value
     * @return void
     */
    protected function spliceIntoParameters(array &$parameters, $offset, $value)
    {
        array_splice(
            $parameters, $offset, 0, [$value]
        );
    }
}
