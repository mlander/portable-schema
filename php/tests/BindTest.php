<?php

declare(strict_types=1);

namespace PortableSchema\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Json;
use PortableSchema\Pointer;

/**
 * x-portable-bind: an annotation for hosts. The validator gives the same result without it and leaves the data alone;
 * the pointer functions find what its sources hold (fixtures/bindings.json).
 */
final class BindTest extends TestCase
{
    private const FIXTURE = 'conformance/validation/keywords/bind.test.json';

    public function testTheResultIsTheSameWithoutTheKeyword(): void
    {
        [$with, $cases] = Fixtures::load(self::FIXTURE);
        $without = json_decode(json_encode($with));
        $removed = 0;
        self::strip($without, $removed);
        self::assertSame(4, $removed);
        foreach ($cases as $case) {
            $before = serialize($case->data);
            self::assertEquals(
                Fixtures::run(self::FIXTURE, $without, $case)->errors,
                Fixtures::run(self::FIXTURE, $with, $case)->errors,
                $case->description,
            );
            self::assertSame($before, serialize($case->data), 'The data is unchanged');
        }
    }

    /**
     * @return iterable<string, array{\stdClass}>
     */
    public static function bindings(): iterable
    {
        foreach (Json::decodeFile(Fixtures::DIRECTORY . '/bindings.json') as $case) {
            yield $case->description => [$case];
        }
    }

    #[DataProvider('bindings')]
    public function testWhatTheSourcesHold(\stdClass $case): void
    {
        $supplies = new \stdClass();
        foreach (get_object_vars($case->bindings) as $name => $pointer) {
            [$found, $value] = Pointer::resolveRelative($pointer, $case->location, $case->data);
            if ($found) {
                $supplies->{$name} = $value;
            }
        }
        self::assertSame(json_encode($case->supplies), json_encode($supplies));
    }

    public function testTheBindingsFileIsValid(): void
    {
        self::assertSame([], Fixtures::problems(Json::decodeFile(Fixtures::DIRECTORY . '/bindings.json'), 'bindings.schema.json'));
    }

    private static function strip(mixed $value, int &$removed): void
    {
        if ($value instanceof \stdClass && isset($value->{'x-portable-bind'})) {
            unset($value->{'x-portable-bind'});
            $removed++;
        }
        if (is_array($value) || $value instanceof \stdClass) {
            foreach ($value as $item) {
                self::strip($item, $removed);
            }
        }
    }
}
