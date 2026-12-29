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
 * `enum`, `const`, `allOf`, `anyOf` and `oneOf` are starting points, static: on a schema that exists they are
 * `with('enum', ...)` and so on. PHP lets a static method be called on an instance and then drops the instance, so
 * `Schema::string()->enum([...])` would lose the `type`; `__call` refuses nothing here because the static method is
 * found first. `KeywordsTest` pins which keywords are static.
 *
 * @method self id(string $id)
 * @method self schema(string $dialect)
 * @method self ref(string $ref)
 * @method self anchor(string $anchor)
 * @method self comment(string $comment)
 * @method self defs(array $schemas)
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
 * @method self links(array $links)
 * @method self messages(array $messages)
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

    /** Keywords that identify or describe a schema and reject no value; `emitted()` leaves them on the outside, with every `x-` keyword. */
    private const DESCRIPTIVE = [
        '$id', '$schema', '$anchor', '$comment', '$defs',
        'title', 'description', 'default', 'deprecated', 'readOnly', 'writeOnly', 'examples',
        'contentMediaType', 'contentEncoding', 'contentSchema',
    ];

    private function __construct()
    {
    }

    // Starting points.

    /**
     * The empty schema: any value.
     */
    public static function any(): self
    {
        return new self();
    }

    /**
     * A reference to a schema by id: a type of the library (`portable:label`), a registry schema, `#/$defs/name`,
     * or a class carrying `#[Document]`, given by name: `Schema::of(PhoneNumber::class)` is its id.
     */
    public static function of(string $ref): self
    {
        return (new self())->with('$ref', ClassReader::id($ref) ?? $ref);
    }

    /**
     * A boolean schema: `true` allows everything, `false` nothing.
     */
    public static function boolean(bool $allows): self
    {
        $schema = new self();
        $schema->boolean = $allows;
        return $schema;
    }

    public static function string(): self
    {
        return (new self())->with('type', 'string');
    }

    public static function integer(): self
    {
        return (new self())->with('type', 'integer');
    }

    public static function number(): self
    {
        return (new self())->with('type', 'number');
    }

    public static function bool(): self
    {
        return (new self())->with('type', 'boolean');
    }

    public static function null(): self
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
    public static function object(array $properties = []): self
    {
        $schema = (new self())->with('type', 'object');
        return $properties === [] ? $schema : $schema->properties($properties);
    }

    /**
     * A list whose items match one schema.
     */
    public static function list(self|array|bool $items): self
    {
        return (new self())->with('type', 'array')->with('items', $items);
    }

    /**
     * A map from any name to values of one schema.
     */
    public static function map(self|array|bool $values): self
    {
        return (new self())->with('type', 'object')->with('additionalProperties', $values);
    }

    /**
     * @param list<Schema|array|bool> $schemas
     */
    public static function anyOf(array $schemas): self
    {
        return (new self())->with('anyOf', $schemas);
    }

    /**
     * @param list<Schema|array|bool> $schemas
     */
    public static function oneOf(array $schemas): self
    {
        return (new self())->with('oneOf', $schemas);
    }

    /**
     * @param list<Schema|array|bool> $schemas
     */
    public static function allOf(array $schemas): self
    {
        return (new self())->with('allOf', $schemas);
    }

    /**
     * @param list<mixed> $values
     */
    public static function enum(array $values): self
    {
        return (new self())->with('enum', array_values($values));
    }

    public static function const(mixed $value): self
    {
        return (new self())->with('const', $value);
    }

    /**
     * A labeled list of allowed values: a `oneOf` of `const` + `title` branches, the shape of a catalog
     * (docs/decisions/0006-catalogs-as-labeled-oneof.md).
     *
     * @param array<int|string, string|\Stringable> $titles value to title
     */
    public static function options(array $titles): self
    {
        $branches = [];
        foreach ($titles as $value => $title) {
            $branches[] = self::const($value)->with('title', $title);
        }
        return self::oneOf($branches);
    }

    /**
     * A schema from a keyword map, e.g. `Schema::keywords(['type' => 'string', 'minLength' => 1])`.
     *
     * @param array<string, mixed> $keywords
     */
    public static function keywords(array $keywords): self
    {
        $schema = new self();
        foreach ($keywords as $keyword => $value) {
            $schema = $schema->with($keyword, $value);
        }
        return $schema;
    }

    /**
     * Reads a schema document. Every keyword is kept, known or not, so a document reads and writes back unchanged.
     */
    public static function from(\stdClass|array|bool|self $document): self
    {
        if ($document instanceof self) {
            return $document;
        }
        if (is_bool($document)) {
            return self::boolean($document);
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
            Keywords::SCHEMA => is_bool($value) || $value instanceof \stdClass || is_array($value) ? self::from($value) : $value,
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
     * @throws \InvalidArgumentException for a keyword outside the vocabulary or refused by the profile
     */
    public function with(string $keyword, mixed $value): self
    {
        if (in_array($keyword, Keywords::REFUSED, true)) {
            throw new \InvalidArgumentException("The profile refuses $keyword.");
        }
        $shape = Keywords::shape($keyword);
        if ($shape === null) {
            throw new \InvalidArgumentException("$keyword is not a Portable Schema keyword. Host annotations start with x-.");
        }
        $copy = clone $this;
        $copy->keywords[$keyword] = match ($shape) {
            Keywords::SCHEMA => self::from($value),
            Keywords::SCHEMA_MAP => array_map(self::from(...), $value),
            Keywords::SCHEMA_LIST => array_map(self::from(...), array_values($value)),
            default => $value,
        };
        return $copy;
    }

    /**
     * This schema without $keyword.
     */
    public function without(string $keyword): self
    {
        $copy = clone $this;
        unset($copy->keywords[$keyword]);
        return $copy;
    }

    /**
     * @param list<mixed> $arguments
     */
    public function __call(string $method, array $arguments): self
    {
        $keyword = Keywords::keyword($method);
        if ($keyword === null) {
            throw new \BadMethodCallException("Schema::$method() is not a keyword method.");
        }
        if (count($arguments) !== 1) {
            throw new \ArgumentCountError("Schema::$method() takes the keyword's value as its one argument.");
        }
        return $this->with($keyword, $arguments[0]);
    }

    /**
     * Without names: marks this schema as required where an object places it. With names: the `required` keyword.
     */
    public function required(string ...$names): self
    {
        if ($names !== []) {
            return $this->with('required', array_values($names));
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
        if ($this->boolean === null && $copy->has('type') && $copy->without('type')->allowsNull() === true) {
            return $copy->with('type', [...(array) $this->keywords['type'], 'null']);
        }
        $constraints = new self();
        foreach ($this->keywords as $keyword => $value) {
            if (!self::isDescriptive((string) $keyword)) {
                $constraints->keywords[$keyword] = $value;
                unset($copy->keywords[$keyword]);
            }
        }
        if ($this->boolean === false) {
            // Nothing but null: `false` has no constraints to keep.
            $copy->boolean = null;
            return $copy->with('type', 'null');
        }
        return $copy->with('anyOf', [$constraints, self::null()]);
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
     * Adds properties, keeping the ones already declared, and lists the ones marked `required()`.
     *
     * @param array<array-key, Schema|array|bool> $properties a name of digits is an integer key in PHP
     */
    public function properties(array $properties): self
    {
        $all = $this->keywords['properties'] ?? [];
        $required = $this->keywords['required'] ?? [];
        foreach ($properties as $name => $property) {
            $property = self::from($property);
            $all[$name] = $property;
            // PHP holds a name of digits as an integer key; `required` lists names.
            if ($property->requiredInParent && !in_array((string) $name, $required, true)) {
                $required[] = (string) $name;
            }
        }
        $copy = $this->with('properties', $all);
        return $required === [] ? $copy : $copy->with('required', $required);
    }

    public function property(string $name, self|array|bool $schema): self
    {
        return $this->properties([$name => $schema]);
    }

    /**
     * A named schema under `$defs`, referenced as `Schema::of('#/$defs/name')`.
     */
    public function def(string $name, self|array|bool $schema): self
    {
        return $this->with('$defs', ($this->keywords['$defs'] ?? []) + [$name => self::from($schema)]);
    }

    /**
     * A named check (`portable-check`), added to the ones already declared.
     *
     * @param array<string, mixed> $options
     */
    public function check(string $name, array $options = []): self
    {
        $checks = $this->keywords['portable-check'] ?? [];
        $checks[$name] = (object) $options;
        return $this->with('portable-check', $checks);
    }

    /**
     * The schema of this value chosen by other values (`portable-typeBy`).
     *
     * @param array<string, string> $source template variables to Relative JSON Pointers; `Location` spells them
     */
    public function typeBy(string $href, array $source, ?string $fallback = null): self
    {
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
        return $this->with('portable-refine', ['provider' => $provider, 'source' => (object) $source]);
    }

    /**
     * A rule against another value (`portable-compare`): this value $op the value at $pointer.
     */
    public function compare(string $op, string $pointer): self
    {
        return $this->with('portable-compare', ['op' => $op, 'pointer' => $pointer]);
    }

    /**
     * UI hints (`x-portable-ui`), merged with the ones already given.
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
        $given = array_filter(compact('widget', 'options', 'fallback', 'group', 'weight', 'groups'), fn ($v) => $v !== null);
        $ui = array_merge((array) ($this->keywords['x-portable-ui'] ?? []), $given);
        return $this->with('x-portable-ui', $ui);
    }

    /**
     * A data source for forms (`x-portable-links`), added to the ones already given.
     *
     * @param array<string, string>|null $source
     */
    public function link(string $rel, string $href, ?array $source = null): self
    {
        $link = ['rel' => $rel, 'href' => $href];
        if ($source !== null) {
            $link['source'] = (object) $source;
        }
        return $this->with('x-portable-links', [...($this->keywords['x-portable-links'] ?? []), $link]);
    }

    /**
     * A custom message source text for an error code (`x-portable-messages`).
     */
    public function message(string $code, string|\Stringable $text): self
    {
        return $this->with('x-portable-messages', ($this->keywords['x-portable-messages'] ?? []) + [$code => $text]);
    }

    /**
     * States that this property cannot change after its instance is created (`x-portable-immutable`): a value stays as
     * it was, null included, and a property left out stays absent. An annotation: a validator sees one document and
     * asserts nothing, the host refuses the change when it writes. The property can still be set at creation, so
     * `readOnly` is not written. `immutable(false)` writes `false`, which says the same as leaving the keyword out.
     */
    public function immutable(bool $immutable = true): self
    {
        return $this->with('x-portable-immutable', $immutable);
    }

    /**
     * A host annotation: an `x-` keyword the validator ignores, e.g. what a form layer records for itself.
     */
    public function annotation(string $name, mixed $value): self
    {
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
        $if = self::object(array_map(self::const(...), $equals))->without('type')->required(...array_map(strval(...), array_keys($equals)));
        $conditional = self::any()->with('if', $if)->with('then', $then);
        if ($else !== null) {
            $conditional = $conditional->with('else', $else);
        }
        return $this->with('allOf', [...($this->keywords['allOf'] ?? []), $conditional]);
    }

    // Reading. A schema marked `nullable()` reads as the document it writes.

    public function has(string $keyword): bool
    {
        return array_key_exists($keyword, $this->emitted()->keywords);
    }

    /**
     * The keyword's value as held: a Schema, a list or map of them, or the JSON value.
     */
    public function get(string $keyword): mixed
    {
        return $this->emitted()->keywords[$keyword] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->emitted()->keywords;
    }

    public function isBoolean(): bool
    {
        return $this->emitted()->boolean !== null;
    }

    public function isRequired(): bool
    {
        return $this->requiredInParent;
    }

    // Writing.

    /**
     * The schema in the JSON data model: objects as \stdClass, schemas as nested documents, translatable strings
     * rendered. What `Registry::add()` and `Validator` take.
     */
    public function toDocument(): \stdClass|bool
    {
        $schema = $this->emitted();
        if ($schema->boolean !== null) {
            return $schema->boolean;
        }
        $document = new \stdClass();
        foreach ($schema->keywords as $keyword => $value) {
            $written = self::write($value);
            // A map of schemas is an object even when its names look like indexes.
            if (Keywords::shape($keyword) === Keywords::SCHEMA_MAP && is_array($written)) {
                $written = (object) $written;
            }
            $document->{$keyword} = $written;
        }
        return $document;
    }

    /**
     * The root document: `$schema` names the dialect and comes first, then `$id`, `title` and `description`, the
     * head every schema file starts with; the rest keeps its authoring order.
     */
    public function document(): \stdClass
    {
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
        return $this->toDocument();
    }

    /**
     * The document as JSON, for fixtures and diffs.
     */
    public function toJson(): string
    {
        return json_encode($this->toDocument(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
