<?php

declare(strict_types=1);

namespace App\Panel;

/** The JSON shape of one violation (422 `violations[]` and the bulk import report). */
final class ViolationView
{
    private function __construct() {}

    /** @return array{propertyPath: string, code: string, message: string, parameters: object, id?: string} */
    public static function toArray(Violation $violation): array
    {
        $item = [
            'propertyPath' => $violation->propertyPath,
            'code' => $violation->code,
            'message' => $violation->message,
            'parameters' => (object) $violation->parameters,
        ];
        if (null !== $violation->id) {
            $item['id'] = $violation->id;
        }

        return $item;
    }
}
