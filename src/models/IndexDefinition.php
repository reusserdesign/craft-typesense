<?php

namespace reusser\typesense\models;

use Closure;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use InvalidArgumentException;
use reusser\typesense\support\Ranking;
use reusser\typesense\support\RuleRows;
use reusser\typesense\support\Rules;

/**
 * One index as declared in config/typesense.php.
 */
final class IndexDefinition
{
    private const REQUIRED = ['elementType', 'criteria', 'transformer', 'schema'];

    public const EMBEDDING_FIELD = 'embedding';

    public const DEFAULT_MODEL = 'ts/all-MiniLM-L12-v2';

    private const SYSTEM_FIELDS = [
        ['name' => 'elementId', 'type' => 'int32'],
        ['name' => 'siteId', 'type' => 'int32', 'facet' => true],
    ];

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<string, mixed>  $schema
     * @param  string[]  $queryBy
     * @param  int[]|string  $sites
     * @param  array<string, mixed>  $searchParams
     * @param  array<string, mixed>|false  $ranking
     * @param  array<int|string, string[]>  $synonyms
     * @param  array<string, mixed>  $pins
     * @param  array{fields: string[], model: string, alpha: float, minWords: int}|null  $semantic
     * @param  array<string, string>  $redirects  exact query => URL
     */
    private function __construct(
        public readonly string $handle,
        public readonly string $elementType,
        private readonly Closure $criteria,
        private readonly Closure $transformer,
        private readonly array $schema,
        public readonly array $queryBy,
        public readonly array|string $sites,
        private readonly array|Closure $searchParams = [],
        private readonly ?Closure $dependents = null,
        public readonly array|false $ranking = [],
        public readonly array $synonyms = [],
        public readonly array $pins = [],
        public readonly ?array $semantic = null,
        public readonly array $redirects = [],
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $handle, array $config): self
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $handle)) {
            throw new InvalidArgumentException("Invalid Typesense index handle \"$handle\".");
        }

        foreach (self::REQUIRED as $key) {
            if (!isset($config[$key])) {
                throw new InvalidArgumentException("Typesense index \"$handle\" is missing \"$key\".");
            }
        }

        if (!is_callable($config['criteria']) || !is_callable($config['transformer'])) {
            throw new InvalidArgumentException("Typesense index \"$handle\" criteria and transformer must be callables.");
        }

        if (isset($config['dependents']) && !is_callable($config['dependents'])) {
            throw new InvalidArgumentException("Typesense index \"$handle\" dependents must be a callable.");
        }

        if (!isset($config['schema']['fields']) || !is_array($config['schema']['fields'])) {
            throw new InvalidArgumentException("Typesense index \"$handle\" schema needs a \"fields\" array.");
        }

        $queryBy = $config['queryBy'] ?? array_values(array_map(
            fn (array $f) => $f['name'],
            array_filter($config['schema']['fields'], fn (array $f) => in_array($f['type'], ['string', 'string[]'], true)),
        ));

        // Fail on bad rules at boot, not halfway through a rebuild
        Rules::synonyms($config['synonyms'] ?? []);
        $semantic = self::_semantic($handle, $config['semantic'] ?? null, array_column($config['schema']['fields'], 'name'));

        return new self(
            $handle,
            $config['elementType'],
            Closure::fromCallable($config['criteria']),
            Closure::fromCallable($config['transformer']),
            $config['schema'],
            $queryBy,
            $config['sites'] ?? '*',
            is_callable($config['searchParams'] ?? null) ? Closure::fromCallable($config['searchParams']) : ($config['searchParams'] ?? []),
            isset($config['dependents']) ? Closure::fromCallable($config['dependents']) : null,
            $config['ranking'] ?? [],
            $config['synonyms'] ?? [],
            $config['pins'] ?? [],
            $semantic,
            array_map('strval', $config['redirects'] ?? []),
        );
    }

    /**
     * Applies the site's criteria to a fresh query for this index's element type.
     */
    public function query(?int $siteId = null): ElementQueryInterface
    {
        /** @var ElementQueryInterface $query */
        $query = ($this->elementType)::find();
        $query->siteId($siteId ?? ($this->sites === '*' ? '*' : $this->sites));

        return ($this->criteria)($query) ?? $query;
    }

    /**
     * @return array<string, mixed>|false|null
     */
    public function transform(ElementInterface $element): array|false|null
    {
        $document = ($this->transformer)($element);

        $rank = is_array($document) ? Ranking::rankScore($this->ranking, $document) : null;
        if ($rank !== null) {
            $document[Ranking::RANK_FIELD] = $rank;
        }

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(string $collectionName): array
    {
        $schema = $this->schema;
        $declared = array_column($schema['fields'], 'name');

        foreach (self::SYSTEM_FIELDS as $field) {
            if (!in_array($field['name'], $declared, true)) {
                $schema['fields'][] = $field;
            }
        }

        if (Ranking::combines($this->ranking) && !in_array(Ranking::RANK_FIELD, $declared, true)) {
            $schema['fields'][] = ['name' => Ranking::RANK_FIELD, 'type' => 'int64', 'sort' => true, 'optional' => true];
        }

        // Typesense embeds these fields itself with a built-in model, on import and on each query
        if ($this->semantic !== null && !in_array(self::EMBEDDING_FIELD, $declared, true)) {
            $schema['fields'][] = [
                'name' => self::EMBEDDING_FIELD,
                'type' => 'float[]',
                'embed' => ['from' => $this->semantic['fields'], 'model_config' => ['model_name' => $this->semantic['model']]],
            ];
        }

        return ['name' => $collectionName] + $schema;
    }

    /**
     * Other elements whose documents embed this one (e.g. a parent that indexes its children's text)
     * and must be re-synced when it changes.
     *
     * @return object[]
     */
    public function dependents(object $element): array
    {
        if ($this->dependents === null) {
            return [];
        }

        return array_values(array_filter(iterator_to_array(($this->dependents)($element) ?? [], false)));
    }

    /**
     * Default Typesense params for a query. Config may give an array or a callable taking the query.
     *
     * @return array<string, mixed>
     */
    public function searchParams(string $query): array
    {
        return $this->searchParams instanceof Closure ? ($this->searchParams)($query) : $this->searchParams;
    }

    /**
     * Fields that can be filtered and counted: declared `facet: true`, plus siteId.
     *
     * @return string[]
     */
    public function facetFields(): array
    {
        $fields = $this->schema('')['fields'];

        return array_values(array_map(
            fn (array $f) => $f['name'],
            array_filter($fields, fn (array $f) => !empty($f['facet'])),
        ));
    }

    public function includesSite(int $siteId): bool
    {
        return $this->sites === '*' || in_array($siteId, $this->sites, true);
    }

    /**
     * Typesense synonyms and overrides for this index.
     *
     * @param  int[]  $siteIds  sites to pin on
     * @param  array{synonyms?: array<int|string, string[]>, pins?: array<int|string, mixed>}  $extra  rules edited in the CP
     * @return array{synonyms: array<string, array<string, mixed>>, overrides: array<string, array<string, mixed>>}
     */
    public function rules(array $siteIds, array $extra = []): array
    {
        $merged = RuleRows::merge(['synonyms' => $this->synonyms, 'pins' => $this->pins], $extra);

        return [
            'synonyms' => Rules::synonyms($merged['synonyms']),
            'overrides' => Rules::overrides($merged['pins'], $siteIds),
        ];
    }

    /**
     * @param  string[]  $schemaFields
     * @return array{fields: string[], model: string, alpha: float, minWords: int}|null
     */
    private static function _semantic(string $handle, mixed $config, array $schemaFields): ?array
    {
        if ($config === null || $config === false) {
            return null;
        }

        $fields = is_array($config) ? array_values($config['fields'] ?? []) : [];
        if ($fields === [] || array_diff($fields, $schemaFields) !== []) {
            throw new InvalidArgumentException("Typesense index \"$handle\" semantic.fields must list schema fields to embed.");
        }

        $alpha = (float) ($config['alpha'] ?? 0.3);
        if ($alpha < 0 || $alpha > 1) {
            throw new InvalidArgumentException("Typesense index \"$handle\" semantic.alpha must be between 0 and 1.");
        }

        return [
            'fields' => $fields,
            'model' => (string) ($config['model'] ?? self::DEFAULT_MODEL),
            'alpha' => $alpha,
            'minWords' => max(1, (int) ($config['minWords'] ?? 3)),
        ];
    }
}
