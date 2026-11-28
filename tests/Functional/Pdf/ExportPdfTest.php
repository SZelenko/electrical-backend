<?php

declare(strict_types=1);

namespace App\Tests\Functional\Pdf;

use App\Entity\UserLocale;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelShapes;

/**
 * `POST /panels/{id}/pdf` success cases; Gotenberg is mocked (see PdfApiTestCase).
 *
 * @phpstan-import-type Content from PanelShapes
 */
final class ExportPdfTest extends PdfApiTestCase
{
    public function testExportReturnsThePdfSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('application/pdf', $response->getHeaders(false)['content-type'][0]);
        self::assertSame(self::PDF_BYTES, $response->getContent());
        self::assertSame('nosniff', $response->getHeaders(false)['x-content-type-options'][0] ?? null);
        self::assertCount(1, $this->gotenbergCalls);
        self::assertSame('POST', $this->lastCall()['method']);
        self::assertSame('http://electrical-api-gotenberg:3000/forms/chromium/convert/html', $this->lastCall()['url']);
        $this->assertLockFree($user);
    }

    public function testResponseIsNeverCachedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(200, $response->getStatusCode());
        $this->assertNoStore($response);
    }

    public function testNothingIsStoredAndThePanelIsUnchangedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $updatedAt = $this->connection()->fetchOne('SELECT updated_at FROM panel WHERE id = ?', [$id]);

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());

        self::assertSame($version, $this->storedVersion($id));
        self::assertSame($updatedAt, $this->connection()->fetchOne('SELECT updated_at FROM panel WHERE id = ?', [$id]));
    }

    public function testAsciiNameInContentDispositionSuccess(): void
    {
        self::mockTime('2026-11-28 21:54:00 UTC');
        [$user, $id, $version] = $this->userWithPanel('Main panel');

        $header = $this->exportPdf($user, $id, $this->exportBody($version))->getHeaders(false)['content-disposition'][0] ?? '';

        self::assertSame("attachment; filename=Main-panel_28-11-2026_23-54.pdf; filename*=utf-8''Main%20panel_28-11-2026_23-54.pdf", $header);
    }

    public function testCyrillicNameInContentDispositionSuccess(): void
    {
        self::mockTime('2026-11-28 21:54:00 UTC');
        [$user, $id, $version] = $this->userWithPanel('щит 1');

        $header = $this->exportPdf($user, $id, $this->exportBody($version))->getHeaders(false)['content-disposition'][0] ?? '';

        self::assertStringStartsWith('attachment; filename=', $header);
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/', explode('; filename*=', $header)[0], 'ASCII fallback.');
        self::assertStringContainsString("filename*=utf-8''" . rawurlencode('щит 1_28-11-2026_23-54.pdf'), $header);
    }

    public function testFilenameDateIsTheFooterStampInstantInTheRequestZoneSuccess(): void
    {
        self::mockTime('2026-12-31 22:30:00 UTC');
        [$user, $id, $version] = $this->userWithPanel('Main panel');

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'Europe/Kyiv']));

        self::assertStringContainsString('Main-panel_01-01-2027_00-30.pdf', $response->getHeaders(false)['content-disposition'][0] ?? '');
        self::assertStringContainsString('01.01.2027 00:30', $this->lastCall()['parts']['footer.html']);
    }

    public function testA4PortraitIsSentToGotenbergSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version, ['paper' => 'A4', 'orientation' => 'portrait']))->getStatusCode());

        $parts = $this->lastCall()['parts'];
        self::assertSame('8.2677', $parts['paperWidth']);
        self::assertSame('11.6929', $parts['paperHeight']);
        self::assertSame('0.3937', $parts['marginTop']);
        self::assertSame('0.7087', $parts['marginBottom']);
        self::assertSame('0.3937', $parts['marginLeft']);
        self::assertSame('0.3937', $parts['marginRight']);
        self::assertSame('true', $parts['printBackground']);
        self::assertArrayHasKey('index.html', $parts);
        self::assertArrayHasKey('footer.html', $parts);
        self::assertArrayHasKey('schematic.svg', $parts);
    }

    public function testA3LandscapeIsSentToGotenbergSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version, ['paper' => 'A3', 'orientation' => 'landscape']))->getStatusCode());

        $parts = $this->lastCall()['parts'];
        self::assertSame('16.5354', $parts['paperWidth']);
        self::assertSame('11.6929', $parts['paperHeight']);
        self::assertSame('0.3937', $parts['marginTop']);
        self::assertSame('0.7087', $parts['marginBottom']);
        self::assertStringContainsString('width="400.000mm" height="269.000mm"', $parts['schematic.svg'], 'The schematic is sized to the printable box.');
    }

    public function testA4PortraitSchematicIsSizedToThePrintableBoxSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertStringContainsString('width="190.000mm" height="269.000mm"', $this->lastCall()['parts']['schematic.svg']);
        self::assertStringContainsString('width: 190.00mm; height: 268.00mm', $this->lastCall()['parts']['index.html']);
    }

    public function testIndexHtmlEmbedsTheSchematicAsAnImageAndTheTableSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $table = ['title' => 'Вміст щита', 'sections' => [
            ['heading' => 'Автомати', 'rows' => [['Q1', 'C16'], ['Q2', 'C25']]],
            ['heading' => 'Кабелі', 'rows' => [['Вх 1', '3x4']]],
        ]];

        $this->exportPdf($user, $id, $this->exportBody($version, ['table' => $table]));

        $html = $this->lastCall()['parts']['index.html'];
        self::assertStringContainsString('<img src="schematic.svg"', $html);
        self::assertStringNotContainsString('<svg', $html, 'The drawing is an image, never inline.');
        self::assertStringContainsString('<h1>Вміст щита</h1>', $html);
        self::assertStringContainsString('<h2>Автомати</h2>', $html);
        self::assertStringContainsString('<td>C25</td>', $html);
        self::assertStringContainsString('<td>3x4</td>', $html);
        self::assertSame(2, substr_count($html, '<table>'));
        self::assertSame(3, substr_count($html, '<tr>'));
        self::assertStringContainsString('lang="uk"', $html);
    }

    public function testEmptyTableMakesOnlyTheSchematicPageSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version, ['table' => ['title' => '', 'sections' => []]]))->getStatusCode());

        $html = $this->lastCall()['parts']['index.html'];
        self::assertStringContainsString('<img src="schematic.svg"', $html);
        self::assertStringNotContainsString('<table>', $html);
        self::assertStringNotContainsString('<h1>', $html);
        self::assertStringNotContainsString('class="sheet break"', $html, 'No page break when there is no table page.');
    }

    public function testTableTextIsEscapedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $table = ['title' => '<script>alert(1)</script>', 'sections' => [['heading' => '<img src=x onerror=alert(1)>', 'rows' => [['<b>bold</b>', '"q" & \'p\'']]]]];

        $this->exportPdf($user, $id, $this->exportBody($version, ['table' => $table]));

        $html = $this->lastCall()['parts']['index.html'];
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<b>bold', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html);
        self::assertStringContainsString('&amp;', $html);
    }

    public function testFooterHasNameDateAndPageCounterInUkrainianByDefaultSuccess(): void
    {
        self::mockTime('2026-06-15 21:30:00 UTC');
        [$user, $id, $version] = $this->userWithPanel('Щиток 1');

        $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'Europe/Kyiv']));

        $footer = $this->lastCall()['parts']['footer.html'];
        self::assertStringContainsString('Щиток 1', $footer);
        self::assertStringContainsString('16.06.2026 00:30', $footer, 'Kyiv is UTC+3 in June.');
        self::assertStringContainsString('Сторінка <span class="pageNumber"></span> з <span class="totalPages"></span>', $footer);
        self::assertStringNotContainsString('Коротких замикань', $footer, 'No short circuits, no count.');
        self::assertStringContainsString('lang="uk"', $footer);
    }

    public function testFooterIsEnglishForAnEnglishUserSuccess(): void
    {
        self::mockTime('2026-06-15 21:30:00 UTC');
        [$user, $id, $version] = $this->userWithPanel('Main panel');
        $this->storeLocale($user, UserLocale::En);

        $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'UTC']));

        $footer = $this->lastCall()['parts']['footer.html'];
        self::assertStringContainsString('Main panel', $footer);
        self::assertStringContainsString('15.06.2026 21:30', $footer);
        self::assertStringContainsString('Page <span class="pageNumber"></span> of <span class="totalPages"></span>', $footer);
        self::assertStringNotContainsString('Сторінка', $footer);
        self::assertStringContainsString('lang="en"', $footer);
        self::assertStringContainsString('lang="en"', $this->lastCall()['parts']['index.html']);
    }

    public function testDateFollowsTheRequestedTimeZoneSuccess(): void
    {
        self::mockTime('2026-01-01 02:30:00 UTC');
        [$user, $id, $version] = $this->userWithPanel();

        $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'America/New_York']));
        self::assertStringContainsString('31.12.2025 21:30', $this->lastCall()['parts']['footer.html']);

        $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'Asia/Tokyo']));
        self::assertStringContainsString('01.01.2026 11:30', $this->lastCall()['parts']['footer.html']);
    }

    public function testFooterNameAndDateAreEscapedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel('<b>A</b> & "B"');

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());

        $footer = $this->lastCall()['parts']['footer.html'];
        self::assertStringNotContainsString('<b>A</b>', $footer);
        self::assertStringContainsString('&lt;b&gt;A&lt;/b&gt; &amp; &quot;B&quot;', $footer);
    }

    public function testFooterShowsTheServerSideShortCircuitCountSuccess(): void
    {
        [$user, $id] = $this->userWithPanel();
        $content = $this->shortCircuitContent();
        $saved = $this->saveContent($user, $id, $content);

        $response = $this->exportPdf($user, $id, $this->exportBody($saved['version']));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertStringContainsString('Коротких замикань: 1', $this->lastCall()['parts']['footer.html']);
    }

    public function testFooterShowsTheShortCircuitCountInEnglishSuccess(): void
    {
        [$user, $id] = $this->userWithPanel();
        $this->storeLocale($user, UserLocale::En);
        $saved = $this->saveContent($user, $id, $this->shortCircuitContent());

        $this->exportPdf($user, $id, $this->exportBody($saved['version']));

        self::assertStringContainsString('Short circuits: 1', $this->lastCall()['parts']['footer.html']);
    }

    public function testNoShortCircuitMeansNoCountInTheFooterSuccess(): void
    {
        [$user, $id] = $this->userWithPanel();
        $saved = $this->saveContent($user, $id, B::sample());

        $this->exportPdf($user, $id, $this->exportBody($saved['version']));

        self::assertStringNotContainsString('Коротких замикань', $this->lastCall()['parts']['footer.html']);
    }

    public function testTrashedPanelExportsSuccess(): void
    {
        [$user, $id] = $this->userWithPanel('In the bin');
        self::assertSame(204, $this->panelApi('DELETE', '/panels/' . $id, $user)->getStatusCode());

        $response = $this->exportPdf($user, $id, $this->exportBody($this->storedVersion($id)));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(self::PDF_BYTES, $response->getContent());
        self::assertStringContainsString('In the bin', $this->lastCall()['parts']['footer.html']);
    }

    public function testExportAfterASaveUsesTheNewVersionSuccess(): void
    {
        [$user, $id] = $this->userWithPanel();
        $saved = $this->saveContent($user, $id, B::sample());

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($saved['version']))->getStatusCode());
    }

    public function testSanitizedSchematicIsSentSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $svg = '<?xml version="1.0"?><!-- secret comment --><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 50" onload="alert(1)">'
            . '<script>alert(2)</script><style>rect{fill:url(http://evil.test/x)}</style>'
            . '<defs><clipPath id="c"><rect width="100" height="50"/></clipPath></defs>'
            . '<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">pwned</div></foreignObject>'
            . '<g id="main" clip-path="url(#c)" style="fill:red" onclick="alert(3)"><?pi x?>'
            . '<rect x="1" y="1" width="10" height="5" fill="#ff0000" href="http://evil.test" xlink:href="javascript:alert(4)"/>'
            . '<image href="http://evil.test/x.png"/><use xlink:href="#main"/>'
            . '<text x="5" y="5" font-family="Noto Sans" font-size="3.5">Щ &amp; Q1</text></g></svg>';

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => $svg]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $sent = $this->lastCall()['parts']['schematic.svg'];
        self::assertStringContainsString('id="s-c"', $sent);
        self::assertStringContainsString('id="s-main"', $sent);
        self::assertStringContainsString('clip-path="url(#s-c)"', $sent);
        self::assertStringContainsString('fill="#ff0000"', $sent);
        self::assertStringContainsString('Щ &amp; Q1', $sent);
        foreach (['script', 'alert', 'style', 'evil', 'foreignObject', 'pwned', 'onload', 'onclick', 'href', 'xlink', 'secret', '<!--', '<?', '<image', '<use'] as $needle) {
            self::assertStringNotContainsString($needle, $sent, "\"$needle\" reached Gotenberg.");
        }
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($sent));
    }

    public function testCommonTimeZonesAreAcceptedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        foreach (['UTC', 'Europe/Kyiv', 'Europe/Kiev', 'Pacific/Auckland'] as $zone) {
            self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => $zone]))->getStatusCode(), $zone);
        }
    }

    public function testTableAtEveryLimitSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $row = array_fill(0, 10, str_repeat('x', 10));
        $sections = array_fill(0, 50, ['heading' => '', 'rows' => array_fill(0, 40, $row)]);

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['table' => ['title' => '', 'sections' => $sections]]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
    }

    public function testSchematicOfExactlyFiveMebibytesIsAcceptedSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $svg = self::validSvg();
        $svg .= str_repeat(' ', 5 * 1024 * 1024 - \strlen($svg));

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => $svg]));

        self::assertSame(200, $response->getStatusCode(), substr($response->getContent(false), 0, 500));
    }

    /**
     * Two wires of one input cable bridged by a panel wire: one short circuit.
     *
     * @return Content
     */
    private function shortCircuitContent(): array
    {
        $content = B::minimal();
        $content['inputCables'] = [B::inputCable(10, [B::uuid(11), B::uuid(12)])];
        $content['wires'] = [B::wire(40, B::cableWireEnd(11), B::cableWireEnd(12))];

        return $content;
    }
}
