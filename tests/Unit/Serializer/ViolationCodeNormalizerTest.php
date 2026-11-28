<?php

declare(strict_types=1);

namespace App\Tests\Unit\Serializer;

use App\Serializer\ViolationCodeNormalizer;
use App\Validation\ViolationCodeMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

#[CoversClass(ViolationCodeNormalizer::class)]
final class ViolationCodeNormalizerTest extends TestCase
{
    private const string GUARD = 'violation_code_normalizer';

    public function testSupportsApiErrorViolationListSuccess(): void
    {
        $normalizer = new ViolationCodeNormalizer(new ViolationCodeMapper());

        self::assertTrue($normalizer->supportsNormalization(new ConstraintViolationList(), 'json', ['api_error_resource' => true]));
    }

    /** @return iterable<string, array{mixed, array<string, mixed>}> */
    public static function unsupported(): iterable
    {
        yield 'guard key set' => [new ConstraintViolationList(), ['api_error_resource' => true, self::GUARD => true]];
        yield 'not an error resource' => [new ConstraintViolationList(), []];
        yield 'error resource flag false' => [new ConstraintViolationList(), ['api_error_resource' => false]];
        yield 'not a violation list' => [['a'], ['api_error_resource' => true]];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('unsupported')]
    public function testDoesNotSupportError(mixed $data, array $context): void
    {
        self::assertFalse(new ViolationCodeNormalizer(new ViolationCodeMapper())->supportsNormalization($data, 'json', $context));
    }

    public function testNormalizeReplacesCodeDropsHintAndWrapsParametersSuccess(): void
    {
        $list = new ConstraintViolationList([
            new ConstraintViolation('Too long.', null, ['{{ limit }}' => 16], null, 'label', 'x', null, Length::TOO_LONG_ERROR),
            new ConstraintViolation('Blank.', null, [], null, 'name', '', null, NotBlank::IS_BLANK_ERROR),
        ]);
        $inner = $this->inner([
            ['propertyPath' => 'label', 'message' => 'Too long.', 'code' => Length::TOO_LONG_ERROR, 'hint' => 'App\\Foo::$bar'],
            ['propertyPath' => 'name', 'message' => 'Blank.', 'code' => NotBlank::IS_BLANK_ERROR, 'hint' => 'App\\Foo::$baz'],
        ]);

        $result = $this->normalizer($inner)->normalize($list, 'json', ['api_error_resource' => true]);

        self::assertIsArray($result);
        /** @var array<int, mixed> $result */
        self::assertSame('value.too_long', $this->at($result, 0)['code']);
        self::assertInstanceOf(\ArrayObject::class, $this->at($result, 0)['parameters']);
        self::assertSame(['max' => 16], $this->at($result, 0)['parameters']->getArrayCopy());
        self::assertSame('value.blank', $this->at($result, 1)['code']);
        self::assertInstanceOf(\ArrayObject::class, $this->at($result, 1)['parameters']);
        self::assertCount(0, $this->at($result, 1)['parameters']);
        foreach ($result as $i => $item) {
            self::assertArrayNotHasKey('hint', $this->at($result, $i));
            self::assertInstanceOf(\ArrayObject::class, $this->at($result, $i)['parameters']);
        }
        self::assertSame('Too long.', $this->at($result, 0)['message']);
        self::assertSame('label', $this->at($result, 0)['propertyPath']);
        self::assertSame('{"max":16}', json_encode($this->at($result, 0)['parameters']));
        self::assertSame('{}', json_encode($this->at($result, 1)['parameters']));
    }

    public function testNormalizeSkipsNonArrayEntriesError(): void
    {
        $list = new ConstraintViolationList([
            new ConstraintViolation('Blank.', null, [], null, 'a', '', null, NotBlank::IS_BLANK_ERROR),
            new ConstraintViolation('Blank.', null, [], null, 'b', '', null, NotBlank::IS_BLANK_ERROR),
        ]);
        $inner = $this->inner(['not an array', ['propertyPath' => 'b', 'message' => 'Blank.', 'code' => 'x']]);

        $result = $this->normalizer($inner)->normalize($list, 'json', ['api_error_resource' => true]);

        self::assertIsArray($result);
        /** @var array<int, mixed> $result */
        self::assertSame('not an array', $result[0]);
        self::assertSame('value.blank', $this->at($result, 1)['code']);
    }

    public function testNormalizeSkipsEntriesWithoutAViolationError(): void
    {
        $list = new ConstraintViolationList([
            new ConstraintViolation('Blank.', null, [], null, 'a', '', null, NotBlank::IS_BLANK_ERROR),
        ]);
        $inner = $this->inner([['propertyPath' => 'a', 'code' => 'x'], ['propertyPath' => 'extra', 'code' => 'y']]);

        $result = $this->normalizer($inner)->normalize($list, 'json', ['api_error_resource' => true]);

        self::assertIsArray($result);
        /** @var array<int, mixed> $result */
        self::assertSame('value.blank', $this->at($result, 0)['code']);
        self::assertSame(['propertyPath' => 'extra', 'code' => 'y'], $result[1]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function passthrough(): iterable
    {
        yield 'a string' => ['text'];
        yield 'null' => [null];
        yield 'an associative array' => [['violations' => [['code' => 'x']]]];
        yield 'an ArrayObject' => [new \ArrayObject(['a' => 1])];
    }

    #[DataProvider('passthrough')]
    public function testNormalizePassesThroughOtherInnerResultsSuccess(mixed $innerResult): void
    {
        $list = new ConstraintViolationList([new ConstraintViolation('Blank.', null, [], null, 'a', '', null, NotBlank::IS_BLANK_ERROR)]);

        $result = $this->normalizer($this->inner($innerResult))->normalize($list, 'json', ['api_error_resource' => true]);

        self::assertSame($innerResult, $result);
    }

    public function testNormalizeSetsTheRecursionGuardForTheInnerCallSuccess(): void
    {
        $seen = null;
        $inner = $this->createMock(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (mixed $data, ?string $format, array $context) use (&$seen): array {
            $seen = $context;

            return [];
        });

        $this->normalizer($inner)->normalize(new ConstraintViolationList(), 'json', ['api_error_resource' => true]);

        self::assertIsArray($seen);
        self::assertTrue($seen[self::GUARD]);
        self::assertTrue($seen['api_error_resource']);
    }

    /**
     * @param array<int, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function at(array $result, int $i): array
    {
        self::assertIsArray($result[$i]);
        /** @var array<string, mixed> $item */
        $item = $result[$i];

        return $item;
    }

    private function normalizer(NormalizerInterface $inner): ViolationCodeNormalizer
    {
        $normalizer = new ViolationCodeNormalizer(new ViolationCodeMapper());
        $normalizer->setNormalizer($inner);

        return $normalizer;
    }

    private function inner(mixed $result): NormalizerInterface
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($result);

        return $inner;
    }
}
