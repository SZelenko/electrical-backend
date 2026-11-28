<?php

declare(strict_types=1);

namespace App\Serializer;

use App\Validation\ViolationCodeMapper;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Adds our stable `code` and `parameters` to every entry of the `violations` list that API Platform
 * renders for a validation error (Symfony constraints and denormalization type errors, all formats).
 * The `code` field API Platform fills with the Symfony error UUID is replaced by our code; the
 * original `propertyPath` and English `message` are kept; API Platform's `hint` is dropped because
 * it leaks internal class names (e.g. a backed enum's FQCN). API Platform's own normalizer does the
 * work first (guarded against recursion); this one only post-processes its list.
 */
#[AutoconfigureTag('serializer.normalizer', ['priority' => 100])]
final class ViolationCodeNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    private const string GUARD = 'violation_code_normalizer';

    public function __construct(private readonly ViolationCodeMapper $mapper) {}

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ConstraintViolationListInterface
            && ($context['api_error_resource'] ?? false)
            && !isset($context[self::GUARD]);
    }

    /** @return array<class-string, false> */
    public function getSupportedTypes(?string $format): array
    {
        return [ConstraintViolationListInterface::class => false];
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        \assert($data instanceof ConstraintViolationListInterface);

        $normalized = $this->normalizer->normalize($data, $format, $context + [self::GUARD => true]);
        if (!\is_array($normalized) || !array_is_list($normalized)) {
            return $normalized;
        }

        $described = array_map($this->mapper->map(...), array_values(iterator_to_array($data)));
        foreach ($normalized as $i => $item) {
            if (!\is_array($item) || !isset($described[$i])) {
                continue;
            }
            unset($item['hint']);
            $item['code'] = $described[$i]['code'];
            $item['parameters'] = new ViolationParameters($described[$i]['parameters']);
            $normalized[$i] = $item;
        }

        return $normalized;
    }
}
