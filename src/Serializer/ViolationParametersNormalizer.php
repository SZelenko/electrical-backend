<?php

declare(strict_types=1);

namespace App\Serializer;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/** Hands ViolationParameters to the encoder as a plain ArrayObject, so an empty one stays `{}`. */
#[AutoconfigureTag('serializer.normalizer', ['priority' => 100])]
final class ViolationParametersNormalizer implements NormalizerInterface
{
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ViolationParameters;
    }

    /** @return array<class-string, true> */
    public function getSupportedTypes(?string $format): array
    {
        return [ViolationParameters::class => true];
    }

    /** @return \ArrayObject<string, scalar> */
    public function normalize(mixed $data, ?string $format = null, array $context = []): \ArrayObject
    {
        \assert($data instanceof ViolationParameters);

        return new \ArrayObject($data->getArrayCopy());
    }
}
