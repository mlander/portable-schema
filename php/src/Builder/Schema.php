<?php

declare(strict_types=1);

namespace PortableSchema\Builder;

/**
 * A Portable Schema as a value: one keyword map that reads from and writes to the schema document 1:1.
 *
 * The class knows the dialect's vocabulary (`Keywords`) and nothing else: no type library, no host. A type from the
 * library is a reference, `Schema::of('portable:label')`; `Types` offers the library by name, generated from `types/`.
 *
 * Every method returns a new instance; a Schema never changes after it is made. Nested schemas are Schema instances
 * until `toDocument()` writes the whole tree in the JSON data model, which the Registry and the Validator take.
 *
 * Keyword methods: one per keyword, named after it without its prefix (`ref()` for `$ref`, `check()` for
 * `portable-check`, `ui()` for `x-portable-ui`), each taking the keyword's value. A few take arguments that build the
 * value (`typeBy()`, `check()`, `ui()`, `link()`, `message()`); `with()` takes any keyword by name.
 *
 * A call keeps what the schema already says. A method that sets a keyword replaces that keyword; one that gives an
 * entry of it (`property()`, `def()`, `check()`, `message()`, `ui()`, `bind()`) replaces only the entry of the same name. A call
 * that could not be written, a keyword on a boolean schema or an argument too many, throws.
 *
 * `Schema::` starts a schema, `->` builds on the one at hand. `enum`, `const`, `allOf`, `anyOf`, `oneOf` and `options`
 * do both: `Schema::enum([...])` starts from nothing, `Schema::string()->enum([...])` keeps the `type`. The other
 * starting points are refused on an instance. No starting point is a public static method: PHP runs such a method on
 * an instance too and drops the instance without a word. `__callStatic()` and `__call()` take the calls instead, so
 * `method_exists()` and reflection do not see them; the `@method static` lines declare them.
 *
 * Starting points:
 *
 * @method static self any() The empty schema: any value.
 * @method static self of(string $ref) A reference to a schema by id, or to a class carrying `#[Document]` by name.
 * @method static self boolean(bool $allows) A boolean schema: `true` allows everything, `false` nothing.
 * @method static self string()
 * @method static self integer()
 * @method static self number()
 * @method static self bool()
 * @method static self null()
 * @method static self object(array $properties = []) An object with these properties, by name.
 * @method static self list(Schema|array|bool $items) A list whose items match one schema.
 * @method static self map(Schema|array|bool $values) A map from any name to values of one schema.
 * @method static self keywords(array $keywords) A schema from a keyword map.
 * @method static self from(\stdClass|array|bool|Schema $document) Reads a schema document; every keyword is kept.
 *
 * Starting points that also build on an instance:
 *
 * @method static self enum(array $values) Replaces an `enum` already there.
 * @method static self const(mixed $value) Replaces a `const` already there.
 * @method static self allOf(array $schemas) Adds to an `allOf` already there, conditions of `when()` included.
 * @method static self anyOf(array $schemas) Replaces an `anyOf` already there.
 * @method static self oneOf(array $schemas) Replaces a `oneOf` already there, `options()` included.
 * @method static self options(array $titles) Labeled allowed values, value to title. Written as `oneOf`, which it replaces.
 *
 * Keywords. The parameter names here are the ones a call by name takes; `parameter()` reads them:
 *
 * @method self id(string $id)
 * @method self schema(string $dialect)
 * @method self ref(string $ref)
 * @method self anchor(string $anchor)
 * @method self comment(string $comment)
 * @method self defs(array $schemas) Sets all of `$defs`; `def()` adds one.
 * @method self prefixItems(array $schemas)
 * @method self items(Schema|array|bool $schema)
 * @method self contains(Schema|array|bool $schema)
 * @method self additionalProperties(Schema|array|bool $schema)
 * @method self patternProperties(array $schemas)
 * @method self dependentSchemas(array $schemas)
 * @method self propertyNames(Schema|array|bool $schema)
 * @method self if(Schema|array|bool $schema)
 * @method self then(Schema|array|bool $schema)
 * @method self else(Schema|array|bool $schema)
 * @method self not(Schema|array|bool $schema)
 * @method self unevaluatedItems(Schema|array|bool $schema)
 * @method self unevaluatedProperties(Schema|array|bool $schema)
 * @method self type(string|array $type)
 * @method self multipleOf(int|float $divisor)
 * @method self maximum(int|float $limit)
 * @method self exclusiveMaximum(int|float $limit)
 * @method self minimum(int|float $limit)
 * @method self exclusiveMinimum(int|float $limit)
 * @method self maxLength(int $limit)
 * @method self minLength(int $limit)
 * @method self pattern(string $pattern)
 * @method self maxItems(int $limit)
 * @method self minItems(int $limit)
 * @method self uniqueItems(bool $unique)
 * @method self maxContains(int $limit)
 * @method self minContains(int $limit)
 * @method self maxProperties(int $limit)
 * @method self minProperties(int $limit)
 * @method self dependentRequired(array $dependencies)
 * @method self title(string|\Stringable $title)
 * @method self description(string|\Stringable $description)
 * @method self default(mixed $value)
 * @method self deprecated(bool $deprecated)
 * @method self readOnly(bool $readOnly)
 * @method self writeOnly(bool $writeOnly)
 * @method self examples(array $examples)
 * @method self format(string $format)
 * @method self contentEncoding(string $encoding)
 * @method self contentMediaType(string $mediaType)
 * @method self contentSchema(Schema|array|bool $schema)
 * @method self portableType(string $type)
 * @method self translatable(bool $translatable)
 * @method self provider(string $provider)
 * @method self links(array $links) Sets all links; `link()` adds one.
 * @method self messages(array $messages) Sets all messages; `message()` adds one.
 * @method self unchecked(array $checks)
 */
final class Schema implements \JsonSerializable
{
    public const DIALECT = 'https://portable-schema.dev/v1/schema';

    /** @var array<string, mixed> keywords as written by the author, in the order they were given; schema-valued ones hold Schema instances */
    private array $keywords = [];

    /** A boolean schema (`true`, `false`), or null for an object schema. */
    private ?bool $boolean = null;

    /** Set by `required()` without names: the object this schema is placed in lists its key as required. */
    private bool $requiredInParent = false;

    /** Set by `nullable()`: `emitted()` writes the keywords so that null is allowed. */
    private bool $nullable = false;

    /** The starting points an instance refuses, by name in lower case, as PHP reads method names. */
    private const STARTING_POINTS = [
        'any' => 'any', 'of' => 'of', 'boolean' => 'boolean', 'string' => 'string', 'integer' => 'integer',
        'number' => 'number', 'bool' => 'bool', 'null' => 'null', 'object' => 'object', 'list' => 'list',
        'map' => 'map', 'keywords' => 'keywords', 'from' => 'from',
    ];

    /** The starting points that also build on an instance, by name in lower case. */
    private const SHARED = [
        'enum' => 'enum', 'const' => 'const', 'allof' => 'allOf', 'anyof' => 'anyOf', 'oneof' => 'oneOf',
        'options' => 'options',
    ];

    /** Keywords that identify or describe a schema and reject no value; `emitted()` leaves them on the outside, with every `x-` keyword. */
    private const DESCRIPTIVE = [
        '$id', '$schema', '$anchor', '$comment', '$defs',
        'title', 'description', 'default', 'deprecated', 'readOnly', 'writeOnly', 'examples',
        'contentMediaType', 'contentEncoding', 'contentSchema',
    ];

    private function __construct()
    {
    }

    // Starting points. Each is a private method under another name: a public static one would answer an instance call.

    /**
     * `Schema::string()` and the other starting points.
     *
     * @param array<array-key, mixed> $arguments by position or by name
     */
    public static function __callStatic(string $method, array $arguments): self
    {
        $name = strtolower($method);
        if (isset(self::STARTING_POINTS[$name])) {
            return self::{self::helper('start', self::STARTING_POINTS[$name], $arguments)}(...$arguments);
        }
        if (isset(self::SHARED[$name])) {
            return (new self())->{self::helper('with', self::SHARED[$name], $arguments)}(...$arguments);
        }
        throw new \BadMethodCallException("Schema::$method() is not a starting point.");
    }

    /**
     * The private method that does the work of a starting point, once the number of arguments is checked.
     *
     * @param array<array-key, mixed> $arguments
     */
    private static function helper(string $prefix, string $method, array $arguments): string
    {
        $helper = $prefix . ucfirst($method);
        self::atMost((new \ReflectionMethod(self::class, $helper))->getNumberOfParameters(), count($arguments), $method);
        return $helper;
    }

    /**
     * `required()` is about a property of an object: on an item of a list or a value of a map it would say nothing.
     */
    private static function refuseMark(string $method, mixed $schema): void
    {
        if ($schema instanceof self && $schema->requiredInParent) {
            throw new \InvalidArgumentException("Schema::$method() was given a schema marked required(), which is about a property of an object. Mark the $method itself: Schema::$method(...)->required().");
        }
    }

    /**
     * PHP ignores an argument a method has no parameter for, so `nullable(false)` would say the opposite of what it does.
     */
    private static function atMost(int $parameters, int $given, string $method): void
    {
        if ($given > $parameters) {
            $takes = match ($parameters) {
                0 => 'no arguments',
                1 => 'one argument',
                default => "at most $parameters arguments",
            };
            throw new \ArgumentCountError("Schema::$method() takes $takes, $given given.");
        }
    }

    /**
     * The empty schema: any value.
     */
    private static function startAny(): self
    {
        return new self();
    }

    /**
     * A reference to a schema by id: a type of the library (`portable:label`), a registry schema, `#/$defs/name`,
     * or a class carrying `#[Document]`, given by name: `Schema::of(PhoneNumber::class)` is its id.
     */
    private static function startOf(string $ref): self
    {
        return (new self())->with('$ref', ClassReader::id($ref) ?? $ref);
    }

    /**
     * A boolean schema: `true` allows everything, `false` nothing.
     */
    private static function startBoolean(bool $allows): self
    {
        $schema = new self();
        $schema->boolean = $allows;
        return $schema;
    }

    private static function startString(): self
    {
        return (new self())->with('type', 'string');
    }

    private static function startInteger(): self
    {
        return (new self())->with('type', 'integer');
    }

    private static function startNumber(): self
    {
        return (new self())->with('type', 'number');
    }

    private static function startBool(): self
    {
        return (new self())->with('type', 'boolean');
    }

    private static function startNull(): self
    {
        return (new self())->with('type', 'null');
    }

    /**
     * An object with these properties. A property marked `required()` is listed in `required`.
     *
     * A name of digits, such as `'403'`, is an integer key in a PHP array; it is still a property name.
     *
     * @param array<array-key, Schema|array|bool> $properties
     */
    private static function startObject(array $properties = []): self
    {
        $schema = (new self())->with('type', 'object');
        return $properties === [] ? $schema : $schema->properties($properties);
    }

    /**
     * A list whose items match one schema.
     */
    private static function startList(self|array|bool $items): self
    {
        self::refuseMark('list', $items);
        return (new self())->with('type', 'array')->with('items', $items);
    }

    /**
     * A map from any name to values of one schema.
     */
    private static function startMap(self|array|bool $values): self
    {
        self::refuseMark('map', $values);
        return (new self())->with('type', 'object')->with('additionalProperties', $values);
    }

    /**
     * @param list<Schema|array|bool> $schemas
     */
    private function withAnyOf(array $schemas): self
    {
        return $this->with('anyOf', $schemas);
    }

    /**
     * @param list<Schema|array|bool> $schemas
     */
    private function withOneOf(array $schemas): self
    {
        return $this->with('oneOf', $schemas);
    }

    /**
     * Adds to the `allOf` already there, `when()` conditions included: every schema in it has to hold, so none is
     * dropped. `with('allOf', [...])` replaces the keyword.
     *
     * @param list<Schema|array|bool> $schemas
     */
    private function withAllOf(array $schemas): self
    {
        return $this->with('allOf', [...($this->keywords['allOf'] ?? []), ...array_values($schemas)]);
    }

    /**
     * @param list<mixed> $values
     */
    private function withEnum(array $values): self
    {
        return $this->with('enum', array_values($values));
    }

    private function withConst(mixed $value): self
    {
        return $this->with('const', $value);
    }

    /**
     * A labeled list of allowed values: a `oneOf` of `const` + `title` branches, the shape of a catalog
     * (docs/decisions/0006-catalogs-as-labeled-oneof.md).
     *
     * @param array<int|string, string|\Stringable> $titles value to title
     */
    private function withOptions(array $titles): self
    {
        $branches = [];
        foreach ($titles as $value => $title) {
            $branches[] = (new self())->with('const', $value)->with('title', $title);
        }
        return $this->with('oneOf', $branches);
    }

    /**
     * A schema from a keyword map, e.g. `Schema::keywords(['type' => 'string', 'minLength' => 1])`.
     *
     * @param array<string, mixed> $keywords
     */
    private static function startKeywords(array $keywords): self
    {
        $schema = new self();
        foreach ($keywords as $keyword => $value) {
            $schema = $schema->with($keyword, $value);
        }
        return $schema;
    }

    /**
     * Reads a schema document. Every keyword is kept, known or not, and none is added, so a document reads and writes
     * back unchanged. As with `with()`, a property marked `required()` is not listed.
     */
    private static function startFrom(\stdClass|array|bool|self $document): self
    {
        if ($document instanceof self) {
            return $document;
        }
        if (is_bool($document)) {
            return self::startBoolean($document);
        }
        $schema = new self();
        foreach ((array) $document as $keyword => $value) {
            $schema->keywords[$keyword] = self::read(Keywords::shape((string) $keyword), $value);
        }
        return $schema;
    }

    private static function read(?string $shape, mixed $value): mixed
    {
        return match ($shape) {
            Keywords::SCHEMA => is_bool($value) || $value instanceof \stdClass || is_array($value) ? self::startFrom($value) : $value,
            Keywords::SCHEMA_MAP => $value instanceof \stdClass || is_array($value)
                ? array_map(fn ($schema) => self::read(Keywords::SCHEMA, $schema), (array) $value)
                : $value,
            Keywords::SCHEMA_LIST => is_array($value) ? array_map(fn ($schema) => self::read(Keywords::SCHEMA, $schema), $value) : $value,
            default => $value,
        };
    }

    // Keywords.

    /**
     * This schema with $keyword set to $value. Schema-valued keywords take a Schema, a keyword map or a boolean.
     *
     * It writes this keyword and no other: a property marked `required()` is listed by `object()`, `properties()` and
     * `property()`, not here, where `required` is stated by its own call. A list of values given with names throws.
     *
     * @throws \InvalidArgumentException for a keyword outside the vocabulary or refused by the profile
     * @throws \LogicException for a boolean schema, which holds no keywords
     */
    public function with(string $keyword, mixed $value): self
    {
        self::atMost(2, func_num_args(), 'with');
        if (in_array($keyword, Keywords::REFUSED, true)) {
            throw new \InvalidArgumentException("The profile refuses $keyword.");
        }
        $shape = Keywords::shape($keyword);
        if ($shape === null) {
            throw new \InvalidArgumentException("$keyword is not a Portable Schema keyword. Host annotations start with x-.");
        }
        // A nullable `false` is written as `type: null`, which holds annotations.
        if ($this->boolean !== null && !($this->boolean === false && $this->nullable && self::isDescriptive($keyword))) {
            throw new \LogicException("A boolean schema holds no keywords, so $keyword has no place in it. Start from Schema::any() or another starting point.");
        }
        $copy = clone $this;
        $copy->keywords[$keyword] = match ($shape) {
            Keywords::SCHEMA => self::startFrom($value),
            Keywords::SCHEMA_MAP => array_map(self::startFrom(...), $value),
            Keywords::SCHEMA_LIST => array_map(self::startFrom(...), array_values($value)),
            default => is_array($value) && in_array($keyword, Keywords::LISTS, true) ? self::listOf($keyword, $value) : $value,
        };
        return $copy;
    }

    /**
     * A list of values without gaps in its indexes. Names in a PHP array say something a list cannot, so they are not
     * dropped.
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<mixed>
     */
    private static function listOf(string $keyword, array $values): array
    {
        foreach (array_keys($values) as $key) {
            if (is_string($key)) {
                throw new \InvalidArgumentException("$keyword is a list, and the value given for it has the name \"$key\". Give the values alone, array_values(...).");
            }
        }
        return array_values($values);
    }

    /**
     * This object with every property of $properties that is marked `required()` in its `required` list. The one place
     * a mark becomes a name.
     *
     * @param array<array-key, self> $properties
     */
    private function listing(array $properties): self
    {
        $marked = array_keys(array_filter($properties, static fn (self $property): bool => $property->requiredInParent));
        // PHP holds a name of digits as an integer key; `required` lists names.
        return $marked === [] ? $this : $this->required(...array_map(strval(...), $marked));
    }

    /**
     * This schema without $keyword; one it does not hold, misspelled or not, changes nothing. It is looked for among the keywords as given: the `anyOf` that `nullable()` writes is not one of them.
     */
    public function without(string $keyword): self
    {
        self::atMost(1, func_num_args(), 'without');
        $copy = clone $this;
        unset($copy->keywords[$keyword]);
        return $copy;
    }

    /**
     * A keyword method, or a starting point that builds on this schema.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        $name = strtolower($method);
        if (isset(self::SHARED[$name])) {
            return $this->{self::helper('with', self::SHARED[$name], $arguments)}(...$arguments);
        }
        if (isset(self::STARTING_POINTS[$name])) {
            $start = self::STARTING_POINTS[$name];
            throw new \BadMethodCallException("$start() does not build on a schema. Use Schema::$start() to start a new schema.");
        }
        $keyword = Keywords::keyword($method);
        if ($keyword === null) {
            throw new \BadMethodCallException("Schema::$method() is not a keyword method.");
        }
        if (count($arguments) !== 1) {
            throw new \ArgumentCountError("Schema::$method() takes the keyword's value as its one argument.");
        }
        $name = array_key_first($arguments);
        if (is_string($name) && $name !== self::parameter($method)) {
            throw new \Error("Unknown named parameter \$$name: Schema::$method() takes \$" . self::parameter($method) . '.');
        }
        return $this->with($keyword, $arguments[$name]);
    }

    /**
     * The parameter name of a keyword method, as its `@method` line above says: the one place that names it. Read only
     * for a call by name.
     */
    private static function parameter(string $method): string
    {
        static $parameters = null;
        if ($parameters === null) {
            preg_match_all('/@method self (\w+)\([^$()]*\$(\w+)\)/', (string) (new \ReflectionClass(self::class))->getDocComment(), $lines);
            $parameters = array_combine($lines[1], $lines[2]);
        }
        return $parameters[$method] ?? throw new \LogicException("Schema::$method() cannot be called by parameter name: PHP was told not to keep comments (opcache.save_comments), which name the parameter.");
    }

    /**
     * Without names: marks this schema as required where an object places it. With names: adds them
     * to the `required` keyword, which may hold names of properties already marked. `with('required', [...])` replaces it.
     *
     * PHP cannot tell `required(...$names)` with an empty list from `required()`: it marks the schema. Guard a list that
     * may be empty.
     */
    public function required(string ...$names): self
    {
        foreach (array_keys($names) as $key) {
            if (is_string($key)) {
                throw new \Error("Unknown named parameter \$$key: Schema::required() takes property names by position.");
            }
        }
        if ($names !== []) {
            return $this->with('required', array_values(array_unique([...($this->keywords['required'] ?? []), ...array_values($names)])));
        }
        $copy = clone $this;
        $copy->requiredInParent = true;
        return $copy;
    }

    /**
     * Marks this schema as allowing JSON null as well; the verdict on every other value stays the same. The order of
     * this call and the other methods makes no difference: those act on the keywords as given, and null is allowed when
     * the schema is read or written. Whether the value has to be present is still said by `required()`.
     */
    public function nullable(): self
    {
        self::atMost(0, func_num_args(), 'nullable');
        $copy = clone $this;
        $copy->nullable = true;
        return $copy;
    }

    /**
     * This schema as it is read and written, with the `nullable()` mark turned into keywords.
     *
     * Where only `type` keeps null out, `null` joins the type. Where another keyword does, or may (a `$ref`), the
     * constraints move into an `anyOf` beside `{"type": "null"}`; identifiers, `$defs` and annotations stay on the
     * outside. A schema that allows null already keeps its keywords.
     */
    private function emitted(): self
    {
        if (!$this->nullable) {
            return $this;
        }
        $copy = clone $this;
        $copy->nullable = false;
        if ($copy->allowsNull() === true) {
            return $copy;
        }
        if ($this->boolean === false) {
            $copy->boolean = null;
            return $copy->with('type', 'null');
        }
        if ($copy->has('type') && $copy->without('type')->allowsNull() === true) {
            return $copy->with('type', [...(array) $this->keywords['type'], 'null']);
        }
        $constraints = new self();
        foreach ($this->keywords as $keyword => $value) {
            if (!self::isDescriptive((string) $keyword)) {
                $constraints->keywords[$keyword] = $value;
                unset($copy->keywords[$keyword]);
            }
        }
        return $copy->with('anyOf', [$constraints, self::startNull()]);
    }

    /**
     * Whether this schema allows null, or null where the document alone does not say: a reference, a named check, a
     * schema chosen or computed from other values.
     */
    private function allowsNull(): ?bool
    {
        if ($this->nullable) {
            return true;
        }
        if ($this->boolean !== null) {
            return $this->boolean;
        }
        $verdicts = [];
        foreach ($this->keywords as $keyword => $value) {
            $verdicts[] = match ($keyword) {
                'type' => in_array('null', (array) $value, true),
                'enum' => in_array(null, (array) $value, true),
                'const' => $value === null,
                'allOf' => self::every(self::branches($value)),
                'anyOf' => self::negate(self::every(array_map(self::negate(...), self::branches($value)))),
                'oneOf' => self::exactlyOne(self::branches($value)),
                'not' => self::negate(self::branches([$value])[0]),
                'if' => $this->conditionalAllowsNull(),
                '$ref', 'portable-typeBy', 'portable-refine', 'portable-check', 'portable-compare' => null,
                // Every other keyword describes, or constrains only strings, numbers, arrays or objects.
                default => true,
            };
        }
        return self::every($verdicts);
    }

    private function conditionalAllowsNull(): ?bool
    {
        [$if, $then, $else] = self::branches([$this->keywords['if'], $this->keywords['then'] ?? true, $this->keywords['else'] ?? true]);
        return match ($if) {
            true => $then,
            false => $else,
            null => $then === $else ? $then : null,
        };
    }

    /**
     * What each schema of a keyword's value says about null.
     *
     * @return list<bool|null>
     */
    private static function branches(mixed $schemas): array
    {
        return array_map(
            static fn (mixed $schema): ?bool => is_bool($schema) ? $schema : ($schema instanceof self ? $schema->allowsNull() : null),
            is_array($schemas) ? array_values($schemas) : [null],
        );
    }

    /**
     * @param list<bool|null> $verdicts
     */
    private static function every(array $verdicts): ?bool
    {
        return in_array(false, $verdicts, true) ? false : (in_array(null, $verdicts, true) ? null : true);
    }

    /**
     * @param list<bool|null> $verdicts
     */
    private static function exactlyOne(array $verdicts): ?bool
    {
        $allowed = count(array_keys($verdicts, true, true));
        return $allowed > 1 ? false : (in_array(null, $verdicts, true) ? null : $allowed === 1);
    }

    private static function negate(?bool $verdict): ?bool
    {
        return $verdict === null ? null : !$verdict;
    }

    private static function isDescriptive(string $keyword): bool
    {
        // A keyword outside the vocabulary, kept by `from()`, asserts nothing.
        return in_array($keyword, self::DESCRIPTIVE, true) || str_starts_with($keyword, 'x-') || Keywords::shape($keyword) === null;
    }

    /**
     * Adds properties, keeping the ones already declared, and lists the ones marked `required()`. A property of the same
     * name is replaced; its name stays in `required` if it was there, since `required('name')` may have put it there.
     *
     * @param array<array-key, Schema|array|bool> $properties a name of digits is an integer key in PHP
     */
    public function properties(array $properties): self
    {
        self::atMost(1, func_num_args(), 'properties');
        $properties = array_map(self::startFrom(...), $properties);
        return $this->with('properties', array_replace($this->keywords['properties'] ?? [], $properties))->listing($properties);
    }

    /**
     * Adds one property, as `properties()` does.
     */
    public function property(string $name, self|array|bool $schema): self
    {
        self::atMost(2, func_num_args(), 'property');
        return $this->properties([$name => $schema]);
    }

    /**
     * A named schema under `$defs`, referenced as `Schema::of('#/$defs/name')`. Added to the ones already given; a
     * definition of the same name is replaced. `defs()` sets them all.
     */
    public function def(string $name, self|array|bool $schema): self
    {
        self::atMost(2, func_num_args(), 'def');
        return $this->with('$defs', array_replace($this->keywords['$defs'] ?? [], [$name => $schema]));
    }

    /**
     * A named check (`portable-check`), added to the ones already declared. A check of the same name is replaced, options
     * included.
     *
     * @param array<string, mixed> $options
     */
    public function check(string $name, array $options = []): self
    {
        self::atMost(2, func_num_args(), 'check');
        return $this->with('portable-check', array_replace((array) ($this->keywords['portable-check'] ?? []), [$name => (object) $options]));
    }

    /**
     * The schema of this value chosen by other values (`portable-typeBy`).
     *
     * @param array<string, string> $source template variables to Relative JSON Pointers; `Location` spells them
     */
    public function typeBy(string $href, array $source, ?string $fallback = null): self
    {
        self::atMost(3, func_num_args(), 'typeBy');
        $value = ['href' => $href, 'source' => (object) $source];
        if ($fallback !== null) {
            $value['fallback'] = $fallback;
        }
        return $this->with('portable-typeBy', $value);
    }

    /**
     * A computed narrowing of this schema by a provider (`portable-refine`).
     *
     * @param array<string, string> $source
     */
    public function refine(string $provider, array $source): self
    {
        self::atMost(2, func_num_args(), 'refine');
        return $this->with('portable-refine', ['provider' => $provider, 'source' => (object) $source]);
    }

    /**
     * A rule against another value (`portable-compare`): this value $op the value at $pointer.
     */
    public function compare(string $op, string $pointer): self
    {
        self::atMost(2, func_num_args(), 'compare');
        return $this->with('portable-compare', ['op' => $op, 'pointer' => $pointer]);
    }

    /**
     * UI hints (`x-portable-ui`), merged with the ones already given: `$options` and `$groups` add to theirs by name, and
     * a later value for the same name, or for another hint, replaces the earlier one.
     *
     * `$groups` goes on the object whose properties name the groups by `$group`: a map from group name to
     * `['label' => string, 'description' => ?string, 'widget' => ?string, 'options' => ?array, 'weight' => ?number]`,
     * with `label` required.
     *
     * @param array<string, mixed>|null $options
     * @param list<string>|null $fallback
     * @param array<string, array<string, mixed>>|null $groups
     */
    public function ui(?string $widget = null, ?array $options = null, ?array $fallback = null, ?string $group = null, int|float|null $weight = null, ?array $groups = null): self
    {
        self::atMost(6, func_num_args(), 'ui');
        $given = array_filter(compact('widget', 'options', 'fallback', 'group', 'weight', 'groups'), fn ($v) => $v !== null);
        if ($given === []) {
            throw new \InvalidArgumentException('Schema::ui() was given no hint.');
        }
        $ui = (array) ($this->keywords['x-portable-ui'] ?? []);
        foreach (['options', 'groups'] as $map) {
            if (isset($given[$map], $ui[$map])) {
                $given[$map] = array_replace((array) $ui[$map], $given[$map]);
            }
        }
        return $this->with('x-portable-ui', array_merge($ui, $given));
    }

    /**
     * A data source for forms (`x-portable-links`), added to the ones already given. `links()` sets them all.
     *
     * @param array<string, string>|null $source
     */
    public function link(string $rel, string $href, ?array $source = null): self
    {
        self::atMost(3, func_num_args(), 'link');
        $link = ['rel' => $rel, 'href' => $href];
        if ($source !== null) {
            $link['source'] = (object) $source;
        }
        return $this->with('x-portable-links', [...($this->keywords['x-portable-links'] ?? []), $link]);
    }

    /**
     * A custom message source text for an error code (`x-portable-messages`), added to the ones already given. A
     * message for the same code is replaced. `messages()` sets them all.
     */
    public function message(string $code, string|\Stringable $text): self
    {
        self::atMost(2, func_num_args(), 'message');
        return $this->with('x-portable-messages', array_replace((array) ($this->keywords['x-portable-messages'] ?? []), [$code => $text]));
    }

    /**
     * States that this property cannot change after its instance is created (`x-portable-immutable`): a value stays as
     * it was, null included, and a property left out stays absent. An annotation: a validator sees one document and
     * asserts nothing, the host refuses the change when it writes. The property can still be set at creation, so
     * `readOnly` is not written. `immutable(false)` writes `false`, which says the same as leaving the keyword out.
     */
    public function immutable(bool $immutable = true): self
    {
        self::atMost(1, func_num_args(), 'immutable');
        return $this->with('x-portable-immutable', $immutable);
    }

    /**
     * Where a host obtains values of this object's properties (`x-portable-bind`): a map from a direct property name to
     * a Relative JSON Pointer, counted from this object's location; `Location` spells them. Added to the ones already
     * given; a binding of the same property is replaced. `with('x-portable-bind', [...])` replaces them all.
     *
     * An annotation: a validator fills and compares nothing. Bind where the object is used, since the pointer depends on
     * what is around it.
     *
     * @param array<array-key, string> $bindings a name of digits is an integer key in PHP
     */
    public function bind(array $bindings): self
    {
        self::atMost(1, func_num_args(), 'bind');
        if ($bindings === []) {
            throw new \InvalidArgumentException('Schema::bind() was given no binding.');
        }
        foreach ($bindings as $property => $pointer) {
            if (!is_string($pointer)) {
                throw new \InvalidArgumentException("The binding of $property is " . get_debug_type($pointer) . ', not a Relative JSON Pointer.');
            }
            Location::pointer($pointer);
        }
        return $this->with('x-portable-bind', array_replace((array) ($this->keywords['x-portable-bind'] ?? []), $bindings));
    }

    /**
     * A host annotation: an `x-` keyword the validator ignores, e.g. what a form layer records for itself.
     */
    public function annotation(string $name, mixed $value): self
    {
        self::atMost(2, func_num_args(), 'annotation');
        if (!str_starts_with($name, 'x-')) {
            throw new \InvalidArgumentException("An annotation keyword starts with x-, $name does not.");
        }
        return $this->with($name, $value);
    }

    /**
     * A conditional on this object: when every named property equals its value, $then applies, else $else.
     * Written as `if`/`then`/`else` in `allOf`, the one spelling every validator reads.
     *
     * @param array<string, mixed> $equals
     */
    public function when(array $equals, self|array|bool $then, self|array|bool|null $else = null): self
    {
        self::atMost(3, func_num_args(), 'when');
        // Fresh schemas: a branch holds nothing of this one.
        $constants = array_map(static fn (mixed $value): self => (new self())->with('const', $value), $equals);
        $if = self::startObject($constants)->without('type')->required(...array_map(strval(...), array_keys($equals)));
        $conditional = (new self())->with('if', $if)->with('then', $then);
        if ($else !== null) {
            $conditional = $conditional->with('else', $else);
        }
        return $this->with('allOf', [...($this->keywords['allOf'] ?? []), $conditional]);
    }

    // Reading. A schema marked `nullable()` reads as the document it writes.

    /**
     * Whether $keyword is held. Any name can be asked for: a document read may hold keywords outside the vocabulary.
     */
    public function has(string $keyword): bool
    {
        self::atMost(1, func_num_args(), 'has');
        return array_key_exists($keyword, $this->emitted()->keywords);
    }

    /**
     * The keyword's value as held: a Schema, a list or map of them, or the JSON value.
     */
    public function get(string $keyword): mixed
    {
        self::atMost(1, func_num_args(), 'get');
        return $this->emitted()->keywords[$keyword] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        self::atMost(0, func_num_args(), 'all');
        return $this->emitted()->keywords;
    }

    public function isBoolean(): bool
    {
        self::atMost(0, func_num_args(), 'isBoolean');
        return $this->emitted()->boolean !== null;
    }

    public function isRequired(): bool
    {
        self::atMost(0, func_num_args(), 'isRequired');
        return $this->requiredInParent;
    }

    // Writing.

    /**
     * The schema in the JSON data model: objects as \stdClass, schemas as nested documents, translatable strings
     * rendered. What `Registry::add()` and `Validator` take.
     */
    public function toDocument(): \stdClass|bool
    {
        self::atMost(0, func_num_args(), 'toDocument');
        $schema = $this->emitted();
        if ($schema->boolean !== null) {
            return $schema->boolean;
        }
        $document = new \stdClass();
        foreach ($schema->keywords as $keyword => $value) {
            $written = self::write($keyword === 'x-portable-ui' ? self::uiMaps($value) : $value);
            // A map of names is an object even when its names look like indexes.
            if (($keyword === 'x-portable-bind' || Keywords::shape($keyword) === Keywords::SCHEMA_MAP) && is_array($written)) {
                $written = (object) $written;
            }
            $document->{$keyword} = $written;
        }
        return $document;
    }

    /**
     * UI hints with their maps as objects, which PHP holds as arrays: an empty one would be written as a list.
     */
    private static function uiMaps(mixed $ui): mixed
    {
        if (!is_array($ui) && !$ui instanceof \stdClass) {
            return $ui;
        }
        $ui = (array) $ui;
        foreach (['options', 'groups'] as $map) {
            if (is_array($ui[$map] ?? null)) {
                $ui[$map] = (object) ($map === 'groups' ? array_map(self::uiMaps(...), $ui[$map]) : $ui[$map]);
            }
        }
        return (object) $ui;
    }

    /**
     * The root document: `$schema` names the dialect and comes first, then `$id`, `title` and `description`, the
     * head every schema file starts with; the rest keeps its authoring order.
     */
    public function document(): \stdClass
    {
        self::atMost(0, func_num_args(), 'document');
        $document = $this->toDocument();
        if (!$document instanceof \stdClass) {
            throw new \LogicException('A boolean schema is not a document.');
        }
        $ordered = new \stdClass();
        $ordered->{'$schema'} = $document->{'$schema'} ?? self::DIALECT;
        foreach (['$id', 'title', 'description'] as $head) {
            if (isset($document->{$head})) {
                $ordered->{$head} = $document->{$head};
            }
        }
        foreach ((array) $document as $keyword => $value) {
            $ordered->{$keyword} ??= $value;
        }
        return $ordered;
    }

    private static function write(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->toDocument();
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if ($value instanceof \stdClass) {
            $copy = new \stdClass();
            foreach ((array) $value as $name => $item) {
                $copy->{$name} = self::write($item);
            }
            return $copy;
        }
        if (is_array($value)) {
            $written = array_map(self::write(...), $value);
            return array_is_list($value) ? $written : (object) $written;
        }
        return $value;
    }

    public function jsonSerialize(): \stdClass|bool
    {
        self::atMost(0, func_num_args(), 'jsonSerialize');
        return $this->toDocument();
    }

    /**
     * The document as JSON, for fixtures and diffs.
     */
    public function toJson(): string
    {
        self::atMost(0, func_num_args(), 'toJson');
        return json_encode($this->toDocument(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
