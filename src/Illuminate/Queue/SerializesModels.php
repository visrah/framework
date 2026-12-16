<?php

namespace Illuminate\Queue;

use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Support\Reflector;
use ReflectionClass;
use ReflectionProperty;

use function array_key_exists;
use function count;
use function is_null;

trait SerializesModels
{
    use SerializesAndRestoresModelIdentifiers;

    /**
     * Prepare the instance values for serialization.
     *
     * @return array
     */
    public function __serialize()
    {
        $values = [];

        foreach (self::serializesModelsPlan($this::class)[0] as [$property, $name, $hasDefault, $default, $withRelations]) {
            if (! $property->isInitialized($this)) {
                continue;
            }

            $value = $this->getPropertyValue($property);

            if ($hasDefault && $value === $default) {
                continue;
            }

            $values[$name] = $this->getSerializedPropertyValue($value, $withRelations);
        }

        return $values;
    }

    /**
     * Restore the model after serialization.
     *
     * @return void
     */
    public function __unserialize(array $values)
    {
        foreach (self::serializesModelsPlan($this::class)[1] as [$property, $name]) {
            if (! array_key_exists($name, $values)) {
                continue;
            }

            $property->setValue(
                $this, $this->getRestoredPropertyValue($values[$name])
            );
        }
    }

    /**
     * Get the cached reflection plan used to (un)serialize instances of the given class.
     *
     * The plan only depends on the class definition, so it is built once per class
     * instead of reflecting every property and attribute on each (un)serialization.
     *
     * @param  class-string  $class
     * @return array{0: list<array{0: \ReflectionProperty, 1: string, 2: bool, 3: mixed, 4: bool}>, 1: list<array{0: \ReflectionProperty, 1: string}>}
     */
    private static function serializesModelsPlan(string $class): array
    {
        static $plans = [];

        if (isset($plans[$class])) {
            return $plans[$class];
        }

        if (count($plans) >= 1024) {
            $plans = [];
        }

        $classLevelWithoutRelations = ! is_null(
            Reflector::getClassAttribute($class, WithoutRelations::class, ascend: true)
        );

        $serialize = $unserialize = [];

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $name = $property->getName();

            if ($property->isPrivate()) {
                $name = "\0{$class}\0{$name}";
            } elseif ($property->isProtected()) {
                $name = "\0*\0{$name}";
            }

            $unserialize[] = [$property, $name];

            if (method_exists($property, 'isVirtual') && $property->isVirtual()) {
                continue;
            }

            $hasDefault = $property->hasDefaultValue();

            $serialize[] = [
                $property,
                $name,
                $hasDefault,
                $hasDefault ? $property->getDefaultValue() : null,
                ! $classLevelWithoutRelations && empty($property->getAttributes(WithoutRelations::class)),
            ];
        }

        return $plans[$class] = [$serialize, $unserialize];
    }

    /**
     * Get the property value for the given property.
     *
     * @return mixed
     */
    protected function getPropertyValue(ReflectionProperty $property)
    {
        return $property->getValue($this);
    }
}
