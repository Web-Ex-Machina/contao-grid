<?php

declare(strict_types=1);

/**
 * GRID for Contao Open Source CMS
 * Copyright (c) 2015-2026 Web ex Machina
 *
 * @category ContaoBundle
 * @package  Web-Ex-Machina/contao-grid
 * @author   Web ex Machina <contact@webexmachina.fr>
 * @link     https://github.com/Web-Ex-Machina/contao-grid/
 */

namespace WEM\GridBundle\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;
use WEM\GridBundle\Elements\GridStart;

/**
 * Converts the 1.x grids to nested elements.
 *
 * 1.x stored a grid as flat siblings: "grid-start", its items, then a "grid-stop".
 * 2.x stores the items as children of the "grid-start" element (ptable = tl_content)
 * and has no "grid-stop" element anymore. The element IDs are kept, so the item
 * settings stored in "grid_items" (keyed by item ID) still apply.
 */
class NestedGridMigration extends AbstractMigration
{
    public const GRID_STOP = 'grid-stop';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function getName(): string
    {
        return 'Grid: nest the grid items under their grid-start element';
    }

    public function shouldRun(): bool
    {
        $schemaManager = $this->connection->createSchemaManager();

        if (!$schemaManager->tablesExist(['tl_content'])) {
            return false;
        }

        return (bool) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_content WHERE type = ?', [self::GRID_STOP]);
    }

    public function run(): MigrationResult
    {
        // Every parent (article, news, portfolio item, ...) that holds a grid
        $parents = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT pid, ptable FROM tl_content WHERE type IN (?, ?)',
            [GridStart::ELEMENT_TYPE, self::GRID_STOP],
        );

        $moved = 0;
        $deleted = 0;

        foreach ($parents as $parent) {
            $elements = $this->connection->fetchAllAssociative(
                'SELECT id, type FROM tl_content WHERE pid = ? AND ptable = ? ORDER BY sorting, id',
                [$parent['pid'], $parent['ptable']],
            );

            ['moves' => $moves, 'deletes' => $deletes] = self::nest($elements);

            $this->connection->transactional(function () use ($moves, $deletes): void {
                foreach ($moves as $id => $gridId) {
                    $this->connection->update('tl_content', ['pid' => $gridId, 'ptable' => 'tl_content'], ['id' => $id]);
                }

                foreach ($deletes as $id) {
                    $this->connection->delete('tl_content', ['id' => $id]);
                }
            });

            $moved += \count($moves);
            $deleted += \count($deletes);
        }

        return $this->createResult(true, \sprintf('%d grid items nested, %d grid-stop elements deleted.', $moved, $deleted));
    }

    /**
     * Walks the flat elements of one parent, in display order.
     *
     * An element belongs to the last grid opened before it and not closed yet. A grid
     * that is never closed keeps the following elements, as 1.x did. A "grid-stop"
     * without an open grid is deleted too, it rendered nothing.
     *
     * @param list<array{id: int|string, type: string}> $elements
     *
     * @return array{moves: array<int, int>, deletes: list<int>} new pid of each moved element, IDs to delete
     */
    public static function nest(array $elements): array
    {
        $openGrids = [];
        $moves = [];
        $deletes = [];

        foreach ($elements as $element) {
            $id = (int) $element['id'];

            if (self::GRID_STOP === $element['type']) {
                array_pop($openGrids);
                $deletes[] = $id;

                continue;
            }

            if ([] !== $openGrids) {
                $moves[$id] = end($openGrids);
            }

            if (GridStart::ELEMENT_TYPE === $element['type']) {
                $openGrids[] = $id;
            }
        }

        return ['moves' => $moves, 'deletes' => $deletes];
    }
}
