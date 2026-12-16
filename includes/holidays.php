<?php
// includes/holidays.php
// Six-month holiday / time off planning grid.

require_once __DIR__ . '/../scripts/accounting/ui_helpers.php';
require_once __DIR__ . '/holiday_company.php';

$holidayPermission = intval($_SESSION['permission'] ?? 0);
$holidayDepartmentId = intval($_SESSION['dpt'] ?? 0);
$holidayCanManage = $holidayPermission === 900
  || ($holidayPermission === 500 && $holidayDepartmentId === 3);
$holidayEmpId = intval($_SESSION['user_id'] ?? 0);
$holidayToday = date('Y-m-d');

function holidayTableExists(mysqli $conn, string $table): bool
{
  $safe = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '{$safe}'");
  return $res && $res->num_rows > 0;
}

function holidayColumnExists(mysqli $conn, string $table, string $column): bool
{
  $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
  $safeColumn = $conn->real_escape_string($column);
  $res = $conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeColumn}'");
  return $res && $res->num_rows > 0;
}

function holidayRedirect(string $url): void
{
  if (!headers_sent()) {
    header('Location: ' . $url, true, 303);
    exit;
  }

  $jsonUrl = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  $htmlUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
  echo "<script>window.location.replace({$jsonUrl});</script>";
  echo "<noscript><meta http-equiv=\"refresh\" content=\"0;url={$htmlUrl}\"></noscript>";
  exit;
}

function holidayTypeLabel(string $type): string
{
  $labels = [
    'holiday' => 'Holiday',
    'toil' => 'Nahradne volno',
    'doctor' => 'Doctor',
    'sick' => 'Sick',
    'other' => 'Other',
  ];
  return $labels[$type] ?? ucfirst($type);
}

function holidayStatusBadge(string $status): string
{
  $map = [
    'pending' => ['warning', 'Pending'],
    'approved' => ['success', 'Approved'],
    'rejected' => ['danger', 'Rejected'],
    'cancelled' => ['secondary', 'Cancelled'],
  ];
  [$class, $label] = $map[$status] ?? ['secondary', ucfirst($status)];
  return '<span class="badge badge-' . $class . '">' . htmlspecialchars($label) . '</span>';
}

function holidayCellCode(string $type, string $status): string
{
  if ($type === 'holiday') {
    return $status === 'approved' ? 'Ah' : 'Rh';
  }
  if ($type === 'toil') {
    return $status === 'approved' ? 'At' : 'Rt';
  }
  if ($type === 'doctor') {
    return 'D';
  }
  if ($type === 'sick') {
    return 'S';
  }
  return $status === 'approved' ? 'A' : 'R';
}

function holidayRangeDates(string $start, string $end): array
{
  $dates = [];
  $cursor = new DateTime($start);
  $last = new DateTime($end);
  while ($cursor <= $last) {
    $dates[] = $cursor->format('Y-m-d');
    $cursor->modify('+1 day');
  }
  return $dates;
}

function holidayValidDate(string $date): bool
{
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    return false;
  }
  [$y, $m, $d] = array_map('intval', explode('-', $date));
  return checkdate($m, $d, $y);
}

function holidayIsNonWorkingDate(string $date, array $publicHolidays): bool
{
  $dt = new DateTime($date);
  $isWeekend = intval($dt->format('N')) >= 6;
  $isPublicHoliday = isset($publicHolidays[$dt->format('d-m')]);
  return $isWeekend || $isPublicHoliday;
}

function holidayNextWorkingDate(string $date, array $publicHolidays): string
{
  $dt = new DateTime($date);
  do {
    $dt->modify('+1 day');
    $candidate = $dt->format('Y-m-d');
  } while (holidayIsNonWorkingDate($candidate, $publicHolidays));

  return $candidate;
}

function holidayPreviousWorkingDate(string $date, array $publicHolidays): string
{
  $dt = new DateTime($date);
  do {
    $dt->modify('-1 day');
    $candidate = $dt->format('Y-m-d');
  } while (holidayIsNonWorkingDate($candidate, $publicHolidays));

  return $candidate;
}

function holidayEditableStartDate(string $date, array $publicHolidays): string
{
  return holidayIsNonWorkingDate($date, $publicHolidays)
    ? holidayNextWorkingDate($date, $publicHolidays)
    : $date;
}

function holidayCollectRequestIds(array $raw): array
{
  $ids = [];
  foreach ($raw as $item) {
    $id = is_array($item) ? intval($item['id'] ?? 0) : intval($item);
    if ($id > 0) {
      $ids[$id] = $id;
    }
  }
  return array_values($ids);
}

function holidayStmtBindParams(mysqli_stmt $stmt, string $types, array $values): bool
{
  $params = [$types];
  foreach ($values as $index => $value) {
    $params[] = &$values[$index];
  }
  return call_user_func_array([$stmt, 'bind_param'], $params);
}

function holidayGroupRequests(array $rows, array $publicHolidays): array
{
  if (empty($rows)) {
    return [];
  }

  usort($rows, static function (array $a, array $b): int {
    $cmp = strcmp((string) ($a['employee_name'] ?? ''), (string) ($b['employee_name'] ?? ''));
    if ($cmp !== 0) {
      return $cmp;
    }
    $cmp = strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? ''));
    if ($cmp !== 0) {
      return $cmp;
    }
    $cmp = strcmp((string) ($a['start_date'] ?? ''), (string) ($b['start_date'] ?? ''));
    if ($cmp !== 0) {
      return $cmp;
    }
    return intval($a['id'] ?? 0) <=> intval($b['id'] ?? 0);
  });

  $grouped = [];

  foreach ($rows as $row) {
    $mergeKey = implode('|', [
      intval($row['employee_id'] ?? 0),
      (string) ($row['request_type'] ?? ''),
      (string) ($row['status'] ?? ''),
      trim((string) ($row['note'] ?? '')),
      trim((string) ($row['admin_note'] ?? '')),
      intval($row['requested_by'] ?? 0),
      intval($row['reviewed_by'] ?? 0),
      (string) ($row['created_at'] ?? ''),
    ]);

    $lastIndex = count($grouped) - 1;
    if ($lastIndex >= 0 && ($grouped[$lastIndex]['_merge_key'] ?? '') === $mergeKey) {
      $expectedNextDate = holidayNextWorkingDate($grouped[$lastIndex]['end_date'], $publicHolidays);
      if (($row['start_date'] ?? '') <= $expectedNextDate) {
        $grouped[$lastIndex]['end_date'] = max($grouped[$lastIndex]['end_date'], $row['end_date']);
        $grouped[$lastIndex]['request_ids'][] = intval($row['id']);
        continue;
      }
    }

    $row['request_ids'] = [intval($row['id'])];
    $row['_merge_key'] = $mergeKey;
    $grouped[] = $row;
  }

  foreach ($grouped as &$group) {
    $group['request_ids'] = holidayCollectRequestIds($group['request_ids']);
    unset($group['_merge_key']);
  }
  unset($group);

  return $grouped;
}

function holidayAvatar(?string $photo, string $name = ''): string
{
  $photo = trim((string) $photo);
  $src = $photo !== '' ? 'images/' . ltrim($photo, '/') : 'images/profile.jpg';
  $src = htmlspecialchars($src, ENT_QUOTES, 'UTF-8');
  $alt = htmlspecialchars($name !== '' ? $name : 'User', ENT_QUOTES, 'UTF-8');
  return '<img src="' . $src . '" alt="' . $alt . '" title="' . $alt . '" class="holiday-avatar" onerror="this.src=\'images/profile.jpg\';">';
}

$holidayPublicHolidays = [];
$holidayPublicHolidayFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'sviatky.php';
if (is_file($holidayPublicHolidayFile)) {
  $sviatky = [];
  ob_start();
  include $holidayPublicHolidayFile;
  ob_end_clean();

  if (isset($sviatky) && is_array($sviatky)) {
    foreach ($sviatky as $holidayDate) {
      $holidayDate = trim((string) $holidayDate);
      if (preg_match('/^\d{2}-\d{2}$/', $holidayDate)) {
        $holidayPublicHolidays[$holidayDate] = true;
      }
    }
  }
}

$holidayHasTable = holidayTableExists($conn, 'holiday_requests');
$holidayHasEmployeeFlag = holidayColumnExists($conn, 'employees', 'holiday_planner_enabled');
$holidayMessage = '';
$holidayError = '';
$holidayCompanyResult = $holidayCanManage ? ($_SESSION['holiday_company_result'] ?? null) : null;
unset($_SESSION['holiday_company_result']);
if ($holidayCanManage && empty($_SESSION['holiday_company_csrf'])) {
  $_SESSION['holiday_company_csrf'] = bin2hex(random_bytes(32));
}
$holidayCompanyStart = '';
$holidayCompanyEnd = '';
$holidayCompanyNote = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $holidayHasTable) {
  $action = $_POST['action'] ?? '';
  $requestIdsRaw = $_POST['request_ids'] ?? [];
  if (!is_array($requestIdsRaw)) {
    $requestIdsRaw = preg_split('/\s*,\s*/', (string) $requestIdsRaw, -1, PREG_SPLIT_NO_EMPTY);
  }
  $requestIds = array_values(array_filter(array_map('intval', $requestIdsRaw), static function (int $id): bool {
    return $id > 0;
  }));
  $returnStart = preg_replace('/[^0-9-]/', '', $_POST['return_start'] ?? ($_GET['start'] ?? ''));
  $returnUrl = $_SERVER['PHP_SELF'] . '?page=holidays' . ($returnStart !== '' ? '&start=' . urlencode($returnStart) : '');

  if ($action === 'create_company_holiday') {
    $holidayCompanyStart = is_string($_POST['start_date'] ?? null) ? trim($_POST['start_date']) : '';
    $holidayCompanyEnd = is_string($_POST['end_date'] ?? null) ? trim($_POST['end_date']) : '';
    $holidayCompanyNote = is_string($_POST['note'] ?? null) ? trim($_POST['note']) : '';
    $csrf = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!$holidayCanManage) {
      $holidayError = 'You do not have permission to add a company-wide holiday.';
    } elseif (!hash_equals($_SESSION['holiday_company_csrf'], $csrf)) {
      $holidayError = 'This form has expired. Refresh the page and try again.';
    } else {
      try {
        $_SESSION['holiday_company_result'] = holidayCreateCompanyLeave(
          $conn, $holidayCanManage, $holidayEmpId,
          $holidayCompanyStart, $holidayCompanyEnd, $holidayCompanyNote, $holidayPublicHolidays
        );
        holidayRedirect($_SERVER['PHP_SELF'] . '?page=holidays&start=' . substr($holidayCompanyStart, 0, 7) . '-01');
      } catch (InvalidArgumentException $error) {
        $holidayError = $error->getMessage();
      } catch (Throwable $error) {
        error_log('Company holiday creation failed: ' . $error->getMessage());
        $holidayError = 'The company-wide holiday could not be saved. All changes were rolled back.';
      }
    }
  }

  if ($action === 'create_holiday_request') {
    $employeeId = $holidayCanManage ? (intval($_POST['employee_id'] ?? 0) ?: $holidayEmpId) : $holidayEmpId;
    $type = $_POST['request_type'] ?? 'holiday';
    $allowedTypes = $holidayCanManage
      ? ['holiday', 'toil', 'doctor', 'sick', 'other']
      : ['holiday', 'toil', 'doctor', 'other'];
    if (!in_array($type, $allowedTypes, true)) {
      $type = 'holiday';
    }
    $start = trim($_POST['start_date'] ?? '');
    $end = trim($_POST['end_date'] ?? '');
    $note = trim($_POST['note'] ?? '');

    $holidayDatesAllowed = $holidayCanManage
      || (holidayValidDate($start) && holidayValidDate($end) && $start >= $holidayToday && $end >= $holidayToday);

    if ($employeeId > 0 && holidayValidDate($start) && holidayValidDate($end) && $holidayDatesAllowed) {
      if (strtotime($end) < strtotime($start)) {
        [$start, $end] = [$end, $start];
      }

      $validDates = [];

      foreach (holidayRangeDates($start, $end) as $date) {
        if (!holidayIsNonWorkingDate($date, $holidayPublicHolidays)) {
          $validDates[] = $date;
        }
      }

      if (!empty($validDates)) {
        $normalizedStart = reset($validDates);
        $normalizedEnd = end($validDates);
        $requestStatus = $type === 'doctor' ? 'approved' : 'pending';

        $stmt = $conn->prepare("INSERT INTO holiday_requests
            (employee_id, request_type, status, start_date, end_date, note, requested_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('isssssi', $employeeId, $type, $requestStatus, $normalizedStart, $normalizedEnd, $note, $holidayEmpId);
        $stmt->execute();
        $stmt->close();
      }
    }
    holidayRedirect($returnUrl);
  }

  if ($action === 'review_holiday_request' && $holidayCanManage) {
    $newStatus = $_POST['status'] ?? '';
    if (empty($requestIds)) {
      $singleRequestId = intval($_POST['request_id'] ?? 0);
      if ($singleRequestId > 0) {
        $requestIds = [$singleRequestId];
      }
    }
    $adminNote = trim($_POST['admin_note'] ?? '');
    if (!empty($requestIds) && in_array($newStatus, ['approved', 'rejected'], true)) {
      $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
      $types = 'ssi' . str_repeat('i', count($requestIds));
      $params = array_merge([$newStatus, $adminNote, $holidayEmpId], $requestIds);
      $stmt = $conn->prepare("UPDATE holiday_requests
          SET status=?, admin_note=?, reviewed_by=?, reviewed_at=NOW(), employee_seen_at=NULL
          WHERE id IN ({$placeholders}) AND status='pending'");
      holidayStmtBindParams($stmt, $types, $params);
      $stmt->execute();
      $stmt->close();
    }
    holidayRedirect($returnUrl);
  }

  if (in_array($action, ['delete_holiday_day', 'delete_approved_holiday_day'], true) && $holidayCanManage) {
    $requestId = intval($_POST['request_id'] ?? 0);
    $deleteDate = trim($_POST['delete_date'] ?? '');

    if ($requestId > 0 && holidayValidDate($deleteDate)) {
      $conn->begin_transaction();
      $operationOk = true;

      $stmt = $conn->prepare("SELECT id, start_date, end_date
          FROM holiday_requests
          WHERE id=? AND status IN ('pending','approved')
          FOR UPDATE");
      if (!$stmt) {
        $operationOk = false;
      } else {
        $stmt->bind_param('i', $requestId);
        $operationOk = $stmt->execute();
        $request = $operationOk ? $stmt->get_result()->fetch_assoc() : null;
        $stmt->close();

        if (
          !$request
          || $deleteDate < $request['start_date']
          || $deleteDate > $request['end_date']
          || holidayIsNonWorkingDate($deleteDate, $holidayPublicHolidays)
        ) {
          $operationOk = false;
        }
      }

      if ($operationOk) {
        // Stored ranges may include weekends or public holidays at either end.
        $startDate = holidayIsNonWorkingDate($request['start_date'], $holidayPublicHolidays)
          ? holidayNextWorkingDate($request['start_date'], $holidayPublicHolidays)
          : $request['start_date'];
        $endDate = holidayIsNonWorkingDate($request['end_date'], $holidayPublicHolidays)
          ? holidayPreviousWorkingDate($request['end_date'], $holidayPublicHolidays)
          : $request['end_date'];

        if ($startDate === $endDate) {
          $stmt = $conn->prepare("DELETE FROM holiday_requests WHERE id=? AND status IN ('pending','approved')");
          if ($stmt) {
            $stmt->bind_param('i', $requestId);
            $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();
          } else {
            $operationOk = false;
          }
        } elseif ($deleteDate === $startDate) {
          $newStart = holidayNextWorkingDate($deleteDate, $holidayPublicHolidays);
          $stmt = $conn->prepare("UPDATE holiday_requests SET start_date=? WHERE id=? AND status IN ('pending','approved')");
          if ($stmt) {
            $stmt->bind_param('si', $newStart, $requestId);
            $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();
          } else {
            $operationOk = false;
          }
        } elseif ($deleteDate === $endDate) {
          $newEnd = holidayPreviousWorkingDate($deleteDate, $holidayPublicHolidays);
          $stmt = $conn->prepare("UPDATE holiday_requests SET end_date=? WHERE id=? AND status IN ('pending','approved')");
          if ($stmt) {
            $stmt->bind_param('si', $newEnd, $requestId);
            $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();
          } else {
            $operationOk = false;
          }
        } else {
          $newRightStart = holidayNextWorkingDate($deleteDate, $holidayPublicHolidays);
          $newLeftEnd = holidayPreviousWorkingDate($deleteDate, $holidayPublicHolidays);
          $stmt = $conn->prepare("INSERT INTO holiday_requests
              (employee_id, request_type, status, start_date, end_date, note, admin_note,
               requested_by, reviewed_by, reviewed_at, employee_seen_at, created_at)
              SELECT employee_id, request_type, status, ?, end_date, note, admin_note,
                     requested_by, reviewed_by, reviewed_at, employee_seen_at, created_at
              FROM holiday_requests
              WHERE id=? AND status IN ('pending','approved')");
          if ($stmt) {
            $stmt->bind_param('si', $newRightStart, $requestId);
            $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
            $stmt->close();
          } else {
            $operationOk = false;
          }

          if ($operationOk) {
            $stmt = $conn->prepare("UPDATE holiday_requests SET end_date=? WHERE id=? AND status IN ('pending','approved')");
            if ($stmt) {
              $stmt->bind_param('si', $newLeftEnd, $requestId);
              $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
              $stmt->close();
            } else {
              $operationOk = false;
            }
          }
        }
      }

      if ($operationOk) {
        $conn->commit();
      } else {
        $conn->rollback();
      }
    }
    holidayRedirect($returnUrl);
  }

  if ($action === 'update_holiday_note') {
    if (empty($requestIds)) {
      $singleRequestId = intval($_POST['request_id'] ?? 0);
      if ($singleRequestId > 0) {
        $requestIds = [$singleRequestId];
      }
    }

    $note = trim($_POST['note'] ?? '');
    if (!empty($requestIds)) {
      $editableStart = holidayEditableStartDate(date('Y-m-d'), $holidayPublicHolidays);
      $conn->begin_transaction();
      $operationOk = true;

      foreach ($requestIds as $requestId) {
        $stmt = $conn->prepare("SELECT id, start_date, end_date
            FROM holiday_requests
            WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
              AND status IN ('pending','approved')
            FOR UPDATE");
        if (!$stmt) {
          $operationOk = false;
          break;
        }

        $stmt->bind_param('ii', $requestId, $holidayEmpId);
        $operationOk = $stmt->execute();
        $request = $operationOk ? $stmt->get_result()->fetch_assoc() : null;
        $stmt->close();

        if (!$operationOk) {
          break;
        }

        if (!$request || $request['end_date'] < $editableStart) {
          continue;
        }

        if ($request['start_date'] >= $editableStart) {
          $stmt = $conn->prepare("UPDATE holiday_requests
              SET note=?
              WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                AND status IN ('pending','approved')");
          if (!$stmt) {
            $operationOk = false;
            break;
          }

          $stmt->bind_param('sii', $note, $requestId, $holidayEmpId);
          $operationOk = $stmt->execute();
          $stmt->close();
          if (!$operationOk) {
            break;
          }
          continue;
        }

        $pastEnd = holidayPreviousWorkingDate($editableStart, $holidayPublicHolidays);
        if ($pastEnd < $request['start_date']) {
          $stmt = $conn->prepare("UPDATE holiday_requests
              SET note=?
              WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                AND status IN ('pending','approved')");
          if (!$stmt) {
            $operationOk = false;
            break;
          }

          $stmt->bind_param('sii', $note, $requestId, $holidayEmpId);
          $operationOk = $stmt->execute();
          $stmt->close();
          if (!$operationOk) {
            break;
          }
          continue;
        }

        $stmt = $conn->prepare("INSERT INTO holiday_requests
            (employee_id, request_type, status, start_date, end_date, note, admin_note,
             requested_by, reviewed_by, reviewed_at, employee_seen_at, created_at)
            SELECT employee_id, request_type, status, ?, end_date, ?, admin_note,
                   requested_by, reviewed_by, reviewed_at, employee_seen_at, created_at
            FROM holiday_requests
            WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
              AND status IN ('pending','approved')");
        if (!$stmt) {
          $operationOk = false;
          break;
        }

        $stmt->bind_param('ssii', $editableStart, $note, $requestId, $holidayEmpId);
        $operationOk = $stmt->execute() && $stmt->affected_rows === 1;
        $stmt->close();
        if (!$operationOk) {
          break;
        }

        $stmt = $conn->prepare("UPDATE holiday_requests
            SET end_date=?
            WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
              AND status IN ('pending','approved')");
        if (!$stmt) {
          $operationOk = false;
          break;
        }

        $stmt->bind_param('sii', $pastEnd, $requestId, $holidayEmpId);
        $operationOk = $stmt->execute();
        $stmt->close();
        if (!$operationOk) {
          break;
        }
      }

      if ($operationOk) {
        $conn->commit();
      } else {
        $conn->rollback();
      }
    }
    holidayRedirect($returnUrl);
  }

  if ($action === 'cancel_holiday_request') {
    if (empty($requestIds)) {
      $singleRequestId = intval($_POST['request_id'] ?? 0);
      if ($singleRequestId > 0) {
        $requestIds = [$singleRequestId];
      }
    }
    if (!empty($requestIds)) {
      $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
      if ($holidayCanManage) {
        $stmt = $conn->prepare("UPDATE holiday_requests
            SET status='cancelled'
            WHERE id IN ({$placeholders}) AND status='pending'");
        $types = str_repeat('i', count($requestIds));
        holidayStmtBindParams($stmt, $types, $requestIds);
      } else {
        $editableStart = holidayEditableStartDate(date('Y-m-d'), $holidayPublicHolidays);
        $conn->begin_transaction();
        $operationOk = true;

        foreach ($requestIds as $requestId) {
          $stmt = $conn->prepare("SELECT id, start_date, end_date
              FROM holiday_requests
              WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                AND status IN ('pending','approved')
              FOR UPDATE");
          if (!$stmt) {
            $operationOk = false;
            break;
          }

          $stmt->bind_param('ii', $requestId, $holidayEmpId);
          $operationOk = $stmt->execute();
          $request = $operationOk ? $stmt->get_result()->fetch_assoc() : null;
          $stmt->close();

          if (!$operationOk) {
            break;
          }

          if (!$request || $request['end_date'] < $editableStart) {
            continue;
          }

          if ($request['start_date'] >= $editableStart) {
            $stmt = $conn->prepare("UPDATE holiday_requests
                SET status='cancelled'
                WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                  AND status IN ('pending','approved')");
            if (!$stmt) {
              $operationOk = false;
              break;
            }

            $stmt->bind_param('ii', $requestId, $holidayEmpId);
            $operationOk = $stmt->execute();
            $stmt->close();
            if (!$operationOk) {
              break;
            }
            continue;
          }

          $pastEnd = holidayPreviousWorkingDate($editableStart, $holidayPublicHolidays);
          if ($pastEnd < $request['start_date']) {
            $stmt = $conn->prepare("UPDATE holiday_requests
                SET status='cancelled'
                WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                  AND status IN ('pending','approved')");
          } else {
            $stmt = $conn->prepare("UPDATE holiday_requests
                SET end_date=?
                WHERE id=? AND employee_id=? AND request_type IN ('holiday','toil','doctor','other')
                  AND status IN ('pending','approved')");
          }

          if (!$stmt) {
            $operationOk = false;
            break;
          }

          if ($pastEnd < $request['start_date']) {
            $stmt->bind_param('ii', $requestId, $holidayEmpId);
          } else {
            $stmt->bind_param('sii', $pastEnd, $requestId, $holidayEmpId);
          }
          $operationOk = $stmt->execute();
          $stmt->close();
          if (!$operationOk) {
            break;
          }
        }

        if ($operationOk) {
          $conn->commit();
        } else {
          $conn->rollback();
        }
        holidayRedirect($returnUrl);
      }
      if ($holidayCanManage) {
        $stmt->execute();
        $stmt->close();
      }
    }
    holidayRedirect($returnUrl);
  }
}

$startParam = $_GET['start'] ?? '';
if (!holidayValidDate($startParam)) {
  $startParam = date('Y-m-01');
}
$windowStart = new DateTime(date('Y-m-01', strtotime($startParam)));
$windowEnd = (clone $windowStart)->modify('+5 months')->modify('last day of this month');
$prevStart = (clone $windowStart)->modify('-6 months')->format('Y-m-01');
$nextStart = (clone $windowStart)->modify('+6 months')->format('Y-m-01');
$currentStart = date('Y-m-01');

if ($holidayHasTable && $holidayEmpId > 0) {
  $seenStmt = $conn->prepare("UPDATE holiday_requests
      SET employee_seen_at=NOW()
      WHERE employee_id=? AND status IN ('approved','rejected') AND employee_seen_at IS NULL");
  if ($seenStmt) {
    $seenStmt->bind_param('i', $holidayEmpId);
    $seenStmt->execute();
    $seenStmt->close();
  }
}

$employeeWhere = "e.active = 'Active'";
if ($holidayHasEmployeeFlag) {
  $employeeWhere .= " AND e.holiday_planner_enabled = 1";
}
$employees = [];
$employeeSql = "
    SELECT e.id, e.firstname, e.lastname, e.photo, e.active, e.position_id,
           COALESCE(p.description, 'No department') AS department_name
    FROM employees e
    LEFT JOIN position p ON p.id = e.position_id
    WHERE {$employeeWhere}
    ORDER BY department_name ASC, e.lastname ASC, e.firstname ASC";
$employeeRes = $conn->query($employeeSql);
if ($employeeRes) {
  while ($row = $employeeRes->fetch_assoc()) {
    $row['name'] = trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
    if ($row['name'] === '') {
      $row['name'] = 'Employee #' . intval($row['id']);
    }
    $employees[] = $row;
  }
}

$requestsByEmployeeDate = [];
$pendingRequests = [];
$holidayReviewRequests = [];
$holidayReviewRequestKeys = [];
$myRequests = [];
if ($holidayHasTable) {
  $rangeStart = $windowStart->format('Y-m-d');
  $rangeEnd = $windowEnd->format('Y-m-d');
  $stmt = $conn->prepare("SELECT hr.*, CONCAT_WS(' ', e.firstname, e.lastname) AS employee_name,
             e.photo, COALESCE(p.description, 'No department') AS department_name,
             CONCAT_WS(' ', rb.firstname, rb.lastname) AS reviewed_name
      FROM holiday_requests hr
      LEFT JOIN employees e ON e.id = hr.employee_id
      LEFT JOIN position p ON p.id = e.position_id
      LEFT JOIN employees rb ON rb.id = hr.reviewed_by
      WHERE hr.start_date <= ? AND hr.end_date >= ? AND hr.status IN ('pending','approved')
      ORDER BY hr.start_date ASC, hr.end_date ASC");
  $stmt->bind_param('ss', $rangeEnd, $rangeStart);
  $stmt->execute();
  $res = $stmt->get_result();
  while ($row = $res->fetch_assoc()) {
    foreach (holidayRangeDates($row['start_date'], $row['end_date']) as $date) {
      if (
        $date >= $rangeStart &&
        $date <= $rangeEnd &&
        !holidayIsNonWorkingDate($date, $holidayPublicHolidays)
      ) {
        $requestsByEmployeeDate[intval($row['employee_id'])][$date][] = $row;
      }
    }
  }
  $stmt->close();

  if ($holidayCanManage) {
    $res = $conn->query("SELECT hr.*, CONCAT_WS(' ', e.firstname, e.lastname) AS employee_name,
               COALESCE(p.description, 'No department') AS department_name
        FROM holiday_requests hr
        LEFT JOIN employees e ON e.id = hr.employee_id
        LEFT JOIN position p ON p.id = e.position_id
        WHERE hr.status='pending'
        ORDER BY hr.created_at ASC");
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $pendingRequests[] = $row;
      }
      $pendingRequests = holidayGroupRequests($pendingRequests, $holidayPublicHolidays);
      // Keep full request groups, including days outside the displayed six-month window.
      foreach ($pendingRequests as $request) {
        if ($request['start_date'] > $rangeEnd || $request['end_date'] < $rangeStart) {
          continue;
        }
        $reviewKey = intval($request['id']);
        $holidayReviewRequests[$reviewKey] = [
          'request_ids' => $request['request_ids'],
          'employee' => $request['employee_name'],
          'department' => $request['department_name'],
          'type' => holidayTypeLabel($request['request_type']),
          'dates' => date('d.m.Y', strtotime($request['start_date'])) . ' - ' . date('d.m.Y', strtotime($request['end_date'])),
          'note' => (string) ($request['note'] ?? ''),
        ];
        foreach ($request['request_ids'] as $requestId) {
          $holidayReviewRequestKeys[$requestId] = $reviewKey;
        }
      }
      $pendingRequests = array_slice($pendingRequests, 0, 50);
    }
  }

  if ($holidayEmpId > 0) {
    $stmt = $conn->prepare("SELECT hr.*, CONCAT_WS(' ', rb.firstname, rb.lastname) AS reviewed_name
        FROM holiday_requests hr
        LEFT JOIN employees rb ON rb.id = hr.reviewed_by
        WHERE hr.employee_id=?
        ORDER BY hr.created_at DESC
        LIMIT 30");
    $stmt->bind_param('i', $holidayEmpId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
      $myRequests[] = $row;
    }
    $stmt->close();
    $myRequests = holidayGroupRequests($myRequests, $holidayPublicHolidays);
  }
}

$employeesByDepartment = [];
foreach ($employees as $employee) {
  $dept = $employee['department_name'] ?: 'No department';
  $employeesByDepartment[$dept][] = $employee;
}

$months = [];
for ($i = 0; $i < 6; $i++) {
  $monthStart = (clone $windowStart)->modify("+{$i} months");
  $monthEnd = (clone $monthStart)->modify('last day of this month');
  $months[] = [$monthStart, $monthEnd];
}

$holidayHelpPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'holidays.md';
$holidayHelpMarkdown = is_file($holidayHelpPath)
  ? (string) file_get_contents($holidayHelpPath)
  : '# Návod sa nenašiel';
?>

<style>
  .holiday-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-bottom: 12px;
  }

  .holiday-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 12px;
  }

  .holiday-avatar {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    object-fit: cover;
    margin-right: 6px;
    border: 1px solid rgba(255, 255, 255, .28);
  }

  .holiday-month-card {
    background: #404852;
    border: 1px solid #56616c;
    border-radius: 6px;
    /* Clip rounded corners without creating a scroll container for the header. */
    overflow: clip;
    box-shadow: 0 0 0 1px rgba(23, 162, 184, .12);
  }

  .holiday-month-card .card-header {
    position: sticky;
    top: var(--holiday-sticky-top, 3.5rem);
    z-index: 6;
    background: #017da3;
    border-bottom: 1px solid rgba(23, 162, 184, .65);
    color: #f8f9fa;
  }

  .holiday-month-card .card-title {
    color: #ffffff;
    font-weight: 700;
  }

  .holiday-month-card .card-body {
    background: #404852;
  }

  .holiday-table-wrap {
    overflow-x: auto;
    max-width: 100%;
    background: #404852;
  }

  .holiday-floating-table-header {
    display: none;
    position: fixed;
    left: 0;
    top: 0;
    overflow: hidden;
    pointer-events: none;
    z-index: 1020;
    background: #404852;
    box-shadow: 0 3px 8px rgba(0, 0, 0, .28);
  }

  .holiday-floating-table-header.is-active {
    display: block;
  }

  .holiday-floating-table-header .holiday-grid {
    margin-bottom: 0 !important;
  }

  .holiday-grid {
    table-layout: fixed;
    min-width: 1180px;
    margin-bottom: 0;
    background: #404852;
    border: 1px solid #56616c;
  }

  .holiday-grid th,
  .holiday-grid td {
    text-align: center;
    vertical-align: middle !important;
    padding: 4px 3px !important;
    height: 34px;
    border-color: #56616c !important;
    color: #e4e6eb;
  }

  .holiday-grid tbody tr:not(.holiday-dept-row) td:not(.holiday-employee-col) {
    padding: 0 !important;
    overflow: hidden;
  }

  .holiday-grid .holiday-employee-col {
    padding-left: 8px !important;
    position: sticky;
    left: 0;
    z-index: 3;
    min-width: 210px;
    width: 210px;
    text-align: left;
    background: #32383e !important;
    color: #f1f3f5;
  }

  .holiday-grid thead .holiday-employee-col {
    z-index: 5;
    background: #28323a !important;
    color: #ffffff;
  }

  .holiday-dept-row td {
    padding-left: 8px !important;
    background: linear-gradient(90deg,
        rgba(23, 162, 184, .28),
        #2c3338 260px,
        #2c3338) !important;
    color: #8fe6f7 !important;
    font-weight: 700;
    text-align: left;
    border-left: 3px solid #17a2b8 !important;
  }

  .holiday-day-weekend {
    background: rgba(220, 53, 69, .16) !important;
  }

  .holiday-day-public {
    background: rgba(220, 53, 69, .24) !important;
    color: #ffd9de !important;
  }

  .holiday-day-today {
    box-shadow: inset 0 0 0 2px rgba(23, 162, 184, .95);
  }

  .holiday-cell-own {
    cursor: pointer;
  }

  .holiday-cell-own:hover {
    background: rgba(23, 162, 184, .22) !important;
  }

  .holiday-pill {
    display: inline-flex;
    min-width: 24px;
    height: 22px;
    border-radius: 4px;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 700;
    border: 1px solid rgba(255, 255, 255, .28);
    box-sizing: border-box;
  }

  .holiday-cell-badges {
    display: flex;
    align-items: stretch;
    justify-content: stretch;
    width: 100%;
    height: 100%;
    min-height: 34px;
  }

  .holiday-cell-badges .holiday-pill,
  .holiday-cell-badges .holiday-delete-day-form {
    flex: 1 1 0;
    min-width: 0;
  }

  .holiday-cell-badges .holiday-pill {
    width: 100%;
    height: auto;
    min-height: 34px;
    border-radius: 0;
  }

  .holiday-delete-day-form {
    display: inline-block;
    margin: 0;
  }

  .holiday-cell-badges .holiday-delete-day-form {
    display: flex;
  }

  .holiday-delete-day {
    cursor: pointer;
    padding: 0 3px;
  }

  .holiday-cell-badges .holiday-delete-day {
    padding: 0;
  }

  .holiday-delete-day:hover,
  .holiday-delete-day:focus-visible {
    border-color: #dc3545;
    box-shadow: inset 0 0 0 1px #dc3545;
  }

  .holiday-delete-day .holiday-delete-mark {
    color: #ffb3bb;
    margin-left: 2px;
  }

  .holiday-cell-badges-stacked {
    flex-direction: column;
    height: auto;
  }

  .holiday-request-actions {
    display: flex;
    min-height: 34px;
    flex: 1 1 0;
    min-width: 0;
  }

  .holiday-request-actions .holiday-review-request {
    padding: 0;
  }

  .holiday-request-actions .holiday-delete-day-form {
    flex: 0 0 14px;
  }

  .holiday-remove-pending-day {
    width: 100%;
    border: 1px solid rgba(220, 53, 69, .65);
    background: rgba(220, 53, 69, .2);
    color: #ffb3bb;
    font-size: 14px;
    font-weight: 700;
  }

  .holiday-review-request {
    cursor: pointer;
    padding: 0 3px;
  }

  .holiday-review-request:hover,
  .holiday-review-request:focus-visible {
    box-shadow: inset 0 0 0 2px #ffc107;
    outline: none;
  }

  #holidayReviewNote {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }

  .holiday-pill-pending {
    background: rgba(255, 193, 7, .32);
    color: #ffe8a1;
  }

  .holiday-pill-approved {
    background: rgba(40, 167, 69, .38);
    color: #dff7e6;
  }

  .holiday-pill-doctor {
    background: rgba(23, 162, 184, .38);
    color: #e1f8ff;
  }

  .holiday-pill-sick {
    background: rgba(220, 53, 69, .38);
    color: #ffe1e5;
  }

  .holiday-note-edit-form {
    display: flex;
    gap: 4px;
    min-width: 240px;
  }

  .holiday-note-edit-form textarea {
    min-height: 32px;
    resize: vertical;
  }

  .holiday-request-table td {
    vertical-align: middle !important;
  }

  .holiday-help-modal .modal-content {
    background: #f8f9fa;
    color: #263238;
  }

  .holiday-help-modal .modal-header,
  .holiday-help-modal .modal-footer {
    border-color: #d7dee3;
  }

  .holiday-help-content {
    padding: 1.75rem 2.25rem;
  }

  .holiday-help-content h1 {
    font-size: 1.75rem;
    border-bottom: 2px solid #17a2b8;
    padding-bottom: .65rem;
    margin-bottom: 1.2rem;
  }

  .holiday-help-content h2 {
    font-size: 1.3rem;
    margin-top: 1.8rem;
    color: #117486;
  }

  .holiday-help-content p,
  .holiday-help-content li {
    line-height: 1.65;
  }

  .holiday-help-content code {
    color: #9c2f5b;
    background: #e9ecef;
    padding: .12rem .3rem;
    border-radius: .2rem;
  }

  @media (max-width: 575.98px) {
    .holiday-help-content {
      padding: 1.15rem;
    }
  }
</style>

<div class="container-fluid holiday-planner">
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:8px;">
    <h4 class="mb-0" style="color:#e4e6eb;"><i class="far fa-calendar-check mr-2"></i>Holiday planner</h4>
    <div class="d-flex flex-wrap" style="gap:8px;">
      <button type="button" class="btn btn-outline-info"
        data-toggle="modal" data-target="#holidayHelpModal"
        data-bs-toggle="modal" data-bs-target="#holidayHelpModal">
        <i class="fas fa-question-circle mr-1"></i> Help
      </button>
      <?php if ($holidayCanManage): ?>
        <button type="button" class="btn btn-outline-success" id="holidayCompanyButton"
          aria-haspopup="dialog" aria-controls="holidayCompanyModal" <?= $holidayHasTable ? '' : 'disabled' ?>>
          <i class="fas fa-calendar-plus mr-1" aria-hidden="true"></i> Company-wide holiday
        </button>
      <?php endif; ?>
      <button type="button" class="btn btn-primary" id="holidayNewRequestButton"
        data-toggle="modal" data-target="#holidayRequestModal"
        data-bs-toggle="modal" data-bs-target="#holidayRequestModal"
        <?= $holidayHasTable ? '' : 'disabled' ?>>
        <i class="fas fa-plus mr-1"></i> New request
      </button>
    </div>
  </div>

  <?php if (!$holidayHasTable || !$holidayHasEmployeeFlag): ?>
    <div class="alert alert-warning">
      Holiday planner database schema is not fully installed yet.
      Run <strong>db/holiday_planner.sql</strong> first. The page can render a preview, but requests need the database
      table.
    </div>
  <?php endif; ?>

  <?php if ($holidayError !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($holidayError, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>
  <?php if ($holidayCompanyResult !== null): ?>
    <div class="alert <?= $holidayCompanyResult['days_skipped'] > 0 ? 'alert-warning' : 'alert-success' ?>" role="status">
      <strong>Company-wide holiday:</strong>
      Added and approved for <?= intval($holidayCompanyResult['employees_added']) ?>
      of <?= intval($holidayCompanyResult['employees_total']) ?> active employees.
      Total days added: <?= intval($holidayCompanyResult['days_added']) ?>.
      Total occupied days skipped: <?= intval($holidayCompanyResult['days_skipped']) ?>.
      <?php if (!empty($holidayCompanyResult['skipped'])): ?>
        <details class="mt-2">
          <summary>Skipped employees and dates</summary>
          <ul class="mb-0 mt-2">
            <?php foreach ($holidayCompanyResult['skipped'] as $skipped): ?>
              <li>
                <?= htmlspecialchars($skipped['employee'], ENT_QUOTES, 'UTF-8') ?>:
                <?= htmlspecialchars(implode(', ', array_map(static function (string $date): string {
                  return date('d.m.Y', strtotime($date));
                }, $skipped['dates'])), ENT_QUOTES, 'UTF-8') ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="holiday-toolbar">
    <a class="btn btn-sm btn-outline-secondary" href="?page=holidays&start=<?= htmlspecialchars($prevStart) ?>">
      <i class="fas fa-chevron-left"></i> Previous 6 months
    </a>
    <a class="btn btn-sm btn-outline-info"
      href="?page=holidays&start=<?= htmlspecialchars($currentStart) ?>">Current</a>
    <a class="btn btn-sm btn-outline-secondary" href="?page=holidays&start=<?= htmlspecialchars($nextStart) ?>">
      Next 6 months <i class="fas fa-chevron-right"></i>
    </a>
    <span class="text-muted ml-2">
      <?= htmlspecialchars($windowStart->format('M Y')) ?> - <?= htmlspecialchars($windowEnd->format('M Y')) ?>
    </span>
  </div>

  <div class="holiday-legend">
    <span class="holiday-pill holiday-pill-pending">Rh</span><span class="text-muted mr-2">Holiday requested</span>
    <span class="holiday-pill holiday-pill-approved">Ah</span><span class="text-muted mr-2">Approved holiday</span>
    <span class="holiday-pill holiday-pill-pending">Rt</span><span class="text-muted mr-2">TOIL requested</span>
    <span class="holiday-pill holiday-pill-approved">At</span><span class="text-muted mr-2">Approved TOIL</span>
    <span class="holiday-pill holiday-pill-pending">R</span><span class="text-muted mr-2">Other absence requested</span>
    <span class="holiday-pill holiday-pill-approved">A</span><span class="text-muted mr-2">Approved other absence</span>
    <span class="holiday-pill holiday-pill-doctor">D</span><span class="text-muted mr-2">Doctor</span>
    <span class="holiday-pill holiday-pill-sick">S</span><span class="text-muted mr-2">Sick</span>
    <?php if ($holidayCanManage): ?>
      <span class="text-muted mr-2"><i class="fas fa-mouse-pointer mr-1"></i> Click a pending request to approve or reject</span>
      <span class="text-muted"><span class="text-danger">&times;</span> Remove one day from a request</span>
    <?php endif; ?>
  </div>

  <?php if ($holidayCanManage && !empty($pendingRequests)): ?>
    <div class="card card-warning card-outline">
      <div class="card-header">
        <h5 class="card-title mb-0"><i class="fas fa-bell mr-1"></i> Pending approval</h5>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-sm table-hover mb-0 holiday-request-table">
            <thead>
              <tr>
                <th>Employee</th>
                <th>Type</th>
                <th>Date</th>
                <th>Note</th>
                <th style="width:260px;">Decision</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($pendingRequests as $request): ?>
                <tr>
                  <td><?= htmlspecialchars($request['employee_name'] ?? '') ?></td>
                  <td><?= htmlspecialchars(holidayTypeLabel($request['request_type'])) ?></td>
                  <td><?= date('d.m.Y', strtotime($request['start_date'])) ?> -
                    <?= date('d.m.Y', strtotime($request['end_date'])) ?>
                  </td>
                  <td><?= htmlspecialchars($request['note'] ?? '') ?></td>
                  <td>
                    <form method="POST" class="d-flex" style="gap:4px;">
                      <input type="hidden" name="action" value="review_holiday_request">
                      <?php foreach (($request['request_ids'] ?? [intval($request['id'])]) as $requestId): ?>
                        <input type="hidden" name="request_ids[]" value="<?= intval($requestId) ?>">
                      <?php endforeach; ?>
                      <input type="hidden" name="return_start"
                        value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
                      <input type="text" name="admin_note" class="form-control form-control-sm" placeholder="Admin note">
                      <button type="submit" name="status" value="approved" class="btn btn-sm btn-success">Approve</button>
                      <button type="submit" name="status" value="rejected" class="btn btn-sm btn-danger">Reject</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <?php foreach ($months as [$monthStart, $monthEnd]): ?>
    <?php
    $days = [];
    $cursor = clone $monthStart;
    while ($cursor <= $monthEnd) {
      $days[] = clone $cursor;
      $cursor->modify('+1 day');
    }
    ?>
    <div class="card card-outline card-secondary holiday-month-card" data-holiday-month="<?= $monthStart->format('Y-m') ?>">
      <div class="card-header py-2">
        <h5 class="card-title mb-0"><?= htmlspecialchars($monthStart->format('F Y')) ?></h5>
      </div>
      <div class="card-body p-0 holiday-table-wrap">
        <table class="table table-sm table-bordered table-hover holiday-grid">
          <thead>
            <tr>
              <th class="holiday-employee-col">Employee</th>
              <?php foreach ($days as $day): ?>
                <?php
                $headerClasses = [];
                if (intval($day->format('N')) >= 6) {
                  $headerClasses[] = 'holiday-day-weekend';
                }
                if (isset($holidayPublicHolidays[$day->format('d-m')])) {
                  $headerClasses[] = 'holiday-day-public';
                }
                ?>
                <th class="<?= htmlspecialchars(implode(' ', $headerClasses)) ?>"
                  <?= isset($holidayPublicHolidays[$day->format('d-m')]) ? 'title="Public holiday" data-toggle="tooltip"' : '' ?>>
                  <div><?= htmlspecialchars($day->format('D')) ?></div>
                  <strong><?= intval($day->format('j')) ?></strong>
                </th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($employeesByDepartment as $department => $deptEmployees): ?>
              <tr class="holiday-dept-row">
                <td colspan="<?= count($days) + 1 ?>"><?= htmlspecialchars($department) ?></td>
              </tr>
              <?php foreach ($deptEmployees as $employee): ?>
                <tr data-holiday-employee-id="<?= intval($employee['id']) ?>">
                  <td class="holiday-employee-col">
                    <?= holidayAvatar($employee['photo'] ?? '', $employee['name']) ?>
                    <?= htmlspecialchars($employee['lastname'] . ' ' . $employee['firstname']) ?>
                  </td>
                  <?php foreach ($days as $day): ?>
                    <?php
                    $date = $day->format('Y-m-d');
                    $isWeekend = intval($day->format('N')) >= 6;
                    $isPublicHoliday = isset($holidayPublicHolidays[$day->format('d-m')]);
                    $isToday = $date === $holidayToday;
                    $isOwn = intval($employee['id']) === $holidayEmpId;
                    $isRequestableDate = !$isWeekend
                      && !$isPublicHoliday
                      && ($holidayCanManage || $date >= $holidayToday);
                    $cellRequests = $requestsByEmployeeDate[intval($employee['id'])][$date] ?? [];
                    $cellClasses = [];
                    if ($isWeekend) {
                      $cellClasses[] = 'holiday-day-weekend';
                    }
                    if ($isPublicHoliday) {
                      $cellClasses[] = 'holiday-day-public';
                    }
                    if ($isToday) {
                      $cellClasses[] = 'holiday-day-today';
                    }
                    if ($isOwn && empty($cellRequests) && $holidayHasTable && $isRequestableDate) {
                      $cellClasses[] = 'holiday-cell-own';
                    }
                    $cellTitle = ($isOwn && empty($cellRequests) && $holidayHasTable && $isRequestableDate)
                      ? $day->format('d.m.Y')
                      : '';
                    $cellTooltipAttrs = $cellTitle !== ''
                      ? ' title="' . htmlspecialchars($cellTitle, ENT_QUOTES, 'UTF-8') . '" data-toggle="tooltip" data-bs-toggle="tooltip"'
                      : '';
                    ?>
                    <td class="<?= htmlspecialchars(implode(' ', $cellClasses)) ?>" data-date="<?= htmlspecialchars($date) ?>"<?= $cellTooltipAttrs ?>>
                      <div class="holiday-cell-badges<?= count($cellRequests) > 1 ? ' holiday-cell-badges-stacked' : '' ?>">
                        <?php foreach ($cellRequests as $request): ?>
                          <?php
                          $pillClass = $request['status'] === 'pending' ? 'holiday-pill-pending' : 'holiday-pill-approved';
                          if ($request['request_type'] === 'doctor') {
                            $pillClass = 'holiday-pill-doctor';
                          } elseif ($request['request_type'] === 'sick') {
                            $pillClass = 'holiday-pill-sick';
                          }
                          $tooltipParts = [holidayTypeLabel($request['request_type']) . ' - ' . $request['status']];

                          if (!empty($request['note'])) {
                            $tooltipParts[] = 'Note: ' . $request['note'];
                          }

                          if ($request['status'] === 'approved' && !empty($request['reviewed_name'])) {
                            $tooltipParts[] = 'Approved by: ' . $request['reviewed_name'];
                          }

                          if ($request['status'] === 'approved' && !empty($request['admin_note'])) {
                            $tooltipParts[] = 'Admin note: ' . $request['admin_note'];
                          }

                          $title = implode(' | ', $tooltipParts);
                          ?>
                          <?php if ($holidayCanManage && $request['status'] === 'pending' && isset($holidayReviewRequestKeys[intval($request['id'])])): ?>
                            <div class="holiday-request-actions">
                              <button type="button" class="holiday-pill <?= $pillClass ?> holiday-review-request"
                                data-holiday-review="<?= $holidayReviewRequestKeys[intval($request['id'])] ?>"
                                aria-haspopup="dialog" aria-controls="holidayReviewModal"
                                aria-label="<?= htmlspecialchars('Review ' . holidayTypeLabel($request['request_type']) . ' request: ' . $employee['name'], ENT_QUOTES, 'UTF-8') ?>"
                                title="<?= htmlspecialchars($title . ' | Click to approve or reject this request block', ENT_QUOTES, 'UTF-8') ?>"
                                data-toggle="tooltip">
                                <?= htmlspecialchars(holidayCellCode($request['request_type'], $request['status'])) ?>
                              </button>
                              <form method="POST" class="holiday-delete-day-form" data-holiday-remove-day
                                data-confirm="<?= htmlspecialchars('Remove ' . $day->format('d.m.Y') . ' from the request for ' . $employee['name'] . '?', ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="delete_holiday_day">
                                <input type="hidden" name="request_id" value="<?= intval($request['id']) ?>">
                                <input type="hidden" name="delete_date" value="<?= htmlspecialchars($date) ?>">
                                <input type="hidden" name="return_start" value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
                                <button type="submit" class="holiday-delete-day holiday-remove-pending-day"
                                  aria-label="<?= htmlspecialchars('Remove ' . $day->format('d.m.Y') . ' from the request for ' . $employee['name'], ENT_QUOTES, 'UTF-8') ?>"
                                  title="Remove this day" data-toggle="tooltip">&times;</button>
                              </form>
                            </div>
                          <?php elseif ($holidayCanManage && $request['status'] === 'approved'): ?>
                            <form method="POST" class="holiday-delete-day-form" data-holiday-remove-day
                              data-confirm="<?= htmlspecialchars('Remove ' . $day->format('d.m.Y') . ' from the approved request for ' . $employee['name'] . '?', ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="action" value="delete_holiday_day">
                              <input type="hidden" name="request_id" value="<?= intval($request['id']) ?>">
                              <input type="hidden" name="delete_date" value="<?= htmlspecialchars($date) ?>">
                              <input type="hidden" name="return_start"
                                value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
                              <button type="submit" class="holiday-pill <?= $pillClass ?> holiday-delete-day"
                                title="<?= htmlspecialchars($title . ' | Delete this approved day', ENT_QUOTES, 'UTF-8') ?>"
                                data-toggle="tooltip">
                                <?= htmlspecialchars(holidayCellCode($request['request_type'], $request['status'])) ?><span
                                  class="holiday-delete-mark">&times;</span>
                              </button>
                            </form>
                          <?php else: ?>
                            <span class="holiday-pill <?= $pillClass ?>"
                              title="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>" data-toggle="tooltip">
                              <?= htmlspecialchars(holidayCellCode($request['request_type'], $request['status'])) ?>
                            </span>
                          <?php endif; ?>
                        <?php endforeach; ?>
                      </div>
                    </td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endforeach; ?>

  <div class="card card-outline card-info">
    <div class="card-header">
      <h5 class="card-title mb-0"><i class="fas fa-list mr-1"></i> My requests</h5>
    </div>
    <div class="card-body p-0">
      <?php if (empty($myRequests)): ?>
        <p class="text-muted text-center py-3 mb-0">No requests yet.</p>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm table-hover mb-0 holiday-request-table">
            <thead>
              <tr>
                <th>Type</th>
                <th>Date</th>
                <th>Status</th>
                <th>Note</th>
                <th>Admin note</th>
                <th style="width:90px;"></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($myRequests as $request): ?>
                <?php
                $myRequestIds = $request['request_ids'] ?? [intval($request['id'])];
                $myRequestStatus = (string) ($request['status'] ?? '');
                $myRequestType = (string) ($request['request_type'] ?? '');
                $myRequestHasEditableDates = in_array($myRequestStatus, ['pending', 'approved'], true)
                  && in_array($myRequestType, ['holiday', 'toil', 'doctor', 'other'], true)
                  && (string) ($request['end_date'] ?? '') >= date('Y-m-d');
                $myRequestCanEditNote = $myRequestHasEditableDates;
                $myRequestCanCancel = $holidayCanManage
                  ? $myRequestStatus === 'pending'
                  : $myRequestHasEditableDates;
                ?>
                <tr>
                  <td><?= htmlspecialchars(holidayTypeLabel($request['request_type'])) ?></td>
                  <td><?= date('d.m.Y', strtotime($request['start_date'])) ?> -
                    <?= date('d.m.Y', strtotime($request['end_date'])) ?>
                  </td>
                  <td><?= holidayStatusBadge($request['status']) ?></td>
                  <td>
                    <?php if ($myRequestCanEditNote): ?>
                      <form method="POST" class="holiday-note-edit-form">
                        <input type="hidden" name="action" value="update_holiday_note">
                        <?php foreach ($myRequestIds as $requestId): ?>
                          <input type="hidden" name="request_ids[]" value="<?= intval($requestId) ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="return_start"
                          value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
                        <textarea name="note" class="form-control form-control-sm" rows="1"><?= htmlspecialchars($request['note'] ?? '') ?></textarea>
                        <button type="submit" class="btn btn-xs btn-outline-info">Save</button>
                      </form>
                    <?php else: ?>
                      <?= htmlspecialchars($request['note'] ?? '') ?>
                    <?php endif; ?>
                  </td>
                  <td><?= htmlspecialchars($request['admin_note'] ?? '') ?></td>
                  <td>
                    <?php if ($myRequestCanCancel): ?>
                      <form method="POST" onsubmit="return confirm('Cancel this request?');">
                        <input type="hidden" name="action" value="cancel_holiday_request">
                        <?php foreach ($myRequestIds as $requestId): ?>
                          <input type="hidden" name="request_ids[]" value="<?= intval($requestId) ?>">
                        <?php endforeach; ?>
                        <input type="hidden" name="return_start"
                          value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
                        <button type="submit" class="btn btn-xs btn-outline-danger">Cancel</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($holidayCanManage): ?>
  <div class="modal fade" id="holidayCompanyModal" tabindex="-1" role="dialog" aria-labelledby="holidayCompanyTitle" aria-hidden="true">
    <div class="modal-dialog">
      <div class="modal-content">
        <form method="POST" id="holidayCompanyForm">
          <input type="hidden" name="action" value="create_company_holiday">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['holiday_company_csrf'], ENT_QUOTES, 'UTF-8') ?>">
          <div class="modal-header bg-success">
            <h5 class="modal-title text-white" id="holidayCompanyTitle">Company-wide holiday</h5>
            <button type="button" class="close text-white" data-holiday-modal-close aria-label="Close">&times;</button>
          </div>
          <div class="modal-body">
            <div class="form-group">
              <label for="holidayCompanyEmployees">Employees</label>
              <input id="holidayCompanyEmployees" class="form-control" value="All active employees" readonly>
            </div>
            <div class="form-row">
              <div class="form-group col-md-6">
                <label for="holidayCompanyStart">From</label>
                <input type="date" name="start_date" id="holidayCompanyStart" class="form-control" required
                  value="<?= htmlspecialchars($holidayCompanyStart, ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div class="form-group col-md-6">
                <label for="holidayCompanyEnd">To</label>
                <input type="date" name="end_date" id="holidayCompanyEnd" class="form-control" required
                  value="<?= htmlspecialchars($holidayCompanyEnd, ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>
            <div class="form-group">
              <label for="holidayCompanyNote">Note</label>
              <textarea name="note" id="holidayCompanyNote" class="form-control" rows="3" maxlength="10000"><?= htmlspecialchars($holidayCompanyNote, ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>
            <div><strong>Status:</strong> <span class="badge badge-success">Approved</span></div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-holiday-modal-close>Cancel</button>
            <button type="submit" class="btn btn-success" <?= $holidayHasTable ? '' : 'disabled' ?>>
              <i class="fas fa-check mr-1" aria-hidden="true"></i> Add and approve
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <script type="application/json" id="holidayReviewData"><?= json_encode($holidayReviewRequests, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  <div class="modal fade" id="holidayReviewModal" tabindex="-1" role="dialog" aria-labelledby="holidayReviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form method="POST" id="holidayReviewForm">
          <input type="hidden" name="action" value="review_holiday_request">
          <input type="hidden" name="return_start" value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
          <div id="holidayReviewRequestIds"></div>
          <div class="modal-header bg-info">
            <h5 class="modal-title text-white" id="holidayReviewTitle">Review time off request</h5>
            <button type="button" class="close text-white" data-dismiss="modal" data-bs-dismiss="modal"
              data-holiday-modal-close aria-label="Close">&times;</button>
          </div>
          <div class="modal-body">
            <dl class="row mb-2">
              <dt class="col-sm-4">Employee</dt><dd class="col-sm-8" id="holidayReviewEmployee"></dd>
              <dt class="col-sm-4">Department</dt><dd class="col-sm-8" id="holidayReviewDepartment"></dd>
              <dt class="col-sm-4">Type</dt><dd class="col-sm-8" id="holidayReviewType"></dd>
              <dt class="col-sm-4">Dates</dt><dd class="col-sm-8" id="holidayReviewDates"></dd>
            </dl>
            <div class="mb-3"><strong>Employee note</strong><p class="mb-0" id="holidayReviewNote"></p></div>
            <div class="form-group">
              <label for="holidayReviewAdminNote">Admin note</label>
              <textarea name="admin_note" id="holidayReviewAdminNote" class="form-control" rows="2" placeholder="Optional reason or comment"></textarea>
            </div>
            <p class="text-muted small mb-0">Your decision applies to the remaining block of dates shown above. Removed days are excluded.</p>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary mr-auto" data-dismiss="modal" data-bs-dismiss="modal" data-holiday-modal-close>Cancel</button>
            <button type="submit" name="status" value="rejected" class="btn btn-danger">Reject</button>
            <button type="submit" name="status" value="approved" class="btn btn-success">Approve</button>
          </div>
        </form>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="modal fade holiday-help-modal" id="holidayHelpModal" tabindex="-1" role="dialog"
  aria-labelledby="holidayHelpModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="holidayHelpModalTitle">
          <i class="fas fa-question-circle text-info mr-2"></i>Pomocník – Dovolenky
        </h5>
        <button type="button" class="close" data-dismiss="modal" data-bs-dismiss="modal"
          data-holiday-modal-close aria-label="Zavrieť">&times;</button>
      </div>
      <div class="modal-body holiday-help-content">
        <?= accountingUiRenderMarkdown($holidayHelpMarkdown) ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal"
          data-holiday-modal-close>Zavrieť</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="holidayRequestModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="create_holiday_request">
        <input type="hidden" name="return_start" value="<?= htmlspecialchars($windowStart->format('Y-m-01')) ?>">
        <div class="modal-header bg-primary">
          <h5 class="modal-title text-white">New time off request</h5>
          <button type="button" class="close text-white" data-dismiss="modal" data-bs-dismiss="modal"
            data-holiday-modal-close aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
          <div class="form-group">
            <label>Employee</label>
            <?php if ($holidayCanManage): ?>
              <select name="employee_id" id="holidayEmployeeId" class="form-control">
                <?php foreach ($employees as $employee): ?>
                  <option value="<?= intval($employee['id']) ?>" <?= intval($employee['id']) === $holidayEmpId ? 'selected' : '' ?>>
                    <?= htmlspecialchars($employee['lastname'] . ' ' . $employee['firstname']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="text" class="form-control"
                value="<?= htmlspecialchars($_SESSION['name'] ?? ('Employee #' . $holidayEmpId), ENT_QUOTES, 'UTF-8') ?>"
                readonly>
              <input type="hidden" name="employee_id" value="<?= $holidayEmpId ?>">
            <?php endif; ?>
          </div>
          <div class="form-row">
            <div class="form-group col-md-6">
              <label>From</label>
              <input type="date" name="start_date" id="holidayStartDate" class="form-control"
                <?= $holidayCanManage ? '' : 'min="' . htmlspecialchars($holidayToday, ENT_QUOTES, 'UTF-8') . '"' ?> required>
            </div>
            <div class="form-group col-md-6">
              <label>To</label>
              <input type="date" name="end_date" id="holidayEndDate" class="form-control"
                <?= $holidayCanManage ? '' : 'min="' . htmlspecialchars($holidayToday, ENT_QUOTES, 'UTF-8') . '"' ?> required>
            </div>
          </div>
          <div class="form-group">
            <label>Type</label>
            <select name="request_type" class="form-control">
              <option value="holiday">Holiday</option>
              <option value="toil">Nahradne volno</option>
              <option value="doctor">Doctor</option>
              <?php if ($holidayCanManage): ?>
                <option value="sick">Sick</option>
              <?php endif; ?>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="form-group">
            <label>Note</label>
            <textarea name="note" class="form-control" rows="3"
              placeholder="Optional note, time, context..."></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal"
            data-holiday-modal-close>Cancel</button>
          <button type="submit" class="btn btn-primary">Submit request</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', function () {
    var holidayPlanner = document.querySelector('.holiday-planner');
    var mainHeader = document.querySelector('.main-header');

    function updateHolidayStickyTop() {
      var headerPosition = mainHeader ? window.getComputedStyle(mainHeader).position : '';
      var top = mainHeader && (headerPosition === 'fixed' || headerPosition === 'sticky')
        ? Math.max(0, mainHeader.getBoundingClientRect().bottom)
        : 0;
      holidayPlanner.style.setProperty('--holiday-sticky-top', top + 'px');
    }

    updateHolidayStickyTop();
    window.addEventListener('resize', updateHolidayStickyTop);
    if (mainHeader && window.ResizeObserver) {
      new ResizeObserver(updateHolidayStickyTop).observe(mainHeader);
    }

    function initHolidayStickyDateRows() {
      var tables = Array.prototype.map.call(
        document.querySelectorAll('.holiday-month-card .holiday-grid'),
        function (table) {
          return {
            table: table,
            wrap: table.closest('.holiday-table-wrap'),
            card: table.closest('.holiday-month-card')
          };
        }
      ).filter(function (config) {
        return config.table && config.table.tHead && config.wrap && config.card;
      });

      if (!tables.length) {
        return;
      }

      var floating = document.createElement('div');
      floating.className = 'holiday-floating-table-header';
      floating.setAttribute('aria-hidden', 'true');
      document.body.appendChild(floating);

      var activeTable = null;
      var activeClone = null;
      var scheduled = false;

      function stickyTopOffset() {
        var value = parseFloat(window.getComputedStyle(holidayPlanner).getPropertyValue('--holiday-sticky-top'));
        return Number.isFinite(value) ? value : 0;
      }

      function syncClone(config) {
        if (activeTable !== config.table) {
          floating.textContent = '';
          activeClone = config.table.cloneNode(false);
          activeClone.removeAttribute('id');
          activeClone.appendChild(config.table.tHead.cloneNode(true));
          floating.appendChild(activeClone);
          activeTable = config.table;
        }

        var sourceCells = config.table.tHead.rows[0].cells;
        var cloneCells = activeClone.tHead.rows[0].cells;
        Array.prototype.forEach.call(sourceCells, function (cell, index) {
          if (!cloneCells[index]) {
            return;
          }
          var width = cell.getBoundingClientRect().width + 'px';
          cloneCells[index].style.width = width;
          cloneCells[index].style.minWidth = width;
          cloneCells[index].style.maxWidth = width;
        });

        activeClone.style.width = config.table.getBoundingClientRect().width + 'px';
        activeClone.style.marginLeft = '-' + config.wrap.scrollLeft + 'px';
      }

      function updateStickyDateRow() {
        scheduled = false;
        var top = stickyTopOffset();
        var activeConfig = null;
        var dateRowTop = top;

        tables.some(function (config) {
          var cardHeader = config.card.querySelector('.card-header');
          var headerHeight = cardHeader ? cardHeader.getBoundingClientRect().height : 0;
          var candidateTop = top + headerHeight;
          var tableRect = config.table.getBoundingClientRect();
          var dateRowHeight = config.table.tHead.getBoundingClientRect().height;

          if (tableRect.top <= candidateTop && tableRect.bottom > candidateTop + dateRowHeight) {
            activeConfig = config;
            dateRowTop = candidateTop;
            return true;
          }
          return false;
        });

        if (!activeConfig) {
          floating.classList.remove('is-active');
          activeTable = null;
          activeClone = null;
          floating.textContent = '';
          return;
        }

        var wrapRect = activeConfig.wrap.getBoundingClientRect();
        syncClone(activeConfig);
        floating.style.top = dateRowTop + 'px';
        floating.style.left = wrapRect.left + 'px';
        floating.style.width = wrapRect.width + 'px';
        floating.classList.add('is-active');
      }

      function requestStickyDateRowUpdate() {
        if (scheduled) {
          return;
        }
        scheduled = true;
        window.requestAnimationFrame(updateStickyDateRow);
      }

      window.addEventListener('scroll', requestStickyDateRowUpdate, { passive: true });
      window.addEventListener('resize', requestStickyDateRowUpdate);
      tables.forEach(function (config) {
        config.wrap.addEventListener('scroll', requestStickyDateRowUpdate, { passive: true });
      });
      requestStickyDateRowUpdate();
    }

    initHolidayStickyDateRows();

    var holidayModalEl = document.getElementById('holidayRequestModal');

    function cleanupHolidayModalBackdrop() {
      document.body.classList.remove('modal-open');
      document.body.style.paddingRight = '';
      document.querySelectorAll('.modal-backdrop').forEach(function (backdrop) {
        backdrop.parentNode.removeChild(backdrop);
      });
    }

    function showHolidayModal(modalEl) {
      modalEl = modalEl || holidayModalEl;
      var $holidayModal = window.jQuery && modalEl ? $(modalEl) : null;
      if ($holidayModal && typeof $holidayModal.modal === 'function') {
        $holidayModal.modal('show');
        return;
      }

      if (window.bootstrap && typeof bootstrap.Modal === 'function' && modalEl) {
        var modal = typeof bootstrap.Modal.getOrCreateInstance === 'function'
          ? bootstrap.Modal.getOrCreateInstance(modalEl)
          : new bootstrap.Modal(modalEl);
        modal.show();
        return;
      }

      if (!modalEl) {
        return;
      }

      modalEl.style.display = 'block';
      modalEl.removeAttribute('aria-hidden');
      modalEl.setAttribute('aria-modal', 'true');
      modalEl.classList.add('show');
      document.body.classList.add('modal-open');
    }

    function hideHolidayModal(event) {
      var modalEl = event ? event.currentTarget.closest('.modal') : holidayModalEl;
      var $holidayModal = window.jQuery && modalEl ? $(modalEl) : null;
      if (event) {
        event.preventDefault();
      }

      if ($holidayModal && typeof $holidayModal.modal === 'function') {
        $holidayModal.modal('hide');
        return;
      }

      if (window.bootstrap && typeof bootstrap.Modal === 'function' && modalEl) {
        var modal = typeof bootstrap.Modal.getInstance === 'function'
          ? bootstrap.Modal.getInstance(modalEl)
          : null;
        if (!modal && typeof bootstrap.Modal.getOrCreateInstance === 'function') {
          modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        }
        if (!modal) {
          modal = new bootstrap.Modal(modalEl);
        }
        modal.hide();
        return;
      }

      if (!modalEl) {
        return;
      }

      modalEl.classList.remove('show');
      modalEl.style.display = 'none';
      modalEl.setAttribute('aria-hidden', 'true');
      modalEl.removeAttribute('aria-modal');
      cleanupHolidayModalBackdrop();
    }

    if (window.bootstrap && typeof bootstrap.Tooltip === 'function') {
      document.querySelectorAll('[data-bs-toggle="tooltip"], [data-toggle="tooltip"]').forEach(function (el) {
        new bootstrap.Tooltip(el, {
          container: 'body',
          trigger: 'hover'
        });
      });
    } else if (window.jQuery && typeof $.fn.tooltip === 'function') {
      $('[data-bs-toggle="tooltip"], [data-toggle="tooltip"]').tooltip({
        container: 'body',
        trigger: 'hover'
      });
    }

    var reviewModal = document.getElementById('holidayReviewModal');
    if (reviewModal) {
      var reviewData = JSON.parse(document.getElementById('holidayReviewData').textContent);
      var reviewForm = document.getElementById('holidayReviewForm');
      var reviewTrigger = null;
      var reviewAnchor = null;
      var positionKey = 'holiday-review-position:<?= $holidayEmpId ?>:<?= $windowStart->format('Y-m-01') ?>';

      function holidayCalendarAnchor(element) {
        var cell = element.closest('td');
        return {
          month: element.closest('[data-holiday-month]').dataset.holidayMonth,
          employee: element.closest('[data-holiday-employee-id]').dataset.holidayEmployeeId,
          date: cell.dataset.date,
          top: cell.getBoundingClientRect().top
        };
      }

      function saveHolidayPosition(anchor) {
        // Anchor to a cell because reviewing or splitting a request changes the summary above it.
        var position = { savedAt: Date.now(), anchor: anchor, x: window.scrollX, y: window.scrollY, months: {} };
        document.querySelectorAll('[data-holiday-month]').forEach(function (card) {
          position.months[card.dataset.holidayMonth] = card.querySelector('.holiday-table-wrap').scrollLeft;
        });
        try {
          sessionStorage.setItem(positionKey, JSON.stringify(position));
        } catch (error) {
          // The form still submits when browser storage is unavailable.
        }
      }

      document.querySelectorAll('[data-holiday-remove-day]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
          if (!window.confirm(form.dataset.confirm)) {
            event.preventDefault();
            return;
          }
          saveHolidayPosition(holidayCalendarAnchor(form));
        });
      });

      document.querySelectorAll('[data-holiday-review]').forEach(function (button) {
        button.addEventListener('click', function () {
          var request = reviewData[button.dataset.holidayReview];
          if (!request) {
            return;
          }
          reviewForm.reset();
          var ids = document.getElementById('holidayReviewRequestIds');
          ids.textContent = '';
          request.request_ids.forEach(function (id) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'request_ids[]';
            input.value = id;
            ids.appendChild(input);
          });
          ['Employee', 'Department', 'Type', 'Dates', 'Note'].forEach(function (field) {
            document.getElementById('holidayReview' + field).textContent = request[field.toLowerCase()] || '—';
          });
          reviewTrigger = button;
          reviewAnchor = holidayCalendarAnchor(button);
          if (window.jQuery && typeof $.fn.tooltip === 'function') {
            $(button).tooltip('hide');
          }
          showHolidayModal(reviewModal);
        });
      });

      $(reviewModal).on('hidden.bs.modal', function () {
        if (reviewTrigger) {
          reviewTrigger.focus({ preventScroll: true });
        }
      });

      reviewForm.addEventListener('submit', function () {
        saveHolidayPosition(reviewAnchor);
      });

      try {
        var savedPosition = JSON.parse(sessionStorage.getItem(positionKey));
        sessionStorage.removeItem(positionKey);
        if (savedPosition && Date.now() - savedPosition.savedAt < 300000) {
          var restoreReviewPosition = function () {
            var anchorCell = null;
            document.querySelectorAll('[data-holiday-month]').forEach(function (card) {
              card.querySelector('.holiday-table-wrap').scrollLeft = savedPosition.months[card.dataset.holidayMonth] || 0;
              if (savedPosition.anchor && card.dataset.holidayMonth === savedPosition.anchor.month) {
                card.querySelectorAll('[data-holiday-employee-id]').forEach(function (row) {
                  if (row.dataset.holidayEmployeeId === savedPosition.anchor.employee) {
                    anchorCell = Array.from(row.querySelectorAll('[data-date]')).find(function (cell) {
                      return cell.dataset.date === savedPosition.anchor.date;
                    });
                  }
                });
              }
            });
            var top = anchorCell
              ? window.scrollY + anchorCell.getBoundingClientRect().top - savedPosition.anchor.top
              : savedPosition.y;
            window.scrollTo(savedPosition.x, top);
          };
          restoreReviewPosition();
          window.addEventListener('load', function () { window.requestAnimationFrame(restoreReviewPosition); }, { once: true });
        }
      } catch (error) {
        // Ignore expired or unavailable saved positions.
      }
    }

    $('#holidayNewRequestButton').on('click', function (event) {
      if (this.disabled) {
        return;
      }
      showHolidayModal();
    });

    $('#holidayCompanyButton').on('click', function () {
      if (!this.disabled) {
        showHolidayModal(document.getElementById('holidayCompanyModal'));
      }
    });

    var companyForm = document.getElementById('holidayCompanyForm');
    if (companyForm) {
      var companyStart = document.getElementById('holidayCompanyStart');
      var companyEnd = document.getElementById('holidayCompanyEnd');
      function updateCompanyDates() {
        companyEnd.min = companyStart.value;
        if (!companyEnd.value) {
          companyEnd.value = companyStart.value;
        }
      }
      companyStart.addEventListener('change', updateCompanyDates);
      updateCompanyDates();
      companyForm.addEventListener('submit', function () {
        companyForm.querySelector('[type="submit"]').disabled = true;
      });
    }

    $('[data-holiday-modal-close]').on('click', hideHolidayModal);

    $('.holiday-cell-own').on('click', function () {
      var date = $(this).data('date');
      if (!date) {
        return;
      }
      $('#holidayStartDate').val(date);
      $('#holidayEndDate').val(date);
      showHolidayModal();
    });
  });
</script>
