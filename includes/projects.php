<?php
// includes/projects.php
// Requires: $conn (mysqli), an authenticated $_SESSION['user_id'].

$empId = intval($_SESSION['user_id'] ?? 0);
$canManageProjects = $empId > 0;
if (!$canManageProjects) {
  http_response_code(403);
  return;
}

require_once __DIR__ . '/project_workflow.php';
$projectWorkflowReady = projectWorkflowInstalled($conn);
$projectWorkflowCsrf = projectWorkflowToken();
if (!$projectWorkflowReady) {
  echo '<div class="alert alert-warning">Projects update requires the database migration <code>db/project_task_workflow.sql</code>.</div>';
  return;
}

// ---------- helpers ----------
function projectStatusBadge(string $s): string
{
  $map = [
    'waiting' => ['secondary', 'Waiting'],
    'in_progress' => ['primary', 'In Progress'],
    'stuck' => ['danger', 'Stuck'],
    'done' => ['success', 'Done'],
    'pending_review' => ['warning', 'Awaiting review'],
    'cancelled' => ['dark', 'Cancelled'],
  ];
  [$cls, $label] = $map[$s] ?? ['light', ucfirst($s)];
  return "<span class=\"badge badge-{$cls}\">{$label}</span>";
}
function priorityBadge(string $p): string
{
  $map = [
    'low' => ['secondary', 'Low'],
    'medium' => ['info', 'Medium'],
    'high' => ['warning', 'High'],
    'urgent' => ['danger', 'Urgent'],
  ];
  [$cls, $label] = $map[$p] ?? ['light', ucfirst($p)];
  return "<span class=\"badge badge-{$cls}\">{$label}</span>";
}
function projectAvatarSrc(?string $photo): string
{
  $photo = trim((string) $photo);
  if ($photo === '') {
    return 'images/profile.jpg';
  }
  if (preg_match('~^(https?:)?//|^/|^images/~i', $photo)) {
    return $photo;
  }
  return 'images/' . ltrim($photo, '/');
}
function projectAvatarImg(?string $photo, string $name = '', string $class = 'project-avatar'): string
{
  $src = htmlspecialchars(projectAvatarSrc($photo), ENT_QUOTES, 'UTF-8');
  $alt = htmlspecialchars($name !== '' ? $name : 'User', ENT_QUOTES, 'UTF-8');
  $cls = htmlspecialchars($class, ENT_QUOTES, 'UTF-8');
  return "<img src=\"{$src}\" alt=\"{$alt}\" title=\"{$alt}\" class=\"{$cls}\" onerror=\"this.src='images/profile.jpg';\">";
}
function projectParseParticipants(?string $packed): array
{
  $participants = [];
  foreach (explode(';;', (string) $packed) as $row) {
    if ($row === '') {
      continue;
    }

    [$id, $name, $photo, $totalTasks, $doneTasks, $hours] = array_pad(explode('|', $row, 6), 6, '');
    $id = intval($id);
    if ($id <= 0) {
      continue;
    }

    $totalTasks = intval($totalTasks);
    $doneTasks = intval($doneTasks);
    $participants[$id] = [
      'id' => $id,
      'name' => $name !== '' ? $name : 'Employee #' . $id,
      'photo' => $photo,
      'total_tasks' => $totalTasks,
      'done_tasks' => $doneTasks,
      'hours' => floatval($hours),
      'progress' => $totalTasks > 0 ? round(($doneTasks / $totalTasks) * 100) : 0,
    ];
  }

  return array_values($participants);
}
function projectEnsureEmployeeStat(array &$stats, int $id, string $name, ?string $photo = ''): void
{
  if ($id <= 0) {
    return;
  }

  if (!isset($stats[$id])) {
    $stats[$id] = [
      'id' => $id,
      'name' => $name !== '' ? $name : 'Employee #' . $id,
      'photo' => $photo ?? '',
      'total_projects' => 0,
      'active_projects' => 0,
      'done_projects' => 0,
      'stuck_projects' => 0,
      'urgent_projects' => 0,
      'owned_projects' => 0,
      'total_tasks' => 0,
      'done_tasks' => 0,
      'total_hours' => 0.0,
    ];
    return;
  }

  if ($stats[$id]['photo'] === '' && $photo) {
    $stats[$id]['photo'] = $photo;
  }
}
function projectNormalizeTaskId(mysqli $conn, ?int $taskId, int $projectId): ?int
{
  if (!$taskId || $projectId <= 0) {
    return null;
  }

  $stmt = $conn->prepare("SELECT id FROM project_tasks WHERE id=? AND project_id=?");
  if (!$stmt) {
    return null;
  }
  $stmt->bind_param('ii', $taskId, $projectId);
  $stmt->execute();
  $exists = (bool) $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $exists ? $taskId : null;
}
function projectNormalizeEmployeeId(mysqli $conn, int $employeeId): int
{
  if ($employeeId <= 0) {
    return 0;
  }

  $stmt = $conn->prepare("SELECT id FROM employees WHERE id=?");
  if (!$stmt) {
    return 0;
  }
  $stmt->bind_param('i', $employeeId);
  $stmt->execute();
  $exists = (bool) $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $exists ? $employeeId : 0;
}
function projectStartFromActivity(mysqli $conn, int $projectId, int $actorId, string $reason): void
{
  $stmt = $conn->prepare("UPDATE projects SET status='in_progress' WHERE id=? AND status='waiting'");
  if (!$stmt) {
    return;
  }
  $stmt->bind_param('i', $projectId);
  $stmt->execute();
  $changed = $stmt->affected_rows > 0;
  $stmt->close();

  if ($changed) {
    require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
    log_order_activity($conn, null, $actorId, 'project_status_autoupdated', 'project', $projectId, [
      'old_status' => 'waiting',
      'new_status' => 'in_progress',
      'reason' => $reason,
    ]);
  }
}
function projectRedirect(string $url): void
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
// ---------- POST handlers ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $act = $_POST['action'] ?? '';

  // ── Create project ──────────────────────────────────────
  if ($act === 'create_project' && $canManageProjects) {
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $status = 'waiting';
    $priority = $_POST['priority'] ?? 'medium';
    $start = $_POST['start_date'] ?: null;
    $due = $_POST['due_date'] ?: null;
    $assignedTo = intval($_POST['assigned_to'] ?? 0) ?: null;
    $notes = trim($_POST['notes'] ?? '');
    $color = $_POST['color'] ?? '#3a7bd5';

    if ($title !== '') {
      $stmt = $conn->prepare("INSERT INTO projects
                (title, description, status, priority, start_date, due_date, assigned_to, created_by, notes, color)
                VALUES (?,?,?,?,?,?,?,?,?,?)");
      $stmt->bind_param(
        'ssssssiiss',
        $title,
        $desc,
        $status,
        $priority,
        $start,
        $due,
        $assignedTo,
        $empId,
        $notes,
        $color
      );
      $stmt->execute();
      $newId = (int) $conn->insert_id;
      $stmt->close();

      // log to order_activity
      require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
      log_order_activity(
        $conn,
        null,
        $empId,
        'project_created',
        'project',
        $newId,
        ['title' => $title, 'status' => $status, 'priority' => $priority, 'assigned_to' => $assignedTo]
      );
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects');
  }

  // ── Edit project ─────────────────────────────────────────
  if ($act === 'edit_project' && $canManageProjects) {
    $pid = intval($_POST['project_id']);
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $status = $_POST['status'] ?? 'waiting';
    $priority = $_POST['priority'] ?? 'medium';
    $start = $_POST['start_date'] ?: null;
    $due = $_POST['due_date'] ?: null;
    $assignedTo = intval($_POST['assigned_to'] ?? 0) ?: null;
    $notes = trim($_POST['notes'] ?? '');
    $color = $_POST['color'] ?? '#3a7bd5';

    if ($title !== '' && $pid > 0) {
      $oldAssignedTo = null;
      $oldStmt = $conn->prepare("SELECT assigned_to FROM projects WHERE id=?");
      if ($oldStmt) {
        $oldStmt->bind_param('i', $pid);
        $oldStmt->execute();
        $oldProject = $oldStmt->get_result()->fetch_assoc();
        $oldAssignedTo = isset($oldProject['assigned_to']) ? intval($oldProject['assigned_to']) : null;
        $oldStmt->close();
      }

      $stmt = $conn->prepare("UPDATE projects SET
                title=?, description=?, status=?, priority=?, start_date=?, due_date=?, assigned_to=?, notes=?, color=?
                WHERE id=?");
      $stmt->bind_param(
        'ssssssissi',
        $title,
        $desc,
        $status,
        $priority,
        $start,
        $due,
        $assignedTo,
        $notes,
        $color,
        $pid
      );
      $stmt->execute();
      $stmt->close();

      require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
      log_order_activity(
        $conn,
        null,
        $empId,
        'project_updated',
        'project',
        $pid,
        ['title' => $title, 'status' => $status, 'priority' => $priority, 'assigned_to' => $assignedTo]
      );

      if ($oldAssignedTo !== $assignedTo) {
        log_order_activity(
          $conn,
          null,
          $empId,
          'project_assignment_changed',
          'project',
          $pid,
          ['old_assigned_to' => $oldAssignedTo, 'new_assigned_to' => $assignedTo]
        );
      }
    }
    $returnView = intval($_POST['return_to_view'] ?? 0);
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects' . ($returnView > 0 ? '&view=' . $returnView : ''));
  }

  // Change project owner / responsible employee
  if ($act === 'assign_project' && $canManageProjects) {
    $pid = intval($_POST['project_id']);
    $assignedTo = intval($_POST['assigned_to'] ?? 0) ?: null;

    if ($pid > 0) {
      $oldAssignedTo = null;
      $oldStmt = $conn->prepare("SELECT assigned_to FROM projects WHERE id=?");
      if ($oldStmt) {
        $oldStmt->bind_param('i', $pid);
        $oldStmt->execute();
        $oldProject = $oldStmt->get_result()->fetch_assoc();
        $oldAssignedTo = isset($oldProject['assigned_to']) ? intval($oldProject['assigned_to']) : null;
        $oldStmt->close();
      }

      $stmt = $conn->prepare("UPDATE projects SET assigned_to=? WHERE id=?");
      $stmt->bind_param('ii', $assignedTo, $pid);
      $stmt->execute();
      $stmt->close();

      if ($oldAssignedTo !== $assignedTo) {
        require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
        log_order_activity(
          $conn,
          null,
          $empId,
          'project_assignment_changed',
          'project',
          $pid,
          ['old_assigned_to' => $oldAssignedTo, 'new_assigned_to' => $assignedTo]
        );
      }
    }

    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects&view=' . $pid);
  }

  // ── Delete project ────────────────────────────────────────
  if ($act === 'delete_project' && $canManageProjects) {
    $pid = intval($_POST['project_id']);
    if ($pid > 0) {
      $stmt = $conn->prepare("DELETE FROM projects WHERE id=?");
      $stmt->bind_param('i', $pid);
      $stmt->execute();
      $stmt->close();

      require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
      log_order_activity($conn, null, $empId, 'project_deleted', 'project', $pid);
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects');
  }

  // Every task mutation uses the same transactional workflow, including modal edits.
  if (in_array($act, ['add_task','edit_task','update_task_status','move_task','approve_task','reject_task','delete_task'], true)) {
    $pid = intval($_POST['project_id'] ?? 0);
    try {
      if (!projectWorkflowValidToken($_POST['csrf_token'] ?? null)) {
        throw new DomainException('The form expired. Reload the page and try again.');
      }
      projectWorkflowMutate($conn, $empId, $act, $_POST);
    } catch (DomainException $error) {
      $_SESSION['project_workflow_error'] = $error->getMessage();
    } catch (Throwable $error) {
      error_log('Project task workflow: ' . $error->getMessage());
      $_SESSION['project_workflow_error'] = 'Could not save the task. Please try again.';
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects&view=' . $pid);
  }

  // ── Log time ──────────────────────────────────────────────
  if ($act === 'log_time') {
    $pid = intval($_POST['project_id']);
    $tid = intval($_POST['task_id'] ?? 0) ?: null;
    $hours = floatval($_POST['hours'] ?? 0);
    $date = $_POST['logged_date'] ?: date('Y-m-d');
    $note = trim($_POST['log_note'] ?? '');

    if ($pid > 0 && $hours > 0) {
      $tid = projectNormalizeTaskId($conn, $tid, $pid);
      $stmt = $conn->prepare("INSERT INTO project_time_log
                (project_id, task_id, employee_id, logged_date, hours, note)
                VALUES (?,?,?,?,?,?)");
      $stmt->bind_param('iiisds', $pid, $tid, $empId, $date, $hours, $note);
      $logged = $stmt->execute();
      $stmt->close();

      if ($logged) {
        require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
        log_order_activity(
          $conn,
          null,
          $empId,
          'time_logged',
          'project',
          $pid,
          ['hours' => $hours, 'date' => $date, 'task_id' => $tid],
          $note
        );
        projectStartFromActivity($conn, $pid, $empId, 'time_logged');
      }
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects&view=' . $pid);
  }

  // Every signed-in employee can edit any project time log.
  if ($act === 'edit_time_log') {
    $logId = intval($_POST['time_log_id'] ?? 0);
    $pid = intval($_POST['project_id'] ?? 0);
    $tid = intval($_POST['task_id'] ?? 0) ?: null;
    $postedEmployeeId = intval($_POST['employee_id'] ?? 0) ?: $empId;
    $targetEmployeeId = projectNormalizeEmployeeId($conn, $postedEmployeeId);
    $hours = floatval($_POST['hours'] ?? 0);
    $date = $_POST['logged_date'] ?: date('Y-m-d');
    $note = trim($_POST['log_note'] ?? '');

    if ($logId > 0 && $pid > 0 && $hours > 0 && $targetEmployeeId > 0) {
      $tid = projectNormalizeTaskId($conn, $tid, $pid);

      $stmt = $conn->prepare("UPDATE project_time_log
                SET employee_id=?, task_id=?, logged_date=?, hours=?, note=?
                WHERE id=? AND project_id=?");
      $stmt->bind_param('iisdsii', $targetEmployeeId, $tid, $date, $hours, $note, $logId, $pid);

      $stmt->execute();
      $changed = $stmt->affected_rows > 0;
      $stmt->close();

      if ($changed) {
        require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
        log_order_activity(
          $conn,
          null,
          $empId,
          'time_log_updated',
          'project',
          $pid,
          ['log_id' => $logId, 'employee_id' => $targetEmployeeId, 'hours' => $hours, 'date' => $date, 'task_id' => $tid],
          $note
        );
      }
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects&view=' . $pid);
  }

  // Every signed-in employee can delete any project time log.
  if ($act === 'delete_time_log') {
    $logId = intval($_POST['time_log_id'] ?? 0);
    $pid = intval($_POST['project_id'] ?? 0);

    if ($logId > 0 && $pid > 0 && $canManageProjects) {
      $stmt = $conn->prepare("DELETE FROM project_time_log WHERE id=? AND project_id=?");
      $stmt->bind_param('ii', $logId, $pid);

      $stmt->execute();
      $deleted = $stmt->affected_rows > 0;
      $stmt->close();

      if ($deleted) {
        require_once dirname(__DIR__) . '/scripts/orders/activity_helper.php';
        log_order_activity(
          $conn,
          null,
          $empId,
          'time_log_deleted',
          'project',
          $pid,
          ['log_id' => $logId]
        );
      }
    }
    projectRedirect($_SERVER['PHP_SELF'] . '?page=projects&view=' . $pid);
  }
}
?>
<?php if (!empty($_SESSION['project_workflow_error'])): ?>
  <div class="alert alert-danger" role="alert"><?= htmlspecialchars($_SESSION['project_workflow_error'], ENT_QUOTES, 'UTF-8') ?></div>
  <?php unset($_SESSION['project_workflow_error']); ?>
<?php endif; ?>
<style>
  .project-task-subtask .project-task-title { padding-left: 28px; border-left: 3px solid #5878a0; }
  .project-task-pending-review { background: rgba(255,193,7,.1); }
  .project-task-drag { cursor: grab; padding: 5px; color: #a7b3c5; }
  .project-task-drop-target { outline: 2px dashed #59b6ff; outline-offset: -2px; background: rgba(60,150,240,.18); }
  .project-task-root-drop { border: 1px dashed #7c8b9d; padding: 10px; margin: 10px; border-radius: 4px; }
  .project-task-row:target { outline: 2px solid #ffc107; outline-offset: -2px; }
  .project-task-complete { width: 17px; height: 17px; cursor: pointer; }

  .project-avatar,
  .project-avatar-sm,
  .project-avatar-lg {
    border-radius: 50%;
    object-fit: cover;
    flex: 0 0 auto;
    background: #343a40;
    border: 1px solid rgba(255, 255, 255, .2);
  }

  .project-avatar {
    width: 32px;
    height: 32px;
  }

  .project-avatar-sm {
    width: 24px;
    height: 24px;
  }

  .project-avatar-lg {
    width: 44px;
    height: 44px;
  }

  .project-user-line {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
  }

  .project-user-line .project-user-text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .project-activity-list {
    padding: 10px;
  }

  .project-activity-item {
    display: grid;
    grid-template-columns: 76px 36px minmax(0, 1fr);
    gap: 8px;
    align-items: start;
    padding: 6px 0;
  }

  .project-activity-time {
    font-size: 11px;
    font-weight: 700;
    line-height: 1.2;
    color: #fff;
    background: #6c757d;
    border-radius: 4px;
    padding: 5px 6px;
    text-align: center;
    white-space: nowrap;
  }

  .project-activity-body {
    min-width: 0;
    border: 1px solid rgba(255, 255, 255, .24);
    border-radius: 4px;
    padding: 8px 10px;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .project-activity-note {
    font-style: italic;
    color: #f8f9fa;
  }

  .project-task-done>td {
    background: rgba(40, 167, 69, .14) !important;
    color: #dcefe1 !important;
    border-color: rgba(40, 167, 69, .24) !important;
  }

  .project-task-done>td:first-child {
    box-shadow: inset 3px 0 0 rgba(40, 167, 69, .85);
  }

  .project-task-done .text-muted {
    color: #aebfb4 !important;
  }

  .project-task-in-progress>td {
    background: rgba(255, 193, 7, .16) !important;
    color: #f7e8b1 !important;
    border-color: rgba(255, 193, 7, .28) !important;
  }

  .project-task-in-progress>td:first-child {
    box-shadow: inset 3px 0 0 rgba(255, 193, 7, .9);
  }

  .project-task-in-progress .text-muted {
    color: #d9c98f !important;
  }

  .project-task-stuck>td {
    background: rgba(220, 53, 69, .16) !important;
    color: #f4c2c8 !important;
    border-color: rgba(220, 53, 69, .3) !important;
  }

  .project-task-stuck>td:first-child {
    box-shadow: inset 3px 0 0 rgba(220, 53, 69, .9);
  }

  .project-task-stuck .text-muted {
    color: #d8a1a8 !important;
  }

  .project-general-icon {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    color: #adb5bd;
    background: rgba(108, 117, 125, .2);
    border: 1px solid rgba(255, 255, 255, .18);
  }

  .project-participants {
    margin-top: 10px;
    padding-top: 8px;
    border-top: 1px solid rgba(255, 255, 255, .08);
  }

  .project-participant-row {
    display: grid;
    grid-template-columns: 24px minmax(0, 1fr) 46px;
    gap: 7px;
    align-items: center;
    margin-bottom: 7px;
    font-size: 12px;
  }

  .project-participant-name {
    color: #e4e6eb;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .min-w-0 {
    min-width: 0;
  }

  .project-participant-progress {
    height: 5px;
    border-radius: 3px;
    margin-top: 3px;
    background: rgba(255, 255, 255, .12);
  }

  .project-participant-count {
    color: #adb5bd;
    text-align: right;
    font-size: 11px;
  }

  .project-participant-empty {
    color: #858f99;
    font-size: 12px;
    margin-top: 8px;
  }

  .project-employee-overview.is-collapsed .card-body {
    display: none;
  }

  .project-employee-overview .card-header {
    cursor: default;
  }

  .project-employee-overview .card-title {
    float: none;
  }

  .project-status-filters {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
  }

  .project-status-filter {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin: 0;
    padding: 5px 9px;
    border: 1px solid #89918b;
    border-radius: 4px;
    background: #303638;
    color: #ced4d2;
    font-size: .78rem;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
    user-select: none;
  }

  .project-status-filter input {
    width: 14px;
    height: 14px;
    margin: 0;
    accent-color: #f8f9fa;
    cursor: pointer;
  }

  .project-status-filter:has(input:focus-visible) {
    outline: 2px solid #c4edff;
    outline-offset: 2px;
  }

  .project-status-filter:has(input:checked) {
    color: #fff;
    border-color: #d8d8c4;
  }

  .project-status-filter[data-filter-tone="all"]:has(input:checked) {
    background: #40515e;
  }

  .project-status-filter[data-filter-tone="in_progress"]:has(input:checked) {
    background: #315f8f;
  }

  .project-status-filter[data-filter-tone="stuck"]:has(input:checked) {
    background: #813d43;
  }

  .project-status-filter[data-filter-tone="waiting"]:has(input:checked) {
    background: #736632;
  }

  .project-status-filter[data-filter-tone="done"]:has(input:checked) {
    background: #276342;
  }

  @media (max-width: 575.98px) {
    .project-activity-item {
      grid-template-columns: 64px 32px minmax(0, 1fr);
      gap: 6px;
    }
  }

  .project-activity-hidden {
    display: none;
  }

  /* ── Row-based project list (table) ─────────────────────────────── */
  #projectsTable td,
  #projectsTable th {
    vertical-align: middle !important;
  }

  .project-day-separator-row>td {
    padding: 7px 0 6px !important;
    border-top: 0 !important;
    border-bottom: 0 !important;
    background: #171b20 !important;
  }

  .project-day-separator {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #9ed6ff;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    white-space: nowrap;
  }

  .project-day-separator::before,
  .project-day-separator::after {
    content: "";
    flex: 1 1 auto;
    height: 1px;
    background: linear-gradient(90deg, rgba(63, 158, 255, .12), rgba(63, 158, 255, .72));
  }

  .project-day-separator::after {
    background: linear-gradient(90deg, rgba(63, 158, 255, .72), rgba(63, 158, 255, .12));
  }

  .project-row {
    cursor: pointer;
  }

  .project-row-urgent {
    background: rgba(220, 53, 69, 0.10) !important;
    box-shadow: inset 4px 0 0 rgba(220, 53, 69, 0.65);
  }

  .project-row-stuck {
    background: rgba(220, 53, 69, 0.14) !important;
  }

  .project-row-done {
    opacity: 0.72;
  }

  #projectsTable .project-row-complete {
    background: rgba(40, 167, 69, 0.14) !important;
  }

  #projectsTable .project-row-complete:hover {
    background: rgba(40, 167, 69, 0.22) !important;
  }

  .project-avatar-group {
    display: flex;
    align-items: center;
    justify-content: center;
  }

  .project-avatar-stacked {
    margin-left: -10px;
    box-shadow: 0 0 0 2px #23272b;
  }

  .project-avatar-stacked:first-child {
    margin-left: 0;
  }

  .project-avatar-more-count {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    font-weight: 700;
    background: rgba(255, 255, 255, .12);
    color: #ddd;
    border: 1px solid rgba(255, 255, 255, .2);
  }
</style>
<?php

// ---------- fetch employees for dropdowns ----------
$employees = [];
$res = $conn->query("SELECT id, CONCAT_WS(' ', firstname, lastname) AS name, photo FROM employees WHERE active='Active' ORDER BY firstname, lastname");
if ($res) {
  while ($r = $res->fetch_assoc())
    $employees[] = $r;
}

// ================================================================
// DETAIL VIEW  ?page=projects&view=N
// ================================================================
$viewId = intval($_GET['view'] ?? 0);
if ($viewId > 0) {
  $stmt = $conn->prepare("SELECT p.*, CONCAT_WS(' ', e.firstname, e.lastname) AS assigned_name, e.photo AS assigned_photo
        FROM projects p
        LEFT JOIN employees e ON e.id = p.assigned_to
        WHERE p.id=?");
  $stmt->bind_param('i', $viewId);
  $stmt->execute();
  $project = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  if (!$project) {
    echo '<div class="alert alert-danger">Project not found.</div>';
    return;
  }

  // tasks
  $tasks = [];
  $res = $conn->query("SELECT pt.*, CONCAT_WS(' ', e.firstname, e.lastname) as employee_name, e.photo AS employee_photo
        FROM project_tasks pt
        LEFT JOIN employees e ON e.id = pt.assigned_to
        WHERE pt.project_id = {$viewId}
        ORDER BY pt.sort_order, pt.id");
  if ($res)
    while ($r = $res->fetch_assoc())
      $tasks[] = $r;

  $tasksById = [];
  $taskChildren = [];
  foreach ($tasks as $task) {
    $tasksById[(int)$task['id']] = $task;
    if ($task['parent_task_id']) $taskChildren[(int)$task['parent_task_id']][] = $task;
  }
  $orderedTasks = [];
  foreach ($tasks as $task) {
    if ($task['parent_task_id']) continue;
    $orderedTasks[] = $task;
    foreach ($taskChildren[(int)$task['id']] ?? [] as $child) $orderedTasks[] = $child;
  }
  $tasks = $orderedTasks;
  $projectReviewerId = projectWorkflowOwner($project);
  $pendingReviewCount = count(array_filter($tasks, fn($task) => $task['status'] === 'pending_review'));

  $totalTasks = count($tasks);
  $doneTasks = count(array_filter($tasks, fn($t) => $t['status'] === 'done'));
  $progress = $totalTasks > 0 ? round(($doneTasks / $totalTasks) * 100) : 0;

  // time logs
  $timeLogs = [];
  $totalHours = 0;
  $res = $conn->query("SELECT ptl.*, CONCAT_WS(' ', e.firstname, e.lastname) as employee_name, e.photo AS employee_photo,
              pt.title AS task_title
        FROM project_time_log ptl
        LEFT JOIN employees e ON e.id = ptl.employee_id
        LEFT JOIN project_tasks pt ON pt.id = ptl.task_id
        WHERE ptl.project_id = {$viewId}
        ORDER BY ptl.logged_date DESC LIMIT 50");
  if ($res)
    while ($r = $res->fetch_assoc()) {
      $timeLogs[] = $r;
      $totalHours += floatval($r['hours']);
    }

  // activity log
  $actLogs = [];
  $res = $conn->query("SELECT oa.*, CONCAT_WS(' ', e.firstname, e.lastname) as actor_name, e.photo AS actor_photo
        FROM order_activity oa
        LEFT JOIN employees e ON e.id = oa.actor_employee_id
        WHERE (oa.entity_type = 'project' AND oa.entity_id = {$viewId})
           OR (
                oa.entity_type = 'project_task'
                AND (
                    oa.entity_id IN (SELECT id FROM project_tasks WHERE project_id = {$viewId})
                    OR JSON_UNQUOTE(JSON_EXTRACT(oa.payload, '$.project_id')) = '{$viewId}'
                )
           )
        ORDER BY oa.created_at DESC LIMIT 50");
  if ($res)
    while ($r = $res->fetch_assoc())
      $actLogs[] = $r;

  switch ($project['status']) {
    case 'done':
      $barColor = 'bg-success';
      break;

    case 'in_progress':
      $barColor = 'bg-primary';
      break;

    case 'stuck':
      $barColor = 'bg-danger';
      break;

    case 'cancelled':
      $barColor = 'bg-dark';
      break;

    default:
      $barColor = 'bg-secondary';
      break;
  }
  ?>
  <!-- ===== DETAIL PAGE ===== -->
  <div class="container-fluid">

    <!-- Breadcrumb back and personal notification settings -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:8px;">
      <a href="?page=projects" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-arrow-left"></i> All Projects
      </a>
      <a href="index.php?page=profile&amp;tab=notifications#projectNotificationSettingsForm" class="btn btn-sm btn-outline-info">
        <i class="fas fa-bell mr-1" aria-hidden="true"></i> Nastavenia upozornení
      </a>
    </div>

    <?php if ($pendingReviewCount > 0 && $empId === $projectReviewerId): ?>
      <div class="alert alert-warning" role="status">
        <i class="fas fa-clipboard-check mr-1"></i> <?= $pendingReviewCount ?> task(s) awaiting your review.
        Use <strong>Approve</strong> or <strong>Return for changes</strong> in the task list.
      </div>
    <?php endif; ?>

    <!-- Header row -->
    <div class="row mb-3">
      <div class="col-md-8">
        <h3 style="color:#e4e6eb;">
          <span
            style="display:inline-block;width:14px;height:14px;border-radius:50%;background:<?= htmlspecialchars($project['color']) ?>;margin-right:8px;vertical-align:middle;"></span>
          <?= htmlspecialchars($project['title']) ?>
          &nbsp;<?= projectStatusBadge($project['status']) ?>
          &nbsp;<?= priorityBadge($project['priority']) ?>
        </h3>
        <?php if (intval($project['assigned_to'] ?? 0) > 0 && !empty($project['assigned_name'])): ?>
          <div class="project-user-line text-muted mb-2" style="font-size:13px;">
            <?= projectAvatarImg($project['assigned_photo'] ?? '', $project['assigned_name'], 'project-avatar-lg') ?>
            <span class="project-user-text">
              Responsible:
              <strong style="color:#e4e6eb;"><?= htmlspecialchars($project['assigned_name']) ?></strong>
            </span>
          </div>
        <?php else: ?>
          <div class="project-user-line text-muted mb-2" style="font-size:13px;">
            <span class="project-general-icon"><i class="fas fa-layer-group"></i></span>
            <span class="project-user-text">
              <strong style="color:#e4e6eb;">General project</strong>
              <span class="text-muted">- tasks are assigned individually</span>
            </span>
          </div>
        <?php endif; ?>
        <?php if ($project['description']): ?>
          <p class="text-muted"><?= nl2br(htmlspecialchars($project['description'])) ?></p>
        <?php endif; ?>
      </div>
      <div class="col-md-4 text-right">
        <?php if ($canManageProjects): ?>
          <button class="btn btn-sm btn-warning" data-toggle="modal" data-target="#detailEditProjectModal">
            <i class="fas fa-pencil-alt"></i> Edit
          </button>
          <button class="btn btn-sm btn-danger" data-toggle="modal" data-target="#detailDeleteProjectModal">
            <i class="fas fa-trash"></i> Delete
          </button>
        <?php endif; ?>
      </div>
    </div>

    <!-- Stats cards -->
    <div class="row mb-3">
      <div class="col-sm-3">
        <div class="info-box bg-primary">
          <span class="info-box-icon"><i class="fas fa-tasks"></i></span>
          <div class="info-box-content">
            <span class="info-box-text">Total Tasks</span>
            <span class="info-box-number"><?= $totalTasks ?></span>
          </div>
        </div>
      </div>
      <div class="col-sm-3">
        <div class="info-box bg-success">
          <span class="info-box-icon"><i class="fas fa-check"></i></span>
          <div class="info-box-content">
            <span class="info-box-text">Done</span>
            <span class="info-box-number"><?= $doneTasks ?></span>
          </div>
        </div>
      </div>
      <div class="col-sm-3">
        <div class="info-box bg-info">
          <span class="info-box-icon"><i class="fas fa-clock"></i></span>
          <div class="info-box-content">
            <span class="info-box-text">Total Hours</span>
            <span class="info-box-number"><?= number_format($totalHours, 1) ?></span>
          </div>
        </div>
      </div>
      <div class="col-sm-3">
        <div class="info-box bg-warning">
          <span class="info-box-icon"><i class="fas fa-percent"></i></span>
          <div class="info-box-content">
            <span class="info-box-text">Progress</span>
            <span class="info-box-number"><?= $progress ?>%</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Progress bar -->
    <div class="row mb-4">
      <div class="col-12">
        <div class="card card-outline card-primary">
          <div class="card-body py-2">
            <label class="mb-1" style="font-size:13px;">Overall completion (tasks done)</label>
            <div class="progress" style="height:22px;border-radius:6px;">
              <div class="progress-bar <?= $barColor ?> progress-bar-striped progress-bar-animated" role="progressbar"
                style="width:<?= $progress ?>%;font-size:13px;font-weight:bold;" data-target="<?= $progress ?>">
                <?= $progress ?>%
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="row">
      <!-- Tasks column -->
      <div class="col-md-8">
        <div class="card card-primary card-outline">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0"><i class="fas fa-list-check mr-2"></i>Tasks</h5>
            <button class="btn btn-sm btn-primary" data-toggle="modal" data-target="#addTaskModal">
              <i class="fas fa-plus"></i> Add Task
            </button>
          </div>
          <div class="card-body p-0">
            <?php if (empty($tasks)): ?>
              <p class="text-muted text-center py-4">No tasks yet. Add the first one!</p>
            <?php else: ?>
              <p class="text-muted small px-3 pt-2 mb-1">Drag the grip onto a main task to make a subtask. Subtasks wait until their parent is complete and approved, if review is required.</p>
              <div id="projectTaskRootDrop" class="project-task-root-drop small" data-parent-id="0">Drop here to make a standalone task</div>
              <div id="projectTaskMoveError" class="alert alert-danger mx-3" role="alert" hidden></div>
              <div class="table-responsive">
              <table id="projectTasksTable" class="table table-sm table-hover mb-0">
                <thead>
                  <tr>
                    <th style="width:36px;"></th>
                    <th>Task</th>
                    <th>Assigned</th>
                    <th>Priority</th>
                    <th>Due</th>
                    <th>Status</th>
                    <?php if ($canManageProjects): ?>
                      <th></th><?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($tasks as $t):
                    $parentTask = $tasksById[(int)$t['parent_task_id']] ?? null;
                    $taskBlocked = $parentTask && $parentTask['status'] !== 'done';
                    $canToggleTask = $canManageProjects && (!$taskBlocked || in_array($t['status'], ['done', 'pending_review'], true));
                    $taskRowClass = '';
                    if ($t['status'] === 'done') {
                      $taskRowClass = 'project-task-done';
                    } elseif ($t['status'] === 'in_progress') {
                      $taskRowClass = 'project-task-in-progress';
                    } elseif ($t['status'] === 'stuck') {
                      $taskRowClass = 'project-task-stuck';
                    } elseif ($t['status'] === 'pending_review') {
                      $taskRowClass = 'project-task-pending-review';
                    }
                    ?>
                    <tr id="project-task-<?= (int)$t['id'] ?>" class="project-task-row <?= $taskRowClass ?> <?= $parentTask ? 'project-task-subtask' : '' ?>"
                      data-task-id="<?= (int)$t['id'] ?>" data-parent-id="<?= (int)$t['parent_task_id'] ?>"
                      data-has-children="<?= empty($taskChildren[(int)$t['id']]) ? '0' : '1' ?>">
                      <td>
                        <?php if ($canToggleTask): ?>
                          <!-- Quick toggle done/undone -->
                          <form method="POST" style="display:inline;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="update_task_status">
                            <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                            <input type="hidden" name="project_id" value="<?= $viewId ?>">
                            <input type="hidden" name="task_status" value="<?= in_array($t['status'], ['done','pending_review'], true) ? 'in_progress' : 'done' ?>">
                            <input type="checkbox" class="project-task-complete" aria-label="<?= htmlspecialchars('Complete / reopen: ' . $t['title'], ENT_QUOTES, 'UTF-8') ?>"
                              <?= in_array($t['status'], ['done','pending_review'], true) ? 'checked' : '' ?> onchange="this.form.submit()"
                              title="<?= $t['status'] === 'pending_review' ? 'Submitted for review; uncheck to reopen' : 'Mark complete / reopen' ?>">
                          </form>
                        <?php endif; ?>
                      </td>
                      <td class="project-task-title">
                        <?php if (empty($taskChildren[(int)$t['id']])): ?>
                          <span class="project-task-drag" draggable="true" title="Drag into a main task" aria-label="Drag task"><i class="fas fa-grip-vertical"></i></span>
                        <?php endif; ?>
                        <?php if ($parentTask): ?><i class="fas fa-level-up-alt fa-rotate-90 mr-1 text-muted" title="Subtask"></i><?php endif; ?>
                        <span class="<?= $t['status'] === 'done' ? 'text-muted' : '' ?>"
                          style="<?= $t['status'] === 'done' ? 'text-decoration:line-through;' : '' ?>"
                          title="<?= htmlspecialchars($t['notes'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-toggle="tooltip"
                          data-placement="top">
                          <?= htmlspecialchars($t['title']) ?>
                        </span>
                        <?php if ($t['notes']): ?>
                          <br><small class="text-muted" style="cursor:help;"
                            title="<?= htmlspecialchars($t['notes'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(mb_strimwidth($t['notes'], 0, 60, '…')) ?></small>
                        <?php endif; ?>
                      </td>
                      <td>
                        <?php if ($t['employee_name']): ?>
                          <div class="project-user-line">
                            <?= projectAvatarImg($t['employee_photo'] ?? '', $t['employee_name'], 'project-avatar-sm') ?>
                            <span class="project-user-text"><?= htmlspecialchars($t['employee_name']) ?></span>
                          </div>
                        <?php else: ?>
                          <span class="text-muted">—</span>
                        <?php endif; ?>
                      </td>
                      <td><?= priorityBadge($t['priority']) ?></td>
                      <td><?= $t['due_date'] ? date('d.m.Y', strtotime($t['due_date'])) : '—' ?></td>
                      <td>
                        <?= projectStatusBadge($t['status']) ?>
                        <?php if ($taskBlocked): ?><small class="d-block text-warning">Waiting for parent</small><?php endif; ?>
                        <?php if ($t['requires_review']): ?><small class="d-block text-muted">Owner review required</small><?php endif; ?>
                        <?php if ($t['status'] === 'pending_review' && $empId === $projectReviewerId): ?>
                          <form method="POST" class="mt-1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                            <input type="hidden" name="project_id" value="<?= $viewId ?>">
                            <button name="action" value="approve_task" class="btn btn-xs btn-success" <?= $taskBlocked ? 'disabled' : '' ?>>Approve</button>
                            <button name="action" value="reject_task" class="btn btn-xs btn-outline-warning">Return for changes</button>
                          </form>
                        <?php endif; ?>
                      </td>
                      <?php if ($canManageProjects): ?>
                        <td>
                          <div class="d-flex" style="gap:4px;">
                            <button type="button" class="btn btn-xs btn-outline-warning" title="Edit task" onclick="openEditTask(<?= htmlspecialchars(json_encode([
                              'id' => intval($t['id']),
                              'project_id' => $viewId,
                              'title' => $t['title'],
                              'assigned_to' => $t['assigned_to'],
                              'status' => $t['status'],
                              'priority' => $t['priority'],
                              'due_date' => $t['due_date'],
                              'notes' => $t['notes'],
                              'parent_task_id' => $t['parent_task_id'],
                              'requires_review' => $t['requires_review'],
                              'has_children' => !empty($taskChildren[(int)$t['id']]),
                            ]), ENT_QUOTES, 'UTF-8') ?>)">
                              <i class="fas fa-pencil-alt"></i>
                            </button>
                            <form method="POST" onsubmit="return confirm('Delete task? Move or delete its subtasks first.');" style="display:inline;">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="action" value="delete_task">
                              <input type="hidden" name="task_id" value="<?= $t['id'] ?>">
                              <input type="hidden" name="project_id" value="<?= $viewId ?>">
                              <button type="submit" class="btn btn-xs btn-danger"><i class="fas fa-trash"></i></button>
                            </form>
                          </div>
                        </td>
                      <?php endif; ?>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Time log -->
        <div class="card card-info card-outline">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0"><i class="fas fa-stopwatch mr-2"></i>Time Log</h5>
            <button class="btn btn-sm btn-info" data-toggle="modal" data-target="#logTimeModal">
              <i class="fas fa-plus"></i> Log Time
            </button>
          </div>
          <div class="card-body p-0">
            <?php if (empty($timeLogs)): ?>
              <p class="text-muted text-center py-3">No time logged yet.</p>
            <?php else: ?>
              <table class="table table-sm mb-0">
                <thead>
                  <tr>
                    <th>Employee</th>
                    <th>Task</th>
                    <th>Date</th>
                    <th>Hours</th>
                    <th>Note</th>
                    <th style="width:76px;"></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($timeLogs as $tl):
                    $canEditTimeLog = $canManageProjects;
                    ?>
                    <tr>
                      <td>
                        <div class="project-user-line">
                          <?= projectAvatarImg($tl['employee_photo'] ?? '', $tl['employee_name'] ?? 'User', 'project-avatar-sm') ?>
                          <span class="project-user-text"><?= htmlspecialchars($tl['employee_name'] ?? '—') ?></span>
                        </div>
                      </td>
                      <td>
                        <?php if (!empty($tl['task_title'])): ?>
                          <?= htmlspecialchars($tl['task_title']) ?>
                        <?php else: ?>
                          <span class="text-muted">Project level</span>
                        <?php endif; ?>
                      </td>
                      <td><?= date('d.m.Y', strtotime($tl['logged_date'])) ?></td>
                      <td><strong><?= number_format($tl['hours'], 1) ?>h</strong></td>
                      <td><?= htmlspecialchars($tl['note'] ?? '') ?></td>
                      <td class="text-right">
                        <?php if ($canEditTimeLog): ?>
                          <div class="d-flex justify-content-end" style="gap:4px;">
                            <button type="button" class="btn btn-xs btn-outline-warning" title="Edit time log"
                              onclick="openEditTimeLog(<?= htmlspecialchars(json_encode([
                                'id' => intval($tl['id']),
                                'project_id' => $viewId,
                                'employee_id' => $tl['employee_id'],
                                'task_id' => $tl['task_id'],
                                'logged_date' => $tl['logged_date'],
                                'hours' => $tl['hours'],
                                'note' => $tl['note'],
                              ]), ENT_QUOTES, 'UTF-8') ?>)">
                              <i class="fas fa-pencil-alt"></i>
                            </button>
                            <form method="POST" onsubmit="return confirm('Delete time log?');" style="display:inline;">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
                              <input type="hidden" name="action" value="delete_time_log">
                              <input type="hidden" name="time_log_id" value="<?= intval($tl['id']) ?>">
                              <input type="hidden" name="project_id" value="<?= $viewId ?>">
                              <button type="submit" class="btn btn-xs btn-danger" title="Delete time log">
                                <i class="fas fa-trash"></i>
                              </button>
                            </form>
                          </div>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <tr style="background:#17a2b8;color:#fff;font-weight:bold;">
                    <td colspan="3">Total</td>
                    <td><?= number_format($totalHours, 1) ?>h</td>
                    <td></td>
                    <td></td>
                  </tr>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Info sidebar -->
      <div class="col-md-4">
        <div class="card card-outline card-secondary">
          <div class="card-header">
            <h5 class="card-title mb-0">Project Info</h5>
          </div>
          <div class="card-body">
            <?php if ($canManageProjects): ?>
              <form method="POST" class="mb-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="assign_project">
                <input type="hidden" name="project_id" value="<?= $viewId ?>">
                <label class="mb-1" style="font-size:12px;">Responsible Employee</label>
                <div class="input-group input-group-sm">
                  <select name="assigned_to" class="form-control">
                    <option value="">General project</option>
                    <?php foreach ($employees as $e): ?>
                      <option value="<?= $e['id'] ?>" <?= intval($project['assigned_to'] ?? 0) === intval($e['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($e['name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <div class="input-group-append">
                    <button type="submit" class="btn btn-outline-primary">Change</button>
                  </div>
                </div>
              </form>
              <hr>
            <?php endif; ?>
            <table class="table table-sm table-borderless mb-0">
              <tr>
                <td class="text-muted" style="width:100px;">Assigned</td>
                <td>
                  <?php if (intval($project['assigned_to'] ?? 0) > 0 && !empty($project['assigned_name'])): ?>
                    <div class="project-user-line">
                      <?= projectAvatarImg($project['assigned_photo'] ?? '', $project['assigned_name'], 'project-avatar') ?>
                      <span class="project-user-text"><?= htmlspecialchars($project['assigned_name']) ?></span>
                    </div>
                  <?php else: ?>
                    <span class="text-muted">General project</span>
                  <?php endif; ?>
                </td>
              </tr>
              <tr>
                <td class="text-muted" style="width:100px;">Start</td>
                <td><?= $project['start_date'] ? date('d.m.Y', strtotime($project['start_date'])) : '—' ?></td>
              </tr>
              <tr>
                <td class="text-muted">Due</td>
                <td><?= $project['due_date'] ? date('d.m.Y', strtotime($project['due_date'])) : '—' ?></td>
              </tr>
              <tr>
                <td class="text-muted">Status</td>
                <td><?= projectStatusBadge($project['status']) ?></td>
              </tr>
              <tr>
                <td class="text-muted">Priority</td>
                <td><?= priorityBadge($project['priority']) ?></td>
              </tr>
              <tr>
                <td class="text-muted">Created</td>
                <td><?= date('d.m.Y', strtotime($project['created_at'])) ?></td>
              </tr>
            </table>
            <?php if ($project['notes']): ?>
              <hr>
              <p class="text-muted mb-0" style="font-size:13px;white-space:pre-line;">
                <?= htmlspecialchars($project['notes']) ?>
              </p>
            <?php endif; ?>
          </div>
        </div>

        <!-- Activity log -->
        <?php if (!empty($actLogs)): ?>
          <div class="card card-outline card-secondary">
            <div class="card-header">
              <h5 class="card-title mb-0"><i class="fas fa-history mr-1"></i>Activity</h5>
            </div>

            <div class="card-body p-0">
              <div class="project-activity-list">
                <?php foreach ($actLogs as $idx => $al): ?>
                  <div class="project-activity-item <?= $idx >= 20 ? 'project-activity-hidden' : '' ?>">
                    <div class="project-activity-time"><?= date('d.m H:i', strtotime($al['created_at'])) ?></div>
                    <?= projectAvatarImg($al['actor_photo'] ?? '', $al['actor_name'] ?? 'System', 'project-avatar') ?>
                    <div class="project-activity-body" style="font-size:12px;">
                      <strong><?= htmlspecialchars($al['actor_name'] ?? 'System') ?></strong>:
                      <?= htmlspecialchars(str_replace('_', ' ', $al['action'])) ?>

                      <?php
                      $payloadTitle = '';
                      $payload = json_decode($al['payload'] ?? '', true);

                      if (is_array($payload)) {
                        // podporuje JSON objekt aj JSON array s prvým objektom
                        if (isset($payload['title'])) {
                          $payloadTitle = (string) $payload['title'];
                        } elseif (isset($payload[0]) && is_array($payload[0]) && isset($payload[0]['title'])) {
                          $payloadTitle = (string) $payload[0]['title'];
                        }
                      }

                      if ($payloadTitle !== '') {
                        $payloadTitle = mb_strimwidth($payloadTitle, 0, 70, '…', 'UTF-8');
                      }
                      ?>

                      <?php if ($payloadTitle !== ''): ?>
                        <span class="text-muted"> — <?= htmlspecialchars($payloadTitle, ENT_QUOTES, 'UTF-8') ?></span>
                      <?php endif; ?>

                      <?php if ($al['note']): ?>
                        <span class="project-activity-note"> - <?= htmlspecialchars($al['note']) ?></span>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>

              <?php if (count($actLogs) > 20): ?>
                <div class="text-center py-3">
                <div style="width:70%; margin:0 auto 12px auto; border-top:1px solid rgba(255,255,255,.08);"></div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btnLoadMoreProjectActivity">
                    <i class="fas fa-history mr-1"></i> Load More
                </button>
            </div>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

    <!-- Add Task Modal -->
    <div class="modal fade" id="addTaskModal" tabindex="-1">
      <div class="modal-dialog">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_task">
            <input type="hidden" name="project_id" value="<?= $viewId ?>">
            <div class="modal-header bg-primary">
              <h5 class="modal-title text-white">Add Task</h5>
              <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              <div class="form-group">
                <label for="addTaskParent">Parent task</label>
                <select name="parent_task_id" id="addTaskParent" class="form-control">
                  <option value="">Standalone task</option>
                  <?php foreach ($tasks as $parentOption): if ($parentOption['parent_task_id']) continue; ?>
                    <option value="<?= (int)$parentOption['id'] ?>"><?= htmlspecialchars($parentOption['title']) ?></option>
                  <?php endforeach; ?>
                </select>
                <small class="text-muted">Two levels only. A task with subtasks must remain a main task.</small>
              </div>
              <div class="form-group form-check">
                <input type="checkbox" name="requires_review" value="1" id="addTaskReview" class="form-check-input">
                <label class="form-check-label" for="addTaskReview">Completion requires project owner review</label>
              </div>
              <div class="form-group">
                <label>Task Title *</label>
                <input type="text" name="task_title" class="form-control" required>
              </div>
              <div class="form-row">
                <div class="form-group col-md-6">
                  <label>Assigned To</label>
                  <select name="assigned_to" class="form-control form-control-sm">
                    <option value="">— nobody —</option>
                    <?php foreach ($employees as $e): ?>
                      <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="form-group col-md-6">
                  <label>Due Date</label>
                  <input type="date" name="task_due_date" class="form-control form-control-sm">
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-6">
                  <label>Priority</label>
                  <select name="task_priority" class="form-control form-control-sm">
                    <option value="low">Low</option>
                    <option value="medium" selected>Medium</option>
                    <option value="high">High</option>
                    <option value="urgent">Urgent</option>
                  </select>
                </div>
                <div class="form-group col-md-6">
                  <label>Status</label>
                  <select name="task_status" class="form-control form-control-sm">
                    <option value="waiting">Waiting</option>
                    <option value="in_progress">In Progress</option>
                    <option value="stuck">Stuck</option>
                    <option value="done">Done</option>
                  </select>
                </div>
              </div>
              <div class="form-group"><label>Notes</label> <textarea name="task_notes" class="form-control form-control-sm" rows="2"></textarea></div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-primary">Add Task</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <?php if ($canManageProjects): ?>
      <!-- Edit Task Modal -->
      <div class="modal fade" id="editTaskModal" tabindex="-1">
        <div class="modal-dialog">
          <div class="modal-content">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
              <input type="hidden" name="action" value="edit_task">
              <input type="hidden" name="task_id" id="editTaskId">
              <input type="hidden" name="project_id" id="editTaskProjectId" value="<?= $viewId ?>">
              <div class="modal-header bg-warning">
                <h5 class="modal-title">Edit Task</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
              </div>
              <div class="modal-body">
              <div class="form-group">
                <label for="editTaskParent">Parent task</label>
                <select name="parent_task_id" id="editTaskParent" class="form-control">
                  <option value="">Standalone task</option>
                  <?php foreach ($tasks as $parentOption): if ($parentOption['parent_task_id']) continue; ?>
                    <option value="<?= (int)$parentOption['id'] ?>"><?= htmlspecialchars($parentOption['title']) ?></option>
                  <?php endforeach; ?>
                </select>
                <small class="text-muted">Two levels only. A task with subtasks must remain a main task.</small>
              </div>
              <div class="form-group form-check">
                <input type="checkbox" name="requires_review" value="1" id="editTaskReview" class="form-check-input">
                <label class="form-check-label" for="editTaskReview">Completion requires project owner review</label>
              </div>
                <div class="form-group">
                  <label>Task Title *</label>
                  <input type="text" name="task_title" id="editTaskTitle" class="form-control" required>
                </div>
                <div class="form-row">
                  <div class="form-group col-md-6">
                    <label>Assigned To</label>
                    <select name="assigned_to" id="editTaskAssignedTo" class="form-control form-control-sm">
                      <option value="">nobody</option>
                      <?php foreach ($employees as $e): ?>
                        <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="form-group col-md-6">
                    <label>Due Date</label>
                    <input type="date" name="task_due_date" id="editTaskDue" class="form-control form-control-sm">
                  </div>
                </div>
                <div class="form-row">
                  <div class="form-group col-md-6">
                    <label>Priority</label>
                    <select name="task_priority" id="editTaskPriority" class="form-control form-control-sm">
                      <option value="low">Low</option>
                      <option value="medium">Medium</option>
                      <option value="high">High</option>
                      <option value="urgent">Urgent</option>
                    </select>
                  </div>
                  <div class="form-group col-md-6">
                    <label>Status</label>
                    <select name="task_status" id="editTaskStatus" class="form-control form-control-sm">
                      <option value="pending_review" disabled>Awaiting review</option>
                      <option value="waiting">Waiting</option>
                      <option value="in_progress">In Progress</option>
                      <option value="stuck">Stuck</option>
                      <option value="done">Done</option>
                    </select>
                  </div>
                </div>
                <div class="form-group"><label>Notes</label><textarea name="task_notes" id="editTaskNotes" class="form-control form-control-sm" rows="2"></textarea>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-warning">Save Task</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <!-- Log Time Modal -->
    <div class="modal fade" id="logTimeModal" tabindex="-1">
      <div class="modal-dialog modal-sm">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="log_time">
            <input type="hidden" name="project_id" value="<?= $viewId ?>">
            <div class="modal-header bg-info">
              <h5 class="modal-title text-white">Log Time</h5>
              <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              <div class="form-group">
                <label>Date</label>
                <input type="date" name="logged_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
              </div>
              <div class="form-group">
                <label>Hours</label>
                <input type="number" name="hours" class="form-control" step="0.25" min="0.25" max="24"
                  placeholder="e.g. 2.5" required>
              </div>
              <div class="form-group">
                <label>Task (optional)</label>
                <select name="task_id" class="form-control form-control-sm">
                  <option value="">— project level —</option>
                  <?php foreach ($tasks as $t): ?>
                    <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['title']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group">
                <label>Note</label>
                <input type="text" name="log_note" class="form-control form-control-sm"
                  placeholder="What did you work on?">
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-info btn-sm">Log Time</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <div class="modal fade" id="editTimeLogModal" tabindex="-1">
      <div class="modal-dialog modal-sm">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="edit_time_log">
            <input type="hidden" name="time_log_id" id="editTimeLogId">
            <input type="hidden" name="project_id" id="editTimeLogProjectId" value="<?= $viewId ?>">
            <div class="modal-header bg-warning">
              <h5 class="modal-title">Edit Time Log</h5>
              <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              <?php if ($canManageProjects): ?>
                <div class="form-group">
                  <label>Employee</label>
                  <select name="employee_id" id="editTimeLogEmployeeId" class="form-control form-control-sm">
                    <?php foreach ($employees as $e): ?>
                      <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              <?php endif; ?>
              <div class="form-group">
                <label>Date</label>
                <input type="date" name="logged_date" id="editTimeLogDate" class="form-control" required>
              </div>
              <div class="form-group">
                <label>Hours</label>
                <input type="number" name="hours" id="editTimeLogHours" class="form-control" step="0.25" min="0.25"
                  max="24" required>
              </div>
              <div class="form-group">
                <label>Task (optional)</label>
                <select name="task_id" id="editTimeLogTaskId" class="form-control form-control-sm">
                  <option value="">project level</option>
                  <?php foreach ($tasks as $t): ?>
                    <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['title']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group">
                <label>Note</label>
                <input type="text" name="log_note" id="editTimeLogNote" class="form-control form-control-sm">
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-warning btn-sm">Save Time</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <?php if ($canManageProjects): ?>
      <div class="modal fade" id="detailEditProjectModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
          <div class="modal-content">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
              <input type="hidden" name="action" value="edit_project">
              <input type="hidden" name="project_id" value="<?= $viewId ?>">
              <input type="hidden" name="return_to_view" value="<?= $viewId ?>">
              <div class="modal-header bg-warning">
                <h5 class="modal-title"><i class="fas fa-pencil-alt mr-1"></i> Edit Project</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
              </div>
              <div class="modal-body">
                <div class="form-group">
                  <label>Project Title *</label>
                  <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($project['title']) ?>"
                    required>
                </div>
                <div class="form-group">
                  <label>Responsible Employee</label>
                  <select name="assigned_to" class="form-control">
                    <option value="">General project</option>
                    <?php foreach ($employees as $e): ?>
                      <option value="<?= $e['id'] ?>" <?= intval($project['assigned_to'] ?? 0) === intval($e['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($e['name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="form-group"><label>Description</label><textarea name="description" class="form-control"
                    rows="2"><?= htmlspecialchars($project['description'] ?? '') ?></textarea>
                </div>
                <div class="form-row">
                  <div class="form-group col-md-4">
                    <label>Status</label>
                    <select name="status" class="form-control form-control-sm">
                      <?php foreach (['waiting' => 'Waiting', 'in_progress' => 'In Progress', 'stuck' => 'Stuck', 'done' => 'Done', 'cancelled' => 'Cancelled'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $project['status'] === $value ? 'selected' : '' ?>><?= $label ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="form-group col-md-4">
                    <label>Priority</label>
                    <select name="priority" class="form-control form-control-sm">
                      <?php foreach (['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $project['priority'] === $value ? 'selected' : '' ?>><?= $label ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="form-group col-md-4">
                    <label>Color</label>
                    <input type="color" name="color" class="form-control form-control-sm"
                      value="<?= htmlspecialchars($project['color'] ?: '#3a7bd5') ?>" style="height:38px;">
                  </div>
                </div>
                <div class="form-row">
                  <div class="form-group col-md-6">
                    <label>Start Date</label>
                    <input type="date" name="start_date" class="form-control form-control-sm"
                      value="<?= htmlspecialchars($project['start_date'] ?? '') ?>">
                  </div>
                  <div class="form-group col-md-6">
                    <label>Due Date</label>
                    <input type="date" name="due_date" class="form-control form-control-sm"
                      value="<?= htmlspecialchars($project['due_date'] ?? '') ?>">
                  </div>
                </div>
                <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control form-control-sm"
                    rows="3"><?= htmlspecialchars($project['notes'] ?? '') ?></textarea>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-warning">Save Changes</button>
              </div>
            </form>
          </div>
        </div>
      </div>

      <div class="modal fade" id="detailDeleteProjectModal" tabindex="-1">
        <div class="modal-dialog modal-sm">
          <div class="modal-content">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
              <input type="hidden" name="action" value="delete_project">
              <input type="hidden" name="project_id" value="<?= $viewId ?>">
              <div class="modal-header bg-danger">
                <h5 class="modal-title text-white">Delete Project</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
              </div>
              <div class="modal-body">
                Are you sure you want to delete <strong><?= htmlspecialchars($project['title']) ?></strong>?
                All tasks and time logs will be deleted.
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm">Delete</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <form method="POST" id="projectTaskMoveForm" hidden>

      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="move_task">
      <input type="hidden" name="project_id" value="<?= $viewId ?>">
      <input type="hidden" name="task_id">
      <input type="hidden" name="parent_task_id">
    </form>
    <script src="scripts/projects/tasks.js?v=20261127-1" defer></script>
    <script>
      function openEditTask(data) {
        data = data || {};
        $('#editTaskId').val(data.id || '');
        $('#editTaskProjectId').val(data.project_id || <?= $viewId ?>);
        $('#editTaskTitle').val(data.title || '');
        $('#editTaskAssignedTo').val(data.assigned_to || '');
        $('#editTaskStatus').val(data.status || 'waiting');
        $('#editTaskPriority').val(data.priority || 'medium');
        $('#editTaskDue').val(data.due_date ? String(data.due_date).substring(0, 10) : '');
        $('#editTaskNotes').val(data.notes || '');
        $('#editTaskParent option').each(function () {
          this.disabled = !!this.value && (Number(this.value) === Number(data.id) || !!data.has_children);
        });
        $('#editTaskParent').val(data.parent_task_id || '');
        $('#editTaskReview').prop('checked', !!Number(data.requires_review));
        $('#editTaskStatus option[value="pending_review"]').prop('disabled', data.status !== 'pending_review');
        $('#editTaskModal').modal('show');
      }

      function openEditTimeLog(data) {
        data = data || {};
        $('#editTimeLogId').val(data.id || '');
        $('#editTimeLogProjectId').val(data.project_id || <?= $viewId ?>);
        $('#editTimeLogEmployeeId').val(data.employee_id || '');
        $('#editTimeLogTaskId').val(data.task_id || '');
        $('#editTimeLogDate').val(data.logged_date ? String(data.logged_date).substring(0, 10) : '');
        $('#editTimeLogHours').val(data.hours || '');
        $('#editTimeLogNote').val(data.note || '');
        $('#editTimeLogModal').modal('show');
      }

      function projectCloseModal($modal) {
        if (!$modal || !$modal.length) {
          return;
        }

        try {
          if ($.fn.modal) {
            $modal.modal('hide');
            setTimeout(function () {
              if ($modal.hasClass('show') || $modal.is(':visible')) {
                $modal.removeClass('show').hide().attr('aria-hidden', 'true').removeAttr('aria-modal');
                $('.modal-backdrop').remove();
                $('body').removeClass('modal-open').css('padding-right', '');
              }
            }, 350);
            return;
          }
        } catch (e) {
        }

        $modal.removeClass('show').hide().attr('aria-hidden', 'true').removeAttr('aria-modal');
        $('.modal-backdrop').remove();
        $('body').removeClass('modal-open').css('padding-right', '');
      }

      $(document).on('click', '.modal [data-dismiss="modal"], .modal [data-bs-dismiss="modal"]', function (e) {
        e.preventDefault();
        projectCloseModal($(this).closest('.modal'));
      });

      $(document).on('click', '#btnLoadMoreProjectActivity', function () {
        var $hidden = $('.project-activity-hidden').slice(0, 20);
        $hidden.removeClass('project-activity-hidden');

        if ($('.project-activity-hidden').length === 0) {
          $(this).closest('.project-activity-more-wrap').hide();
        }
      });
    </script>

    <?php
    return; // stop, don't render list view
} // end detail view
?>

  <!-- ================================================================
     LIST VIEW  ?page=projects
     ================================================================ -->
  <?php
  // Fetch all projects with task stats and task assignees.
  $projects = [];
  $sql = "
    SELECT p.*,
           CONCAT_WS(' ', e.firstname, e.lastname) AS assigned_name,
           e.photo AS assigned_photo,
           COALESCE(ts.total_tasks, 0)        AS total_tasks,
           COALESCE(ts.done_tasks, 0)         AS done_tasks,
           COALESCE(tl.total_hours, 0)        AS total_hours,
           COALESCE(pa.participants, '')      AS participants
    FROM projects p
    LEFT JOIN employees e ON e.id = p.assigned_to
    LEFT JOIN (
        SELECT project_id,
               COUNT(*) AS total_tasks,
               SUM(status = 'done') AS done_tasks
        FROM project_tasks
        GROUP BY project_id
    ) ts ON ts.project_id = p.id
    LEFT JOIN (
        SELECT project_id,
               SUM(hours) AS total_hours
        FROM project_time_log
        GROUP BY project_id
    ) tl ON tl.project_id = p.id
    LEFT JOIN (
        SELECT project_id,
               GROUP_CONCAT(
                   CONCAT_WS('|', employee_id, employee_name, photo, total_tasks, done_tasks, total_hours)
                   ORDER BY employee_name SEPARATOR ';;'
               ) AS participants
        FROM (
            SELECT pt.project_id,
                   e.id AS employee_id,
                   REPLACE(REPLACE(CONCAT_WS(' ', e.firstname, e.lastname), '|', ' '), ';;', ' ') AS employee_name,
                   REPLACE(REPLACE(COALESCE(e.photo, ''), '|', ' '), ';;', ' ') AS photo,
                   COUNT(*) AS total_tasks,
                   SUM(pt.status = 'done') AS done_tasks,
                   COALESCE(th.total_hours, 0) AS total_hours
            FROM project_tasks pt
            JOIN employees e ON e.id = pt.assigned_to
            LEFT JOIN (
                SELECT project_id, employee_id, SUM(hours) AS total_hours
                FROM project_time_log
                GROUP BY project_id, employee_id
            ) th ON th.project_id = pt.project_id AND th.employee_id = e.id
            GROUP BY pt.project_id, e.id, e.firstname, e.lastname, e.photo, th.total_hours
        ) participant_rows
        GROUP BY project_id
    ) pa ON pa.project_id = p.id
    ORDER BY
        DATE(p.created_at) DESC,
        FIELD(p.status,'in_progress','stuck','waiting','done','cancelled'),
        FIELD(p.priority,'urgent','high','medium','low'),
        p.created_at DESC,
        p.id DESC
";
  $res = $conn->query($sql);
  if ($res) {
    while ($r = $res->fetch_assoc()) {
      $r['_participants'] = projectParseParticipants($r['participants'] ?? '');
      $filterIds = [];
      $ownerId = intval($r['assigned_to'] ?? 0);
      if ($ownerId > 0) {
        $filterIds[] = $ownerId;
      }
      foreach ($r['_participants'] as $participant) {
        $filterIds[] = intval($participant['id']);
      }
      $r['_filter_employee_ids'] = array_values(array_unique($filterIds));
      $r['_participant_names'] = implode(' ', array_map(fn($participant) => $participant['name'], $r['_participants']));
      $projects[] = $r;
    }
  }

  $employeeStats = [];
  foreach ($projects as $p) {
    $projectMembers = [];
    $ownerId = intval($p['assigned_to'] ?? 0);
    if ($ownerId > 0) {
      projectEnsureEmployeeStat($employeeStats, $ownerId, $p['assigned_name'] ?? '', $p['assigned_photo'] ?? '');
      $employeeStats[$ownerId]['owned_projects']++;
      $projectMembers[$ownerId] = true;
    }

    foreach ($p['_participants'] as $participant) {
      $participantId = intval($participant['id']);
      projectEnsureEmployeeStat($employeeStats, $participantId, $participant['name'], $participant['photo'] ?? '');
      $employeeStats[$participantId]['total_tasks'] += intval($participant['total_tasks']);
      $employeeStats[$participantId]['done_tasks'] += intval($participant['done_tasks']);
      $employeeStats[$participantId]['total_hours'] += floatval($participant['hours']);
      $projectMembers[$participantId] = true;
    }

    foreach (array_keys($projectMembers) as $memberId) {
      $employeeStats[$memberId]['total_projects']++;
      if (!in_array($p['status'], ['done', 'cancelled'], true)) {
        $employeeStats[$memberId]['active_projects']++;
      }
      if ($p['status'] === 'done') {
        $employeeStats[$memberId]['done_projects']++;
      }
      if ($p['status'] === 'stuck') {
        $employeeStats[$memberId]['stuck_projects']++;
      }
      if ($p['priority'] === 'urgent') {
        $employeeStats[$memberId]['urgent_projects']++;
      }
    }
  }
  $defaultEmployeeFilter = isset($employeeStats[$empId]) ? (string) $empId : 'all';
  $employeeStats = array_values($employeeStats);
  usort($employeeStats, fn($a, $b) => $b['active_projects'] <=> $a['active_projects'] ?: strcasecmp($a['name'], $b['name']));
  ?>

  <div class="container-fluid">
    <!-- Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:8px;">
      <h4 class="mb-0" style="color:#e4e6eb;"><i class="fas fa-project-diagram mr-2"></i>Projects</h4>
      <div class="d-flex flex-wrap align-items-center" style="gap:8px;">
        <a href="index.php?page=profile&amp;tab=notifications#projectNotificationSettingsForm" class="btn btn-outline-info">
          <i class="fas fa-bell mr-1" aria-hidden="true"></i> Nastavenia upozornení
        </a>
        <?php if ($canManageProjects): ?>
          <button class="btn btn-primary" data-toggle="modal" data-target="#createProjectModal">
            <i class="fas fa-plus"></i> New Project
          </button>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!empty($employeeStats)): ?>
      <div class="card card-outline card-secondary mb-3 project-employee-overview is-collapsed"
        id="projectEmployeeOverview">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
          <h5 class="card-title mb-0">
            <i class="fas fa-users mr-1"></i>Projects by Employee
            <span class="badge badge-secondary ml-2"><?= count($employeeStats) ?></span>
          </h5>
          <button type="button" class="btn btn-xs btn-outline-secondary" id="projectEmployeeOverviewToggle"
            aria-expanded="false">
            <i class="fas fa-chevron-down mr-1"></i><span>Show overview</span>
          </button>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th class="text-center">Active</th>
                  <th class="text-center">Total</th>
                  <th class="text-center">Stuck</th>
                  <th class="text-center">Urgent</th>
                  <th class="text-center">Tasks</th>
                  <th class="text-right">Hours</th>
                  <th style="width:80px;"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($employeeStats as $stat): ?>
                  <tr>
                    <td>
                      <div class="project-user-line">
                        <?= projectAvatarImg($stat['photo'] ?? '', $stat['name'], 'project-avatar-sm') ?>
                        <strong class="project-user-text"><?= htmlspecialchars($stat['name']) ?></strong>
                      </div>
                    </td>
                    <td class="text-center"><?= intval($stat['active_projects']) ?></td>
                    <td class="text-center"><?= intval($stat['total_projects']) ?></td>
                    <td class="text-center"><?= intval($stat['stuck_projects']) ?></td>
                    <td class="text-center"><?= intval($stat['urgent_projects']) ?></td>
                    <td class="text-center"><?= intval($stat['done_tasks']) ?>/<?= intval($stat['total_tasks']) ?></td>
                    <td class="text-right"><?= number_format(floatval($stat['total_hours']), 1) ?>h</td>
                    <td class="text-right">
                      <button type="button" class="btn btn-xs btn-outline-primary employee-filter-btn"
                        data-employee="<?= intval($stat['id']) ?>">
                        Show
                      </button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <!-- Filter bar -->
      <div class="row mb-3">
        <div class="col-12 d-flex flex-wrap align-items-center" style="gap:8px;">

          <div class="project-status-filters" id="statusFilter" role="group" aria-label="Status filters">
            <?php foreach ([
              'all' => ['All', false],
              'in_progress' => ['In Progress', true],
              'stuck' => ['Stuck', true],
              'waiting' => ['Waiting', true],
              'done' => ['Done', false],
            ] as $filter => [$label, $checked]): ?>
              <label class="project-status-filter" data-filter-tone="<?= $filter ?>">
                <input type="checkbox" role="switch" data-project-status-filter="<?= $filter ?>"
                  <?= $checked ? 'checked' : '' ?> aria-label="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>">
                <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
              </label>
            <?php endforeach; ?>
          </div>

          <select id="employeeFilter"
                  class="form-control form-control-sm"
                  style="width:220px;">
            <option value="all" <?= $defaultEmployeeFilter === 'all' ? 'selected' : '' ?>>All employees</option>
            <?php foreach ($employeeStats as $stat): ?>
              <option value="<?= intval($stat['id']) ?>" <?= $defaultEmployeeFilter === (string) intval($stat['id']) ? 'selected' : '' ?>>
                <?= htmlspecialchars($stat['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <input type="text"
                id="projectSearch"
                class="form-control form-control-sm"
                placeholder="Search projects…"
                style="max-width:300px;">

        </div>
      </div>

    <!-- Projects table -->
    <div id="projectsTableWrap">
      <table id="projectsTable" class="table table-bordered table-hover table-sm">
        <thead>
          <tr style="background:#343a40;color:#fff;">
            <th>Project</th>
            <th class="text-center" width="13%">Responsible</th>
            <th class="text-center" width="12%">Team</th>
            <th class="text-center" width="8%">Priority</th>
            <th class="text-center" width="8%">Status</th>
            <th width="15%">Progress</th>
            <th class="text-center" width="7%">Due</th>
            <th class="text-center" width="6%">Hours</th>
            <th class="text-center" width="11%">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($projects)): ?>
            <tr>
              <td colspan="9">
                <div class="alert alert-info mb-0">No projects yet. Click "New Project" to create the first one.
                </div>
              </td>
            </tr>
          <?php endif; ?>
          <?php $projectsPreviousCreatedDay = null; ?>
          <?php foreach ($projects as $p):
            $createdTime = !empty($p['created_at']) ? strtotime($p['created_at']) : false;
            $createdDay = $createdTime !== false ? date('Y-m-d', $createdTime) : 'unknown';
            $createdDayLabel = $createdTime !== false ? date('d.m.Y', $createdTime) : 'Unknown date';
            $total = intval($p['total_tasks']);
            $done = intval($p['done_tasks']);
            $pct = $total > 0 ? round(($done / $total) * 100) : 0;
            switch ($p['status']) {
              case 'done':
                $barCls = 'bg-success';
                break;

              case 'in_progress':
                $barCls = 'bg-primary';
                break;

              case 'stuck':
                $barCls = 'bg-danger';
                break;

              case 'cancelled':
                $barCls = 'bg-dark';
                break;

              default:
                $barCls = 'bg-secondary';
                break;
            }
            $dueStr = $p['due_date'] ? date('d.m.Y', strtotime($p['due_date'])) : null;
            $isOverdue = $p['due_date'] && $p['status'] !== 'done' && strtotime($p['due_date']) < time();
            $participants = $p['_participants'] ?? [];
            $employeeIdsAttr = implode(',', array_map('intval', $p['_filter_employee_ids'] ?? []));
            $peopleSearch = strtolower(trim(($p['assigned_name'] ?? '') . ' ' . ($p['_participant_names'] ?? '')));
            $rowClasses = ['project-row'];
            if ($p['status'] === 'stuck') {
              $rowClasses[] = 'project-row-stuck';
            } elseif ($p['status'] === 'done') {
              $rowClasses[] = 'project-row-done';
            } elseif ($p['priority'] === 'urgent') {
              $rowClasses[] = 'project-row-urgent';
            }
            if ($pct == 100) {
              $rowClasses[] = 'project-row-complete';
            }
            ?>
            <?php if ($createdDay !== $projectsPreviousCreatedDay): ?>
              <?php $projectsPreviousCreatedDay = $createdDay; ?>
              <tr class="project-day-separator-row">
                <td colspan="9">
                  <div class="project-day-separator"><span><?= htmlspecialchars($createdDayLabel) ?></span></div>
                </td>
              </tr>
            <?php endif; ?>
            <tr class="<?= implode(' ', $rowClasses) ?>" data-status="<?= $p['status'] ?>"
              data-employees="<?= htmlspecialchars($employeeIdsAttr, ENT_QUOTES, 'UTF-8') ?>"
              data-title="<?= strtolower(htmlspecialchars($p['title'])) ?>"
              data-people="<?= htmlspecialchars($peopleSearch, ENT_QUOTES, 'UTF-8') ?>"
              data-href="?page=projects&view=<?= $p['id'] ?>">
              <td style="border-left:4px solid <?= htmlspecialchars($p['color']) ?>;">
                <a href="?page=projects&view=<?= $p['id'] ?>" class="d-block" style="color:#e4e6eb;font-weight:600;font-size:14px;text-decoration:none;">
                  <?= htmlspecialchars($p['title']) ?>
                </a>
                <?php if ($p['description']): ?>
                  <div class="text-muted" style="font-size:12px;">
                    <?= htmlspecialchars(mb_strimwidth($p['description'], 0, 90, '…')) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td class="text-center">
                <?php if (intval($p['assigned_to'] ?? 0) > 0 && !empty($p['assigned_name'])): ?>
                  <div class="project-user-line text-muted justify-content-center" style="font-size:12px;">
                    <?= projectAvatarImg($p['assigned_photo'] ?? '', $p['assigned_name'], 'project-avatar-sm') ?>
                    <span class="project-user-text"><?= htmlspecialchars($p['assigned_name']) ?></span>
                  </div>
                <?php else: ?>
                  <div class="project-user-line text-muted justify-content-center" style="font-size:12px;">
                    <span class="project-general-icon" style="width:24px;height:24px;font-size:11px;">
                      <i class="fas fa-layer-group"></i>
                    </span>
                    <span class="project-user-text">General</span>
                  </div>
                <?php endif; ?>
              </td>
              <td class="text-center">
                <?php if (!empty($participants)): ?>
                  <div class="project-avatar-group">
                    <?php foreach (array_slice($participants, 0, 5) as $participant):
                      $pTitle = htmlspecialchars($participant['name'] . ' — ' . intval($participant['done_tasks']) . '/' . intval($participant['total_tasks']) . ' tasks', ENT_QUOTES, 'UTF-8');
                      ?>
                      <?= projectAvatarImg($participant['photo'] ?? '', $participant['name'], 'project-avatar-sm project-avatar-stacked') ?>
                    <?php endforeach; ?>
                    <?php if (count($participants) > 5): ?>
                      <span class="project-avatar-sm project-avatar-stacked project-avatar-more-count"
                        title="+<?= count($participants) - 5 ?> more people">+<?= count($participants) - 5 ?></span>
                    <?php endif; ?>
                  </div>
                <?php else: ?>
                  <span class="project-participant-empty">—</span>
                <?php endif; ?>
              </td>
              <td class="text-center"><?= priorityBadge($p['priority']) ?></td>
              <td class="text-center"><?= projectStatusBadge($p['status']) ?></td>
              <td>
                <div class="d-flex justify-content-between mb-1" style="font-size:11px;">
                  <span class="text-muted"><?= $done ?>/<?= $total ?> tasks</span>
                  <span style="color:#e4e6eb;font-weight:600;"><?= $pct ?>%</span>
                </div>
                <div class="progress" style="height:7px;border-radius:4px;">
                  <div class="progress-bar <?= $barCls ?>" role="progressbar"
                    style="width:<?= $pct ?>%;transition:width 0.6s ease;" data-target="<?= $pct ?>">
                  </div>
                </div>
              </td>
              <td class="text-center" style="font-size:12px;">
                <?php if ($dueStr): ?>
                  <span class="<?= $isOverdue ? 'text-danger font-weight-bold' : 'text-muted' ?>">
                    <?= $isOverdue ? '⚠ ' : '' ?><?= $dueStr ?>
                  </span>
                <?php else: ?>
                  <span class="text-muted">—</span>
                <?php endif; ?>
              </td>
              <td class="text-center text-muted" style="font-size:12px;">
                <?= number_format(floatval($p['total_hours']), 1) ?>h
              </td>
              <td class="text-nowrap text-center">
                <a href="?page=projects&view=<?= $p['id'] ?>" class="btn btn-xs btn-primary" title="Open">
                  <i class="fas fa-folder-open"></i>
                </a>
                <?php if ($canManageProjects): ?>
                  <button class="btn btn-xs btn-warning" title="Edit" onclick="openEditProject(<?= $p['id'] ?>, <?= htmlspecialchars(json_encode([
                      'title' => $p['title'],
                      'description' => $p['description'],
                      'status' => $p['status'],
                      'priority' => $p['priority'],
                      'assigned_to' => $p['assigned_to'],
                      'start_date' => $p['start_date'],
                      'due_date' => $p['due_date'],
                      'notes' => $p['notes'],
                      'color' => $p['color'],
                    ]), ENT_QUOTES) ?>)">
                    <i class="fas fa-pencil-alt"></i>
                  </button>
                  <button class="btn btn-xs btn-danger" title="Delete"
                    onclick="confirmDelete(<?= $p['id'] ?>, '<?= addslashes($p['title']) ?>')">
                    <i class="fas fa-trash"></i>
                  </button>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div><!-- /projectsTableWrap -->
  </div>

  <!-- ===== Create Project Modal ===== -->
  <?php if ($canManageProjects): ?>
    <div class="modal fade" id="createProjectModal" tabindex="-1">
      <div class="modal-dialog modal-lg">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="create_project">
            <div class="modal-header bg-primary">
              <h5 class="modal-title text-white"><i class="fas fa-plus mr-1"></i> New Project</h5>
              <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              <div class="form-group">
                <label>Project Title *</label>
                <input type="text" name="title" class="form-control" required placeholder="e.g. KTM Plastics 2025">
              </div>
              <div class="form-group">
                <label>Responsible Employee</label>
                <select name="assigned_to" class="form-control">
                  <option value="">General project</option>
                  <?php foreach ($employees as $e): ?>
                    <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group"><label>Description</label><textarea name="description" class="form-control" rows="2"></textarea>
              </div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label>Status</label>
                  <input type="text" class="form-control form-control-sm" value="Waiting" readonly>
                </div>
                <div class="form-group col-md-4">
                  <label>Priority</label>
                  <select name="priority" class="form-control form-control-sm">
                    <option value="low">Low</option>
                    <option value="medium" selected>Medium</option>
                    <option value="high">High</option>
                    <option value="urgent">Urgent</option>
                  </select>
                </div>
                <div class="form-group col-md-4">
                  <label>Color</label>
                  <input type="color" name="color" class="form-control form-control-sm" value="#3a7bd5"
                    style="height:38px;">
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-6">
                  <label>Start Date</label>
                  <input type="date" name="start_date" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-6">
                  <label>Due Date</label>
                  <input type="date" name="due_date" class="form-control form-control-sm">
                </div>
              </div>
              <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control form-control-sm" rows="3"></textarea>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-primary">Create Project</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Edit Project Modal -->
    <div class="modal fade" id="editProjectModal" tabindex="-1">
      <div class="modal-dialog modal-lg">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="edit_project">
            <input type="hidden" name="project_id" id="editProjectId">
            <div class="modal-header bg-warning">
              <h5 class="modal-title"><i class="fas fa-pencil-alt mr-1"></i> Edit Project</h5>
              <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              <div class="form-group">
                <label>Project Title *</label>
                <input type="text" name="title" id="editTitle" class="form-control" required>
              </div>
              <div class="form-group">
                <label>Responsible Employee</label>
                <select name="assigned_to" id="editAssignedTo" class="form-control">
                  <option value="">General project</option>
                  <?php foreach ($employees as $e): ?>
                    <option value="<?= $e['id'] ?>"><?= htmlspecialchars($e['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group"><label>Description</label><textarea name="description" id="editDesc" class="form-control" rows="2"></textarea>
              </div>
              <div class="form-row">
                <div class="form-group col-md-4">
                  <label>Status</label>
                  <select name="status" id="editStatus" class="form-control form-control-sm">
                    <option value="waiting">Waiting</option>
                    <option value="in_progress">In Progress</option>
                    <option value="stuck">Stuck</option>
                    <option value="done">Done</option>
                    <option value="cancelled">Cancelled</option>
                  </select>
                </div>
                <div class="form-group col-md-4">
                  <label>Priority</label>
                  <select name="priority" id="editPriority" class="form-control form-control-sm">
                    <option value="low">Low</option>
                    <option value="medium">Medium</option>
                    <option value="high">High</option>
                    <option value="urgent">Urgent</option>
                  </select>
                </div>
                <div class="form-group col-md-4">
                  <label>Color</label>
                  <input type="color" name="color" id="editColor" class="form-control form-control-sm"
                    style="height:38px;">
                </div>
              </div>
              <div class="form-row">
                <div class="form-group col-md-6">
                  <label>Start Date</label>
                  <input type="date" name="start_date" id="editStart" class="form-control form-control-sm">
                </div>
                <div class="form-group col-md-6">
                  <label>Due Date</label>
                  <input type="date" name="due_date" id="editDue" class="form-control form-control-sm">
                </div>
              </div>
              <div class="form-group"><label>Notes</label><textarea name="notes" id="editNotes" class="form-control form-control-sm" rows="3"></textarea>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-warning">Save Changes</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Delete confirmation modal -->
    <div class="modal fade" id="deleteProjectModal" tabindex="-1">
      <div class="modal-dialog modal-sm">
        <div class="modal-content">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($projectWorkflowCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="delete_project">
            <input type="hidden" name="project_id" id="deleteProjectId">
            <div class="modal-header bg-danger">
              <h5 class="modal-title text-white">Delete Project</h5>
              <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
              Are you sure you want to delete <strong id="deleteProjectName"></strong>?
              All tasks and time logs will be deleted.
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Cancel</button>
              <button type="submit" class="btn btn-danger btn-sm">Delete</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <script>
    var projectFiltersStorageKey = 'darkscrub.projects.filters:' + window.location.pathname + ':<?= $empId ?>';

    function restoreProjectFilters() {
      try {
        var savedFilters = JSON.parse(window.localStorage.getItem(projectFiltersStorageKey));
        if (!savedFilters || typeof savedFilters !== 'object') {
          return;
        }

        var $employeeOption = $('#employeeFilter option').filter(function () {
          return this.value === savedFilters.employee;
        });
        if ($employeeOption.length) {
          $('#employeeFilter').val(savedFilters.employee);
        }

      } catch (e) {
        // Keep the defaults if storage is unavailable or contains invalid JSON.
      }
    }

    // ── Filter buttons ──────────────────────────────────────────
    $('#statusFilter [data-project-status-filter]').on('change', function () {
      var filter = $(this).data('project-status-filter');
      if (filter !== 'all') {
        $('#statusFilter [data-project-status-filter="all"]').prop('checked', false);
      }
      filterProjects();
    });

    // klik na celý riadok otvorí detail projektu
    $(document).on('click', '.project-row', function (e) {
      // ak klikol na tlačidlo, link alebo ikonku → ignoruj
      if ($(e.target).closest('button, a, .btn').length) {
        return;
      }

      var href = $(this).data('href');
      if (href) {
        window.location.href = href;
      }
    });

    $('#projectSearch').on('input', filterProjects);
    $('#employeeFilter').on('change', filterProjects);

    $('.employee-filter-btn').on('click', function () {
      $('#employeeFilter').val(String($(this).data('employee')));
      filterProjects();
    });

    $('#projectEmployeeOverviewToggle').on('click', function () {
      var $card = $('#projectEmployeeOverview');
      var shouldOpen = $card.hasClass('is-collapsed');
      $card.toggleClass('is-collapsed', !shouldOpen);
      $(this).attr('aria-expanded', shouldOpen ? 'true' : 'false');
      $(this).find('span').text(shouldOpen ? 'Hide overview' : 'Show overview');
      $(this).find('i')
        .toggleClass('fa-chevron-down', !shouldOpen)
        .toggleClass('fa-chevron-up', shouldOpen);
    });

    function filterProjects() {
      var showAll = $('#statusFilter [data-project-status-filter="all"]').prop('checked');
      var selectedStatuses = $('#statusFilter [data-project-status-filter]:checked').not('[data-project-status-filter="all"]').map(function () {
        return $(this).data('project-status-filter');
      }).get();
      var employee = $('#employeeFilter').val() || 'all';
      var search = $('#projectSearch').val().toLowerCase();
      $('.project-row').each(function () {
        var statusMatch = showAll || selectedStatuses.indexOf($(this).data('status')) !== -1;
        var employees = String($(this).data('employees') || '');
        var employeeMatch = employee === 'all' || employees.split(',').indexOf(employee) !== -1;
        var title = String($(this).data('title') || '');
        var people = String($(this).data('people') || '');
        var searchMatch = !search || title.indexOf(search) !== -1 || people.indexOf(search) !== -1;
        $(this).toggle(statusMatch && employeeMatch && searchMatch);
      });
      $('#projectsTable .project-day-separator-row').each(function () {
        var hasVisibleProjects = $(this)
          .nextUntil('.project-day-separator-row', '.project-row')
          .filter(':visible').length > 0;
        $(this).toggle(hasVisibleProjects);
      });

      try {
        window.localStorage.setItem(projectFiltersStorageKey, JSON.stringify({
          employee: employee
        }));
      } catch (e) {
        // Filtering still works when browser storage is unavailable.
      }
    }

    // ── Edit modal ──────────────────────────────────────────────
    function openEditProject(id, data) {
      if (data) {
        $('#editProjectId').val(id);
        $('#editTitle').val(data.title || '');
        $('#editDesc').val(data.description || '');
        $('#editStatus').val(data.status || 'waiting');
        $('#editPriority').val(data.priority || 'medium');
        $('#editAssignedTo').val(data.assigned_to || '');
        $('#editStart').val(data.start_date ? data.start_date.substring(0, 10) : '');
        $('#editDue').val(data.due_date ? data.due_date.substring(0, 10) : '');
        $('#editNotes').val(data.notes || '');
        $('#editColor').val(data.color || '#3a7bd5');
      } else {
        // called from detail page without data - just set id
        $('#editProjectId').val(id);
      }
      $('#editProjectModal').modal('show');
    }

    // ── Delete modal ────────────────────────────────────────────
    function confirmDelete(id, name) {
      $('#deleteProjectId').val(id);
      $('#deleteProjectName').text(name);
      $('#deleteProjectModal').modal('show');
    }

    // ── Animate progress bars on load ──────────────────────────
    function projectCloseModal($modal) {
      if (!$modal || !$modal.length) {
        return;
      }

      try {
        if ($.fn.modal) {
          $modal.modal('hide');
          setTimeout(function () {
            if ($modal.hasClass('show') || $modal.is(':visible')) {
              $modal.removeClass('show').hide().attr('aria-hidden', 'true').removeAttr('aria-modal');
              $('.modal-backdrop').remove();
              $('body').removeClass('modal-open').css('padding-right', '');
            }
          }, 350);
          return;
        }
      } catch (e) {
      }

      $modal.removeClass('show').hide().attr('aria-hidden', 'true').removeAttr('aria-modal');
      $('.modal-backdrop').remove();
      $('body').removeClass('modal-open').css('padding-right', '');
    }

    $(document).on('click', '.modal [data-dismiss="modal"], .modal [data-bs-dismiss="modal"]', function (e) {
      e.preventDefault();
      projectCloseModal($(this).closest('.modal'));
    });

    $(document).ready(function () {
      restoreProjectFilters();
      filterProjects();

      // Small delay so CSS transition is visible
      setTimeout(function () {
        $('.progress-bar[data-target]').each(function () {
          var target = $(this).data('target');
          $(this).css('width', target + '%');
        });
      }, 100);
    });
  </script>
