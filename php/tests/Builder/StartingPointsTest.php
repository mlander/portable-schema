<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Schema;
use PortableSchema\Registry;
use PortableSchema\Validator;

/**
 * `Schema::` starts a schema; `->` builds on the one at hand, or is refused. Neither ever drops what was declared.
 */
final class StartingPointsTest extends TestCase
{
    /**
     * The starting points an instance refuses: arguments by name, and the document.
     */
    private const FACTORIES = [
        'any' => [[], '{}'],
        'of' => [['ref' => 'portable:label'], '{"$ref":"portable:label"}'],
        'boolean' => [['allows' => false], 'false'],
        'string' => [[], '{"type":"string"}'],
        'integer' => [[], '{"type":"integer"}'],
        'number' => [[], '{"type":"number"}'],
        'bool' => [[], '{"type":"boolean"}'],
        'null' => [[], '{"type":"null"}'],
        'object' => [['properties' => ['a' => ['type' => 'string']]], '{"type":"object","properties":{"a":{"type":"string"}}}'],
        'list' => [['items' => ['type' => 'string']], '{"type":"array","items":{"type":"string"}}'],
        'map' => [['values' => true], '{"type":"object","additionalProperties":true}'],
        'keywords' => [['keywords' => ['type' => 'string', 'minLength' => 1]], '{"type":"string","minLength":1}'],
        'from' => [['document' => ['type' => 'string', 'unknown' => 1]], '{"type":"string","unknown":1}'],
    ];

    /**
     * The ones that build on an instance too: arguments by name, and the keyword written.
     */
    private const SHARED = [
        'enum' => [['values' => ['x' => 'a', 'y' => 'b']], '"enum":["a","b"]'],
        'const' => [['value' => null], '"const":null'],
        'allOf' => [['schemas' => [3 => ['minLength' => 1], 4 => true]], '"allOf":[{"minLength":1},true]'],
        'anyOf' => [['schemas' => [['minLength' => 1], false]], '"anyOf":[{"minLength":1},false]'],
        'oneOf' => [['schemas' => [['minLength' => 1]]], '"oneOf":[{"minLength":1}]'],
        'options' => [['titles' => ['a' => 'A', 1 => 'One']], '"oneOf":[{"const":"a","title":"A"},{"const":1,"title":"One"}]'],
    ];

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function factories(): iterable
    {
        foreach (self::FACTORIES as $method => [$arguments, $document]) {
            yield $method => [$method, $arguments, $document];
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function shared(): iterable
    {
        foreach (self::SHARED as $method => [$arguments, $keyword]) {
            yield $method => [$method, $arguments, $keyword];
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('factories')]
    public function testAFactoryStartsASchemaAndIsRefusedOnOne(string $method, array $arguments, string $document): void
    {
        self::assertSame($document, self::json(Schema::$method(...array_values($arguments))));
        self::assertSame($document, self::json(Schema::$method(...$arguments)), 'Named arguments');
        self::assertSame($document, self::json(Schema::$method(...)(...$arguments)), 'First-class callable');
        self::assertSame($document, self::json(call_user_func_array([Schema::class, $method], $arguments)), 'Array callable');

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage("$method() does not build on a schema. Use Schema::$method() to start a new schema.");
        Schema::string()->title('T')->$method(...$arguments);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('shared')]
    public function testASharedMethodStartsOrBuilds(string $method, array $arguments, string $keyword): void
    {
        $started = '{' . $keyword . '}';
        self::assertSame($started, self::json(Schema::$method(...array_values($arguments))));
        self::assertSame($started, self::json(Schema::$method(...$arguments)), 'Named arguments');
        self::assertSame($started, self::json(Schema::$method(...)(...$arguments)), 'First-class callable');

        $base = Schema::string()->title('T')->required();
        $expected = '{"type":"string","title":"T",' . $keyword . '}';
        foreach ([$base->$method(...array_values($arguments)), $base->$method(...$arguments), $base->$method(...)(...$arguments)] as $built) {
            self::assertSame($expected, self::json($built));
            self::assertTrue($built->isRequired());
        }
        self::assertSame('{"type":"string","title":"T"}', self::json($base), 'The original is unchanged');
    }

    /**
     * A public static method of the class would answer `$schema->name()` with no instance and no error, so there is
     * none but PHP's own hook. A new starting point goes into the lists that `__callStatic()` and `__call()` read.
     */
    public function testNoPublicStaticMethodBypassesTheInstance(): void
    {
        $class = new \ReflectionClass(Schema::class);
        $public = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            array_filter($class->getMethods(\ReflectionMethod::IS_STATIC), static fn (\ReflectionMethod $m): bool => $m->isPublic()),
        );
        self::assertSame(['__callStatic'], array_values($public));

        $listed = [...array_values($class->getConstant('STARTING_POINTS')), ...array_values($class->getConstant('SHARED'))];
        self::assertSame([...array_keys(self::FACTORIES), ...array_keys(self::SHARED)], $listed, 'Every starting point is covered here');
        preg_match_all('/@method static self (\w+)\(/', $class->getDocComment(), $declared);
        self::assertSame($listed, $declared[1], 'Every starting point is declared in the docblock');
        foreach ($listed as $method) {
            self::assertFalse($class->hasMethod($method), "$method() is reached through the magic methods only");
        }
    }

    public function testTheOrderOfAFluentEnumDoesNotMatter(): void
    {
        $a = Schema::string()->title('Field type')->required()->nullable()->immutable()->enum(['text', 'integer']);
        $b = Schema::string()->enum(['text', 'integer'])->title('Field type')->required()->nullable()->immutable();

        $documents = [];
        foreach ([$a, $b] as $property) {
            $object = Schema::object(['field_type' => $property]);
            self::assertSame(['field_type'], $object->get('required'));
            self::assertSame('Field type', $property->get('title'));
            self::assertTrue($property->get('x-portable-immutable'));
            self::assertSame('{"type":"string","enum":["text","integer"]}', self::json($property->get('anyOf')[0]));
            foreach (['{"field_type":null}' => true, '{"field_type":"text"}' => true, '{"field_type":"integer"}' => true, '{}' => false, '{"field_type":"other"}' => false, '{"field_type":1}' => false] as $data => $valid) {
                self::assertSame($valid, self::accepts($object, $data), $data);
            }
            $documents[] = json_decode($object->toJson(), true);
        }
        self::assertEquals($documents[0], $documents[1]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('shared')]
    public function testTheMarksHoldForEverySharedMethod(string $method, array $arguments): void
    {
        $late = Schema::string()->required()->nullable()->immutable()->$method(...$arguments);
        $early = Schema::string()->$method(...$arguments)->required()->nullable()->immutable();
        self::assertEquals(
            json_decode(Schema::object(['v' => $early])->toJson(), true),
            json_decode(Schema::object(['v' => $late])->toJson(), true),
        );
        self::assertTrue($late->isRequired());
        self::assertTrue(self::accepts(Schema::object(['v' => $late]), '{"v":null}'));
    }

    public function testAllOfAddsAndKeepsConditions(): void
    {
        $when = static fn (Schema $s): Schema => $s->when(['a' => 1], Schema::any()->required('b'));
        $condition = '{"if":{"properties":{"a":{"const":1}},"required":["a"]},"then":{"required":["b"]}}';
        $base = Schema::object();
        $after = $when($base)->allOf([['maxProperties' => 2]]);
        $before = $when($base->allOf([['maxProperties' => 2]]));
        self::assertSame("{\"type\":\"object\",\"allOf\":[$condition,{\"maxProperties\":2}]}", self::json($after));
        self::assertSame("{\"type\":\"object\",\"allOf\":[{\"maxProperties\":2},$condition]}", self::json($before));
        foreach (['{}' => true, '{"a":1}' => false, '{"a":1,"b":1}' => true, '{"a":2}' => true, '{"c":1,"d":1,"e":1}' => false] as $data => $valid) {
            self::assertSame($valid, self::accepts($after, $data), $data);
            self::assertSame($valid, self::accepts($before, $data), $data);
        }

        $twice = Schema::string()->allOf([['minLength' => 1]])->allOf([['maxLength' => 2], true]);
        self::assertSame('{"type":"string","allOf":[{"minLength":1},{"maxLength":2},true]}', self::json($twice));
        self::assertSame('{"type":"string","allOf":[{"minLength":3}]}', self::json($twice->with('allOf', [['minLength' => 3]])), 'with() replaces');
        self::assertSame('{"allOf":[true]}', self::json(Schema::allOf([true])));
    }

    public function testAlternativesAndValuesAreReplaced(): void
    {
        $string = Schema::string()->title('T');
        self::assertSame('{"type":"string","title":"T","enum":["b"]}', self::json($string->enum(['a'])->enum(['b'])));
        self::assertSame('{"type":"string","title":"T","const":"b"}', self::json($string->const('a')->const('b')));
        self::assertSame('{"type":"string","title":"T","anyOf":[false]}', self::json($string->anyOf([true])->anyOf([false])));
        self::assertSame('{"type":"string","title":"T","oneOf":[false]}', self::json($string->oneOf([true])->oneOf([false])));
        // One keyword, oneOf.
        self::assertSame('{"type":"string","title":"T","oneOf":[{"const":"a","title":"A"}]}', self::json($string->oneOf([true])->options(['a' => 'A'])));
        self::assertSame('{"type":"string","title":"T","oneOf":[true]}', self::json($string->options(['a' => 'A'])->oneOf([true])));
    }

    public function testBranchesHoldNothingOfTheSchemaTheyAreAddedTo(): void
    {
        $base = Schema::string()->title('Status')->minLength(1)->required()->nullable()->immutable();
        self::assertSame('[{"const":"a","title":"A"}]', json_encode($base->options(['a' => 'A'])->get('anyOf')[0]->get('oneOf')));

        $object = Schema::object(['public' => Schema::bool()])->title('T')->required('public')->immutable()
            ->when(['public' => true, 'note' => null], Schema::any()->required('at'), false);
        self::assertSame(
            '[{"if":{"properties":{"public":{"const":true},"note":{"const":null}},"required":["public","note"]},"then":{"required":["at"]},"else":false}]',
            json_encode($object->get('allOf')),
        );
    }

    /**
     * PHP reads method names without regard to case, and did so for these when they were static methods.
     */
    public function testTheCaseOfTheNameDoesNotMatter(): void
    {
        self::assertSame('{"anyOf":[true]}', self::json(Schema::anyof([true])));
        self::assertSame('{"type":"string","anyOf":[true]}', self::json(Schema::String()->ANYOF([true])));
        $this->expectExceptionMessage('Use Schema::integer() to start a new schema.');
        Schema::string()->Integer();
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, class-string<\Throwable>, string}>
     */
    public static function invalidCalls(): iterable
    {
        yield 'unknown static' => [static fn () => Schema::label('x'), \BadMethodCallException::class, 'Schema::label() is not a starting point.'];
        yield 'keyword called statically' => [static fn () => Schema::minLength(1), \BadMethodCallException::class, 'Schema::minLength() is not a starting point.'];
        yield 'internal helper' => [static fn () => Schema::startOf('x'), \BadMethodCallException::class, 'Schema::startOf() is not a starting point.'];
        yield 'unknown on an instance' => [static fn () => Schema::string()->label('x'), \BadMethodCallException::class, 'Schema::label() is not a keyword method.'];
        yield 'internal helper on an instance' => [static fn () => Schema::string()->withEnum(['a']), \BadMethodCallException::class, 'is not a keyword method'];
        yield 'static without arguments' => [static fn () => Schema::of(), \ArgumentCountError::class, 'Too few arguments'];
        yield 'instance without arguments' => [static fn () => Schema::string()->enum(), \ArgumentCountError::class, 'Too few arguments'];
        yield 'wrong type' => [static fn () => Schema::enum('a'), \TypeError::class, '($values) must be of type array'];
        yield 'wrong type on an instance' => [static fn () => Schema::string()->allOf('a'), \TypeError::class, '($schemas) must be of type array'];
        yield 'wrong name' => [static fn () => Schema::string()->enum(value: ['a']), \Error::class, 'Unknown named parameter $value'];
    }

    /**
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('invalidCalls')]
    public function testAnInvalidCallIsRefused(\Closure $call, string $class, string $message): void
    {
        $this->expectException($class);
        $this->expectExceptionMessage($message);
        $call();
    }

    public function testMagicMethodsAreNotSeenByReflection(): void
    {
        foreach (['from', 'enum', 'integer'] as $method) {
            self::assertFalse(method_exists(Schema::class, $method));
            self::assertTrue(is_callable([Schema::class, $method]));
            self::assertTrue(is_callable([Schema::string(), $method]));
        }
        // True for any name, since the class answers static calls: it says nothing about the name.
        self::assertTrue(is_callable([Schema::class, 'label']));
    }

    private static function accepts(Schema $object, string $data): bool
    {
        $registry = Registry::withTypes()->add($object->id('test:starting')->document());
        return (new Validator($registry))->validate(json_decode($data, false, 512, JSON_THROW_ON_ERROR), 'test:starting')->valid;
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
