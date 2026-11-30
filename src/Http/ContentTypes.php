<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;

/** Content-Type checks shared by the HTTP edge listener and the processors. */
final class ContentTypes
{
    private function __construct() {}

    /** `application/zip`, or the `application/x-zip-compressed` that Windows clients send; parameters ignored. */
    public static function isZip(Request $request): bool
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

        return 'application/zip' === $type || 'application/x-zip-compressed' === $type;
    }
}
