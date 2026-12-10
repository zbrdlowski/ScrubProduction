<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../scripts/social_calendar/service.php';
if ((int) ($_SESSION['user_id'] ?? 0) <= 0 || !auth_can('social_calendar.manage')) {
    http_response_code(403);
    echo '<div class="alert alert-danger">You do not have permission to access this calendar.</div>';
    return;
}
header('Cache-Control: private, no-store');
if (empty($_SESSION['social_calendar_csrf'])) $_SESSION['social_calendar_csrf'] = bin2hex(random_bytes(32));
$scOptions = sc_options();
$scToday = (new DateTimeImmutable('now', new DateTimeZone('Europe/Bratislava')))->format('Y-m-d');
$scCssVersion = substr(hash_file('sha256', __DIR__ . '/../assets/css/social-calendar.css'), 0, 12);
$scJsVersion = substr(hash_file('sha256', __DIR__ . '/../scripts/social_calendar/calendar.js'), 0, 12);
?>
<link rel="stylesheet" href="assets/css/social-calendar.css?v=<?= $scCssVersion ?>">
<section id="sc-app" class="sc-app" lang="en" aria-labelledby="sc-title">
  <div class="sc-heading">
    <div>
      <div class="sc-eyebrow"><i class="fas fa-users" aria-hidden="true"></i> Shared workspace</div>
      <h1 id="sc-title">Social Media Calendar</h1>
      <p class="sc-muted">Plan your content. Track every post from idea to publication.</p>
    </div>
    <button type="button" class="btn sc-primary" id="sc-new"><i class="fas fa-plus mr-1" aria-hidden="true"></i> New post</button>
  </div>
  <div class="sc-overview" aria-label="Monthly overview">
    <div><span class="sc-muted">Posts this month</span><strong id="sc-total">—</strong></div>
    <div><span class="sc-muted">In production</span><strong id="sc-production">—</strong></div>
    <div><span class="sc-muted">Scheduled</span><strong id="sc-scheduled">—</strong></div>
    <div><span class="sc-muted">Published</span><strong id="sc-published">—</strong></div>
  </div>
  <div id="sc-message" class="sc-message" role="status" hidden></div>
  <div class="sc-workspace">
  <div class="sc-panel">
    <div class="sc-toolbar">
      <div class="sc-month-nav">
        <button type="button" class="btn sc-subtle" id="sc-prev" aria-label="Previous month"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
        <h2 id="sc-month" aria-live="polite"></h2>
        <button type="button" class="btn sc-subtle" id="sc-next" aria-label="Next month"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
        <button type="button" class="btn sc-subtle" id="sc-today">Today</button>
      </div>
      <div class="sc-filters">
        <label for="sc-platform-filter">Platform
          <select id="sc-platform-filter" class="form-control"><option value="">All platforms</option>
            <?php foreach ($scOptions['platforms'] as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?>
          </select>
        </label>
        <label for="sc-status-filter">Status
          <select id="sc-status-filter" class="form-control"><option value="">All statuses</option>
            <?php foreach ($scOptions['statuses'] as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?>
          </select>
        </label>
        <button type="button" class="btn sc-subtle" id="sc-refresh" aria-label="Refresh calendar"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>
      </div>
    </div>
    <div class="sc-legend" aria-label="Post statuses">
      <?php foreach ($scOptions['statuses'] as $value => $label): ?><span class="sc-status-<?= $value ?>"><i class="sc-dot" aria-hidden="true"></i><?= $label ?></span><?php endforeach; ?>
    </div>
    <p class="sc-scroll-hint">Scroll horizontally to see the full week.</p>
    <div class="sc-calendar-scroll" tabindex="0" role="region" aria-label="Monthly calendar">
      <table class="sc-calendar" aria-labelledby="sc-month" aria-busy="true">
        <thead><tr><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $day): ?><th scope="col"><?= $day ?></th><?php endforeach; ?></tr></thead>
        <tbody id="sc-days"></tbody>
      </table>
    </div>
    <div class="sc-calendar-footer"><span id="sc-count" aria-live="polite">Loading posts…</span><span>Click a day to add a post · All times: Europe/Bratislava</span></div>
  </div>
  <aside class="sc-task-panel" aria-labelledby="sc-task-title">
    <h2 id="sc-task-title">Tasks &amp; ideas <span id="sc-task-count"></span></h2>
    <button type="button" class="btn sc-primary" id="sc-new-task">+ New task</button>
    <p class="sc-muted sc-task-hint">Drag tasks onto a day. Move posts between days, or drop them here to return to ideas.</p>
    <div id="sc-tasks" aria-live="polite"></div>
  </aside>
  </div>
  <p class="sc-footnote"><i class="fas fa-info-circle" aria-hidden="true"></i> This calendar tracks your publishing plan. Schedule and publish posts in the social platform, then update their status here.</p>

  <dialog id="sc-dialog" class="sc-dialog" aria-labelledby="sc-dialog-title">
    <form id="sc-form">
      <div class="sc-dialog-header"><div><div class="sc-eyebrow">Content planner</div><h2 id="sc-dialog-title">New post</h2></div><button type="button" class="btn sc-subtle" id="sc-close" aria-label="Close post form">×</button></div>
      <div class="sc-dialog-body">
        <div id="sc-form-error" class="sc-form-error" role="alert" hidden></div>
        <label for="sc-title-input">Post title <span aria-hidden="true">*</span></label>
        <input id="sc-title-input" class="form-control" name="title" required maxlength="180" placeholder="e.g. Behind the scenes — winter collection">
        <div class="sc-form-grid">
          <div id="sc-date-field"><label for="sc-date">Publication date *</label><input id="sc-date" type="date" class="form-control" name="publish_date" required min="1000-01-01" max="9999-12-31"></div>
          <div id="sc-time-field"><label for="sc-time">Time <span class="sc-muted">(optional)</span></label><input id="sc-time" type="time" class="form-control" name="publish_time"><small class="sc-muted">Europe/Bratislava</small></div>
          <div><label for="sc-platform">Platform *</label><select id="sc-platform" class="form-control" name="platform" required><?php foreach ($scOptions['platforms'] as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select></div>
          <div><label for="sc-type">Content format *</label><select id="sc-type" class="form-control" name="content_type" required><?php foreach ($scOptions['content_types'] as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select></div>
        </div>
        <label for="sc-status">Status *</label><select id="sc-status" class="form-control" name="status" required><?php foreach ($scOptions['statuses'] as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?></select>
        <p id="sc-status-help" class="sc-muted sc-field-help"></p>
        <label for="sc-caption">Caption</label><textarea id="sc-caption" class="form-control" name="caption" rows="3" maxlength="10000" placeholder="Post copy, hashtags and mentions…"></textarea>
        <div class="sc-form-grid">
          <div><label for="sc-asset">Media / asset link</label><input id="sc-asset" type="url" class="form-control" name="asset_url" maxlength="2000" placeholder="https://…"></div>
          <div><label for="sc-link">Published post link</label><input id="sc-link" type="url" class="form-control" name="published_url" maxlength="2000" placeholder="https://…"></div>
        </div>
        <label for="sc-thumbnail">Thumbnail URL <span class="sc-muted">(optional)</span></label>
        <input id="sc-thumbnail" type="url" class="form-control" name="thumbnail_url" maxlength="2000" placeholder="https://…/cover.jpg" aria-describedby="sc-thumbnail-help">
        <p id="sc-thumbnail-help" class="sc-muted sc-field-help">Use a direct image URL for the reel cover. The thumbnail opens your published post in a new tab. A direct image in Media / asset link is also supported.</p>
        <label for="sc-notes">Internal notes</label><textarea id="sc-notes" class="form-control" name="notes" rows="2" maxlength="10000" placeholder="Brief, next steps or feedback for your team…"></textarea>
        <p id="sc-meta" class="sc-muted sc-field-help"></p>
        <div id="sc-delete-confirm" class="sc-delete-confirm" hidden><p>Delete this post? This cannot be undone.</p><button type="button" class="btn btn-danger" id="sc-delete-yes">Delete post</button> <button type="button" class="btn sc-subtle" id="sc-delete-no">Keep post</button></div>
      </div>
      <div class="sc-dialog-footer"><button type="button" class="btn btn-outline-danger" id="sc-delete" hidden>Delete</button><button type="button" class="btn sc-subtle" id="sc-return-task" hidden>Move to ideas</button><div class="sc-dialog-actions"><button type="button" class="btn sc-subtle" id="sc-cancel">Cancel</button><button type="submit" class="btn sc-primary" id="sc-save">Save post</button></div></div>
    </form>
  </dialog>
</section>
<script type="application/json" id="sc-config"><?= json_encode($scOptions + ['csrf' => $_SESSION['social_calendar_csrf'], 'today' => $scToday], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="scripts/social_calendar/calendar.js?v=<?= $scJsVersion ?>" defer></script>
