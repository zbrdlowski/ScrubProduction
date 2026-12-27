<?php
declare(strict_types=1);

function orderHeaderExpandedByDefault(mysqli $conn, int $userId): bool
{
    try {
        $stmt = $conn->prepare('SELECT header_expanded FROM order_display_preferences WHERE user_id = ?');
        if (!$stmt) {
            if ($conn->errno === 1146) return false;
            throw new RuntimeException('Could not load order display preferences.');
        }
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1146) return false;
        throw $error;
    }

    try {
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not load order display preferences.');
        }
        $row = $stmt->get_result()->fetch_assoc();
        return (int) ($row['header_expanded'] ?? 0) === 1;
    } finally {
        $stmt->close();
    }
}

function saveOrderHeaderDisplayPreference(mysqli $conn, int $userId, bool $expanded): void
{
    $stmt = $conn->prepare('INSERT INTO order_display_preferences (user_id, header_expanded) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE header_expanded = VALUES(header_expanded)');
    if (!$stmt) {
        throw new RuntimeException('Could not prepare order display preferences update.');
    }

    try {
        $headerExpanded = (int) $expanded;
        $stmt->bind_param('ii', $userId, $headerExpanded);
        if (!$stmt->execute()) {
            throw new RuntimeException('Could not save order display preferences.');
        }
    } finally {
        $stmt->close();
    }
}
