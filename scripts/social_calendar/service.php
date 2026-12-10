<?php
declare(strict_types=1);

final class SocialCalendarError extends RuntimeException {}

function sc_options(): array
{
    return [
        'statuses' => ['idea' => 'Idea', 'in_progress' => 'In progress', 'created' => 'Created',
            'uploaded' => 'Uploaded', 'scheduled' => 'Scheduled', 'published' => 'Published'],
        'platforms' => ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok',
            'youtube' => 'YouTube', 'linkedin' => 'LinkedIn', 'x' => 'X', 'pinterest' => 'Pinterest', 'other' => 'Other'],
        'content_types' => ['reel' => 'Reel', 'video' => 'Video', 'story' => 'Story', 'carousel' => 'Carousel',
            'image' => 'Image', 'text' => 'Text'],
    ];
}

function sc_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function sc_ready(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT id, title, platform, content_type, publish_date, publish_time, status,
            caption, notes, asset_url, published_url, thumbnail_url, created_by, updated_by, version, created_at, updated_at
            FROM social_calendar_posts LIMIT 0');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function sc_text($value, string $label, int $max, bool $required = false): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false) {
        throw new SocialCalendarError($label . ': invalid value.', 422);
    }
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $max) {
        throw new SocialCalendarError($label . ': enter ' . ($required ? '1 to ' : 'no more than ') . $max . ' characters.', 422);
    }
    return $value;
}

function sc_positive_int($value, string $label): int
{
    if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1 || (int) $value > 2147483647) {
        throw new SocialCalendarError($label . ': invalid value.', 422);
    }
    return (int) $value;
}

function sc_date($value): string
{
    $value = sc_text($value, 'Date', 10, true);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-01' || $value > '9999-12-31') {
        throw new SocialCalendarError('Enter a valid publication date.', 422);
    }
    return $value;
}

function sc_validate(array $data): array
{
    $post = ['title' => sc_text($data['title'] ?? '', 'Title', 180, true)];
    foreach (['platform' => 'platforms', 'content_type' => 'content_types', 'status' => 'statuses'] as $field => $group) {
        $value = sc_text($data[$field] ?? '', ucfirst(str_replace('_', ' ', $field)), 24, true);
        if (!isset(sc_options()[$group][$value])) throw new SocialCalendarError('Select a valid ' . str_replace('_', ' ', $field) . '.', 422);
        $post[$field] = $value;
    }
    $post['publish_date'] = sc_date($data['publish_date'] ?? '');
    $time = sc_text($data['publish_time'] ?? '', 'Time', 5);
    if ($time !== '' && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
        throw new SocialCalendarError('Enter a valid publication time.', 422);
    }
    $post['publish_time'] = $time === '' ? null : $time . ':00';
    $post['caption'] = sc_text($data['caption'] ?? '', 'Caption', 10000);
    $post['notes'] = sc_text($data['notes'] ?? '', 'Notes', 10000);
    foreach (['asset_url', 'published_url', 'thumbnail_url'] as $field) {
        $url = sc_text($data[$field] ?? '', 'Link', 2000);
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            throw new SocialCalendarError('Links must be valid HTTP or HTTPS URLs.', 422);
        }
        $post[$field] = $url;
    }
    return $post;
}

function sc_read(PDO $pdo, array $filters): array
{
    $month = sc_text($filters['month'] ?? '', 'Month', 7, true);
    if (!preg_match('/^[1-9][0-9]{3}-(?:0[1-9]|1[0-2])$/D', $month)) {
        throw new SocialCalendarError('Select a valid month.', 422);
    }
    $first = $month . '-01';
    $last = (new DateTimeImmutable($first))->format('Y-m-t');
    $rows = sc_query($pdo, 'SELECT * FROM social_calendar_posts WHERE publish_date BETWEEN ? AND ? ORDER BY publish_date, publish_time, id', [$first, $last])->fetchAll(PDO::FETCH_ASSOC);
    $tasks = sc_query($pdo, 'SELECT * FROM social_calendar_posts WHERE publish_date IS NULL ORDER BY updated_at DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
    return ['posts' => sc_normalize($rows), 'tasks' => sc_normalize($tasks)];
}

function sc_normalize(array $rows): array
{
    foreach ($rows as &$row) {
        foreach (['id', 'version', 'created_by', 'updated_by'] as $field) $row[$field] = (int) $row[$field];
        $row['publish_time'] = $row['publish_time'] === null ? '' : substr($row['publish_time'], 0, 5);
    }
    unset($row);
    return $rows;
}

function sc_mutate(PDO $pdo, int $employeeId, string $action, array $data): array
{
    if ($employeeId <= 0) throw new SocialCalendarError('Please sign in to the application.', 401);
    if (!in_array($action, ['save', 'save_task', 'plan_task', 'move_post', 'delete'], true)) throw new SocialCalendarError('Unknown action.', 400);
    $id = isset($data['id']) ? sc_positive_int($data['id'], 'Post') : null;
    if ($action === 'delete' && $id === null) throw new SocialCalendarError('Select a post to delete.', 422);
    if ($action === 'plan_task' && $id === null) throw new SocialCalendarError('Select a task to plan.', 422);
    if ($action === 'move_post' && $id === null) throw new SocialCalendarError('Select a post to move.', 422);
    if ($id !== null) {
        $version = sc_positive_int($data['version'] ?? null, 'Version');
        $existing = sc_query($pdo, 'SELECT id FROM social_calendar_posts WHERE id = ?', [$id])->fetchColumn();
        if (!$existing) throw new SocialCalendarError('This post no longer exists. Refresh the calendar.', 404);
    }
    if ($action === 'plan_task') {
        $date = sc_date($data['publish_date'] ?? '');
        $stmt = sc_query($pdo, 'UPDATE social_calendar_posts SET publish_date = ?, updated_by = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND version = ? AND publish_date IS NULL', [$date, $employeeId, $id, $version]);
    } elseif ($action === 'move_post') {
        if (!array_key_exists('publish_date', $data)) throw new SocialCalendarError('Select a destination.', 422);
        $date = $data['publish_date'] === null ? null : sc_date($data['publish_date']);
        $stmt = sc_query($pdo, 'UPDATE social_calendar_posts SET publish_date = ?, updated_by = ?, version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND version = ? AND publish_date IS NOT NULL', [$date, $employeeId, $id, $version]);
    } elseif ($action === 'delete') {
        $stmt = sc_query($pdo, 'DELETE FROM social_calendar_posts WHERE id = ? AND version = ?', [$id, $version]);
    } else {
        // Tasks share the post record so planning is an atomic move, not a duplicate.
        $post = sc_validate($action === 'save_task' ? array_replace($data, ['publish_date' => '2000-01-01']) : $data);
        if ($action === 'save_task') $post['publish_date'] = null;
        $post['updated_by'] = $employeeId;
        if ($id === null) {
            $post['created_by'] = $employeeId;
            sc_query($pdo, 'INSERT INTO social_calendar_posts (' . implode(', ', array_keys($post)) . ') VALUES (' . implode(', ', array_fill(0, count($post), '?')) . ')', array_values($post));
            return ['id' => (int) $pdo->lastInsertId()];
        }
        $assignments = implode(', ', array_map(static function (string $key): string { return $key . ' = ?'; }, array_keys($post)));
        $stmt = sc_query($pdo, 'UPDATE social_calendar_posts SET ' . $assignments . ', version = version + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND version = ?', array_merge(array_values($post), [$id, $version]));
    }
    if ($stmt->rowCount() !== 1) {
        throw new SocialCalendarError('Another user changed this post. Close this form, refresh the calendar and reopen the post before saving.', 409);
    }
    return ['id' => $id];
}
