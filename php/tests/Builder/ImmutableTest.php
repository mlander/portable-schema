<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\ClassReader;
use PortableSchema\Builder\Schema;
use PortableSchema\Registry;
use PortableSchema\Validator;

/**
 * `Schema::immutable()`: an annotation on the property, and no other difference.
 */
final class ImmutableTest extends TestCase
{
    /**
     * A schema for the property `v`, built with the given marking call, its document, and values to validate.
     *
     * @return iterable<string, array{\Closure(\Closure(Schema): Schema): Schema, string, list<string>}>
     */
    public static function properties(): iterable
    {
        $strings = ['null', '""', '"a"', '"a@example.org"', '0', 'false', '[]', '{}'];
        yield 'plain' => [
            static fn (\Closure $mark) => $mark(Schema::string()),
            '{"type":"string","x-portable-immutable":true}',
            $strings,
        ];
        yield 'field type' => [
            static fn (\Closure $mark) => $mark(Schema::string()->title('Field type')->description('Determines which settings this field supports.')->minLength(1)->required()),
            '{"type":"string","title":"Field type","description":"Determines which settings this field supports.","minLength":1,"x-portable-immutable":true}',
            $strings,
        ];
        yield 'object' => [
            static fn (\Closure $mark) => $mark(Schema::object(['city' => Schema::string()->required()])),
            '{"type":"object","properties":{"city":{"type":"string"}},"required":["city"],"x-portable-immutable":true}',
            ['null', '{}', '{"city":"York"}', '{"city":null}', '"York"'],
        ];
        yield 'property of a list item' => [
            static fn (\Closure $mark) => Schema::list(Schema::object(['id' => $mark(Schema::integer())->required()])),
            '{"type":"array","items":{"type":"object","properties":{"id":{"type":"integer","x-portable-immutable":true}},"required":["id"]}}',
            ['[]', '[{"id":1}]', '[{"id":1},{"id":1}]', '[{}]', '[{"id":"a"}]'],
        ];
        yield 'list item' => [
            static fn (\Closure $mark) => Schema::list($mark(Schema::string())),
            '{"type":"array","items":{"type":"string","x-portable-immutable":true}}',
            ['[]', '["a"]', '[1]', '[null]'],
        ];
        yield 'reference' => [
            static fn (\Closure $mark) => $mark(Schema::of('portable:email')),
            '{"$ref":"portable:email","x-portable-immutable":true}',
            $strings,
        ];
        yield 'nullable' => [
            static fn (\Closure $mark) => $mark(Schema::string()->nullable()),
            '{"type":["string","null"],"x-portable-immutable":true}',
            $strings,
        ];
        yield 'nullable reference' => [
            static fn (\Closure $mark) => $mark(Schema::of('portable:email')->nullable()),
            '{"x-portable-immutable":true,"anyOf":[{"$ref":"portable:email"},{"type":"null"}]}',
            $strings,
        ];
        yield 'in a conditional' => [
            static fn (\Closure $mark) => Schema::object(['public' => Schema::bool()])
                ->when(['public' => true], Schema::any()->property('at', $mark(Schema::string())->required())),
            '{"type":"object","properties":{"public":{"type":"boolean"}},"allOf":[{"if":{"properties":{"public":{"const":true}},"required":["public"]},"then":{"properties":{"at":{"type":"string","x-portable-immutable":true}},"required":["at"]}}]}',
            ['{}', '{"public":false}', '{"public":true}', '{"public":true,"at":"now"}', '{"public":true,"at":1}'],
        ];
    }

    /**
     * @param \Closure(\Closure(Schema): Schema): Schema $build
     * @param list<string> $values
     */
    #[DataProvider('properties')]
    public function testTheDocumentAndItsVerdicts(\Closure $build, string $expected, array $values): void
    {
        $marked = $build(static fn (Schema $s): Schema => $s->immutable());
        $plain = $build(static fn (Schema $s): Schema => $s);

        self::assertSame($expected, self::json($marked));
        self::assertSame($expected, self::json(Schema::from($marked->toDocument())), 'Read back');
        self::assertSame($marked->toJson(), Schema::from(json_decode($marked->toJson()))->toJson(), 'Read back from JSON');
        self::assertSame($expected, self::json($build(static fn (Schema $s): Schema => $s->immutable()->immutable())), 'Repeated');
        self::assertSame(self::json($plain), str_replace([',"x-portable-immutable":true', '"x-portable-immutable":true,'], '', $expected), 'Nothing else changed');
        self::assertStringNotContainsString('readOnly', $expected);
        self::assertSame($plain->isRequired(), $marked->isRequired());

        foreach (['{}', ...array_map(static fn (string $v): string => "{\"v\":$v}", $values)] as $data) {
            self::assertSame(self::errors($plain, $data), self::errors($marked, $data), $data);
        }
    }

    public function testTheOriginalIsUnchanged(): void
    {
        $string = Schema::string()->minLength(1);
        $object = Schema::object(['type' => $string->immutable()->required(), 'label' => $string]);
        self::assertFalse($string->has('x-portable-immutable'));
        self::assertSame(
            '{"type":"object","properties":{"type":{"type":"string","minLength":1,"x-portable-immutable":true},"label":{"type":"string","minLength":1}},"required":["type"]}',
            self::json($object),
        );
    }

    public function testTheOrderWithNullableAndRequiredDoesNotMatter(): void
    {
        $orders = [
            ['immutable', 'nullable', 'required'], ['immutable', 'required', 'nullable'],
            ['nullable', 'immutable', 'required'], ['nullable', 'required', 'immutable'],
            ['required', 'immutable', 'nullable'], ['required', 'nullable', 'immutable'],
        ];
        $expected = [
            '{"type":["string","null"],"x-portable-immutable":true}' => Schema::string(),
            '{"x-portable-immutable":true,"anyOf":[{"$ref":"portable:email"},{"type":"null"}]}' => Schema::of('portable:email'),
        ];
        foreach ($expected as $property => $base) {
            foreach ($orders as $order) {
                $schema = array_reduce($order, static fn (Schema $s, string $method): Schema => $s->$method(), $base);
                $object = Schema::object(['v' => $schema]);
                self::assertSame("{\"type\":\"object\",\"properties\":{\"v\":$property},\"required\":[\"v\"]}", self::json($object), implode(', ', $order));
                self::assertTrue($schema->get('x-portable-immutable'));
            }
        }
    }

    public function testTheArgumentIsWritten(): void
    {
        $true = '{"type":"string","x-portable-immutable":true}';
        $false = '{"type":"string","x-portable-immutable":false}';
        $string = Schema::string();
        self::assertSame($true, self::json($string->immutable()));
        self::assertSame($true, self::json($string->immutable(true)));
        self::assertSame($false, self::json($string->immutable(false)));
        self::assertSame($false, self::json($string->immutable()->immutable(false)));
        self::assertSame($true, self::json($string->immutable(false)->immutable()));
        self::assertSame($false, self::json($string->immutable()->title('T')->immutable(false)->without('title')));
        self::assertSame($false, self::json(Schema::from($string->immutable(false)->toDocument())), 'Read back');
        self::assertSame('{"type":["string","null"],"x-portable-immutable":false}', self::json($string->immutable(false)->nullable()));
        // As the neighboring boolean annotation does.
        self::assertSame('{"type":"string","x-portable-translatable":false}', self::json($string->translatable(false)));
        foreach (['null', '"a"', '1'] as $value) {
            self::assertSame(self::errors($string, "{\"v\":$value}"), self::errors($string->immutable(false), "{\"v\":$value}"));
        }
    }

    public function testAnAttributeSaysTheSame(): void
    {
        $class = new class () {
            #[\PortableSchema\Builder\Attribute\Schema(immutable: true)]
            public string $type;
        };
        self::assertSame('{"type":"string","x-portable-immutable":true}', json_encode(ClassReader::read($class::class)->toDocument()->properties->type));
    }

    /**
     * @return list<array{string, string}>
     */
    private static function errors(Schema $property, string $data): array
    {
        $registry = Registry::withTypes()->add(Schema::object(['v' => $property])->id('test:immutable')->document());
        $result = (new Validator($registry))->validate(json_decode($data, false, 512, JSON_THROW_ON_ERROR), 'test:immutable');
        self::assertSame([], $result->unchecked);
        return array_map(static fn ($e): array => [$e->instanceLocation, $e->code], $result->errors);
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
