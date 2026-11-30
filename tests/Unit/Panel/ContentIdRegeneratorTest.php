<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel;

use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\WireColour;
use App\Entity\Panel\WireCrossSection;
use App\Panel\Content\EndpointDto;
use App\Panel\Content\PanelContent;
use App\Panel\Content\PanelContentIdRegenerator;
use App\Panel\Content\WireDto;
use App\Panel\Exchange\PanelFileReader;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PanelContentIdRegenerator::class)]
final class ContentIdRegeneratorTest extends TestCase
{
    /** @return array<string, mixed> */
    private function toArray(PanelContent $content): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(json_encode($content, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @return iterable<string, array{PanelContent}> */
    public static function contents(): iterable
    {
        yield 'web builder sample' => [B::toContent(B::sample())];
        yield 'minimal' => [B::toContent(B::minimal())];
        foreach (Fixtures::validFiles() as $file) {
            yield $file => [new PanelFileReader()->read(Fixtures::raw($file))->content];
        }
    }

    #[DataProvider('contents')]
    public function testEveryIdIsNewAndReferencesStayConsistentSuccess(PanelContent $content): void
    {
        $before = $this->toArray($content);

        $after = $this->toArray(new PanelContentIdRegenerator()->regenerate($content));

        $oldIds = Fixtures::idsIn($before);
        $newIds = Fixtures::idsIn($after);
        self::assertNotSame([], $oldIds);
        self::assertCount(\count($oldIds), $newIds);
        self::assertSame([], array_intersect($oldIds, $newIds), 'No id is kept.');
        // Every item id is unique; references (endpoints, busbar anchors) repeat an id, so compare the sets.
        self::assertSame(\count(array_unique($oldIds)), \count(array_unique($newIds)), 'Equal ids stay equal, different ids stay different.');
        foreach ($newIds as $id) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id, 'A lowercase UUID v7.');
        }
        // The same tree, key order included, once the ids are numbered in order of appearance:
        // a reference points at the regenerated id of exactly the item it pointed at before.
        self::assertSame(Fixtures::withoutIds($before), Fixtures::withoutIds($after));
    }

    public function testEverythingButTheIdsIsKeptSuccess(): void
    {
        $content = new PanelFileReader()->read(Fixtures::raw('valid/full.json'))->content;

        $regenerated = new PanelContentIdRegenerator()->regenerate($content);

        self::assertSame($content->railWidthModules, $regenerated->railWidthModules);
        self::assertSame($content->layoutVersion, $regenerated->layoutVersion);
        self::assertSame($content->inputCableSide, $regenerated->inputCableSide);
        self::assertSame($content->outputCableSide, $regenerated->outputCableSide);
        self::assertCount(\count($content->wires), $regenerated->wires);
        self::assertEquals($content->wires[0]->bends, $regenerated->wires[0]->bends);
        self::assertSame($content->rails[0]->elements[0]->label, $regenerated->rails[0]->elements[0]->label);
        self::assertSame($content->rails[0]->busbars[0]->type, $regenerated->rails[0]->busbars[0]->type);
        self::assertSame($content->rails[0]->elements[7]->phases, $regenerated->rails[0]->elements[7]->phases);
        self::assertSame($content->rails[0]->elements[7]->state, $regenerated->rails[0]->elements[7]->state);
    }

    public function testBusbarAnchorFollowsTheRegeneratedElementSuccess(): void
    {
        $content = new PanelFileReader()->read(Fixtures::raw('valid/full.json'))->content;

        $regenerated = new PanelContentIdRegenerator()->regenerate($content);

        foreach ($regenerated->rails as $i => $rail) {
            $elementIds = array_map(static fn($e) => $e->id, $rail->elements);
            foreach ($rail->busbars as $k => $busbar) {
                self::assertContains($busbar->firstElementId, $elementIds);
                $oldIndex = array_search($content->rails[$i]->busbars[$k]->firstElementId, array_map(static fn($e) => $e->id, $content->rails[$i]->elements), true);
                self::assertSame($oldIndex, array_search($busbar->firstElementId, $elementIds, true), 'The anchor is the same element.');
            }
        }
    }

    public function testEachRunUsesFreshIdsSuccess(): void
    {
        $content = B::toContent(B::sample());
        $regenerator = new PanelContentIdRegenerator();

        $first = Fixtures::idsIn($this->toArray($regenerator->regenerate($content)));
        $second = Fixtures::idsIn($this->toArray($regenerator->regenerate($content)));

        self::assertSame([], array_intersect($first, $second));
    }

    public function testReferenceToAnUnknownIdIsLeftAsItIsError(): void
    {
        $content = B::toContent(B::minimal());
        $dangling = B::uuid(999);
        $wire = new WireDto(
            B::uuid(500),
            WireColour::Brown,
            WireCrossSection::Mm4,
            new EndpointDto(EndpointKind::CableWire, cableWireId: $content->inputCables[0]->wires[0]->id),
            new EndpointDto(EndpointKind::Busbar, busbarId: $dangling, feedIndex: 0),
            [],
        );
        $withWire = new PanelContent($content->railWidthModules, 2, $content->inputCableSide, $content->outputCableSide, $content->inputCables, [], [], [], [], [$wire]);

        $regenerated = new PanelContentIdRegenerator()->regenerate($withWire);

        // (validation runs before regeneration, so a real import never gets here; the dangling reference must not be invented)
        self::assertSame($dangling, $regenerated->wires[0]->end->busbarId);
        self::assertNotSame($content->inputCables[0]->wires[0]->id, $regenerated->wires[0]->start->cableWireId);
        self::assertSame($regenerated->inputCables[0]->wires[0]->id, $regenerated->wires[0]->start->cableWireId);
        self::assertNotSame(B::uuid(500), $regenerated->wires[0]->id);
    }

    public function testAnIdUsedTwiceMapsToOneNewIdError(): void
    {
        // (a duplicate id is a validation error and never reaches the regenerator; the mapping is still deterministic)
        $content = B::toContent(B::minimal());
        $same = new WireDto(
            B::uuid(500),
            WireColour::Brown,
            WireCrossSection::Mm4,
            new EndpointDto(EndpointKind::CableWire, cableWireId: $content->inputCables[0]->wires[0]->id),
            new EndpointDto(EndpointKind::CableWire, cableWireId: $content->inputCables[0]->wires[1]->id),
            [],
        );
        $twice = new PanelContent($content->railWidthModules, 2, $content->inputCableSide, $content->outputCableSide, $content->inputCables, [], [], [], [], [$same, $same]);

        $regenerated = new PanelContentIdRegenerator()->regenerate($twice);

        self::assertSame($regenerated->wires[0]->id, $regenerated->wires[1]->id);
        self::assertNotSame(B::uuid(500), $regenerated->wires[0]->id);
    }
}
