<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../includes/conn.php';

function modelFinderRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function modelFinderValue(string $key): string
{
    return trim((string) ($_GET[$key] ?? ''));
}

if (!isset($_SESSION['permission'])) {
    modelFinderRespond(401, ['ok' => false, 'error' => 'Your session has expired. Refresh the page and sign in again.']);
}

$action = modelFinderValue('action');

try {
    if ($action === 'bootstrap') {
        $brands = $pdo->query(
            "SELECT DISTINCT brand AS value, brand AS label FROM scrubdata
             WHERE brand IS NOT NULL AND TRIM(brand) <> '' ORDER BY brand"
        )->fetchAll(PDO::FETCH_ASSOC);
        $stats = $pdo->query(
            "SELECT
                (SELECT COUNT(DISTINCT brand) FROM scrubdata WHERE brand IS NOT NULL AND TRIM(brand) <> '') AS brands,
                (SELECT COUNT(*) FROM (SELECT DISTINCT brand, model FROM scrubdata WHERE model IS NOT NULL AND TRIM(model) <> '') pairs) AS models,
                (SELECT COUNT(DISTINCT modelcode) FROM scrubdata WHERE modelcode IS NOT NULL AND TRIM(modelcode) <> '') AS codes,
                (SELECT COUNT(*) FROM scrubcompat) AS compatible"
        )->fetch(PDO::FETCH_ASSOC);
        modelFinderRespond(200, ['ok' => true, 'brands' => $brands, 'stats' => $stats]);
    }

    if ($action === 'options') {
        $brand = modelFinderValue('brand');
        $model = modelFinderValue('model');
        $range = modelFinderValue('range');
        if ($brand === '') {
            modelFinderRespond(400, ['ok' => false, 'error' => 'Select a brand.']);
        }
        if ($model === '') {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT model AS value, model AS label FROM scrubdata
                 WHERE brand = ? AND model IS NOT NULL AND TRIM(model) <> '' ORDER BY model"
            );
            $stmt->execute([$brand]);
        } elseif ($range === '') {
            $stmt = $pdo->prepare(
                "SELECT rangeyear AS value, rangeyear AS label FROM scrubdata
                 WHERE brand = ? AND model = ? AND rangeyear IS NOT NULL AND TRIM(rangeyear) <> ''
                 GROUP BY rangeyear ORDER BY MAX(exactyear) DESC, MIN(exactyear) DESC, rangeyear"
            );
            $stmt->execute([$brand, $model]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT exactyear AS value, exactyear AS label FROM scrubdata
                 WHERE brand = ? AND model = ? AND rangeyear = ? ORDER BY exactyear DESC"
            );
            $stmt->execute([$brand, $model, $range]);
        }
        modelFinderRespond(200, ['ok' => true, 'options' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'search') {
        $q = modelFinderValue('q');
        if ($q === '') {
            modelFinderRespond(200, ['ok' => true, 'results' => []]);
        }
        $stmt = $pdo->prepare(
            "SELECT modelcode,
                    GROUP_CONCAT(DISTINCT CONCAT(brand, ' ', model) ORDER BY brand, model SEPARATOR ' · ') AS summary
             FROM scrubdata WHERE modelcode LIKE ? GROUP BY modelcode
             ORDER BY CASE WHEN modelcode LIKE ? THEN 0 ELSE 1 END, modelcode LIMIT 15"
        );
        $stmt->execute(['%' . $q . '%', $q . '%']);
        modelFinderRespond(200, ['ok' => true, 'results' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'details') {
        $modelcode = modelFinderValue('modelcode');
        $selectionYears = null;
        if ($modelcode !== '') {
            $stmt = $pdo->prepare(
                "SELECT DISTINCT modelcode FROM scrubdata WHERE UPPER(modelcode) = UPPER(?) ORDER BY modelcode"
            );
            $stmt->execute([$modelcode]);
            $codes = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $brand = modelFinderValue('brand');
            $model = modelFinderValue('model');
            $range = modelFinderValue('range');
            $yearRaw = modelFinderValue('year');
            $year = $yearRaw === '' ? null : filter_var($yearRaw, FILTER_VALIDATE_INT);
            if ($brand === '' || $model === '' || $range === '' || $year === false) {
                modelFinderRespond(400, ['ok' => false, 'error' => 'Select a brand, model, and production range.']);
            }
            $sql = 'SELECT DISTINCT modelcode, exactyear FROM scrubdata
                    WHERE brand = ? AND model = ? AND rangeyear = ?';
            $params = [$brand, $model, $range];
            if ($year !== null) {
                $sql .= ' AND exactyear = ?';
                $params[] = $year;
            }
            $stmt = $pdo->prepare($sql . ' ORDER BY exactyear DESC, modelcode');
            $stmt->execute($params);
            $selectionYears = [];
            $codesByKey = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = strtoupper($row['modelcode']);
                $codesByKey[$key] ??= $row['modelcode'];
                $selectionYears[$key][$row['exactyear']] = true;
            }
            $codes = array_values($codesByKey);
        }
        if (!$codes) {
            modelFinderRespond(200, ['ok' => true, 'groups' => []]);
        }

        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $registeredStmt = $pdo->prepare(
            "SELECT brand, model, exactyear, rangeyear, modelcode FROM scrubdata
             WHERE modelcode IN ($placeholders) ORDER BY exactyear DESC, brand, model, modelcode"
        );
        $registeredStmt->execute($codes);
        $compatibleStmt = $pdo->prepare(
            "SELECT compatbrand, compatmodel, compatyear, compatcode FROM scrubcompat
             WHERE compatcode IN ($placeholders) ORDER BY compatyear DESC, compatbrand, compatmodel, compatcode"
        );
        $compatibleStmt->execute($codes);

        $groups = [];
        foreach ($codes as $code) {
            $groups[strtoupper($code)] = ['modelcode' => (string) $code, 'registered' => [], 'compatible' => []];
        }
        foreach ($registeredStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = strtoupper($row['modelcode']);
            if (isset($groups[$key]) && ($selectionYears === null || isset($selectionYears[$key][$row['exactyear']]))) {
                $groups[$key]['registered'][] = $row;
            }
        }
        foreach ($compatibleStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = strtoupper($row['compatcode']);
            if (isset($groups[$key]) && ($selectionYears === null || isset($selectionYears[$key][$row['compatyear']]))) {
                $groups[$key]['compatible'][] = $row;
            }
        }
        modelFinderRespond(200, ['ok' => true, 'groups' => array_values($groups)]);
    }

    modelFinderRespond(400, ['ok' => false, 'error' => 'Unknown action.']);
} catch (Throwable $e) {
    error_log('Model finder error: ' . $e->getMessage());
    modelFinderRespond(500, ['ok' => false, 'error' => 'Unable to load model data.']);
}
