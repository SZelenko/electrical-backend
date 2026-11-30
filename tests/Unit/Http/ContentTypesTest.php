<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\ContentTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ContentTypesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function zipTypes(): iterable
    {
        yield 'zip' => ['application/zip'];
        yield 'windows' => ['application/x-zip-compressed'];
        yield 'upper case' => ['Application/ZIP'];
        yield 'parameter' => ['application/zip; charset=binary'];
        yield 'surrounding whitespace' => ['  application/x-zip-compressed ; q=1'];
    }

    /** @return iterable<string, array{?string}> */
    public static function otherTypes(): iterable
    {
        yield 'json' => ['application/json'];
        yield 'octet-stream' => ['application/octet-stream'];
        yield 'x-zip' => ['application/x-zip'];
        yield 'longer subtype' => ['application/zip-extra'];
        yield 'prefix' => ['xapplication/zip'];
        yield 'parameter looks like zip' => ['application/json; type=application/zip'];
        yield 'empty' => [''];
    }

    #[DataProvider('zipTypes')]
    public function testZipContentTypesAreRecognisedSuccess(string $contentType): void
    {
        self::assertTrue(ContentTypes::isZip($this->request($contentType)));
    }

    #[DataProvider('otherTypes')]
    public function testOtherContentTypesAreNotZipError(string $contentType): void
    {
        self::assertFalse(ContentTypes::isZip($this->request($contentType)));
    }

    public function testMissingContentTypeIsNotZipError(): void
    {
        self::assertFalse(ContentTypes::isZip(new Request()));
    }

    private function request(string $contentType): Request
    {
        $request = new Request();
        $request->headers->set('Content-Type', $contentType);

        return $request;
    }
}
