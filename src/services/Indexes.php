<?php

namespace reusser\typesense\services;

use craft\base\Component;
use craft\base\ElementInterface;
use InvalidArgumentException;
use reusser\typesense\models\IndexDefinition;
use reusser\typesense\Plugin;

/**
 * Index definitions from config/typesense.php.
 */
class Indexes extends Component
{
    /** @var array<string, IndexDefinition>|null */
    private ?array $_definitions = null;

    /**
     * @return array<string, IndexDefinition>
     */
    public function all(): array
    {
        if ($this->_definitions === null) {
            $this->_definitions = [];
            foreach (Plugin::getInstance()->getSettings()->indexes as $handle => $config) {
                $this->_definitions[$handle] = IndexDefinition::fromConfig($handle, $config);
            }
        }

        return $this->_definitions;
    }

    public function get(string $handle): IndexDefinition
    {
        return $this->all()[$handle] ?? throw new InvalidArgumentException("Unknown Typesense index \"$handle\".");
    }

    /**
     * Indexes that could hold this kind of element.
     *
     * @return IndexDefinition[]
     */
    public function forElementType(string $elementType): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (IndexDefinition $def) => is_a($elementType, $def->elementType, true),
        ));
    }

    /**
     * @return IndexDefinition[]
     */
    public function forElement(ElementInterface $element): array
    {
        return $this->forElementType($element::class);
    }
}
