<?php

namespace Illuminate\Support\Traits;

use Exception;
use ReflectionClass;

use function array_key_exists;
use function count;
use function is_null;
use function is_string;

trait ReadsClassAttributes
{
    /**
     * Get a configuration value from an attribute, falling back to a property.
     *
     * @param  object  $target
     * @param  class-string  $attributeClass
     * @param  mixed  $default
     * @return mixed
     */
    protected function getAttributeValue($target, string $attributeClass, ?string $property = null, $default = null)
    {
        $metadata = self::classAttributeMetadata(is_string($target) ? $target : $target::class);

        if (isset($target->{$property})) {
            if ($target->{$property} !== ($metadata['defaults'][$property] ?? null)) {
                return $target->{$property};
            }
        }

        if ($instance = $this->getAttributeInstance($target, $attributeClass, $attributeDeclaringClass)) {
            if ($this->propertyOverridesAttribute($target, $metadata['reflection'], $property, $attributeDeclaringClass)) {
                return $target->{$property};
            }

            return $this->extractAttributeValue($instance);
        }

        return $target->{$property} ?? $default;
    }

    /**
     * Extract the value from an attribute instance.
     *
     * @param  object  $instance
     * @return mixed
     */
    protected function extractAttributeValue($instance)
    {
        $properties = get_object_vars($instance);

        return $properties === [] ? true : reset($properties);
    }

    /**
     * Get an instance of the given attribute class from the target class or its parents.
     *
     * @param  object  $target
     * @param  class-string  $attributeClass
     * @return object|null
     */
    protected function getAttributeInstance($target, string $attributeClass, ?ReflectionClass &$declaringClass = null)
    {
        $metadata = self::classAttributeMetadata(is_string($target) ? $target : $target::class);

        if (! array_key_exists($attributeClass, $metadata['attributes'])) {
            $metadata['attributes'][$attributeClass] = $this->findClassAttribute($metadata['reflection'], $attributeClass);

            self::classAttributeMetadata(is_string($target) ? $target : $target::class, $metadata);
        }

        if (is_null($found = $metadata['attributes'][$attributeClass])) {
            return null;
        }

        $declaringClass = $found[1];

        try {
            // Attributes are instantiated on every read so that callers always receive a
            // fresh object, exactly as if the attribute had been reflected again.
            return $found[0]->newInstance();
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Find the first matching attribute on the class, its traits, or its parents.
     *
     * @param  class-string  $attributeClass
     * @return array{0: \ReflectionAttribute, 1: \ReflectionClass}|null
     */
    private function findClassAttribute(ReflectionClass $reflection, string $attributeClass)
    {
        try {
            do {
                $attributes = $reflection->getAttributes($attributeClass);

                if (count($attributes) > 0) {
                    return [$attributes[0], $reflection];
                }

                foreach ($reflection->getTraits() as $trait) {
                    $attributes = $trait->getAttributes($attributeClass);

                    if (count($attributes) > 0) {
                        return [$attributes[0], $reflection];
                    }
                }
            } while ($reflection = $reflection->getParentClass());
        } catch (Exception) {
            //
        }

        return null;
    }

    /**
     * Get (or store) the cached reflection metadata for the given class.
     *
     * @param  class-string  $class
     * @return array{reflection: \ReflectionClass, defaults: array<string, mixed>, attributes: array<class-string, array|null>}
     */
    private static function classAttributeMetadata(string $class, ?array $metadata = null): array
    {
        static $cache = [];

        if ($metadata !== null) {
            return $cache[$class] = $metadata;
        }

        if (isset($cache[$class])) {
            return $cache[$class];
        }

        if (count($cache) >= 1024) {
            $cache = [];
        }

        $reflection = new ReflectionClass($class);

        return $cache[$class] = [
            'reflection' => $reflection,
            'defaults' => $reflection->getDefaultProperties(),
            'attributes' => [],
        ];
    }

    /**
     * Determine if a property declared on a child class overrides an inherited attribute.
     *
     * @param  object  $target
     * @return bool
     */
    protected function propertyOverridesAttribute($target, ReflectionClass $reflection, ?string $property, ReflectionClass $attributeDeclaringClass)
    {
        if (is_null($property) || ! $reflection->hasProperty($property)) {
            return false;
        }

        $property = $reflection->getProperty($property);

        return $property->isPublic()
            && $property->isInitialized($target)
            && ! is_null($target->{$property->getName()})
            && $property->getDeclaringClass()->isSubclassOf($attributeDeclaringClass->getName());
    }
}
