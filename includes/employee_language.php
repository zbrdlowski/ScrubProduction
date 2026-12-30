<?php
declare(strict_types=1);

const EMPLOYEE_LANGUAGES = ['SVK' => 'sk', 'ENG' => 'en'];

function employeeLanguageCode($value): string
{
    return is_string($value) && isset(EMPLOYEE_LANGUAGES[$value]) ? $value : 'SVK';
}

function currentEmployeeLanguage(?mysqli $conn): string
{
    return $conn === null ? 'SVK' : employeeLanguageForUser($conn, (int) ($_SESSION['user_id'] ?? 0));
}

function employeePageLocale(string $profileLanguage, $requested = null): string
{
    return in_array($requested, EMPLOYEE_LANGUAGES, true)
        ? $requested
        : EMPLOYEE_LANGUAGES[employeeLanguageCode($profileLanguage)];
}

function employeeLanguageForUser(mysqli $conn, int $userId): string
{
    if ($userId <= 0) {
        return 'SVK';
    }

    try {
        $stmt = $conn->prepare('SELECT lang FROM employees WHERE id = ?');
        if (!$stmt) {
            if ($conn->errno === 1054) return 'SVK';
            throw new RuntimeException('Could not read the employee language.');
        }
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1054) return 'SVK';
        throw $error;
    }

    try {
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not read the employee language.');
        }
        $row = $stmt->get_result()->fetch_assoc();
        return employeeLanguageCode($row['lang'] ?? null);
    } finally {
        $stmt->close();
    }
}

function saveEmployeeLanguage(mysqli $conn, int $userId, string $language): void
{
    $stmt = $conn->prepare('UPDATE employees SET lang = ? WHERE id = ?');
    if (!$stmt) {
        throw new RuntimeException('Could not prepare the employee language update.');
    }

    try {
        $stmt->bind_param('si', $language, $userId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not save the employee language.');
        }
    } finally {
        $stmt->close();
    }
}
