<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/employee_language.php';

function co_locale_override($value): string
{
    $locale = is_string($value) ? strtolower(trim($value)) : '';
    return in_array($locale, EMPLOYEE_LANGUAGES, true) ? $locale : '';
}

function co_dictionary(): array
{
    static $dictionary;
    return $dictionary ??= json_decode((string) file_get_contents(__DIR__ . '/locales/sk.json'), true, 512, JSON_THROW_ON_ERROR);
}

function co_t(string $text, array $values = [], ?string $locale = null): string
{
    $locale ??= $GLOBALS['customOrdersLocale'] ?? 'en';
    $text = $locale === 'sk' ? (co_dictionary()[$text] ?? $text) : $text;
    $replacements = [];
    foreach ($values as $key => $value) {
        $replacements['{' . $key . '}'] = (string) $value;
    }
    return strtr($text, $replacements);
}

function co_e(string $text, array $values = []): string
{
    return htmlspecialchars(co_t($text, $values), ENT_QUOTES, 'UTF-8');
}

function co_message_templates(): array
{
    return [
        'Official number assigned: {number}',
        'Official number {number} already exists in the database.',
        'Custom order {number} deleted.',
        'Duplicate order created: {number}.',
        'Custom order status saved. Official SO assigned: {number}.',
        'Custom order saved. Official SO assigned: {number}.',
        'This custom order is already taken by {name}.',
        'Missing sequence for {prefix}.',
        'Custom lead imported from email: {name}.',
        'Custom order header was not saved: {reason}',
        'Custom order status was not saved: {reason}',
        'Note could not be updated: {reason}',
        'Note could not be deleted: {reason}',
        'Could not export custom order: {reason}',
        'Exported to Production. Order ID: {id}.',
    ];
}

function co_message(string $message): string
{
    if (($GLOBALS['customOrdersLocale'] ?? 'en') !== 'sk') return $message;

    $translation = co_dictionary()[$message] ?? null;
    if ($translation !== null) return $translation;
    foreach (co_message_templates() as $template) {
        $pattern = '';
        foreach (preg_split('/(\{\w+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            $pattern .= preg_match('/^\{(\w+)\}$/', $part, $match)
                ? '(?P<' . $match[1] . '>.+?)'
                : preg_quote($part, '~');
        }
        if (preg_match('~\A' . $pattern . '\z~s', $message, $values)) {
            if (isset($values['reason'])) $values['reason'] = co_message($values['reason']);
            return co_t($template, array_filter($values, 'is_string', ARRAY_FILTER_USE_KEY));
        }
    }
    return $message;
}
