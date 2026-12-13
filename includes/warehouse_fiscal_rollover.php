<?php
require_once __DIR__ . '/auth.php';
if ((int) ($_SESSION['user_id'] ?? 0) <= 0 || !auth_can('administration.warehouse_fiscal_rollover')) {
    http_response_code(403);
    echo '<div class="alert alert-danger">You do not have permission to access this page.</div>';
    return;
}
require_once __DIR__ . '/inventory_movement_archive.php';

$lastArchivedYear = array_key_last(inventoryMovementYearlyArchives($pdo));
$closingYear = $lastArchivedYear === null ? (int) date('Y') : $lastArchivedYear + 1;
$_SESSION['warehouse_fiscal_rollover_token'] ??= bin2hex(random_bytes(32));
?>

<div class="panel panel-default">
    <div class="panel-heading">
        <h3 class="panel-title">Fiškálna uzávierka skladu</h3>
    </div>
    <div class="panel-body">
        <p>Uzávierka uloží všetky pohyby z aktívnej evidencie aj z priebežného archívu do ročného archívu.
            Pre nové obdobie pripraví prázdny priebežný archív.</p>
        <?php if ($lastArchivedYear !== null): ?>
            <p>Posledný uzavretý rok: <strong><?= $lastArchivedYear ?></strong></p>
        <?php endif; ?>

        <form id="warehouse-fiscal-rollover" action="scripts/warehouse_fiscal_rollover.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['warehouse_fiscal_rollover_token'] ?>">
            <div class="form-group">
                <label for="fiscal-closing-year">Uzatváraný rok</label>
                <input type="number" class="form-control" id="fiscal-closing-year" name="closing_year"
                    min="<?= $lastArchivedYear === null ? 1000 : $closingYear ?>" max="9998" step="1"
                    value="<?= $closingYear ?>" required style="max-width: 10em;">
            </div>
            <p>Nové fiškálne obdobie: <strong id="fiscal-next-year"><?= $closingYear + 1 ?></strong></p>
            <button type="submit" class="btn btn-warning" disabled><i class="fa fa-calendar-check"></i> Spustiť uzávierku</button>
        </form>
        <noscript><p class="help-block">Na spustenie uzávierky a zobrazenie jej priebehu povoľte JavaScript.</p></noscript>

        <ul id="fiscal-rollover-progress" role="log" aria-label="Priebeh uzávierky" hidden style="margin-top: 15px;"></ul>
        <p id="fiscal-rollover-result" role="status" hidden style="margin-top: 15px;"></p>
    </div>
</div>
<script src="js/warehouse-fiscal-rollover.js?v=<?= filemtime(__DIR__ . '/../js/warehouse-fiscal-rollover.js') ?>" defer></script>
