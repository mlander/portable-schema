<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Schema;

/**
 * Rule 7 of docs/builder.md: a call keeps what was declared, replaces only what it says it replaces, and refuses what
 * it cannot use.
 */
final class PreservationTest extends TestCase
{
    public function testADefinitionOfTheSameNameIsReplaced(): void
    {
        $schema = Schema::any()->def('a', Schema::string())->def('b', true)->def('a', Schema::integer());
        self::assertSame('{"$defs":{"a":{"type":"integer"},"b":true}}', self::json($schema));
    }

    public function testAMessageOfTheSameCodeIsReplaced(): void
    {
        $schema = Schema::any()->message('enum', 'one')->message('type', 'other')->message('enum', 'two');
        self::assertSame('{"x-portable-messages":{"enum":"two","type":"other"}}', self::json($schema));
        $read = Schema::from(json_decode($schema->toJson()))->message('enum', 'three');
        self::assertSame('{"x-portable-messages":{"enum":"three","type":"other"}}', self::json($read));
    }

    /**
     * @return iterable<string, array{\Closure(): Schema}>
     */
    public static function keywordsOnABooleanSchema(): iterable
    {
        foreach ([true, false] as $allows) {
            $schema = Schema::boolean($allows);
            $name = json_encode($allows);
            yield "$name, keyword" => [static fn () => $schema->minLength(1)];
            yield "$name, annotation" => [static fn () => $schema->title('T')];
            yield "$name, with" => [static fn () => $schema->with('type', 'string')];
            yield "$name, enum" => [static fn () => $schema->enum(['a'])];
            yield "$name, options" => [static fn () => $schema->options(['a' => 'A'])];
            yield "$name, when" => [static fn () => $schema->when(['a' => 1], true)];
            yield "$name, property" => [static fn () => $schema->property('a', true)];
            yield "$name, required names" => [static fn () => $schema->required('a')];
            yield "$name, nullable" => [static fn () => $schema->nullable()->minLength(1)];
            yield "$name, read" => [static fn () => Schema::from($allows)->minLength(1)];
        }
        yield 'true, nullable, annotation' => [static fn () => Schema::boolean(true)->nullable()->title('T')];
    }

    /**
     * @param \Closure(): Schema $call
     */
    #[DataProvider('keywordsOnABooleanSchema')]
    public function testABooleanSchemaRefusesAKeyword(\Closure $call): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A boolean schema holds no keywords');
        $call();
    }

    public function testABooleanSchemaTakesTheMarks(): void
    {
        self::assertSame('{"type":"object","properties":{"v":true},"required":["v"]}', self::json(Schema::object(['v' => Schema::boolean(true)->nullable()->required()])));
        // Written as `type: null`, so there is a document to hold the title.
        self::assertSame('{"title":"Gone","type":"null"}', self::json(Schema::boolean(false)->nullable()->title('Gone')));
    }

    /**
     * Every public method with a fixed number of parameters, with arguments it accepts.
     *
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function methods(): iterable
    {
        $arguments = [
            'with' => ['title', 'T'], 'without' => ['title'], 'nullable' => [], 'properties' => [[]], 'property' => ['a', true],
            'def' => ['a', true], 'check' => ['a:b', []], 'typeBy' => ['a', ['a' => '0'], 'f'], 'refine' => ['a', ['a' => '0']],
            'compare' => ['<', '0'], 'ui' => ['w', [], [], 'g', 1, []], 'link' => ['a', 'b', ['a' => '0']], 'message' => ['a', 'b'],
            'immutable' => [true], 'bind' => [['a' => '0']], 'annotation' => ['x-a', 1], 'when' => [['a' => 1], true, false], 'has' => ['title'],
            'get' => ['title'], 'all' => [], 'isBoolean' => [], 'isRequired' => [], 'toDocument' => [], 'document' => [],
            'jsonSerialize' => [], 'toJson' => [],
            // Through the magic methods.
            'minLength' => [1], 'enum' => [['a']], 'const' => ['a'], 'allOf' => [[]], 'anyOf' => [[]], 'oneOf' => [[]], 'options' => [[]],
        ];
        foreach ($arguments as $method => $given) {
            yield $method => [$method, $given];
        }
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('methods')]
    public function testAnExtraArgumentIsRefused(string $method, array $arguments): void
    {
        Schema::any()->$method(...$arguments);
        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage("Schema::$method() takes");
        Schema::any()->$method(...$arguments, ...['extra']);
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function starts(): iterable
    {
        $arguments = [
            'any' => [], 'of' => ['a:b'], 'boolean' => [true], 'string' => [], 'integer' => [], 'number' => [], 'bool' => [], 'null' => [],
            'object' => [[]], 'list' => [true], 'map' => [true], 'keywords' => [[]], 'from' => [true],
            'enum' => [['a']], 'const' => ['a'], 'allOf' => [[]], 'anyOf' => [[]], 'oneOf' => [[]], 'options' => [[]],
        ];
        foreach ($arguments as $method => $given) {
            yield $method => [$method, $given];
        }
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('starts')]
    public function testAnExtraArgumentToAStartingPointIsRefused(string $method, array $arguments): void
    {
        Schema::$method(...$arguments);
        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage("Schema::$method() takes");
        Schema::$method(...$arguments, ...['extra']);
    }

    /**
     * A public method added later has to refuse an extra argument too.
     */
    public function testEveryMethodIsCoveredHere(): void
    {
        $class = new \ReflectionClass(Schema::class);
        $public = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isVariadic() && !str_starts_with($method->getName(), '__')) {
                $public[] = $method->getName();
            }
        }
        self::assertSame([], array_diff($public, array_keys(iterator_to_array(self::methods()))));
        self::assertSame(
            [...array_values($class->getConstant('STARTING_POINTS')), ...array_values($class->getConstant('SHARED'))],
            array_keys(iterator_to_array(self::starts())),
        );
    }

    public function testNullableTakesNoArgument(): void
    {
        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage('Schema::nullable() takes no arguments, 1 given.');
        Schema::string()->nullable(false);
    }

    public function testRequiredNamesAreAdded(): void
    {
        $object = Schema::object(['a' => Schema::string()->required(), 'b' => true, 'c' => true]);
        self::assertSame(['a', 'b'], $object->required('b')->get('required'));
        self::assertSame(['a', 'c', 'b'], $object->required('c', 'a')->required('b', 'c')->get('required'));
        self::assertSame(['b'], $object->with('required', ['b'])->get('required'), 'with() replaces');
        self::assertSame(['a'], $object->required()->get('required'), 'Without names it marks the object itself');
        self::assertTrue($object->required()->isRequired());
    }

    public function testUiHintsMerge(): void
    {
        $schema = Schema::object()
            ->ui(options: ['open' => true, 'help' => 'H'], groups: ['a' => ['label' => 'A']])
            ->ui(options: ['open' => false, '403' => 'x'], groups: ['b' => ['label' => 'B']], weight: 1);
        $expected = '{"type":"object","x-portable-ui":{"options":{"open":false,"help":"H","403":"x"},"groups":{"a":{"label":"A"},"b":{"label":"B"}},"weight":1}}';
        self::assertSame($expected, self::json($schema));

        $read = Schema::from(json_decode('{"x-portable-ui":{"options":{},"groups":{"a":{"label":"A"}}}}'));
        self::assertSame('{"x-portable-ui":{"options":{},"groups":{"a":{"label":"A2"}}}}', self::json($read->ui(options: [], groups: ['a' => ['label' => 'A2']])));
        self::assertSame('{"x-portable-ui":{"fallback":["b"]}}', self::json(Schema::any()->ui(fallback: ['a'])->ui(fallback: ['b'])), 'A list is one value');
    }

    public function testACheckOfTheSameNameIsReplaced(): void
    {
        $schema = Schema::any()->check('a:one', ['x' => 1])->check('a:two')->check('a:one', ['y' => 2]);
        self::assertSame('{"portable-check":{"a:one":{"y":2},"a:two":{}}}', self::json($schema));
    }

    public function testAReplacedPropertyStaysInTheRequiredList(): void
    {
        $object = Schema::object(['a' => Schema::string()]);
        self::assertSame(['a'], $object->property('a', Schema::integer()->required())->get('required'));
        $listed = $object->required('a')->property('a', Schema::integer());
        self::assertSame('{"type":"object","properties":{"a":{"type":"integer"}},"required":["a"]}', self::json($listed));
    }

    public function testThePluralMethodsSetTheWholeKeyword(): void
    {
        self::assertSame('{"$defs":{"b":true}}', self::json(Schema::any()->def('a', true)->defs(['b' => true])));
        self::assertSame('{"x-portable-messages":{"b":"2"}}', self::json(Schema::any()->message('a', '1')->messages(['b' => '2'])));
        self::assertSame('{"x-portable-links":[{"rel":"b","href":"\/b"}]}', self::json(Schema::any()->link('a', '/a')->links([['rel' => 'b', 'href' => '/b']])));
    }

    public function testWithoutActsOnTheKeywordsAsWritten(): void
    {
        $schema = Schema::of('test:a')->title('T')->nullable();
        self::assertTrue($schema->has('anyOf'));
        self::assertSame(self::json($schema), self::json($schema->without('anyOf')));
        self::assertSame('{"title":"T"}', self::json($schema->without('$ref')));
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_THROW_ON_ERROR);
    }
}
