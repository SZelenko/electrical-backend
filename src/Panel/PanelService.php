<?php

declare(strict_types=1);

namespace App\Panel;

use App\Entity\Panel\Cable;
use App\Entity\Panel\CableWire;
use App\Entity\Panel\Panel;
use App\Entity\Panel\WireColour;
use App\Entity\User;
use App\Panel\Content\PanelContent;
use App\Panel\Content\PanelContentIdRegenerator;
use App\Repository\PanelRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Application service of the panel use cases (transaction script per method; one flush each).
 * Every mutating use case loads the panel owner-scoped with a row lock (`FOR UPDATE`), so
 * concurrent writers are serialised and the explicit version check cannot race. A foreign or
 * missing panel is 404 before any other check. Exceptions: copy() only reads its source panel (owner-scoped,
 * active, no lock; the source is never changed) and locks nothing; emptyTrash() runs one autocommit DELETE
 * per batch instead of one transaction.
 */
final readonly class PanelService
{
    private const string NAME_KEY_INDEX = 'uniq_panel__owner_name_key';
    private const int MAX_IMPORT_NAME_ATTEMPTS = 1000;
    private const int TRASH_BATCH_SIZE = 100;
    private const int TRASH_TIME_BUDGET_SECONDS = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private PanelRepository $panels,
        private PanelNameNormalizer $names,
        private PanelContentValidator $validator,
        private PanelContentMapper $mapper,
        private ClockInterface $clock,
        private PanelContentIdRegenerator $ids,
    ) {}

    public function create(User $owner, string $rawName): PanelDetails
    {
        $name = $this->names->normalize($rawName);

        return $this->transactional(function () use ($owner, $name): PanelDetails {
            if ($this->panels->isNameKeyTaken($owner, $name->key)) {
                throw new PanelException(PanelError::NameConflict);
            }

            $panel = new Panel($owner, $name, $this->now());
            $this->em->persist($panel);

            $cable = Cable::input(Uuid::v7(), $panel, 0, '', 230.0, 50.0, 4.0);
            $this->em->persist($cable);
            foreach ([WireColour::Brown, WireColour::Blue] as $position => $colour) {
                $this->em->persist(new CableWire(Uuid::v7(), $cable, $position, $colour));
            }
            $this->em->flush();

            return $this->details($panel);
        });
    }

    /**
     * Creates a NEW panel from an imported file: the name is normalised like on create (a name taken by an
     * active panel gets ` $conflictSuffix`, then ` $conflictSuffix 2`, ... within the name length limit), the
     * content is validated as on save (any violation: nothing is persisted), every content id is regenerated
     * and the layout version is the content's (2). One transaction, one flush. The new panel starts at
     * version 2 (created, then its content replaced), like a panel created and saved once.
     *
     * The owner row is locked for the transaction, so concurrent imports of the owner are serialised and
     * the name chosen by freeName() cannot be taken by another import meanwhile (a retry is not possible:
     * a failed flush closes the EntityManager). A concurrent create/rename can still win the name: 409.
     */
    public function import(User $owner, string $rawName, PanelContent $content, string $conflictSuffix): PanelDetails
    {
        $name = $this->names->normalize($rawName);
        $this->validator->validate($content);
        $content = $this->ids->regenerate($content);

        return $this->transactional(function () use ($owner, $name, $content, $conflictSuffix): PanelDetails {
            $this->em->lock($owner, LockMode::PESSIMISTIC_WRITE);
            $now = $this->now();
            $panel = new Panel($owner, $this->freeName($owner, $name, $conflictSuffix), $now);
            $this->em->persist($panel);

            $tree = $this->mapper->build($panel, $content);
            foreach ($tree->all() as $row) {
                $this->em->persist($row);
            }
            $panel->contentReplaced(
                $now,
                $content->railWidthModules,
                $content->inputCableSide,
                $content->outputCableSide,
                $content->layoutVersion,
            );
            $this->em->flush();

            return new PanelDetails($panel, $this->mapper->toContent($tree, $panel));
        }, true);
    }

    /**
     * "Save as": creates a NEW panel named `$rawName` from the editor's (possibly unsaved) content of the
     * active source panel. Validation runs on the SUBMITTED content (so violation paths and ids refer to what
     * the editor sent), then every content id is regenerated (ids are global keys; the editor's belong to the
     * source panel). The name rule is the one of create(): taken by an active panel is a 409. One transaction,
     * one flush; nothing is persisted on any error. The new panel starts at version 2 like an import.
     */
    public function copy(User $owner, Uuid $sourceId, string $rawName, PanelContent $content): PanelDetails
    {
        // A foreign, missing or trashed source is 404 before any other check (re-checked in the transaction).
        $this->panels->findOne($owner, $sourceId, PanelState::Active) ?? throw $this->notFound();

        $name = $this->names->normalize($rawName);
        $this->validator->validate($content);
        // A new panel is created on the current layout: a legacy (1) payload is a downgrade, as in saveContent().
        if ($content->layoutVersion < Panel::LAYOUT_VERSION_CURRENT) {
            throw new PanelValidationException([new Violation(
                'content.layoutVersion',
                'layout_version.downgrade',
                \sprintf('The layout version cannot be lowered (stored: %d).', Panel::LAYOUT_VERSION_CURRENT),
                ['current' => Panel::LAYOUT_VERSION_CURRENT],
            )]);
        }
        $content = $this->ids->regenerate($content);

        return $this->transactional(function () use ($owner, $sourceId, $name, $content): PanelDetails {
            $this->panels->findOne($owner, $sourceId, PanelState::Active) ?? throw $this->notFound();
            if ($this->panels->isNameKeyTaken($owner, $name->key)) {
                throw new PanelException(PanelError::NameConflict);
            }

            $now = $this->now();
            $panel = new Panel($owner, $name, $now);
            $this->em->persist($panel);

            $tree = $this->mapper->build($panel, $content);
            foreach ($tree->all() as $row) {
                $this->em->persist($row);
            }
            $panel->contentReplaced(
                $now,
                $content->railWidthModules,
                $content->inputCableSide,
                $content->outputCableSide,
                $content->layoutVersion,
            );
            $this->em->flush();

            return new PanelDetails($panel, $this->mapper->toContent($tree, $panel));
        }, true);
    }

    /**
     * Permanently deletes the owner's trashed panels, TRASH_BATCH_SIZE per statement (ids are selected, never
     * entities, so memory stays flat). Each batch is its own atomic DELETE (the database cascades): no long
     * transaction, and a failure midway leaves the remaining panels in the trash (the user repeats the call).
     * A panel restored meanwhile is not deleted. Stops between batches once TRASH_TIME_BUDGET_SECONDS are used
     * up (below the proxy timeout). `remaining` is true when trashed panels may be left (budget hit).
     */
    public function emptyTrash(User $owner): TrashEmptied
    {
        $deadline = hrtime(true) + self::TRASH_TIME_BUDGET_SECONDS * 1_000_000_000;
        $deleted = 0;
        while ([] !== ($ids = $this->panels->findTrashedIds($owner, self::TRASH_BATCH_SIZE))) {
            if (hrtime(true) >= $deadline) {
                return new TrashEmptied($deleted, true);
            }
            $deleted += $this->panels->deleteTrashedByIds($owner, $ids);
        }

        return new TrashEmptied($deleted, false);
    }

    /**
     * The name itself, or the first of `name suffix`, `name suffix 2`, ... that no active panel of the owner
     * has. All possibly colliding keys are loaded in one query (they share the prefix of the most truncated
     * candidate); the free one is picked in PHP.
     */
    private function freeName(User $owner, PanelName $name, string $conflictSuffix): PanelName
    {
        $longestSuffix = ' ' . $conflictSuffix . ' ' . self::MAX_IMPORT_NAME_ATTEMPTS;
        // one character less than the shortest base: case folding at the cut (final sigma) cannot break the prefix
        $prefixLength = max(1, PanelNameNormalizer::MAX_LENGTH - mb_strlen($longestSuffix) - 1);
        $taken = array_flip($this->panels->findActiveNameKeysStartingWith($owner, mb_substr($name->key, 0, $prefixLength)));

        $candidate = $name;
        for ($attempt = 1; isset($taken[$candidate->key]); ++$attempt) {
            if ($attempt > self::MAX_IMPORT_NAME_ATTEMPTS) {
                throw new PanelException(PanelError::NameConflict);
            }
            $suffix = ' ' . (1 === $attempt ? $conflictSuffix : $conflictSuffix . ' ' . $attempt);
            $base = mb_substr($name->value, 0, PanelNameNormalizer::MAX_LENGTH - mb_strlen($suffix));
            $base = (string) preg_replace('/[\p{Z}\s]+$/u', '', $base);
            $candidate = $this->names->normalize($base . $suffix);
        }

        return $candidate;
    }

    /** The saved panel row (active or trashed) without its content; 404 when missing or foreign. */
    public function getPanel(User $owner, Uuid $id): Panel
    {
        return $this->panels->findOne($owner, $id) ?? throw $this->notFound();
    }

    /**
     * The ids of the owner's ACTIVE panels (trash excluded) on the given layout, oldest first.
     *
     * @return list<Uuid>
     */
    public function activePanelIds(User $owner, int $layoutVersion): array
    {
        return $this->panels->findActiveIdsOnLayout($owner, $layoutVersion);
    }

    /** The number of the owner's ACTIVE panels on a layout other than `$layoutVersion`. */
    public function countActivePanelsNotOnLayout(User $owner, int $layoutVersion): int
    {
        return $this->panels->countActiveNotOnLayout($owner, $layoutVersion);
    }

    /** The content of a panel obtained from getPanel(). */
    public function contentOf(Panel $panel): PanelContent
    {
        return $this->mapper->toContent($this->panels->loadTree($panel), $panel);
    }

    public function get(User $owner, Uuid $id): PanelDetails
    {
        return $this->details($this->panels->findOne($owner, $id) ?? throw $this->notFound());
    }

    public function rename(User $owner, Uuid $id, string $rawName): PanelDetails
    {
        $name = $this->names->normalize($rawName);

        $lockedVersion = null;

        return $this->transactional(function () use ($owner, $id, $name, &$lockedVersion): PanelDetails {
            $panel = $this->panels->findOne($owner, $id, PanelState::Any, true) ?? throw $this->notFound();
            $lockedVersion = $panel->version;
            if (!$panel->isTrashed && $this->panels->isNameKeyTaken($owner, $name->key, $panel->id)) {
                throw new PanelException(PanelError::NameConflict, $lockedVersion);
            }

            $panel->rename($name, $this->now());
            $this->em->flush();

            return $this->details($panel);
        }, lockedVersion: $lockedVersion);
    }

    public function saveContent(User $owner, Uuid $id, int $version, PanelContent $content): PanelDetails
    {
        // Validated before the transaction opens, so no row lock is held for it (a stale and invalid payload is a 422).
        $this->validator->validate($content);
        $lockedVersion = null;

        return $this->transactional(function () use ($owner, $id, $version, $content, &$lockedVersion): PanelDetails {
            $panel = $this->panels->findOne($owner, $id, PanelState::Active, true) ?? throw $this->notFound();
            $lockedVersion = $panel->version;
            if ($panel->version !== $version) {
                throw new PanelException(PanelError::VersionConflict, $panel->version);
            }

            if ($content->layoutVersion < $panel->layoutVersion) {
                throw new PanelValidationException([new Violation(
                    'content.layoutVersion',
                    'layout_version.downgrade',
                    \sprintf('The layout version cannot be lowered (stored: %d).', $panel->layoutVersion),
                    ['current' => $panel->layoutVersion],
                )]);
            }

            $this->panels->deleteContent($panel);
            $tree = $this->mapper->build($panel, $content);
            foreach ($tree->all() as $row) {
                $this->em->persist($row);
            }
            $panel->contentReplaced(
                $this->now(),
                $content->railWidthModules,
                $content->inputCableSide,
                $content->outputCableSide,
                $content->layoutVersion,
            );
            $this->em->flush();

            return new PanelDetails($panel, $this->mapper->toContent($tree, $panel));
        }, true, $lockedVersion);
    }

    public function moveToTrash(User $owner, Uuid $id): void
    {
        $this->transactional(function () use ($owner, $id): void {
            $panel = $this->panels->findOne($owner, $id, PanelState::Active, true) ?? throw $this->notFound();
            $panel->moveToTrash($this->now());
            $this->em->flush();
        });
    }

    public function restore(User $owner, Uuid $id): PanelDetails
    {
        $lockedVersion = null;

        return $this->transactional(function () use ($owner, $id, &$lockedVersion): PanelDetails {
            $panel = $this->panels->findOne($owner, $id, PanelState::Any, true) ?? throw $this->notFound();
            $lockedVersion = $panel->version;
            if (!$panel->isTrashed) {
                throw new PanelException(PanelError::NotInTrash, $lockedVersion);
            }
            if ($this->panels->isNameKeyTaken($owner, $panel->nameKey)) {
                throw new PanelException(PanelError::NameConflict, $lockedVersion);
            }

            $panel->restore();
            $this->em->flush();

            return $this->details($panel);
        }, lockedVersion: $lockedVersion);
    }

    public function deletePermanently(User $owner, Uuid $id): void
    {
        $this->transactional(function () use ($owner, $id): void {
            $panel = $this->panels->findOne($owner, $id, PanelState::Any, true) ?? throw $this->notFound();
            if (!$panel->isTrashed) {
                throw new PanelException(PanelError::NotInTrash, $panel->version);
            }

            $this->panels->deletePermanently($panel);
        });
    }

    private function details(Panel $panel): PanelDetails
    {
        return new PanelDetails($panel, $this->mapper->toContent($this->panels->loadTree($panel), $panel));
    }

    /**
     * Runs the callback in a transaction (one flush at its end) and maps the unique violations we
     * expect to catalogue problems: the name-key index always; a child primary key (a client id
     * already used by another panel) only when `$contentWrite` is set. Anything else is rethrown.
     * `$lockedVersion` is filled by the callback once it holds the lock; it is attached to those 409s.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function transactional(callable $callback, bool $contentWrite = false, ?int &$lockedVersion = null): mixed
    {
        try {
            return $this->em->wrapInTransaction($callback);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), self::NAME_KEY_INDEX)) {
                throw new PanelException(PanelError::NameConflict, $lockedVersion, $e);
            }
            if ($contentWrite && 1 === preg_match('/unique constraint "[a-z_]+_pkey"/', $e->getMessage())) {
                throw new PanelException(PanelError::ContentIdConflict, $lockedVersion, $e);
            }

            throw $e;
        }
    }

    /** Current time without sub-second precision (the columns are timestamptz(0)). */
    private function now(): \DateTimeImmutable
    {
        $now = $this->clock->now();

        return $now->setTimestamp($now->getTimestamp());
    }

    private function notFound(): NotFoundHttpException
    {
        return new NotFoundHttpException('Panel not found.');
    }
}
