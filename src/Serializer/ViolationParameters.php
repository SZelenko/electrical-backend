<?php

declare(strict_types=1);

namespace App\Serializer;

/**
 * The `parameters` object of a violation. A marker type (an ArrayObject, so it encodes as `{}` when
 * empty) that ViolationParametersNormalizer keeps intact: API Platform normalizes the already
 * normalized violation list once more, and a plain empty ArrayObject or stdClass would be turned
 * into `[]` by that second pass.
 *
 * @extends \ArrayObject<string, scalar>
 */
final class ViolationParameters extends \ArrayObject {}
