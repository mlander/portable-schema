<?php

declare(strict_types=1);

namespace PortableSchema\Tests\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PortableSchema\Builder\Keywords;
use PortableSchema\Builder\Schema;

/**
 * A keyword method takes its value by the name its `@method` line documents, and by no other.
 */
final class NamedArgumentsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function calls(): iterable
    {
        yield 'a string' => ['ref', 'ref', 'x'];
        yield 'a number' => ['minLength', 'limit', 3];
        yield 'null' => ['default', 'value', null];
        yield 'a boolean' => ['readOnly', 'readOnly', false];
        yield 'a schema' => ['items', 'schema', ['type' => 'string']];
        yield 'a word PHP reserves' => ['if', 'schema', ['required' => ['a']]];
        yield 'a list of schemas' => ['prefixItems', 'schemas', [['type' => 'string'], true]];
        yield 'a map of schemas' => ['patternProperties', 'schemas', ['^a' => ['type' => 'string']]];
        yield 'an x-portable keyword' => ['portableType', 'type', 'label'];
        yield 'another one' => ['messages', 'messages', ['enum' => 'Pick one.']];
    }

    #[DataProvider('calls')]
    public function testANameSaysTheSameAsThePosition(string $method, string $parameter, mixed $value): void
    {
        $base = Schema::string()->title('T')->required()->nullable();
        self::assertSame($base->$method($value)->toJson(), $base->$method(...[$parameter => $value])->toJson());
    }

    /**
     * The `@method` lines are the one list of names; this holds that every keyword method without a method of its own
     * has one, in the form the class reads.
     */
    public function testEveryKeywordMethodTakesItsDocumentedName(): void
    {
        $class = new \ReflectionClass(Schema::class);
        $starts = array_values($class->getConstant('SHARED'));
        $count = 0;
        foreach (Keywords::TABLE as $keyword => $shape) {
            $method = Keywords::method($keyword);
            if ($class->hasMethod($method) || in_array($method, $starts, true)) {
                continue;
            }
            self::assertSame(1, preg_match('/@method self ' . $method . '\([^$)]*\$(\w+)\)/', $class->getDocComment(), $line), $method);
            $value = $shape === Keywords::VALUE ? 'v' : ($shape === Keywords::SCHEMA ? true : ['a' => true]);
            self::assertSame(Schema::any()->$method($value)->toJson(), Schema::any()->$method(...[$line[1] => $value])->toJson(), $method);
            $count++;
        }
        self::assertGreaterThan(40, $count);
    }

    public function testAnUnknownNameIsRefused(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Unknown named parameter $max: Schema::minLength() takes $limit.');
        Schema::string()->minLength(max: 3);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function counts(): iterable
    {
        yield 'none' => [[]];
        yield 'two' => [[1, 2]];
        yield 'by position and by name' => [[1, 'limit' => 2]];
        yield 'an unknown name beside the value' => [[1, 'max' => 2]];
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    #[DataProvider('counts')]
    public function testAnotherNumberOfArgumentsIsRefused(array $arguments): void
    {
        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage("Schema::minLength() takes the keyword's value as its one argument.");
        Schema::string()->minLength(...$arguments);
    }
}
