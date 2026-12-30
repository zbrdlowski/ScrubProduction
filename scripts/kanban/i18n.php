<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/employee_language.php';

/** Translate interface strings only. Saved card/column values remain user data. */
function kb_i18n_dictionary(): array
{
    static $dictionary;
    return $dictionary ??= json_decode((string) file_get_contents(__DIR__ . '/locales/sk.json'), true, 512, JSON_THROW_ON_ERROR);
}

function kb_resolve_language(string $profileLanguage = 'SVK'): string
{
    return employeePageLocale($profileLanguage, $_GET['kb_lang'] ?? null);
}

function kb_language(): string
{
    return $GLOBALS['kbLanguage'] ?? kb_resolve_language();
}

function kb_t(string $key, array $values = [], ?string $language = null): string
{
    $text = ($language ?? kb_language()) === 'sk' ? (kb_i18n_dictionary()[$key] ?? $key) : $key;
    $replacements = [];
    foreach ($values as $name => $value) $replacements['{' . $name . '}'] = (string) $value;
    return strtr($text, $replacements);
}
