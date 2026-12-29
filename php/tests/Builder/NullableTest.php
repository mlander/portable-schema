<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Schema;
use PortableSchema\Check\CheckResult;
use PortableSchema\Message\Formatter;
use PortableSchema\Registry;
use PortableSchema\Validator;

/**
 * `Schema::nullable()`: null is allowed, every other verdict stays, and the parent decides presence.
 */
final class NullableTest extends TestCase
{
    /**
     * A property schema, then the values it accepts and the ones it rejects, all as JSON.
     */
    private const REFERENCE = [
        'string' => ['{"type":"string","minLength":1}', ['"ok"'], ['""', '9']],
        'enum' => ['{"enum":["draft","live"]}', ['"draft"'], ['"other"']],
        'library reference' => ['{"$ref":"portable:email"}', ['"a@example.org"'], ['"abc"']],
        'object' => ['{"type":"object","properties":{"city":{"type":"string","minLength":1}},"required":["city"]}', ['{"city":"York"}'], ['{}', '{"city":null}']],
        'list' => ['{"type":"array","items":{"type":"string","minLength":1}}', ['[]', '["yes"]'], ['[null]']],
        'list of nullable items' => ['{"type":"array","items":{"anyOf":[{"type":"string","minLength":1},{"type":"null"}]}}', ['[]', '[null]'], ['[""]']],
        'type union with null' => ['{"type":["string","null"],"minLength":1}', ['"ok"'], ['""']],
    ];

    /**
     * @return iterable<string, array{string, bool, string, bool}>
     */
    public static function referenceCases(): iterable
    {
        foreach (self::REFERENCE as $name => [$base, $valid, $invalid]) {
            foreach (['optional' => false, 'required' => true] as $mode => $required) {
                yield "$name, $mode, absent" => [$base, $required, '{}', !$required];
                yield "$name, $mode, null" => [$base, $required, '{"v":null}', true];
                foreach ($valid as $value) {
                    yield "$name, $mode, $value" => [$base, $required, "{\"v\":$value}", true];
                }
                foreach ($invalid as $value) {
                    yield "$name, $mode, $value" => [$base, $required, "{\"v\":$value}", false];
                }
            }
        }
    }

    public function testThereAre64ReferenceCases(): void
    {
        self::assertCount(64, iterator_to_array(self::referenceCases()));
    }

    #[DataProvider('referenceCases')]
    public function testAReferenceCase(string $base, bool $required, string $data, bool $valid): void
    {
        $property = Schema::from(self::decode($base))->nullable();
        $object = Schema::object(['v' => $required ? $property->required() : $property]);
        self::assertSame($valid, self::accepts($object, $data), $object->toJson());
    }

    /**
     * A schema and the constraints `nullable()` writes for it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function shapes(): iterable
    {
        $null = '{"type":"null"}';
        $unchanged = [
            'any' => '{}',
            'true' => 'true',
            'null' => $null,
            'no type' => '{"minLength":2}',
            'type with null' => '{"type":["string","null"],"minLength":1}',
            'enum with null' => '{"enum":["a",null]}',
            'const null' => '{"const":null}',
            'allOf allowing null' => '{"allOf":[{"type":["string","null"]},{"minLength":1}]}',
            'anyOf allowing null' => '{"anyOf":[{"$ref":"portable:email"},{"type":"null"}]}',
            'oneOf allowing null' => '{"oneOf":[{"type":"string"},{"type":"null"}]}',
            'not allowing null' => '{"not":{"type":"string"}}',
            'conditional allowing null' => '{"if":{"type":"string"},"then":{"minLength":2},"else":true}',
        ];
        foreach ($unchanged as $name => $schema) {
            yield $name => [$schema, $schema];
        }
        yield 'false' => ['false', $null];
        yield 'type' => ['{"type":"string","minLength":2}', '{"type":["string","null"],"minLength":2}'];
        yield 'type list' => ['{"type":["string","integer"]}', '{"type":["string","integer","null"]}'];
        yield 'type and a composition that lets null through' => [
            '{"type":"object","allOf":[{"if":{"required":["a"]},"then":{"required":["b"]}}]}',
            '{"type":["object","null"],"allOf":[{"if":{"required":["a"]},"then":{"required":["b"]}}]}',
        ];
        $wrapped = [
            'type and enum' => '{"type":"string","enum":["draft","live"]}',
            'type and const' => '{"type":"string","const":"a"}',
            'enum' => '{"enum":["draft","live"]}',
            'const' => '{"const":"a"}',
            'reference' => '{"$ref":"portable:email"}',
            'reference and constraint' => '{"$ref":"portable:email","minLength":8}',
            'allOf' => '{"allOf":[{"type":"string"},{"minLength":2}]}',
            'anyOf' => '{"anyOf":[{"type":"string"},{"type":"integer"}]}',
            'oneOf' => '{"oneOf":[{"type":"string"},{"type":"integer"}]}',
            // Both branches accept null, so oneOf rejects it.
            'oneOf with null twice' => '{"oneOf":[{"type":["string","null"]},{"type":["integer","null"]}]}',
            'labeled options' => '{"oneOf":[{"const":"a","title":"A"},{"const":"b","title":"B"}]}',
            'not' => '{"not":{"type":"null"}}',
            'conditional' => '{"if":{"type":"string"},"then":{"minLength":2},"else":{"type":"integer"}}',
            'closed object with a composition' => '{"type":"object","properties":{"a":{"type":"string"}},"allOf":[{"type":"object","properties":{"b":true}}],"unevaluatedProperties":false}',
            'check' => '{"type":"integer","portable-check":{"test:odd":{}}}',
            'compare' => '{"type":"integer","portable-compare":{"op":"<","pointer":"1/w"}}',
        ];
        foreach ($wrapped as $name => $schema) {
            yield $name => [$schema, "{\"anyOf\":[$schema,$null]}"];
        }
    }

    #[DataProvider('shapes')]
    public function testAShape(string $schema, string $expected): void
    {
        $original = Schema::from(self::decode($schema));
        $nullable = $original->nullable();

        self::assertSame($expected, self::json($nullable));
        self::assertSame($expected, self::json($nullable->nullable()), 'Repeated');
        self::assertSame($expected, self::json(Schema::from($nullable->toDocument())->nullable()), 'Repeated on the document read back');
        self::assertSame($schema, self::json($original), 'The original is unchanged');

        self::assertTrue(self::accepts(Schema::object(['v' => $nullable]), '{"v":null}'));
        foreach (['"a"', '"draft"', '"other"', '""', '"a@example.org"', '1', '2', '1.5', 'true', '[]', '["a"]', '{}', '{"a":"x"}', '{"a":"x","b":1}', '{"c":1}'] as $value) {
            self::assertSame(
                self::accepts(Schema::object(['v' => $original]), "{\"v\":$value}"),
                self::accepts(Schema::object(['v' => $nullable]), "{\"v\":$value}"),
                $value,
            );
        }
    }

    /**
     * A start, the calls made on it, and values to compare. `nullable()` goes into every position among the calls.
     *
     * @return iterable<string, array{Schema, list<\Closure(Schema): Schema>, list<string>}>
     */
    public static function chains(): iterable
    {
        $with = static fn (string $keyword, mixed $value): \Closure => static fn (Schema $s): Schema => $s->with($keyword, $value);
        $strings = ['""', '"a"', '"ab"', '"other"', '"a@example.org"', '1'];
        $objects = ['{}', '{"a":"x"}', '{"a":""}', '{"b":"x"}', '{"a":"x","b":"y"}', '"x"'];
        $string = Schema::string();
        yield 'required' => [$string, [static fn (Schema $s) => $s->required()], $strings];
        yield 'minLength' => [$string, [static fn (Schema $s) => $s->minLength(1)], $strings];
        yield 'format' => [$string, [static fn (Schema $s) => $s->format('email')], $strings];
        yield 'enum' => [$string, [$with('enum', ['a', 'ab'])], $strings];
        yield 'enum with null' => [$string, [$with('enum', ['a', null])], $strings];
        yield 'const' => [$string, [$with('const', 'a')], $strings];
        yield 'type again' => [$string, [$with('type', 'string')], $strings];
        yield 'type without null' => [Schema::any(), [$with('type', 'string')], $strings];
        yield 'without type' => [$string, [static fn (Schema $s) => $s->without('type')], $strings];
        yield 'title and default' => [$string, [static fn (Schema $s) => $s->title('T'), static fn (Schema $s) => $s->default('a')], $strings];
        yield 'title and default on a reference' => [Schema::of('portable:email'), [static fn (Schema $s) => $s->title('T'), static fn (Schema $s) => $s->default('a')], $strings];
        yield 'reference and minLength' => [Schema::of('portable:email'), [static fn (Schema $s) => $s->minLength(20)], $strings];
        yield 'reference and enum' => [Schema::of('portable:email'), [$with('enum', ['a@example.org'])], $strings];
        yield 'reference added' => [$string, [static fn (Schema $s) => $s->ref('portable:email')], $strings];
        yield 'local reference' => [Schema::of('#/$defs/code'), [static fn (Schema $s) => $s->maxLength(3)], $strings];
        yield 'allOf' => [$string, [$with('allOf', [['type' => 'string', 'minLength' => 2]])], $strings];
        yield 'anyOf' => [$string, [$with('anyOf', [['const' => 'a'], ['const' => 'ab']])], $strings];
        yield 'anyOf on an anyOf' => [Schema::anyOf([Schema::integer(), Schema::string()]), [$with('anyOf', [['const' => 'a'], ['const' => 'ab']])], $strings];
        yield 'oneOf' => [$string, [$with('oneOf', [['type' => ['string', 'null'], 'maxLength' => 1], ['type' => ['string', 'null'], 'minLength' => 2]])], $strings];
        yield 'not' => [$string, [$with('not', ['enum' => ['a', null]])], $strings];
        yield 'check' => [Schema::integer(), [static fn (Schema $s) => $s->check('test:odd')], ['1', '2', '"a"']];
        yield 'when' => [Schema::object(), [static fn (Schema $s) => $s->when(['a' => 'x'], Schema::any()->required('b'))], $objects];
        yield 'when with a typed then' => [Schema::object(), [static fn (Schema $s) => $s->when(['a' => 'x'], Schema::object()->required('b'), Schema::object())], $objects];
        yield 'property and required names' => [Schema::object(), [
            static fn (Schema $s) => $s->property('a', Schema::string()->minLength(1)),
            static fn (Schema $s) => $s->required('a'),
        ], $objects];
        yield 'object with a composition' => [Schema::object(), [
            $with('allOf', [['type' => 'object', 'properties' => ['b' => true]]]),
            static fn (Schema $s) => $s->property('a', Schema::string()->minLength(1)->required()),
            static fn (Schema $s) => $s->unevaluatedProperties(false),
        ], $objects];
        yield 'definitions and identifiers' => [Schema::of('#/$defs/code'), [
            static fn (Schema $s) => $s->def('inner', Schema::string()),
            static fn (Schema $s) => $s->comment('C'),
        ], $strings];
        yield 'a longer chain' => [$string, [
            static fn (Schema $s) => $s->title('T'),
            static fn (Schema $s) => $s->minLength(1),
            $with('enum', ['a', 'other']),
            static fn (Schema $s) => $s->ui(widget: 'select'),
            static fn (Schema $s) => $s->required(),
            static fn (Schema $s) => $s->message('anyOf', 'Pick one.'),
        ], $strings];
        yield 'false and title' => [Schema::boolean(false), [static fn (Schema $s) => $s->title('Gone')], $strings];
    }

    /**
     * @param list<\Closure(Schema): Schema> $calls
     * @param list<string> $values
     */
    #[DataProvider('chains')]
    public function testTheOrderOfCallsDoesNotMatter(Schema $start, array $calls, array $values): void
    {
        $chain = static function (?int ...$positions) use ($start, $calls): Schema {
            $schema = $start;
            foreach ([...$calls, null] as $position => $call) {
                $schema = in_array($position, $positions, true) ? $schema->nullable() : $schema;
                $schema = $call === null ? $schema : $call($schema);
            }
            return $schema;
        };
        $place = static fn (Schema $v): Schema => Schema::object(['v' => $v])->def('code', Schema::string()->minLength(2));
        $last = $chain(count($calls));
        $plain = $chain();
        for ($position = 0; $position < count($calls); $position++) {
            $early = $chain($position);
            self::assertSame($place($last)->toJson(), $place($early)->toJson(), "nullable() at $position");
            self::assertSame($place($last)->toJson(), $place($chain($position, count($calls)))->toJson(), "nullable() at $position and last");
            self::assertSame(array_keys($last->all()), array_keys($early->all()));
            self::assertSame($plain->isRequired(), $early->isRequired());
            self::assertTrue(self::accepts($place($early), '{"v":null}'), "null, nullable() at $position");
            foreach ($values as $value) {
                self::assertSame(self::accepts($place($plain), "{\"v\":$value}"), self::accepts($place($early), "{\"v\":$value}"), $value);
            }
        }
    }

    public function testReadingAgreesWithTheDocument(): void
    {
        foreach (self::shapes() as $name => [$schema]) {
            $nullable = Schema::from(self::decode($schema))->nullable();
            $document = $nullable->toDocument();
            self::assertSame(is_bool($document), $nullable->isBoolean(), $name);
            $keywords = is_bool($document) ? [] : array_keys((array) $document);
            self::assertSame($keywords, array_keys($nullable->all()), $name);
            foreach ($keywords as $keyword) {
                self::assertTrue($nullable->has($keyword), $name);
                self::assertEquals($nullable->all()[$keyword], $nullable->get($keyword), $name);
            }
        }
        $email = Schema::of('portable:email')->nullable();
        self::assertFalse($email->has('$ref'));
        self::assertSame(['string', 'null'], Schema::string()->nullable()->get('type'));
    }

    public function testADocumentReadBackIsNotMarked(): void
    {
        $read = Schema::from(Schema::string()->nullable()->toDocument());
        self::assertSame('{"type":"string"}', self::json($read->with('type', 'string')));
    }

    public function testTheNestedAddressExample(): void
    {
        $address = Schema::object(['city' => Schema::string()->required()]);
        $expected = '{"type":"object","properties":{"address":{"type":["object","null"],"properties":{"city":{"type":"string"}},"required":["city"]}},"required":["address"]}';
        $object = Schema::object(['address' => $address->nullable()->required()]);
        self::assertSame($expected, self::json($object));
        self::assertSame($expected, self::json(Schema::object(['address' => $address->required()->nullable()])));
        self::assertTrue(self::accepts($object, '{"address":null}'));
        self::assertTrue(self::accepts($object, '{"address":{"city":"York"}}'));
        self::assertFalse(self::accepts($object, '{"address":{}}'));
        self::assertFalse(self::accepts($object, '{}'));
    }

    public function testTheArticleExample(): void
    {
        $article = Schema::object([
            'title' => Schema::string()->title('Title')->minLength(1)->required(),
            'summary' => Schema::string()->title('Summary')->nullable(),
            'published_at' => Schema::string()->format('date-time')
                ->title('Publication date')
                ->description('The publication timestamp, or null while unpublished.')
                ->nullable()->required(),
        ]);
        self::assertTrue(self::accepts($article, '{"title":"Draft","published_at":null}'));
        self::assertTrue(self::accepts($article, '{"title":"Draft","summary":null,"published_at":"2026-01-02T03:04:05Z"}'));
        self::assertFalse(self::accepts($article, '{"title":"Draft"}'));
        self::assertFalse(self::accepts($article, '{"title":null,"published_at":null}'));
        self::assertFalse(self::accepts($article, '{"title":"Draft","published_at":"soon"}'));
    }

    #[DataProvider('shapes')]
    public function testRequiredHoldsInBothOrders(string $schema): void
    {
        $base = Schema::from(self::decode($schema));
        $after = Schema::object(['v' => $base->nullable()->required()]);
        $before = Schema::object(['v' => $base->required()->nullable()]);
        self::assertSame($after->toJson(), $before->toJson());

        $read = Schema::from(self::decode($before->toJson()));
        self::assertSame(['v'], $read->get('required'));
        self::assertFalse(self::accepts($read, '{}'));
        self::assertTrue(self::accepts($read, '{"v":null}'));
        self::assertFalse($base->nullable()->isRequired());
    }

    public function testANestedObjectKeepsItsOwnRequiredList(): void
    {
        $address = Schema::object(['city' => Schema::string()->required()]);
        $wrapped = $address->with('allOf', [Schema::object()]);
        $parent = Schema::object(['plain' => $address->nullable(), 'wrapped' => $wrapped->nullable()->required()]);
        self::assertSame(['wrapped'], $parent->get('required'));
        self::assertSame(['city'], $parent->get('properties')['plain']->get('required'));
        self::assertFalse($parent->get('properties')['wrapped']->has('required'));
        self::assertSame(['city'], $parent->get('properties')['wrapped']->get('anyOf')[0]->get('required'));
        self::assertTrue(self::accepts($parent, '{"plain":null,"wrapped":null}'));
        self::assertFalse(self::accepts($parent, '{"plain":{},"wrapped":null}'));
        self::assertFalse(self::accepts($parent, '{"wrapped":{}}'));
    }

    public function testANullableItemIsNotANullableList(): void
    {
        $items = Schema::object(['v' => Schema::list(Schema::string()->nullable())]);
        self::assertTrue(self::accepts($items, '{"v":[null]}'));
        self::assertFalse(self::accepts($items, '{"v":null}'));

        $list = Schema::object(['v' => Schema::list(Schema::string())->nullable()]);
        self::assertFalse(self::accepts($list, '{"v":[null]}'));
        self::assertTrue(self::accepts($list, '{"v":null}'));
    }

    public function testTheOriginalServesANonNullableSibling(): void
    {
        $email = Schema::of('portable:email')->title('Email');
        $object = Schema::object(['backup' => $email->nullable(), 'main' => $email]);
        self::assertTrue(self::accepts($object, '{"backup":null,"main":"a@example.org"}'));
        self::assertFalse(self::accepts($object, '{"main":null}'));
        self::assertSame('{"$ref":"portable:email","title":"Email"}', self::json($email));
    }

    /**
     * @return iterable<string, array{Schema}>
     */
    public static function bases(): iterable
    {
        yield 'union' => [Schema::string()];
        yield 'anyOf' => [Schema::of('portable:label')];
    }

    #[DataProvider('bases')]
    public function testAnnotationsStayOnTheProperty(Schema $base): void
    {
        $annotated = $base
            ->title('Title')->description('Description')->default('x')->examples(['y'])->deprecated(true)
            ->readOnly(true)->writeOnly(false)->comment('Comment')->contentMediaType('text/plain')
            ->message('minLength', 'Give a name.')->ui(widget: 'text', group: 'main')->link('options', '/api')
            ->translatable(true)->portableType('label')->annotation('x-surface', ['locked' => true]);
        $nullable = $annotated->nullable();
        foreach ($annotated->all() as $keyword => $value) {
            if (!in_array($keyword, ['type', '$ref'], true)) {
                self::assertSame($value, $nullable->get($keyword), $keyword);
            }
        }
        if ($nullable->has('anyOf')) {
            self::assertSame(['$ref'], array_keys($nullable->get('anyOf')[0]->all()));
        }
    }

    public function testMessagesAndLabelsApplyToAWrappedValue(): void
    {
        // No branch can be singled out, so the error's code is `anyOf`, not `enum`.
        $status = Schema::enum(['draft', 'live'])->title('Status')->message('anyOf', 'Pick a status.');
        $registry = Registry::withTypes()->add(Schema::object(['v' => $status->nullable()])->id('test:nullable')->document());
        $result = (new Validator($registry))->validate(self::decode('{"v":"other"}'), 'test:nullable');
        self::assertSame('Status', $result->annotations('/v')->title);
        self::assertSame(['anyOf' => 'Pick a status.'], $result->annotations('/v')->messages);
        self::assertSame(['Pick a status.'], Formatter::create()->messages($result));
    }

    public function testALocalReferenceResolves(): void
    {
        $object = Schema::object(['v' => Schema::of('#/$defs/code')->nullable()])->def('code', Schema::string()->minLength(2));
        self::assertTrue(self::accepts($object, '{"v":null}'));
        self::assertTrue(self::accepts($object, '{"v":"ab"}'));
        self::assertFalse(self::accepts($object, '{"v":"a"}'));
    }

    public function testADocumentKeepsItsIdentifiersAndDefinitions(): void
    {
        $document = Schema::of('#/$defs/code')->def('code', Schema::string()->minLength(2))
            ->schema(Schema::DIALECT)->id('test:code')->anchor('code')->title('Code')->nullable()->document();
        self::assertSame(['$schema', '$id', 'title', '$defs', '$anchor', 'anyOf'], array_keys((array) $document));

        $registry = Registry::withTypes()->add($document)
            ->add(Schema::object(['v' => Schema::of('test:code')])->id('test:holder')->document());
        $validator = new Validator($registry);
        self::assertTrue($validator->validate(null, 'test:code')->valid);
        self::assertTrue($validator->validate('ab', 'test:code')->valid);
        self::assertFalse($validator->validate('a', 'test:code')->valid);
        self::assertTrue($validator->validate((object) ['v' => null], 'test:holder')->valid);
        self::assertFalse($validator->validate((object) ['v' => 'a'], 'test:holder')->valid);
    }

    public function testACheckIsNotAskedAboutNull(): void
    {
        $reject = static fn (array $requests): array => array_map(
            static fn () => new CheckResult([['code' => 'check.test:never', 'params' => []]]),
            $requests,
        );
        $object = Schema::object(['v' => Schema::integer()->check('test:never')->nullable()])->id('test:nullable');
        $validator = (new Validator(Registry::withTypes()->add($object->document())))->withCheck('test:never', $reject);
        self::assertTrue($validator->validate((object) ['v' => null], 'test:nullable')->valid);
        self::assertFalse($validator->validate((object) ['v' => 1], 'test:nullable')->valid);
    }

    private static function accepts(Schema $object, string $data): bool
    {
        $registry = Registry::withTypes()->add(Schema::from($object->toDocument())->id('test:nullable')->document());
        $validator = (new Validator($registry))->withCheck('test:odd', static fn (array $requests): array => array_map(
            static fn ($request) => new CheckResult(is_int($request->value) && $request->value % 2 === 0 ? [['code' => 'check.test:odd', 'params' => []]] : []),
            $requests,
        ));
        return $validator->validate(self::decode($data), 'test:nullable')->valid;
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    private static function json(Schema $schema): string
    {
        return json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
