<?php

declare(strict_types=1);

namespace Padmission\DataLens\Casts;

use Exception;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Crypt;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Casts\Uncastable;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\Contracts\TransformableData;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;
use Throwable;

class AbstractDataCollectionCast implements Cast, Transformer
{
    protected DataConfig $dataConfig;

    public function __construct(
        protected string $dataClass,
        protected string $dataCollectionClass = DataCollection::class,
        protected array $arguments = []
    ) {
        $this->dataConfig = app(DataConfig::class);
    }

    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        if ($value === null) {
            return null;
        }

        // Handle encrypted values
        if (is_string($value) && in_array('encrypted', $this->arguments)) {
            try {
                $value = Crypt::decryptString($value);
            } catch (Exception) {
                return Uncastable::create();
            }
        }

        // Default empty collection for null values
        if ($value === null && in_array('default', $this->arguments)) {
            $value = '[]';
        }

        // Already a properly typed DataCollection
        if ($value instanceof $this->dataCollectionClass &&
            $value->getDataClass() === $this->dataClass) {
            return $value;
        }

        try {
            // Parse string value
            if (is_string($value)) {
                $data = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    return Uncastable::create();
                }
            } elseif (is_array($value)) {
                $data = $value;
            } elseif ($value instanceof Arrayable) {
                $data = $value->toArray();
            } else {
                return Uncastable::create();
            }

            // Handle empty arrays - return empty DataCollection immediately
            if (empty($data)) {
                return new ($this->dataCollectionClass)($this->dataClass, []);
            }

            $dataClass = $this->dataConfig->getDataClass($this->dataClass);
            $items = [];

            // Process each item in the collection
            foreach ($data as $item) {
                $processed = $this->castCollectionItem($dataClass, $item, $context);

                if ($processed instanceof Uncastable) {
                    return $processed;
                }

                $items[] = $processed;
            }

            return new ($this->dataCollectionClass)($this->dataClass, $items);
        } catch (Exception $e) {
            report($e);

            return Uncastable::create();
        }
    }

    /**
     * Cast an individual item within the collection
     *
     * @throws Exception
     */
    protected function castCollectionItem($dataClass, $item, CreationContext $context): mixed
    {
        $actualDataClass = $this->dataClass; // Default class

        // Handle polymorphic abstract data classes
        if ($dataClass->isAbstract) {

            if (is_array($item) && isset($item['type']) && is_string($item['type'])) {
                // Polymorphic serialized format with type/data
                $morphedClass = $this->dataConfig->morphMap->getMorphedDataClass($item['type']) ?? $item['type'];

                if (! is_string($morphedClass) || ! class_exists($morphedClass) || ! is_subclass_of($morphedClass, $this->dataClass)) {
                    return Uncastable::create();
                }

                $actualDataClass = $morphedClass;
            } elseif (is_array($item) && isset($item['class']) && is_string($item['class'])) {
                // Alternative format with class/attributes
                $class = $item['class'];

                if (! class_exists($class) || ! is_subclass_of($class, $this->dataClass)) {
                    return Uncastable::create();
                }

                $actualDataClass = $class;
                $item = $item['attributes'] ?? [];
            } elseif ($item instanceof BaseData) {
                // Already a data object, just return it
                return $item;
            }
        }

        // Use the from method on the data class with the current context
        if (is_array($item)) {
            try {
                return $actualDataClass::from($item);
            } catch (Throwable $e) {
                // Log for debugging but return Uncastable to handle gracefully
                report($e);

                return Uncastable::create();
            }
        }

        return Uncastable::create();
    }

    /**
     * Transform method for serializing the DataCollection back
     */
    public function transform(DataProperty $property, mixed $value, TransformationContext $context): mixed
    {
        if ($value === null) {
            return null;
        }

        // Handle different types of collections
        if ($value instanceof BaseDataCollectable && $value instanceof TransformableData) {
            $items = $value->all();
        } elseif ($value instanceof Arrayable) {
            $items = $value->toArray();
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            return $value; // Can't transform
        }

        $dataClass = $this->dataConfig->getDataClass($this->dataClass);
        $result = [];

        // Transform each item in the collection
        foreach ($items as $item) {
            if ($dataClass->isAbstract && $item instanceof BaseData) {
                $result[] = $item;
            } elseif ($item instanceof BaseData) {
                $result[] = $item->toArray();
            } elseif (is_array($item)) {
                $result[] = $item;
            } else {
                $result[] = (string) $item;
            }
        }

        // Handle encryption if needed
        if (in_array('encrypted', $this->arguments)) {
            return Crypt::encryptString(json_encode($result));
        }

        return $result;
    }
}
