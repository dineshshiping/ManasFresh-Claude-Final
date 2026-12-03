<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;

/**
 * Builds and renders the printable "Tax Invoice" (seller GSTIN configured) or "Order Receipt".
 * Only orders with a server-generated document number (i.e. confirmed orders) have a document.
 */
final class InvoiceService
{
    public static function forCustomer(int $orderId, int $userId): array
    {
        return self::build(OrderService::ownedOrder($orderId, $userId));
    }

    public static function forAdmin(int $orderId): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            throw ApiException::notFound('Order not found.');
        }
        return self::build($o);
    }

    private static function build(array $o): array
    {
        if ($o['invoice_number'] === null) {
            throw ApiException::conflict('DOCUMENT_NOT_READY', 'The invoice/receipt is generated once the order is confirmed.');
        }
        $items = Database::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [(int) $o['id']]);
        $user = Database::one('SELECT name, email, phone FROM users WHERE id = ?', [(int) $o['user_id']]);
        $summary = [];
        foreach ($items as $i) {
            $key = ($i['product_hsn_code'] ?: '—') . '|' . $i['gst_percent'];
            $summary[$key] ??= ['hsn' => $i['product_hsn_code'] ?: '—', 'rate' => $i['gst_percent'], 'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0];
            foreach (['taxable' => 'taxable_amount', 'cgst' => 'cgst_amount', 'sgst' => 'sgst_amount', 'igst' => 'igst_amount'] as $k => $col) {
                $summary[$key][$k] += Money::toPaise($i[$col]);
            }
        }
        return [
            'order' => $o,
            'items' => $items,
            'address' => json_decode((string) $o['shipping_address'], true) ?: [],
            'buyer' => $user ?? [],
            'hsn_summary' => array_values($summary),
            'document_type' => $o['seller_gstin'] ? 'Tax Invoice' : 'Order Receipt',
            'seller' => [
                'legal_name' => $o['seller_legal_name'] ?: Settings::get('site_name'),
                'gstin' => $o['seller_gstin'],
                'state' => Settings::get('seller_state'),
                'address' => Settings::get('site_address'),
                'email' => Settings::get('site_email'),
                'phone' => Settings::get('site_phone'),
            ],
            'issued_at' => Time::display($o['invoice_date'], 'd M Y'),
            'timezone' => Settings::get('timezone', 'UTC'),
        ];
    }

    public static function render(array $doc): never
    {
        SecurityHeaders::send();
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: private, no-store');
        extract($doc);
        require MF_ROOT . '/includes/views/invoice.php';
        exit;
    }
}
