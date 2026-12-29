<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Keywords;
use PortableSchema\Builder\Schema;
use PortableSchema\Json;
use PortableSchema\Registry;
use PortableSchema\Validator;

/**
 * A declaration means the same whichever way it reaches the schema: by its method, by `with()`, by `keywords()`, or on
 * a schema read from a document.
 */
final class RoutesTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(array<string, Schema>): Schema}>
     */
    public static function routes(): iterable
    {
        yield 'object' => [static fn (array $p) => Schema::object($p)];
        yield 'properties' => [static fn (array $p) => Schema::object()->properties($p)];
        yield 'property' => [static fn (array $p) => Schema::object()->property('a', $p['a'])->property('b', $p['b'])];
        yield 'with' => [static fn (array $p) => Schema::object()->with('properties', $p)];
        yield 'keywords' => [static fn (array $p) => Schema::keywords(['type' => 'object', 'properties' => $p])];
    }

    /**
     * @param \Closure(array<string, Schema>): Schema $build
     */
    #[DataProvider('routes')]
    public function testAMarkedPropertyIsListed(\Closure $build): void
    {
        $object = $build(['a' => Schema::string()->required(), 'b' => Schema::string()]);
        $expected = '{"type":"object","properties":{"a":{"type":"string"},"b":{"type":"string"}},"required":["a"]}';
        self::assertSame($expected, self::json($object));
        self::assertSame('{"$defs":{"x":' . $expected . '}}', self::json(Schema::any()->def('x', $object)));
        self::assertSame('{"$defs":{"x":' . $expected . '}}', self::json(Schema::any()->defs(['x' => $object])));
    }

    public function testListedNamesStay(): void
    {
        $a = Schema::string()->required();
        self::assertSame(['b', 'a'], Schema::object()->required('b')->with('properties', ['a' => $a])->get('required'));
        self::assertSame(['b', 'a'], Schema::keywords(['required' => ['b'], 'properties' => ['a' => $a]])->get('required'));
        self::assertSame(['b', 'a'], Schema::keywords(['properties' => ['a' => $a], 'required' => ['b']])->get('required'));
        self::assertSame(['403'], Schema::object()->with('properties', ['403' => $a])->get('required'));
    }

    /**
     * `with('required', ...)` states the whole list; writing the same properties back does not undo it.
     */
    public function testWritingPropertiesBackKeepsTheList(): void
    {
        $object = Schema::object(['a' => Schema::string()->required(), 'b' => true])->with('required', ['b']);
        self::assertSame(['b'], $object->with('properties', $object->get('properties'))->get('required'));
        self::assertSame(['b', 'c'], $object->with('properties', $object->get('properties') + ['c' => Schema::string()->required()])->get('required'));
        self::assertFalse($object->without('required')->with('properties', $object->get('properties'))->has('required'));
    }

    /**
     * `from()` keeps the keywords it is given and adds none: the `required` of a document is the one it states.
     */
    public function testReadingAddsNothing(): void
    {
        $object = Schema::object(['a' => Schema::string()->required()])->without('required');
        self::assertSame(self::json($object), self::json(Schema::from($object->all())));
        self::assertFalse(Schema::from(['properties' => ['a' => Schema::string()->required()]])->has('required'));
    }

    public function testMethodsBuildOnASchemaReadFromADocument(): void
    {
        $document = '{"type":"object","properties":{"a":{"type":"string"}},"required":["a"],"$defs":{"d":{"type":"string"}},'
            . '"allOf":[{"minProperties":1}],"portable-check":{"t:one":{"x":1},"t:two":{}},"x-portable-messages":{"type":"one"},'
            . '"x-portable-links":[{"rel":"a","href":"/a"}],"x-portable-ui":{"options":{"open":true},"groups":{"g":{"label":"G"}}}}';
        $calls = [
            static fn (Schema $s): Schema => $s->check('t:three')->check('t:one', ['y' => 2]),
            static fn (Schema $s): Schema => $s->message('enum', 'two')->message('type', 'other'),
            static fn (Schema $s): Schema => $s->ui(widget: 'w', options: ['help' => 'H'], groups: ['h' => ['label' => 'H']]),
            static fn (Schema $s): Schema => $s->link('b', '/b', ['q' => '0']),
            static fn (Schema $s): Schema => $s->def('e', true)->def('d', Schema::integer()),
            static fn (Schema $s): Schema => $s->property('b', Schema::string()->required())->property('a', Schema::integer()),
            static fn (Schema $s): Schema => $s->required('b', 'a'),
            static fn (Schema $s): Schema => $s->when(['a' => 'x'], true)->allOf([true]),
        ];
        $built = Schema::object(['a' => Schema::string()->required()])->def('d', Schema::string())->allOf([['minProperties' => 1]])
            ->check('t:one', ['x' => 1])->check('t:two')->message('type', 'one')->link('a', '/a')
            ->ui(options: ['open' => true], groups: ['g' => ['label' => 'G']]);
        $read = Schema::from(json_decode($document));
        foreach ($calls as $i => $call) {
            self::assertSame(self::json($call($built)), self::json($call($read)), "call $i");
        }
        self::assertSame('{"t:one":{"y":2},"t:two":{},"t:three":{}}', json_encode($calls[0]($read)->toDocument()->{'portable-check'}));
    }

    public function testEmptyUiHintsAreObjects(): void
    {
        self::assertSame('{"x-portable-ui":{}}', self::json(Schema::any()->with('x-portable-ui', [])));
        self::assertSame('{"x-portable-ui":{"options":{}}}', self::json(Schema::any()->ui(options: [])));
        $schema = Schema::any()->ui(groups: [])->ui(widget: 'w', fallback: []);
        self::assertSame('{"x-portable-ui":{"groups":{},"widget":"w","fallback":[]}}', self::json($schema));
        $group = Schema::any()->ui(options: [], groups: ['g' => ['label' => 'G', 'options' => []]]);
        self::assertSame('{"x-portable-ui":{"options":{},"groups":{"g":{"label":"G","options":{}}}}}', self::json($group));
        new Validator(Registry::withTypes()->add($group->id('test:ui')->document()));
    }

    public function testUiWithoutAHintIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema::ui() was given no hint.');
        Schema::any()->ui();
    }

    /**
     * `Keywords::LISTS` is the vocabulary's: every keyword whose value is, or can be, a list of values.
     */
    public function testTheListKeywordsAreTheVocabularys(): void
    {
        $isList = static function (\stdClass $schema) use (&$isList): bool {
            return ($schema->type ?? null) === 'array' || str_ends_with($schema->{'$ref'} ?? '', '/stringArray')
                || array_filter($schema->anyOf ?? [], $isList) !== [];
        };
        $lists = [];
        $root = __DIR__ . '/../../..';
        foreach ([...glob($root . '/php/resources/json-schema-2020-12/*.json'), $root . '/spec/v1/vocab.json'] as $file) {
            foreach ((array) (Json::decodeFile($file)->properties ?? []) as $keyword => $schema) {
                if ($schema instanceof \stdClass && isset(Keywords::TABLE[$keyword]) && $isList($schema)) {
                    $lists[] = $keyword;
                }
            }
        }
        self::assertEqualsCanonicalizing(array_values(array_unique($lists)), Keywords::LISTS);
    }

    public function testAListOfValuesIsReindexed(): void
    {
        $values = ['enum' => ['a', 'b'], 'examples' => ['a', 'b'], 'required' => ['a', 'b'], 'type' => ['string', 'null'], 'x-portable-links' => [], 'x-portable-unchecked' => ['a', 'b']];
        self::assertEqualsCanonicalizing(Keywords::LISTS, array_keys($values));
        foreach ($values as $keyword => $list) {
            $keyed = [];
            foreach ($list as $i => $value) {
                $keyed["k$i"] = $value;
            }
            self::assertSame(json_encode([$keyword => $list]), self::json(Schema::any()->with($keyword, $keyed)), $keyword);
        }
        self::assertSame('{"type":"string"}', self::json(Schema::any()->with('type', 'string')));
        self::assertSame('{"default":{"x":"a"}}', self::json(Schema::any()->default(['x' => 'a'])), 'A value is kept as given');
    }

    public function testAMisspelledKeywordIsAskedForAsGiven(): void
    {
        $read = Schema::from(['unknown' => 1]);
        self::assertTrue($read->has('unknown'));
        self::assertSame('{}', self::json($read->without('unknown')));
        self::assertFalse($read->has('minLenght'));
    }

    public function testRequiredWithoutNamesMarksTheSchema(): void
    {
        self::assertTrue(Schema::object()->required(...[])->isRequired());
    }

    /**
     * @return iterable<string, array{\Closure(): Schema, class-string<\Throwable>, string}>
     */
    public static function refused(): iterable
    {
        yield 'a marked list item' => [static fn () => Schema::list(Schema::string()->required()), \InvalidArgumentException::class, 'Schema::list(...)->required()'];
        yield 'a marked map value' => [static fn () => Schema::map(values: Schema::string()->required()), \InvalidArgumentException::class, 'Schema::map(...)->required()'];
        yield 'a named argument to required' => [static fn () => Schema::object()->required(foo: 'a'), \Error::class, 'Unknown named parameter $foo: Schema::required() takes property names by position.'];
        yield 'a named argument after a name' => [static fn () => Schema::object()->required('a', foo: 'b'), \Error::class, 'Unknown named parameter $foo'];
    }

    /**
     * @param \Closure(): Schema $call
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('refused')]
    public function testACallThatSaysNothingUsefulIsRefused(\Closure $call, string $class, string $message): void
    {
        $this->expectException($class);
        $this->expectExceptionMessage($message);
        $call();
    }

    public function testAListAndAMapAreMarkedThemselves(): void
    {
        $object = Schema::object(['l' => Schema::list(Schema::string())->required(), 'm' => Schema::map(Schema::object(['a' => Schema::string()->required()]))->required()]);
        self::assertSame(['l', 'm'], $object->get('required'));
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
