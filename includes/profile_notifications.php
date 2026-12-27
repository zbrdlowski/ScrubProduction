<?php
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    return;
}

require_once __DIR__ . '/employee_language.php';
require_once __DIR__ . '/order_display_preferences.php';

$settingsUserId = (int) $_SESSION['user_id'];
$settingsLanguage = $profileLanguage ?? employeeLanguageForUser($conn, $settingsUserId);
$settingsCopy = $settingsLanguage === 'ENG' ? [
    'language' => 'Language',
    'chat_title' => 'Message notifications',
    'chat_mode' => 'Notification display',
    'chat_persistent' => 'Persistent – until dismissed or the message is read',
    'chat_badge_help' => 'The message icon always shows the number of unread conversations.',
    'chat_sound' => 'Play a sound for new messages',
    'chat_help' => 'Dismissing a notification also dismisses it in other windows of this browser. Open the chat to mark the message as read.',
    'chat_save' => 'Save notification settings',
    'chat_saved' => 'Message notification settings saved.',
    'project_title' => 'Project owner notifications',
    'project_mode' => 'Project notification display',
    'project_persistent' => 'Persistent – until dismissed or handled',
    'project_badge_help' => 'Applies to completed tasks and tasks awaiting approval in projects you own.',
    'project_help' => 'Use the top bar to review notifications and approve or return tasks. Notifications for your assigned subtasks stay visible until dismissed.',
    'project_save' => 'Save project settings',
    'project_saved' => 'Project notification settings saved.',
    'brief' => 'Brief – hide after 10 seconds',
    'badge' => 'Badge only',
    'order_title' => 'Order display',
    'order_header' => 'Header when opening order details',
    'collapsed' => 'Collapsed',
    'expanded' => 'Expanded',
    'order_save' => 'Save order display settings',
    'order_saved' => 'Order display settings saved.',
    'saving' => 'Saving…',
    'unavailable' => 'Could not load the settings. Reload the page to try again.',
    'save_error' => 'Could not save the settings. Try again.',
] : [
    'language' => 'Jazyk',
    'chat_title' => 'Upozornenia na správy',
    'chat_mode' => 'Zobrazovanie upozornení',
    'chat_persistent' => 'Trvalé – do zatvorenia alebo prečítania správy',
    'chat_badge_help' => 'Ikonka správy vždy zobrazuje počet neprečítaných konverzácií.',
    'chat_sound' => 'Zvuk pri novej správe',
    'chat_help' => 'Zatvorenie upozornenia sa prejaví aj v ostatných oknách tohto prehliadača. Správu označíte za prečítanú otvorením chatu.',
    'chat_save' => 'Uložiť nastavenia upozornení',
    'chat_saved' => 'Nastavenia upozornení na správy boli uložené.',
    'project_title' => 'Upozornenia pre vlastníkov projektov',
    'project_mode' => 'Zobrazovanie projektových upozornení',
    'project_persistent' => 'Trvalé – do zatvorenia alebo vybavenia upozornenia',
    'project_badge_help' => 'Platí pre dokončené úlohy a úlohy čakajúce na schválenie v projektoch, za ktoré zodpovedáte.',
    'project_help' => 'V hornej lište môžete zobraziť upozornenia a schváliť alebo vrátiť úlohy. Upozornenia na vaše pridelené podúlohy zostávajú zobrazené až do zatvorenia.',
    'project_save' => 'Uložiť nastavenia projektov',
    'project_saved' => 'Nastavenia projektových upozornení boli uložené.',
    'brief' => 'Krátke – skryť po 10 sekundách',
    'badge' => 'Iba ikonka',
    'order_title' => 'Zobrazenie objednávok',
    'order_header' => 'Hlavička pri otvorení detailu objednávky',
    'collapsed' => 'Zbalená',
    'expanded' => 'Rozbalená',
    'order_save' => 'Uložiť nastavenie objednávok',
    'order_saved' => 'Nastavenie objednávok bolo uložené.',
    'saving' => 'Ukladám…',
    'unavailable' => 'Nastavenia sa nepodarilo načítať. Obnovte stránku.',
    'save_error' => 'Nastavenia sa nepodarilo uložiť. Skúste to znova.',
];
$settingsText = static fn(string $key): string => htmlspecialchars($settingsCopy[$key], ENT_QUOTES, 'UTF-8');
$orderHeaderExpanded = orderHeaderExpandedByDefault($conn, $settingsUserId);
$_SESSION['order_display_csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['profile_language_csrf'] ??= bin2hex(random_bytes(32));
?>
<style>
.profile-language-settings {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 8px;
    margin-bottom: 14px;
}

.profile-language-field {
    margin-left: auto;
}

.profile-language-title {
    margin-bottom: 4px;
    font-weight: 600;
}

.profile-language-options {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 4px;
}

.profile-language-options label {
    margin: 0;
}

.profile-language-options input:checked + label {
    background: rgba(23, 162, 184, .24);
    color: #fff;
}

.profile-language-options input:focus-visible + label {
    outline: 2px solid #80d5e5;
    outline-offset: 2px;
}

.profile-language-options input:disabled + label {
    opacity: .65;
    cursor: default;
}

.profile-settings-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr));
    gap: 14px;
}

.profile-settings-card {
    display: flex;
    flex-direction: column;
    min-width: 0;
    padding: 16px;
    background: rgba(0, 0, 0, .14);
    border: 1px solid rgba(255, 255, 255, .14);
    border-radius: 12px;
}

.profile-settings-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 16px;
    font-size: 1rem;
    font-weight: 600;
}

.profile-settings-icon {
    display: grid;
    place-items: center;
    flex: 0 0 34px;
    height: 34px;
    border-radius: 9px;
    color: #83d9ea;
    background: rgba(23, 162, 184, .17);
}

.profile-settings-actions {
    margin-top: auto;
}

.profile-settings-actions [role="status"]:empty {
    display: none;
}
</style>

<form class="profile-language-settings" id="profileLanguageSettingsForm" method="post" action="scripts/save_profile_language.php"
    lang="<?= EMPLOYEE_LANGUAGES[$settingsLanguage] ?>" data-saving="<?= $settingsText('saving') ?>" data-save-error="<?= $settingsText('save_error') ?>">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['profile_language_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <div class="small" role="status" aria-live="polite"></div>
    <div class="profile-language-field">
        <div class="profile-language-title" id="profileLanguageHeading"><?= $settingsText('language') ?></div>
        <div class="profile-language-options" role="radiogroup" aria-labelledby="profileLanguageHeading">
            <?php foreach (EMPLOYEE_LANGUAGES as $language => $htmlLanguage): ?>
                <input type="radio" class="sr-only" name="lang" id="profile_lang_<?= $language ?>" value="<?= $language ?>"
                    <?= $settingsLanguage === $language ? 'checked' : '' ?>>
                <label class="btn btn-sm btn-outline-info" for="profile_lang_<?= $language ?>" lang="<?= $htmlLanguage ?>"><?= $language ?></label>
            <?php endforeach; ?>
        </div>
    </div>
</form>

<div class="profile-settings-grid" lang="<?= EMPLOYEE_LANGUAGES[$settingsLanguage] ?>">
    <form class="profile-settings-card" id="chatNotificationSettingsForm" aria-labelledby="chatNotificationHeading"
        data-unavailable="<?= $settingsText('unavailable') ?>" data-saving="<?= $settingsText('saving') ?>"
        data-saved="<?= $settingsText('chat_saved') ?>" data-save-error="<?= $settingsText('save_error') ?>">
        <h5 id="chatNotificationHeading" class="profile-settings-heading">
            <span class="profile-settings-icon"><i class="fas fa-comment-dots" aria-hidden="true"></i></span>
            <?= $settingsText('chat_title') ?>
        </h5>
        <div class="form-group">
            <label for="chatNotificationMode"><?= $settingsText('chat_mode') ?></label>
            <select id="chatNotificationMode" name="toast_mode" class="form-control">
                <option value="persistent"><?= $settingsText('chat_persistent') ?></option>
                <option value="brief"><?= $settingsText('brief') ?></option>
                <option value="badge"><?= $settingsText('badge') ?></option>
            </select>
            <small class="form-text text-muted"><?= $settingsText('chat_badge_help') ?></small>
        </div>
        <div class="custom-control custom-checkbox mb-3">
            <input type="checkbox" id="chatNotificationSound" name="sound_enabled" class="custom-control-input">
            <label class="custom-control-label" for="chatNotificationSound"><?= $settingsText('chat_sound') ?></label>
        </div>
        <p class="small text-muted"><?= $settingsText('chat_help') ?></p>
        <div class="profile-settings-actions">
            <button type="submit" class="btn btn-primary btn-sm"><?= $settingsText('chat_save') ?></button>
            <div id="chatNotificationSettingsStatus" class="mt-3" role="status" aria-live="polite"></div>
        </div>
    </form>

    <form class="profile-settings-card" id="projectNotificationSettingsForm" aria-labelledby="projectNotificationHeading"
        data-unavailable="<?= $settingsText('unavailable') ?>" data-saving="<?= $settingsText('saving') ?>"
        data-saved="<?= $settingsText('project_saved') ?>" data-save-error="<?= $settingsText('save_error') ?>">
        <h5 id="projectNotificationHeading" class="profile-settings-heading">
            <span class="profile-settings-icon"><i class="fas fa-tasks" aria-hidden="true"></i></span>
            <?= $settingsText('project_title') ?>
        </h5>
        <div class="form-group">
            <label for="projectNotificationMode"><?= $settingsText('project_mode') ?></label>
            <select id="projectNotificationMode" name="toast_mode" class="form-control">
                <option value="persistent"><?= $settingsText('project_persistent') ?></option>
                <option value="brief"><?= $settingsText('brief') ?></option>
                <option value="badge"><?= $settingsText('badge') ?></option>
            </select>
            <small class="form-text text-muted"><?= $settingsText('project_badge_help') ?></small>
        </div>
        <p class="small text-muted"><?= $settingsText('project_help') ?></p>
        <div class="profile-settings-actions">
            <button type="submit" class="btn btn-primary btn-sm"><?= $settingsText('project_save') ?></button>
            <div id="projectNotificationSettingsStatus" class="mt-3" role="status" aria-live="polite"></div>
        </div>
    </form>

    <form class="profile-settings-card" id="orderDisplaySettingsForm" method="post" action="scripts/save_order_display_preferences.php"
        aria-labelledby="orderDisplaySettingsHeading" data-saving="<?= $settingsText('saving') ?>"
        data-saved="<?= $settingsText('order_saved') ?>" data-save-error="<?= $settingsText('save_error') ?>">
        <h5 id="orderDisplaySettingsHeading" class="profile-settings-heading">
            <span class="profile-settings-icon"><i class="fas fa-list-alt" aria-hidden="true"></i></span>
            <?= $settingsText('order_title') ?>
        </h5>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['order_display_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-group">
            <label for="orderHeaderExpanded"><?= $settingsText('order_header') ?></label>
            <select id="orderHeaderExpanded" name="header_expanded" class="form-control">
                <option value="0"<?= !$orderHeaderExpanded ? ' selected' : '' ?>><?= $settingsText('collapsed') ?></option>
                <option value="1"<?= $orderHeaderExpanded ? ' selected' : '' ?>><?= $settingsText('expanded') ?></option>
            </select>
        </div>
        <div class="profile-settings-actions">
            <button type="submit" class="btn btn-primary btn-sm"><?= $settingsText('order_save') ?></button>
            <div class="mt-3" role="status" aria-live="polite"></div>
        </div>
    </form>
</div>

<script>
(function () {
    const form = document.getElementById('profileLanguageSettingsForm');
    const radios = Array.from(form.querySelectorAll('input[name="lang"]'));
    const savedChoice = radios.find(radio => radio.defaultChecked);
    const status = form.querySelector('[role="status"]');
    form.addEventListener('change', async function (event) {
        const selected = event.target;
        if (selected === savedChoice) {
            status.textContent = '';
            return;
        }
        const body = new FormData(form);
        radios.forEach(radio => { radio.disabled = true; });
        status.className = 'small text-muted';
        status.textContent = form.dataset.saving;
        try {
            const response = await fetch(form.action, { method: 'POST', body });
            if (!response.ok) throw new Error();
            window.location.reload();
        } catch {
            savedChoice.checked = true;
            radios.forEach(radio => { radio.disabled = false; });
            status.className = 'small text-danger';
            status.textContent = form.dataset.saveError;
            savedChoice.focus();
        }
    });
})();

(function () {
    const form = document.getElementById('chatNotificationSettingsForm');
    const service = window.darkScrubChatNotifications;
    const status = document.getElementById('chatNotificationSettingsStatus');
    const button = form.querySelector('button[type="submit"]');
    if (!service) {
        button.disabled = true;
        status.textContent = form.dataset.unavailable;
        return;
    }
    function populate() {
        const preferences = service.getPreferences();
        form.elements.toast_mode.value = preferences.toast_mode;
        form.elements.sound_enabled.checked = preferences.sound_enabled;
    }
    populate();
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        button.disabled = true;
        status.className = 'mt-3 text-muted';
        status.textContent = form.dataset.saving;
        try {
            await service.savePreferences(form.elements.toast_mode.value, form.elements.sound_enabled.checked);
            populate();
            status.className = 'mt-3 text-success';
            status.textContent = form.dataset.saved;
        } catch {
            status.className = 'mt-3 text-danger';
            status.textContent = form.dataset.saveError;
        } finally {
            button.disabled = false;
        }
    });
})();

(function () {
    const form = document.getElementById('orderDisplaySettingsForm');
    const status = form.querySelector('[role="status"]');
    const button = form.querySelector('button[type="submit"]');
    const select = form.elements.header_expanded;
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        const body = new FormData(form);
        button.disabled = true;
        select.disabled = true;
        status.className = 'mt-3 text-muted';
        status.textContent = form.dataset.saving;
        try {
            const response = await fetch(form.action, { method: 'POST', body });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error();
            status.className = 'mt-3 text-success';
            status.textContent = form.dataset.saved;
        } catch {
            status.className = 'mt-3 text-danger';
            status.textContent = form.dataset.saveError;
        } finally {
            button.disabled = false;
            select.disabled = false;
        }
    });
})();
</script>
<script src="scripts/projects/notification_settings.js?v=<?= (int) filemtime(__DIR__ . '/../scripts/projects/notification_settings.js') ?>" defer></script>
