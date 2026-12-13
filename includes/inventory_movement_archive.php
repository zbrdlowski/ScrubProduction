<?php
declare(strict_types=1);

class InventoryMovementArchiveException extends RuntimeException
{
}

function inventoryMovementYearlyArchives(PDO $pdo): array
{
    // SQLite is used by the historical report's isolated fixtures.
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name GLOB 'archive_inventory_movements_*'"
        : "SELECT TABLE_NAME FROM information_schema.TABLES
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
             AND TABLE_NAME LIKE 'archive!_inventory!_movements!_%' ESCAPE '!'";
    $archives = [];
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (preg_match('/\Aarchive_inventory_movements_([1-9][0-9]{3})\z/', $table, $matches)) {
            $archives[(int) $matches[1]] = $table;
        }
    }
    ksort($archives, SORT_NUMERIC);
    return $archives;
}

function withInventoryMovementArchiveLock(PDO $pdo, callable $work)
{
    $lockName = "CONCAT('darkscrub.archive.', SHA1(DATABASE()))";
    if ((int) $pdo->query("SELECT GET_LOCK($lockName, 0)")->fetchColumn() !== 1) {
        throw new InventoryMovementArchiveException('Práve prebieha archivácia skladových pohybov. Skúste to znova po jej skončení.');
    }

    try {
        return $work();
    } finally {
        try {
            $pdo->query("SELECT RELEASE_LOCK($lockName)")->closeCursor();
        } catch (PDOException $e) {
            error_log('Warehouse archive lock release failed: ' . $e->getMessage());
        }
    }
}

// The active archive uses its own ID and stores the same movement fields as the routine archive.
// Call while holding the archive lock.
function moveInventoryMovementsToArchive(PDO $pdo, ?string $before = null): int
{
    $where = $before === null ? '' : 'WHERE `timestamp` < :cutoff';
    $params = $before === null ? [] : ['cutoff' => $before];
    $columns = 'order_id, item_name, shelf_name, quantity, movement_type, operator, `timestamp`';

    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    try {
        // Lock the selected range, including gaps, until the corresponding delete commits.
        $insert = $pdo->prepare("INSERT INTO archive_inventory_movements ($columns)
            SELECT $columns FROM inventory_movements $where FOR UPDATE");
        $insert->execute($params);
        $delete = $pdo->prepare("DELETE FROM inventory_movements $where");
        $delete->execute($params);
        $moved = $insert->rowCount();
        if ($moved !== $delete->rowCount()) {
            throw new InventoryMovementArchiveException('Počet skopírovaných pohybov nesúhlasí s počtom odstránených. Presun sa vrátil späť.');
        }
        $pdo->commit();
        return $moved;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function rollOverInventoryMovementArchive(PDO $pdo, int $year, callable $progress): void
{
    if ($year < 1000 || $year > 9998) {
        throw new InventoryMovementArchiveException('Zadajte platný štvormiestny rok uzávierky.');
    }

    withInventoryMovementArchiveLock($pdo, static function () use ($pdo, $year, $progress): void {
        $progress('Overujem ročné archívy a pripravenosť skladových tabuliek.');
        $archives = inventoryMovementYearlyArchives($pdo);
        if (isset($archives[$year])) {
            throw new InventoryMovementArchiveException("Archív za rok $year už existuje. Obnovte stránku a skontrolujte zvolený rok.");
        }
        if ($archives && $year <= array_key_last($archives)) {
            throw new InventoryMovementArchiveException('Rok uzávierky musí nasledovať po poslednom uloženom ročnom archíve.');
        }
        $engines = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('inventory_movements', 'archive_inventory_movements')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (($engines['inventory_movements'] ?? null) !== 'InnoDB'
            || ($engines['archive_inventory_movements'] ?? null) !== 'InnoDB') {
            throw new InventoryMovementArchiveException('Aktívne skladové tabuľky chýbajú alebo nepoužívajú InnoDB. Uzávierku nemožno spustiť.');
        }

        $annualArchive = "archive_inventory_movements_$year";
        $newArchive = 'archive_inventory_movements_next_' . bin2hex(random_bytes(6));
        $progress('Pripravujem prázdny archív pre nové fiškálne obdobie.');
        $pdo->exec("CREATE TABLE `$newArchive` LIKE `archive_inventory_movements`");
        try {
            $progress('Prázdny archív pre nové fiškálne obdobie je pripravený.');
            $progress('Presúvam všetky pohyby z aktívnej evidencie do archívu.');
            $moved = moveInventoryMovementsToArchive($pdo);
            $count = number_format($moved, 0, ',', ' ');
            $progress("Presunuté pohyby: $count.");
            $progress("Ukladám ročný archív $annualArchive a otváram nový priebežný archív.");

            // MySQL DDL commits implicitly. Swap both names in one statement, after the move commits.
            $pdo->exec("RENAME TABLE `archive_inventory_movements` TO `$annualArchive`,
                `$newArchive` TO `archive_inventory_movements`");
        } catch (Throwable $e) {
            try {
                $pdo->exec("DROP TABLE IF EXISTS `$newArchive`");
            } catch (PDOException $cleanupError) {
                error_log('Warehouse archive temporary table cleanup failed: ' . $cleanupError->getMessage());
            }
            throw $e;
        }
    });
}
