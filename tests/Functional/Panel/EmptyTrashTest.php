<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel;

use App\Entity\User;
use App\Tests\Support\PanelContentBuilder as B;

/** DELETE /panels/trash: permanently deletes all of the caller's trashed panels. */
final class EmptyTrashTest extends PanelApiTestCase
{
    // ---- Success

    public function testEmptyTrashSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $first = $this->createPanel($user, 'One');
        $second = $this->createPanel($user, 'Two');
        $this->saveContent($user, $first['id'], B::sample());
        $this->trash($user, $first['id']);
        $this->trash($user, $second['id']);
        self::assertSame(3, $this->sqlInt('SELECT COUNT(*) FROM panel_wire'));

        $response = $this->panelApi('DELETE', '/panels/trash', $user);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['deleted' => 2, 'remaining' => false], $this->json($response));
        self::assertFalse($this->panelExists($first['id']));
        self::assertFalse($this->panelExists($second['id']));
        foreach (['panel', 'cable', 'cable_wire', 'din_rail', 'element', 'panel_wire', 'terminal_block'] as $table) {
            self::assertSame(0, $this->sqlInt('SELECT COUNT(*) FROM ' . $table), $table . ' rows cascade.');
        }
        self::assertSame([], $this->listBody($this->panelApi('GET', '/panels/trash', $user))['member']);
    }

    public function testEmptyTrashKeepsActivePanelsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $active = $this->createPanel($user, 'Active');
        $this->saveContent($user, $active['id'], B::sample());
        $trashed = $this->createPanel($user, 'Trashed');
        $this->trash($user, $trashed['id']);

        $body = $this->json($this->panelApi('DELETE', '/panels/trash', $user));

        self::assertSame(['deleted' => 1, 'remaining' => false], $body);
        self::assertTrue($this->panelExists($active['id']));
        self::assertSame(3, $this->countRows('panel_wire', $active['id']), 'The active panel content is kept.');
        self::assertSame([$active['id']], array_column($this->listBody($this->panelApi('GET', '/panels', $user))['member'], 'id'));
    }

    public function testEmptyTrashKeepsOtherUsersTrashSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $mine = $this->createPanel($user, 'Mine');
        $theirs = $this->createPanel($other, 'Theirs');
        $this->saveContent($other, $theirs['id'], B::sample());
        $this->trash($user, $mine['id']);
        $this->trash($other, $theirs['id']);

        $body = $this->json($this->panelApi('DELETE', '/panels/trash', $user));

        self::assertSame(['deleted' => 1, 'remaining' => false], $body);
        self::assertFalse($this->panelExists($mine['id']));
        self::assertTrue($this->panelExists($theirs['id']));
        self::assertNotNull($this->panelRow($theirs['id'])?->deletedAt, 'Still trashed.');
        self::assertSame(3, $this->countRows('panel_wire', $theirs['id']));
    }

    public function testEmptyTrashWhenEmptySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $active = $this->createPanel($user, 'Active');

        $response = $this->panelApi('DELETE', '/panels/trash', $user);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['deleted' => 0, 'remaining' => false], $this->json($response));
        self::assertTrue($this->panelExists($active['id']));
    }

    public function testEmptyTrashTwiceSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->trash($user, $this->createPanel($user)['id']);

        self::assertSame(['deleted' => 1, 'remaining' => false], $this->json($this->panelApi('DELETE', '/panels/trash', $user)));
        self::assertSame(['deleted' => 0, 'remaining' => false], $this->json($this->panelApi('DELETE', '/panels/trash', $user)));
    }

    public function testEmptyTrashDeletesMoreThanOneBatchSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $active = $this->createPanel($user, 'Active');
        $this->bulkInsert($user, 250, true);
        $this->bulkInsert($user, 3, false);
        $this->bulkInsert($other, 120, true);
        self::assertSame(250, $this->trashedCount($user));

        $response = $this->panelApi('DELETE', '/panels/trash', $user);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['deleted' => 250, 'remaining' => false], $this->json($response));
        self::assertSame(0, $this->trashedCount($user));
        self::assertSame(120, $this->trashedCount($other));
        self::assertSame(4, $this->sqlInt('SELECT COUNT(*) FROM panel WHERE owner_id = ?', [$user->id->toRfc4122()]), 'Active panels stay.');
        self::assertTrue($this->panelExists($active['id']));
    }

    public function testEmptyTrashExactlyOneBatchSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->bulkInsert($user, 100, true);

        self::assertSame(['deleted' => 100, 'remaining' => false], $this->json($this->panelApi('DELETE', '/panels/trash', $user)));
    }

    public function testEmptyTrashDoesNotClashWithPermanentDeleteRouteSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $trashed = $this->createPanel($user, 'Trashed');
        $this->trash($user, $trashed['id']);

        // DELETE /panels/{id} (soft delete) still works and `trash` is not taken for an id.
        $active = $this->createPanel($user, 'Active');
        self::assertSame(204, $this->panelApi('DELETE', '/panels/' . $active['id'], $user)->getStatusCode());
        self::assertSame(['deleted' => 2, 'remaining' => false], $this->json($this->panelApi('DELETE', '/panels/trash', $user)));
    }

    // ---- Error

    public function testEmptyTrashUnauthorizedError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->trash($user, $panel['id']);

        self::assertSame(401, $this->panelApi('DELETE', '/panels/trash', null)->getStatusCode());
        self::assertTrue($this->panelExists($panel['id']));
    }

    public function testEmptyTrashOverTheSaveLimitError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->trash($user, $panel['id']);
        /** @var \Symfony\Component\RateLimiter\RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.panel_save_user');
        self::assertTrue($factory->create($user->id->toRfc4122())->consume(60)->isAccepted());

        $response = $this->panelApi('DELETE', '/panels/trash', $user);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('rate_limited', $this->json($response)['type']);
        self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        self::assertTrue($this->panelExists($panel['id']), 'Nothing deleted.');
    }

    public function testEmptyTrashRestoredPanelIsKeptError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->trash($user, $panel['id']);
        self::assertSame(200, $this->panelApi('POST', '/panels/' . $panel['id'] . '/restore', $user)->getStatusCode());

        self::assertSame(['deleted' => 0, 'remaining' => false], $this->json($this->panelApi('DELETE', '/panels/trash', $user)));
        self::assertTrue($this->panelExists($panel['id']));
    }

    // ---- helpers

    private function trash(User $user, string $id): void
    {
        self::assertSame(204, $this->panelApi('DELETE', '/panels/' . $id, $user)->getStatusCode());
    }

    private function bulkInsert(User $owner, int $count, bool $trashed): void
    {
        $prefix = $trashed ? 'trashed' : 'active';
        $this->connection()->executeStatement(
            "INSERT INTO panel (id, name, name_key, version, created_at, updated_at, deleted_at, owner_id, rail_width_modules, input_cable_side, output_cable_side, layout_version)
             SELECT gen_random_uuid(), :p || ' ' || n, lower(:p || ' ' || n || ' ' || :o), 1, now(), now(), CASE WHEN :t THEN now() END, :o, 60, 'top', 'bottom', 2
             FROM generate_series(1, :c) AS n",
            ['p' => $prefix, 'o' => $owner->id->toRfc4122(), 't' => $trashed, 'c' => $count],
            ['t' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'c' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
    }

    private function trashedCount(User $owner): int
    {
        return $this->sqlInt('SELECT COUNT(*) FROM panel WHERE owner_id = ? AND deleted_at IS NOT NULL', [$owner->id->toRfc4122()]);
    }
}
