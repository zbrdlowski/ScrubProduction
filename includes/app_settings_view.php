<?php
declare(strict_types=1);
require_once __DIR__ . '/app_settings_store.php';

function appRenderSettings(AppSettingsStore $store, string $section, string $csrf, ?array $flash = null): void
{
    $labels = ['general' => 'General', 'fedex' => 'FedEx', 'base' => 'Base.com', 'sftp' => 'SFTP', 'smtp' => 'SMTP', 'cron' => 'Cron Run History'];
    $icons = ['general' => 'sliders-h', 'fedex' => 'shipping-fast', 'base' => 'plug', 'sftp' => 'server', 'smtp' => 'envelope', 'cron' => 'history'];
    $canTestConnection = appSettingsCanTestConnection($section);
    $testEnabled = $canTestConnection && $store->integrationEnabled($section);
    $isTransport = $section === 'sftp' || $section === 'smtp';
    $externalAccessAllowed = $isTransport ? $store->transportTestsAllowed() : $store->networkAllowed();
    if ($section !== 'cron') {
        $fields = appSettingsDefinitions()[$section];
        $values = $store->values($section);
        $row = $store->row($section);
        $history = $store->history();
    }
    $e = static function ($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); };
    ?>
    <link rel="stylesheet" href="assets/css/app-settings.css">
    <section class="app-settings" aria-label="Application Settings">
      <header class="as-heading">
        <h2><i class="fas fa-sliders-h" aria-hidden="true"></i> Application Settings</h2>
        <div class="as-state"><span class="badge <?= $store->environment() === 'production' ? 'badge-warning' : 'badge-info' ?>"><?= $e(ucfirst($store->environment())) ?></span><span class="as-network"><i class="fas fa-<?= $externalAccessAllowed ? 'globe' : 'lock' ?>" aria-hidden="true"></i> <?= $isTransport ? 'Connection tests' : 'External API' ?>: <?= $externalAccessAllowed ? 'allowed' : 'blocked' ?></span></div>
      </header>
      <nav class="as-tabs" aria-label="Settings sections">
        <?php foreach ($labels as $key => $label): ?>
        <a href="index.php?page=app_settings&amp;section=<?= $e($key) ?>" class="<?= $key === $section ? 'active' : '' ?>" <?= $key === $section ? 'aria-current="page"' : '' ?>><i class="fas fa-<?= $icons[$key] ?>" aria-hidden="true"></i> <?= $e($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($section === 'cron'): ?>
        <?php require_once __DIR__ . '/cron_run_history_view.php'; ?>
        <?php appRenderCronHistory($store->environment()); ?>
      <?php else: ?>
      <?php if ($flash): ?>
      <div role="status" class="alert alert-<?= $flash['type'] === 'success' ? 'success' : 'danger' ?>">
        <?= $e($flash['message']) ?>
        <?php $uploadUrl = $flash['upload_url'] ?? ''; ?>
        <?php if ($section === 'sftp' && is_string($uploadUrl) && appSettingsIsPublicHttpsUrl($uploadUrl)): ?>
        <div><a href="<?= $e($uploadUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $e($uploadUrl) ?></a></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="as-section-heading">
        <h3><?= $e($labels[$section]) ?></h3>
        <span class="as-meta">Source: <?= $row !== null ? 'Database' : ($section === 'fedex' && $store->legacyAllowed() ? 'Server environment' : 'Defaults') ?></span>
      </div>
      <form method="post" action="scripts/admin/app_settings.php" autocomplete="off" class="as-form" id="as-settings-form">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="section" value="<?= $e($section) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="version" value="<?= (int) ($row['version'] ?? 0) ?>">
        <div class="as-fields">
        <?php foreach ($fields as $key => $field): $id = 'as-' . $key; ?>
          <div class="as-field <?= $field['type'] === 'bool' ? 'as-toggle' : '' ?>">
          <?php if ($field['type'] === 'bool'): ?>
            <input type="hidden" name="values[<?= $e($key) ?>]" value="0">
            <div class="custom-control custom-switch">
              <input class="custom-control-input" type="checkbox" id="<?= $id ?>" name="values[<?= $e($key) ?>]" value="1" <?= $values[$key] === '1' ? 'checked' : '' ?>>
              <label class="custom-control-label" for="<?= $id ?>"><?= $e($field['label']) ?></label>
            </div>
          <?php else: ?>
            <label for="<?= $id ?>"><?= $e($field['label']) ?></label>
            <?php if (in_array($field['type'], ['enum', 'timezone'], true)):
              $options = $field['type'] === 'timezone' ? array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()) : $field['options']; ?>
              <select id="<?= $id ?>" class="form-control" name="values[<?= $e($key) ?>]">
                <?php foreach ($options as $option => $label): ?><option value="<?= $e($option) ?>" <?= (string) $option === $values[$key] ? 'selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
              </select>
            <?php elseif ($field['type'] === 'secret'): ?>
              <input id="<?= $id ?>" class="form-control" type="password" name="values[<?= $e($key) ?>]" value="" maxlength="4096" autocomplete="new-password" spellcheck="false" placeholder="<?= $values[$key] !== '' ? 'Stored' : 'Not configured' ?>" title="Leave blank to keep the stored credential">
              <label class="as-clear"><input type="checkbox" name="clear[]" value="<?= $e($key) ?>"> Remove stored <?= $e(strtolower($field['label'])) ?></label>
            <?php else: ?>
              <?php $inputType = ['int' => 'number', 'email' => 'email', 'https_url' => 'url'][$field['type']] ?? 'text'; ?>
              <input id="<?= $id ?>" class="form-control" type="<?= $inputType ?>" name="values[<?= $e($key) ?>]" value="<?= $e($values[$key]) ?>"
                <?= ($field['required'] ?? true) ? 'required' : '' ?>
                <?= $field['type'] === 'int' ? 'min="' . $field['min'] . '" max="' . $field['max'] . '" step="1"' : 'maxlength="' . ($field['max'] ?? 80) . '"' ?>
                <?= isset($field['help']) ? 'aria-describedby="' . $id . '-help"' : '' ?>>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (isset($field['help'])): ?><small class="form-text text-muted" id="<?= $id ?>-help"><?= $e($field['help']) ?></small><?php endif; ?>
          </div>
        <?php endforeach; ?>
        </div>
      </form>
      <?php if ($canTestConnection): ?>
      <form method="post" action="scripts/admin/app_settings.php" id="as-test-form">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="section" value="<?= $e($section) ?>"><input type="hidden" name="action" value="test">
        <?php if ($section === 'smtp'): ?>
        <div class="as-fields mt-3">
          <div class="as-field">
            <label for="as-test-recipient">Test email recipient</label>
            <input id="as-test-recipient" class="form-control" type="email" name="test_recipient" maxlength="254"
              autocomplete="off" required <?= $testEnabled ? '' : 'disabled' ?>>
          </div>
        </div>
        <?php endif; ?>
      </form>
      <?php endif; ?>
      <?php if ($section === 'sftp'): ?>
      <form method="post" action="scripts/admin/app_settings.php" id="as-upload-form">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="section" value="sftp"><input type="hidden" name="action" value="test_upload">
      </form>
      <?php endif; ?>
      <div class="as-actions">
        <button type="submit" form="as-settings-form" class="btn btn-info"><i class="fas fa-save" aria-hidden="true"></i> Save settings</button>
        <button type="reset" form="as-settings-form" class="btn btn-outline-secondary as-icon-button" aria-label="Reset" title="Discard unsaved changes"><i class="fas fa-undo" aria-hidden="true"></i></button>
        <?php if ($canTestConnection): ?>
        <?php
        $testHint = $testEnabled ? 'Test saved settings' : 'Save connection settings and enable external access to test.';
        ?>
        <span title="<?= $testHint ?>"><button type="submit" form="as-test-form" class="btn btn-outline-info" <?= $testEnabled ? '' : 'disabled' ?>><i class="fas fa-plug" aria-hidden="true"></i> Test connection</button></span>
        <?php endif; ?>
        <?php if ($section === 'sftp'): ?>
        <?php
        $uploadEnabled = $testEnabled && $values['SFTP_REMOTE_DIRECTORY'] !== '' && appSettingsIsPublicHttpsUrl($values['SFTP_PUBLIC_BASE_URL']);
        $uploadHint = $uploadEnabled ? 'Upload one public test file' : 'Enable connection tests and save the remote directory and public base URL.';
        ?>
        <span title="<?= $uploadHint ?>"><button type="submit" form="as-upload-form" class="btn btn-outline-info" <?= $uploadEnabled ? '' : 'disabled' ?>><i class="fas fa-upload" aria-hidden="true"></i> Test upload</button></span>
        <?php endif; ?>
      </div>
      <section class="as-audit" aria-label="Settings history">
        <h3>Recent changes</h3>
        <?php if (!$history): ?><p class="as-meta">No changes recorded.</p><?php else: ?>
        <div class="as-table-scroll"><table class="table table-sm"><thead><tr><th>Date</th><th>Section</th><th>Action</th><th>User ID</th><th>Fields</th></tr></thead><tbody>
        <?php foreach ($history as $entry): ?>
          <tr><td><?= $e($entry['created_at']) ?></td><td><?= $e($labels[$entry['section']] ?? $entry['section']) ?></td><td><?= $e($entry['action']) ?></td><td><?= $e($entry['actor_employee_id'] ?? '-') ?></td><td><?= $e(implode(', ', array_map(static function (string $key) use ($entry): string { return appSettingsDefinitions()[$entry['section']][$key]['label'] ?? $key; }, json_decode($entry['changed_keys'], true) ?: []))) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
      </section>
      <?php endif; ?>
    </section>
    <?php
}
