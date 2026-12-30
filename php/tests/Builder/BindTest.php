<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Location;
use PortableSchema\Builder\Schema;
use PortableSchema\Pointer;
use PortableSchema\Registry;
use PortableSchema\Validator;

/**
 * `Schema::bind()`: where a host obtains an object's values, as an annotation where the object is used.
 */
final class BindTest extends TestCase
{
    public function testAReferenceIsBoundWhereItIsUsed(): void
    {
        $storage = Schema::of('example:field.storage');
        $field = Schema::object([
            'field_type' => Schema::string()->title('Field type')->required(),
            'storage' => $storage->title('Field storage')->bind(['field_type' => Location::sibling('field_type')]),
        ]);
        self::assertSame(
            '{"type":"object","properties":{"field_type":{"type":"string","title":"Field type"},"storage":{"$ref":"example:field.storage","title":"Field storage","x-portable-bind":{"field_type":"1/field_type"}}},"required":["field_type"]}',
            self::json($field),
        );
        self::assertSame('{"$ref":"example:field.storage"}', self::json($storage), 'The reference can be used again');
        self::assertSame('{"$ref":"example:field.storage","x-portable-bind":{"field_type":"2/type"}}', self::json($storage->bind(['field_type' => Location::up(2, 'type')])));
    }

    public function testAnObjectInAListIsBoundInEitherPlace(): void
    {
        $line = Schema::object(['currency_code' => Schema::string()->required(), 'quantity' => Schema::integer()->minimum(1)]);
        $bindings = ['currency_code' => Location::up(2, 'currency')];
        $bound = $line->bind($bindings);
        $expected = '{"type":"object","properties":{"currency":{"type":"string"},"lines":{"type":"array","items":{"type":"object","properties":{"currency_code":{"type":"string"},"quantity":{"type":"integer","minimum":1}},"required":["currency_code"],"x-portable-bind":{"currency_code":"2/currency"}}}},"required":["currency"]}';
        foreach ([Schema::list($line->bind($bindings)), Schema::list($bound)] as $lines) {
            $invoice = Schema::object(['currency' => Schema::string()->required(), 'lines' => $lines]);
            self::assertSame($expected, self::json($invoice));
            self::assertSame($expected, self::json(Schema::from(json_decode($invoice->toJson()))), 'Read back');
        }
        self::assertFalse($line->has('x-portable-bind'));

        $validator = new Validator(Registry::withTypes()->add($invoice->id('test:invoice')->document()));
        self::assertTrue($validator->validate(json_decode('{"currency":"EUR","lines":[{"currency_code":"USD"}]}'), 'test:invoice')->valid, 'Nothing is compared');
        self::assertFalse($validator->validate(json_decode('{"currency":"EUR","lines":[{"quantity":1}]}'), 'test:invoice')->valid, 'Nothing is supplied');
    }

    public function testAnObjectInAMapIsBoundToItsName(): void
    {
        $warehouse = Schema::object(['code' => Schema::string()->required()]);
        $map = Schema::object(['warehouses' => Schema::map($warehouse->bind(['code' => Location::name()]))]);
        self::assertSame(
            '{"type":"object","properties":{"warehouses":{"type":"object","additionalProperties":{"type":"object","properties":{"code":{"type":"string"}},"required":["code"],"x-portable-bind":{"code":"0#"}}}}}',
            self::json($map),
        );
        self::assertSame([true, 'london'], Pointer::resolveRelative(Location::name(), '/warehouses/london', json_decode('{"warehouses":{"london":{}}}')));
    }

    public function testLocationSpellsEscapedNames(): void
    {
        $data = json_decode('{"a/b~c":1,"o":{}}');
        $bound = Schema::object()->bind(['x.y' => Location::sibling('a/b~c')]);
        self::assertSame('{"type":"object","x-portable-bind":{"x.y":"1/a~1b~0c"}}', self::json($bound));
        self::assertSame([true, 1], Pointer::resolveRelative($bound->get('x-portable-bind')['x.y'], '/o', $data));
    }

    public function testASecondCallAddsAndReplacesTheSameProperty(): void
    {
        $schema = Schema::object()->bind(['a' => '1/a', 'b' => '1/b'])->title('T')->bind(['b' => '2/b', 'c' => '1/c']);
        self::assertSame('{"type":"object","x-portable-bind":{"a":"1/a","b":"2/b","c":"1/c"},"title":"T"}', self::json($schema));
        self::assertSame('{"type":"object","x-portable-bind":{"d":"1/d"},"title":"T"}', self::json($schema->with('x-portable-bind', ['d' => '1/d'])), 'with() replaces');
        self::assertSame('{"type":"object","title":"T"}', self::json($schema->without('x-portable-bind')));

        $read = Schema::from(json_decode('{"x-portable-bind":{"a":"1/a","0":"1/z"}}'));
        self::assertSame('{"x-portable-bind":{"a":"1/b","0":"1/z","c":"1/c"}}', self::json($read->bind(['a' => '1/b', 'c' => '1/c'])));
    }

    public function testANameOfDigitsStaysAName(): void
    {
        self::assertSame('{"x-portable-bind":{"0":"1/a"}}', self::json(Schema::any()->bind(['0' => '1/a'])));
        self::assertSame('{"x-portable-bind":{"0":"1/a","1":"1/b"}}', self::json(Schema::any()->bind(['0' => '1/a'])->bind(['1' => '1/b'])));
        self::assertSame('{"x-portable-bind":{"0":"1/a"}}', self::json(Schema::any()->with('x-portable-bind', ['0' => '1/a'])));
        self::assertSame('{"x-portable-bind":{"403":"1/a","0":"1/b"}}', self::json(Schema::from(json_decode('{"x-portable-bind":{"403":"1/a"}}'))->bind(['0' => '1/b'])));
    }

    public function testANamedArgumentSaysTheSame(): void
    {
        self::assertSame(self::json(Schema::any()->bind(['a' => '1/a'])), self::json(Schema::any()->bind(bindings: ['a' => '1/a'])));
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Unknown named parameter $source');
        Schema::any()->bind(source: ['a' => '1/a']);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [[], 'Schema::bind() was given no binding.'];
        yield 'null' => [['a' => null], 'The binding of a is null, not a Relative JSON Pointer.'];
        yield 'a number' => [['a' => 1], 'The binding of a is int, not a Relative JSON Pointer.'];
        yield 'a nested map' => [['a' => ['b' => '1/b']], 'The binding of a is array, not a Relative JSON Pointer.'];
        yield 'names alone' => [['field_type'], 'field_type is not a Relative JSON Pointer in the allowed form.'];
        yield 'an absolute pointer' => [['a' => '/a'], '/a is not a Relative JSON Pointer in the allowed form.'];
        yield 'an invalid pointer after a valid one' => [['a' => '1/a', 'b' => '../b'], '../b is not a Relative JSON Pointer in the allowed form.'];
    }

    /**
     * @param array<array-key, mixed> $bindings
     */
    #[DataProvider('refused')]
    public function testAnUnusableBindingIsRefused(array $bindings, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Schema::object()->bind($bindings);
    }

    public function testTheOrderWithTheOtherCallsDoesNotMatter(): void
    {
        $calls = [
            'bind' => static fn (Schema $s): Schema => $s->bind(['a' => '1/a']),
            'nullable' => static fn (Schema $s): Schema => $s->nullable(),
            'required' => static fn (Schema $s): Schema => $s->required(),
            'immutable' => static fn (Schema $s): Schema => $s->immutable(),
        ];
        $expected = [
            '{"title":"T","description":"D","x-portable-bind":{"a":"1/a"},"x-portable-immutable":true,"anyOf":[{"$ref":"test:a"},{"type":"null"}]}' => Schema::of('test:a'),
            '{"type":["object","null"],"title":"T","description":"D","x-portable-bind":{"a":"1/a"},"x-portable-immutable":true}' => Schema::object(),
        ];
        foreach ($expected as $property => $base) {
            foreach (self::permutations(array_keys($calls)) as $order) {
                $schema = array_reduce($order, static fn (Schema $s, string $name): Schema => $calls[$name]($s), $base->title('T')->description('D'));
                $object = Schema::object(['v' => $schema]);
                self::assertEquals(json_decode("{\"type\":\"object\",\"properties\":{\"v\":$property},\"required\":[\"v\"]}", true), json_decode($object->toJson(), true), implode(', ', $order));
            }
        }
    }

    /**
     * @param list<string> $items
     *
     * @return iterable<list<string>>
     */
    private static function permutations(array $items): iterable
    {
        if ($items === []) {
            yield [];
        }
        foreach ($items as $i => $item) {
            $rest = $items;
            unset($rest[$i]);
            foreach (self::permutations(array_values($rest)) as $order) {
                yield [$item, ...$order];
            }
        }
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
