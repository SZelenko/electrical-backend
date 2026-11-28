<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel;

use App\Tests\Support\Doc;
use App\Tests\Support\PanelContentBuilder as B;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `layoutVersion` of the panel content and the output-cable `load`.
 */
final class LayoutVersionAndLoadTest extends PanelApiTestCase
{
    public function testNewPanelHasLayoutVersion2Success(): void
    {
        $user = $this->createVerifiedUser();

        $panel = $this->createPanel($user);

        self::assertSame(2, $panel['content']['layoutVersion']);
        self::assertSame(2, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame(2, $get['content']['layoutVersion']);
    }

    public function testKeepingLayoutVersion2Success(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $data = $this->saveContent($user, $panel['id'], B::sample());

        self::assertSame(2, $data['content']['layoutVersion']);
        self::assertSame(2, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));
    }

    public function testRaisingLayoutVersion1To2Success(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->connection()->executeStatement('UPDATE panel SET layout_version = 1 WHERE id = ?', [$panel['id']]);
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame(1, $get['content']['layoutVersion']);

        $keep = $this->saveContent($user, $panel['id'], B::with(B::sample(), ['layoutVersion' => 1]));
        self::assertSame(1, $keep['content']['layoutVersion'], 'A legacy panel may stay legacy.');
        self::assertSame(1, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));

        $raised = $this->saveContent($user, $panel['id'], B::sample());

        self::assertSame(2, $raised['content']['layoutVersion']);
        self::assertSame(2, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));
        $again = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame(2, $again['content']['layoutVersion']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function outOfRangeLayoutVersions(): iterable
    {
        yield 'zero' => [0];
        yield 'three' => [3];
        yield 'negative' => [-1];
    }

    #[DataProvider('outOfRangeLayoutVersions')]
    public function testLayoutVersionOutOfRangeError(int $value): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $response = $this->putContent($user, $panel['id'], B::with(B::sample(), ['layoutVersion' => $value]));

        self::assertSame(
            [['code' => 'value.out_of_range', 'parameters' => ['min' => 1, 'max' => 2]]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
        self::assertSame(1, $this->storedVersion($panel['id']));
        self::assertSame(2, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));
    }

    public function testLayoutVersionMissingError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $doc = new Doc(B::sample());
        $doc->unset('layoutVersion');

        $response = $this->putContent($user, $panel['id'], $doc->content());

        self::assertSame(
            [['code' => 'value.invalid_type', 'parameters' => []]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    public function testLayoutVersionStringError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $response = $this->putContent($user, $panel['id'], B::with(B::sample(), ['layoutVersion' => '2']));

        self::assertSame(
            [['code' => 'value.invalid_type', 'parameters' => []]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
    }

    public function testLayoutVersionDowngradeError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $stored = $this->saveContent($user, $panel['id'], B::sample());
        $before = $this->connection()->fetchAssociative('SELECT version, updated_at, layout_version FROM panel WHERE id = ?', [$panel['id']]);

        $response = $this->putContent($user, $panel['id'], B::with(B::minimal(), ['layoutVersion' => 1]));

        self::assertSame(
            [['code' => 'layout_version.downgrade', 'parameters' => ['current' => 2]]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
        // Nothing persisted: row, version, and the whole content tree are unchanged.
        self::assertSame($before, $this->connection()->fetchAssociative('SELECT version, updated_at, layout_version FROM panel WHERE id = ?', [$panel['id']]));
        self::assertSame(2, $this->countRows('cable', $panel['id']));
        self::assertSame(3, $this->countRows('panel_wire', $panel['id']));
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertEquals($stored['content'], $get['content']);
        self::assertSame($stored['version'], $get['version']);
    }

    public function testStaleVersionWithDowngradeIs409Error(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $response = $this->putContent($user, $panel['id'], B::with(B::sample(), ['layoutVersion' => 1]), 99);

        $this->assertPanelProblem($response, 409, 'panel_version_conflict');
        self::assertSame(1, $this->storedVersion($panel['id']));
        self::assertSame(2, $this->sqlInt('SELECT layout_version FROM panel WHERE id = ?', [$panel['id']]));
    }

    /** @return iterable<string, array{string}> */
    public static function loads(): iterable
    {
        yield 'socket' => ['socket'];
        yield 'lighting' => ['lighting'];
    }

    #[DataProvider('loads')]
    public function testOutputLoadRoundTripSuccess(string $load): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::sample();
        $content['outputCables'] = [B::outputCable(20, [B::uuid(21)], 'First', '', 'socket'), B::outputCable(25, [B::uuid(26)], 'Second', '', $load)];

        $data = $this->saveContent($user, $panel['id'], $content);

        self::assertSame(['socket', $load], array_column($data['content']['outputCables'], 'load'));
        self::assertSame([$load], $this->connection()->fetchFirstColumn("SELECT load FROM cable WHERE panel_id = ? AND position = 1 AND kind = 'output'", [$panel['id']]));
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame(['socket', $load], array_column($get['content']['outputCables'], 'load'));
    }

    public function testLoadChangeIsPersistedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::sample();
        $this->saveContent($user, $panel['id'], $content);
        $content = B::with($content, ['outputCables.0.load' => 'lighting']);

        $data = $this->saveContent($user, $panel['id'], $content);

        self::assertSame('lighting', $data['content']['outputCables'][0]['load']);
        self::assertSame(['lighting'], $this->connection()->fetchFirstColumn("SELECT load FROM cable WHERE panel_id = ? AND kind = 'output'", [$panel['id']]));
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame('lighting', $get['content']['outputCables'][0]['load']);
    }

    public function testInputCableHasNoLoadSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $created = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertArrayNotHasKey('load', $created['content']['inputCables'][0]);

        $data = $this->saveContent($user, $panel['id'], B::sample());
        self::assertArrayNotHasKey('load', $data['content']['inputCables'][0]);
        self::assertSame(
            0,
            $this->sqlInt("SELECT COUNT(*) FROM cable WHERE panel_id = ? AND kind = 'input' AND load IS NOT NULL", [$panel['id']]),
        );
    }

    public function testLoadOnAnInputCableIsIgnoredSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(B::sample(), ['inputCables.0.load' => 'lighting']);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayNotHasKey('load', $this->panelBody($response)['content']['inputCables'][0]);
        self::assertSame(
            0,
            $this->sqlInt("SELECT COUNT(*) FROM cable WHERE panel_id = ? AND kind = 'input' AND load IS NOT NULL", [$panel['id']]),
        );
    }

    /** @return iterable<string, array{callable(Doc): void}> */
    public static function invalidLoads(): iterable
    {
        yield 'missing' => [static function (Doc $c): void {
            $c->unset('outputCables.0.load');
        }];
        yield 'null' => [static function (Doc $c): void {
            $c->set('outputCables.0.load', null);
        }];
        yield 'unknown value' => [static function (Doc $c): void {
            $c->set('outputCables.0.load', 'heater');
        }];
        yield 'uppercase' => [static function (Doc $c): void {
            $c->set('outputCables.0.load', 'SOCKET');
        }];
        yield 'number' => [static function (Doc $c): void {
            $c->set('outputCables.0.load', 1);
        }];
    }

    /** @param callable(Doc): void $mutate */
    #[DataProvider('invalidLoads')]
    public function testOutputLoadInvalidError(callable $mutate): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $doc = new Doc(B::sample());
        $mutate($doc);

        $response = $this->putContent($user, $panel['id'], $doc->content());

        self::assertSame(
            [['code' => 'value.invalid_type', 'parameters' => []]],
            $this->violationCodesAt($response, 'content.outputCables[0].load'),
        );
        self::assertSame(1, $this->storedVersion($panel['id']));
        self::assertSame(1, $this->countRows('cable', $panel['id']));
    }

    public function testDatabaseRejectsOutputCableWithoutLoadError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], B::sample());

        try {
            $this->connection()->executeStatement("UPDATE cable SET load = NULL WHERE panel_id = ? AND kind = 'output'", [$panel['id']]);
            self::fail('chk_cable__load must reject an output cable without load.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_cable__load', $e->getMessage());
        }
    }

    public function testDatabaseRejectsInputCableWithLoadError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        try {
            $this->connection()->executeStatement("UPDATE cable SET load = 'socket' WHERE panel_id = ? AND kind = 'input'", [$panel['id']]);
            self::fail('chk_cable__load must reject an input cable with a load.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_cable__load', $e->getMessage());
        }
    }

    public function testDatabaseRejectsUnknownLoadError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], B::sample());

        try {
            $this->connection()->executeStatement("UPDATE cable SET load = 'heater' WHERE panel_id = ? AND kind = 'output'", [$panel['id']]);
            self::fail('chk_cable__load must reject an unknown load.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_cable__load', $e->getMessage());
        }
    }

    /** @return iterable<string, array{int}> */
    public static function invalidStoredLayoutVersions(): iterable
    {
        yield 'zero' => [0];
        yield 'three' => [3];
    }

    #[DataProvider('invalidStoredLayoutVersions')]
    public function testDatabaseRejectsLayoutVersionOutsideRangeError(int $value): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        try {
            $this->connection()->executeStatement('UPDATE panel SET layout_version = ? WHERE id = ?', [$value, $panel['id']]);
            self::fail('chk_panel__layout_version must reject ' . $value . '.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_panel__layout_version', $e->getMessage());
        }
    }
}
