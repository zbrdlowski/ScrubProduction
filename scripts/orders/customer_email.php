<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ordersCustomerEmailResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode(['ok' => $status >= 200 && $status < 300] + $data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function ordersCustomerEmailBody($value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
        || trim($value) === '' || mb_strlen($value, 'UTF-8') > 20000) {
        throw new InvalidArgumentException('Enter a message of up to 20,000 characters.');
    }
    return str_replace(["\r\n", "\r"], "\n", $value);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    ordersCustomerEmailResponse(405, ['error' => 'POST required.']);
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$csrf = $_POST['csrf_token'] ?? null;
$expectedCsrf = $_SESSION['orders_customer_email_csrf'] ?? '';
if ($userId <= 0 || !is_string($csrf) || $expectedCsrf === '' || !hash_equals($expectedCsrf, $csrf)) {
    ordersCustomerEmailResponse(403, ['error' => 'Reopen the order and try again.']);
}

require_once __DIR__ . '/../../includes/conn.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/orders_customer_email.php';
require_once __DIR__ . '/../../includes/app_integration_test.php';
require_once __DIR__ . '/activity_helper.php';

if (!auth_can('orders.view') || !auth_can('orders.work')) {
    ordersCustomerEmailResponse(403, ['error' => 'You cannot email customers from Orders.']);
}

$action = $_POST['action'] ?? '';
if (!in_array($action, ['compose', 'save_template', 'update_template', 'delete_template', 'send'], true)) {
    ordersCustomerEmailResponse(400, ['error' => 'Invalid email action.']);
}

try {
    $templateId = null;
    if ($action === 'update_template' || $action === 'delete_template') {
        $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($templateId === false) {
            throw new InvalidArgumentException('Invalid template.');
        }
    }

    if ($action === 'delete_template') {
        $stmt = $pdo->prepare('DELETE FROM order_email_templates WHERE id = ? AND owner_employee_id = ?');
        $stmt->execute([$templateId, $userId]);
        if ($stmt->rowCount() === 0) {
            ordersCustomerEmailResponse(404, ['error' => 'This template is unavailable or belongs to another user.']);
        }
        ordersCustomerEmailResponse(200, ['message' => 'Template deleted.']);
    }

    if ($action === 'save_template' || $action === 'update_template') {
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        $visibility = $_POST['visibility'] ?? '';
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 100
            || preg_match('/[\x00-\x1f\x7f]/', $name) || !in_array($visibility, ['private', 'public'], true)) {
            throw new InvalidArgumentException('Enter a template name of up to 100 characters and select its visibility.');
        }
        $body = ordersCustomerEmailBody($_POST['body'] ?? null);
        try {
            if ($action === 'save_template') {
                $stmt = $pdo->prepare('INSERT INTO order_email_templates (owner_employee_id, name, visibility, body) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $name, $visibility, $body]);
                $templateId = (int) $pdo->lastInsertId();
            } else {
                $stmt = $pdo->prepare('UPDATE order_email_templates SET name = ?, visibility = ?, body = ? WHERE id = ? AND owner_employee_id = ?');
                $stmt->execute([$name, $visibility, $body, $templateId, $userId]);
                if ($stmt->rowCount() === 0) {
                    // MySQL also reports zero affected rows when the template content is unchanged.
                    $stmt = $pdo->prepare('SELECT id FROM order_email_templates WHERE id = ? AND owner_employee_id = ?');
                    $stmt->execute([$templateId, $userId]);
                    if ($stmt->fetchColumn() === false) {
                        ordersCustomerEmailResponse(404, ['error' => 'This template is unavailable or belongs to another user.']);
                    }
                }
            }
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                ordersCustomerEmailResponse(409, ['error' => 'You already have a template with this name.']);
            }
            throw $e;
        }
        ordersCustomerEmailResponse($action === 'save_template' ? 201 : 200, ['template' => [
            'id' => $templateId, 'name' => $name, 'visibility' => $visibility, 'body' => $body, 'can_manage' => true,
        ]]);
    }

    $orderId = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($orderId === false) {
        throw new InvalidArgumentException('Invalid order.');
    }
    $details = ordersCustomerEmailDetails($pdo, $orderId);
    if ($details === null) {
        ordersCustomerEmailResponse(404, ['error' => 'Order not found.']);
    }
    if (!filter_var($details['recipient'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('This order has no valid customer email address.');
    }

    $store = appSettingsStore();
    $sendUnavailableReason = '';
    if (!$store->networkAllowed()) {
        $sendUnavailableReason = 'Sending customer email is disabled by this server’s configuration (allow_integrations).';
    } elseif (!$store->integrationEnabled('smtp')) {
        $sendUnavailableReason = 'Configure SMTP in Application Settings to send customer email.';
    }
    if ($action === 'compose') {
        $stmt = $pdo->prepare("
            SELECT id, name, visibility, body, (owner_employee_id = ?) AS can_manage FROM order_email_templates
            WHERE visibility = 'public' OR owner_employee_id = ?
            ORDER BY name, id
        ");
        $stmt->execute([$userId, $userId]);
        $templates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($templates as &$template) {
            $template['can_manage'] = (bool) $template['can_manage'];
        }
        unset($template);
        $requestId = bin2hex(random_bytes(16));
        $_SESSION['orders_customer_email_drafts'] = array_slice($_SESSION['orders_customer_email_drafts'] ?? [], -31, null, true);
        $_SESSION['orders_customer_email_drafts'][$requestId] = $details + ['order_id' => $orderId, 'state' => 'ready'];
        ordersCustomerEmailResponse(200, $details + [
            'request_id' => $requestId, 'templates' => $templates,
            'can_send' => $sendUnavailableReason === '', 'send_unavailable_reason' => $sendUnavailableReason,
        ]);
    }

    $requestId = $_POST['request_id'] ?? null;
    $draft = is_string($requestId) ? ($_SESSION['orders_customer_email_drafts'][$requestId] ?? null) : null;
    if ($draft === null || $draft['order_id'] !== $orderId) {
        ordersCustomerEmailResponse(409, ['error' => 'Reopen the email editor before sending.', 'reopen' => true]);
    }
    if ($draft['state'] === 'sent') {
        ordersCustomerEmailResponse(200, ['message' => 'The SMTP server accepted the email.']);
    }
    if ($draft['state'] !== 'ready') {
        ordersCustomerEmailResponse(409, ['error' => 'This message has already been submitted. Check the order activity before sending it again.', 'reopen' => true]);
    }
    if ($draft['recipient'] !== $details['recipient'] || $draft['subject'] !== $details['subject']) {
        ordersCustomerEmailResponse(409, ['error' => 'The order number or email address changed. Reopen the email editor.', 'reopen' => true]);
    }
    if ($sendUnavailableReason !== '') {
        ordersCustomerEmailResponse(503, ['error' => $sendUnavailableReason]);
    }
    $body = ordersCustomerEmailBody($_POST['body'] ?? null);
    if (preg_match('/\{\{(?:customer_name|order_number)\}\}/', $body)) {
        throw new InvalidArgumentException('Fill in the remaining template fields before sending the email.');
    }
    $mail = appPrepareSmtpMessage($store, $details['recipient'], $details['subject'], $body);

    // Persist the claim before SMTP so a retry of the same request cannot send a second message.
    $_SESSION['orders_customer_email_drafts'][$requestId]['state'] = 'sending';
    session_write_close();
    try {
        appDeliverSmtpMessage($mail);
    } catch (Throwable $e) {
        $error = get_class($e) === RuntimeException::class ? $e->getMessage() : 'SMTP could not confirm submission.';
        ordersCustomerEmailResponse(502, ['error' => $error . ' Check the order activity before sending again.', 'reopen' => true]);
    }
    session_start();
    if (isset($_SESSION['orders_customer_email_drafts'][$requestId])) {
        $_SESSION['orders_customer_email_drafts'][$requestId]['state'] = 'sent';
    }
    session_write_close();

    log_order_activity($conn, $orderId, $userId, 'customer_email_sent', 'order', $orderId,
        ['recipient' => $details['recipient'], 'subject' => $details['subject']], 'Customer email accepted by SMTP');
    ordersCustomerEmailResponse(200, ['message' => 'The SMTP server accepted the email.']);
} catch (InvalidArgumentException $e) {
    ordersCustomerEmailResponse(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    $error = get_class($e) === RuntimeException::class
        ? $e->getMessage()
        : 'Could not process the email request. Check the application setup.';
    ordersCustomerEmailResponse(500, ['error' => $error]);
}
