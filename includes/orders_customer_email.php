<?php
declare(strict_types=1);

function ordersCustomerDeliveryEmail(array $order, array $addresses): string
{
    $shipping = $addresses['SHIPPING'] ?? null;
    $email = trim((string) ($shipping['email'] ?? ''));
    $isCustom = strtoupper(trim((string) ($order['source_code'] ?? ''))) === 'CUSTOM';
    if ($email === '' && !($isCustom && is_array($shipping))) {
        return trim((string) ($order['customer_email'] ?? ($addresses['BILLING']['email'] ?? '')));
    }
    return $email;
}

function ordersCustomerEmailOrderNumber(array $order): string
{
    $number = trim((string) ($order['order_number'] ?? ''));
    if ($number === '') {
        $number = trim((string) ($order['external_order_id'] ?? ''));
    }
    if ($number === '') {
        $number = (string) $order['id'];
    }
    return preg_replace('/[\x00-\x1f\x7f]+/', ' ', $number);
}

function ordersCustomerEmailDetails(PDO $pdo, int $orderId): ?array
{
    $stmt = $pdo->prepare('
        SELECT o.id, o.order_number, o.external_order_id, os.code AS source_code,
            c.name AS customer_name, c.email AS customer_email
        FROM orders o
        JOIN order_sources os ON os.id = o.source_id
        LEFT JOIN customers c ON c.id = o.customer_id
        WHERE o.id = ?
    ');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT type, name, email FROM order_addresses WHERE order_id = ? ORDER BY id');
    $stmt->execute([$orderId]);
    $addresses = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $address) {
        $addresses[$address['type']] = $address;
    }
    $customerName = trim((string) ($order['customer_name'] ?? ''));
    if ($customerName === '') {
        $customerName = trim((string) ($addresses['SHIPPING']['name'] ?? ''));
    }
    if ($customerName === '') {
        $customerName = trim((string) ($addresses['BILLING']['name'] ?? ''));
    }
    $orderNumber = ordersCustomerEmailOrderNumber($order);
    return [
        'recipient' => ordersCustomerDeliveryEmail($order, $addresses),
        'subject' => 'Your order ' . $orderNumber . ' at Scrubdesignz',
        'template_fields' => ['customer_name' => $customerName, 'order_number' => $orderNumber],
    ];
}
