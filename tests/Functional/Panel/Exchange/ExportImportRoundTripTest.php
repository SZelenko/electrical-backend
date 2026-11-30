<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\DataProvider;

/** Export, then import the exported file: the same drawing comes back (only the ids are new). */
final class ExportImportRoundTripTest extends ExchangeApiTestCase
{
    public function testWebPanelRoundTripsThroughTheFileSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Round trip');
        $saved = $this->saveContent($user, $panel['id'], B::sample());

        $imported = $this->importOk($user, $this->exportOk($user, $panel['id']));

        self::assertNotSame($panel['id'], $imported['id']);
        self::assertSame('Round trip (імпорт)', $imported['name'], 'The name is taken by the original.');
        self::assertSame(Fixtures::withoutIds($saved['content']), Fixtures::withoutIds($imported['content']));
        self::assertSame([], array_intersect(Fixtures::idsIn($saved['content']), Fixtures::idsIn($imported['content'])), 'The ids of the original are not reused.');
        self::assertSame(\count($saved['shortCircuits']), \count($imported['shortCircuits']));
        // the original is untouched
        $original = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertEquals($saved['content'], $original['content']);
        self::assertSame($saved['version'], $original['version']);
    }

    /** @return iterable<string, array{string}> */
    public static function validFixtures(): iterable
    {
        foreach (Fixtures::validFiles() as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('validFixtures')]
    public function testFixtureSurvivesImportExportImportExportSuccess(string $fixture): void
    {
        $user = $this->createVerifiedUser();

        $first = $this->importOk($user, Fixtures::raw($fixture));
        $exported1 = $this->exportOk($user, $first['id']);
        $second = $this->importOk($user, $exported1);
        $exported2 = $this->exportOk($user, $second['id']);

        $a = $this->decode($exported1);
        $b = $this->decode($exported2);
        self::assertSame(Fixtures::withoutIds($a->get('content')), Fixtures::withoutIds($b->get('content')));
        self::assertSame(Fixtures::withoutIds(PanelFileDoc::fixture($fixture)->get('content')), Fixtures::withoutIds($a->get('content')), 'The export is the fixture again: the Java writer\'s form.');
        self::assertSame(Fixtures::withoutIds($first['content']), Fixtures::withoutIds($second['content']));
        self::assertNotSame($a->get('id'), $b->get('id'));
        self::assertSame([], array_intersect(Fixtures::idsIn($a->at('content')->toArray()), Fixtures::idsIn($b->at('content')->toArray())));
    }

    public function testShortCircuitSurvivesTheRoundTripSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $first = $this->importOk($user, Fixtures::raw('valid/short-circuit.json'));

        $second = $this->importOk($user, $this->exportOk($user, $first['id']));

        self::assertCount(1, $first['shortCircuits']);
        self::assertCount(1, $second['shortCircuits']);
        self::assertSame(Fixtures::withoutIds($first['shortCircuits']), Fixtures::withoutIds($second['shortCircuits']));
    }

    public function testExportOfATrashedPanelImportsAsAnActivePanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Thrown away');
        $this->saveContent($user, $panel['id'], B::sample());
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $user);

        $imported = $this->importOk($user, $this->exportOk($user, $panel['id']));

        self::assertSame('Thrown away', $imported['name'], 'A trashed panel does not hold its name.');
        self::assertNull($this->panelRow($imported['id'])?->deletedAt);
    }

    public function testImportedPanelCanBeEditedAndSavedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $imported = $this->importOk($user, Fixtures::raw('valid/full.json'));

        $response = $this->putContent($user, $imported['id'], $imported['content'], $imported['version']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame($imported['version'] + 1, $this->panelBody($response)['version']);
    }

    public function testImportedPanelExportsWithTheVersionItWasSavedAtSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $imported = $this->importOk($user, Fixtures::raw('valid/minimal.json'));

        self::assertSame(200, $this->exportFile($user, $imported['id'], '?version=' . $imported['version'])->getStatusCode());
        self::assertSame(409, $this->exportFile($user, $imported['id'], '?version=' . ($imported['version'] - 1))->getStatusCode());
    }
}
