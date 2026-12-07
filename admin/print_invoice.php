<?php
/**
 * Kasir Ibtidaiyah - Cetak Invoice
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin', 'Kasir']);

$db = Database::conn();
$saleId = (int)($_GET['id'] ?? 0);
$type = $_GET['type'] ?? 'a4'; // a4 or thermal

if (!function_exists('h')) {
    function h($str) {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8', false);
    }
}

$stmt = $db->prepare("
    SELECT s.*, COALESCE(s.customer_name, c.name, 'Umum') as display_customer_name, 
           COALESCE(pt.name, 'Umum') as customer_type_name,
           c.phone as customer_phone, c.address as customer_address, u.full_name as cashier_name
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    LEFT JOIN price_types pt ON c.price_type_id = pt.id
    LEFT JOIN users u ON s.cashier_id = u.id
    WHERE s.id = ?
");
$stmt->execute([$saleId]);
$sale = $stmt->fetch();

if (!$sale) {
    die("Transaksi tidak ditemukan.");
}
$customerPriceType = $sale['customer_type_name'] ?? 'Umum';
$salePriceType = $sale['price_type_name'] ?? $customerPriceType;
$isEditedTransaction = strpos((string)($sale['notes'] ?? ''), 'Edit transaksi:') !== false;
$editHistory = null;
if (preg_match_all('/\[\[EDIT_RECEIPT:([^\]]+)\]\]/', (string)($sale['notes'] ?? ''), $editMatches) && !empty($editMatches[1])) {
    $latestHistory = end($editMatches[1]);
    $editHistory = json_decode(base64_decode($latestHistory), true);
    $sale['notes'] = trim(preg_replace('/\s*\[\[EDIT_RECEIPT:[^\]]+\]\]/', '', (string)$sale['notes']));
}

$stmt = $db->prepare("
    SELECT sd.*, 
    COALESCE((SELECT SUM(rd.qty_returned) FROM return_details rd JOIN returns r ON rd.return_id = r.id WHERE rd.sale_detail_id = sd.id), 0) as qty_returned
    FROM sale_details sd WHERE sd.sale_id = ?
");
$stmt->execute([$saleId]);
$rawItems = $stmt->fetchAll();

$items = [];
$returnedItems = [];
$totalRefund = 0;
foreach ($rawItems as $item) {
    // Keep original qty for the main list
    $item['subtotal'] = $item['qty'] * $item['unit_price'];
    $items[] = $item;
    
    if ($item['qty_returned'] > 0) {
        $item['refund_subtotal'] = $item['qty_returned'] * $item['unit_price'];
        $totalRefund += $item['refund_subtotal'];
        $returnedItems[] = $item;
    }
}

if (!$isEditedTransaction) {
    $sale['grand_total'] -= $totalRefund;
}

$stmt = $db->prepare("SELECT * FROM shipping_details WHERE sale_id = ?");
$stmt->execute([$saleId]);
$shipping = $stmt->fetch();

// Format phone numbers (change +62 to 0 for local displays to make it easier for couriers)
$displayPhone = $shipping ? ($shipping['phone'] ?? '') : ($sale['customer_phone'] ?? '');
if ($displayPhone) {
    if (strpos($displayPhone, '+62') === 0) {
        $displayPhone = '0' . substr($displayPhone, 3);
    } elseif (strpos($displayPhone, '62') === 0) {
        $displayPhone = '0' . substr($displayPhone, 2);
    }
}
$displayPhone = $displayPhone ?: '-';

$cashierName = $sale['cashier_name'] ?? ($_SESSION['user']['full_name'] ?? 'Admin');
$isDropship  = !empty($sale['is_dropship']);
$shippingAddress = !empty($shipping['shipping_address']) ? $shipping['shipping_address'] : ($sale['customer_address'] ?? '');


$storeName = getSetting('store_name', APP_NAME);
$storeAddress = getSetting('store_address', 'Jl. Pendidikan No. 1');
$storePhone = getSetting('store_phone', '08123456789');
$storeLogo = getSetting('store_logo', 'assets/img/tokoibtidaiyah.png');
$storeTagline = getSetting('store_tagline', '');
$receiptFooter = getSetting('receipt_footer', 'Terima kasih atas kunjungan Anda');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice <?= h($sale['invoice_number']) ?></title>
    <style>
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; margin: 0; padding: 0; color: #333; }
        
        <?php if ($type === 'thermal'): ?>
        /* THERMAL 58MM STYLES */
        @page { margin: 0; size: 58mm auto; }
        html, body { width: 58mm; max-width: 58mm; margin: 0 auto; padding: 0; background: #fff; }
        body { font-size: 11px; font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; box-sizing: border-box; text-align: center; }
        .thermal-wrapper { width: 58mm; max-width: 58mm; box-sizing: border-box; margin: 0 auto; padding: 3mm 3mm 4mm; text-align: left; display: block; overflow-wrap: break-word; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-bold { font-weight: bold; }
        .mb-2 { margin-bottom: 5px; }
        .mb-4 { margin-bottom: 10px; }
        .dashed-line { border-top: 1px dashed #000; margin: 8px 0; }
        .flex-between { display: flex; justify-content: space-between; align-items: flex-start; }
        .flex-between > span { min-width: 0; }
        @media print { 
            html, body { width: 58mm; max-width: 58mm; } 
            .thermal-wrapper { page-break-inside: avoid; } 
            .no-print { display: none !important; }
        }
        .no-print-bar {
            position: sticky;
            top: 0;
            background: #f8fafc;
            border-bottom: 1px solid #cbd5e1;
            padding: 8px;
            margin-bottom: 8px;
            display: flex;
            gap: 6px;
            justify-content: center;
            flex-wrap: wrap;
            z-index: 100;
        }
        .btn-print-action {
            padding: 6px 10px;
            font-size: 11px;
            font-weight: 600;
            border-radius: 4px;
            cursor: pointer;
            border: 1px solid transparent;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        <?php else: ?>
        /* A4 STYLES */
        @page { margin: 15mm; size: A4; }
        body { background: #f0f2f5; padding: 20px; }
        .invoice-box { max-width: 800px; margin: auto; padding: 20px; border: 1px solid #eee; box-shadow: 0 0 10px rgba(0, 0, 0, 0.15); font-size: 12px; line-height: 1.4; font-family: 'Helvetica Neue', 'Helvetica', Helvetica, Arial, sans-serif; color: #555; background: #fff; }
        .invoice-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .invoice-table th, .invoice-table td { padding: 4px 6px; vertical-align: middle; border-bottom: 1px solid #eee; }
        .invoice-table thead th { background: #f9fafb; font-weight: bold; border-bottom: 2px solid #ddd; }
        .invoice-table tfoot td { border-top: 2px solid #ddd; font-weight: bold; }
        .text-bold { font-weight: bold; color: #333; }
        @media print { body { background: none; padding: 0; } .invoice-box { box-shadow: none; border: none; padding: 0; } }
        <?php endif; ?>
    </style>
</head>
<body <?= isset($_GET['preview']) && $_GET['preview'] == '1' ? '' : 'onload="window.print()"' ?>>

<?php if ($type === 'thermal'): ?>
    <div class="no-print no-print-bar">
        <button class="btn-print-action" onclick="window.print()" style="background:#1A512E; color:#fff;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            Cetak Browser
        </button>
        <button class="btn-print-action" id="btnBtInvoice" onclick="printBluetoothInvoice()" style="background:#0284c7; color:#fff;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 7 10 10-5 5V2l5 5L7 17"/></svg>
            Cetak Bluetooth
        </button>
        <button class="btn-print-action" onclick="printRawBtInvoice()" style="background:#f1f5f9; color:#334155; border-color:#cbd5e1;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/></svg>
            RawBT
        </button>
    </div>

    <!-- THERMAL LAYOUT -->
    <div class="thermal-wrapper">
    <?php if ($storeLogo): ?>
        <div class="text-center" style="margin-bottom: 4px;">
            <img src="<?= BASE_URL . '/' . htmlspecialchars($storeLogo) ?>" style="max-height: 40px; object-fit: contain; filter: grayscale(100%);">
        </div>
    <?php endif; ?>
    <div class="text-center text-bold" style="font-size:14px; margin-bottom: 2px;"><?= h($storeName) ?></div>
    <?php if ($storeTagline): ?>
        <div class="text-center" style="font-size:11px; margin-bottom: 4px; font-style: italic;"><?= h($storeTagline) ?></div>
    <?php endif; ?>
    <div class="text-center" style="font-size:10px; margin-bottom: 2px;"><?= nl2br(h($storeAddress)) ?></div>
    <div class="text-center mb-4" style="font-size:10px;">Telp: <?= h($storePhone) ?></div>
    
    <div class="dashed-line"></div>
    
    <?php
    $thermalCustName = $shipping ? $shipping['recipient_name'] : $sale['display_customer_name'];
    $thermalCustDisplay = ($customerPriceType && strcasecmp($customerPriceType, (string)$thermalCustName) !== 0)
        ? $thermalCustName . ' (' . $customerPriceType . ')'
        : $thermalCustName;
    ?>
    <div class="flex-between" style="font-size:10px; margin-bottom:2px; gap:8px;">
        <span style="text-align:left; flex-shrink:0;">No.Inv</span>
        <span style="text-align:right; word-break:break-word;"><?= h($sale['invoice_number']) ?></span>
    </div>
    <div class="flex-between" style="font-size:10px; margin-bottom:2px; gap:8px;">
        <span style="text-align:left; flex-shrink:0;">Tgl</span>
        <span style="text-align:right;"><?= date('d/m/Y H:i', strtotime($sale['created_at'])) ?></span>
    </div>
    <div class="flex-between" style="font-size:10px; margin-bottom:2px; gap:8px;">
        <span style="text-align:left; flex-shrink:0;">Kasir</span>
        <span style="text-align:right; word-break:break-word;"><?= h($cashierName) ?></span>
    </div>
    <div class="flex-between <?= ($shipping || $isDropship) ? 'mb-2' : 'mb-4' ?>" style="font-size:10px; gap:8px;">
        <span style="text-align:left; flex-shrink:0;">Plg</span>
        <span style="text-align:right; word-break:break-word;"><?= h($thermalCustDisplay) ?></span>
    </div>
    <?php if ($isDropship): ?>
    <div class="flex-between mb-2" style="font-size:10px;">
        <span>Dropship:</span>
        <span class="text-right">Ya</span>
    </div>
    <?php endif; ?>
    
    <div class="dashed-line"></div>
    
    <?php 
    $totalQty = 0;
    $hasChanges = $isEditedTransaction || $totalRefund > 0;
    if ($editHistory):
    ?>
    <div class="text-center text-bold" style="font-size:11px; margin-bottom:6px;">TRANSAKSI AWAL</div>
    <?php foreach ($editHistory['original_items'] as $index => $item):
        $itemSubtotal = $item['qty'] * $item['unit_price'];
    ?>
        <div class="mb-2" style="font-size:11px;">
            <div style="margin-bottom: 3px; text-align: left;"><?= $index + 1 ?>. <?= h($item['product_name']) ?><?= !empty($item['variation_name']) ? ' ('.h($item['variation_name']).')' : '' ?></div>
            <div class="flex-between" style="font-size:10px; color:#555;"><span><?= $item['qty'] ?> x <?= formatRupiah($item['unit_price']) ?></span><span class="text-bold" style="color:#000;"> <?= formatRupiah($itemSubtotal) ?></span></div>
        </div>
    <?php endforeach; ?>
    <div class="dashed-line"></div>
    <div class="text-center text-bold" style="font-size:11px; margin-bottom:6px;">RETUR / TAMBAHAN</div>
    <?php foreach ($editHistory['changes'] as $index => $change):
        $changeSubtotal = $change['qty'] * $change['unit_price'];
        $isAddition = ($change['type'] ?? '') === 'addition';
    ?>
        <div class="mb-2" style="font-size:11px;">
            <div style="margin-bottom: 3px; text-align: left;"><?= $index + 1 ?>. <?= h($change['product_name']) ?><?= !empty($change['variation_name']) ? ' ('.h($change['variation_name']).')' : '' ?></div>
            <div class="flex-between" style="font-size:10px; color:<?= $isAddition ? '#555' : 'red' ?>;"><span><?= $isAddition ? '+' : '-' ?><?= $change['qty'] ?> x <?= formatRupiah($change['unit_price']) ?></span><span class="text-bold" style="color:<?= $isAddition ? '#000' : 'red' ?>;"> <?= $isAddition ? '+' : '-' ?><?= formatRupiah($changeSubtotal) ?></span></div>
        </div>
    <?php endforeach; ?>
    <?php else: ?>
    <?php foreach ($items as $index => $item): 
        $totalQty += $item['qty'];
    ?>
        <div class="mb-2" style="font-size:11px;">
            <div style="margin-bottom: 3px; text-align: left;"><?= $index + 1 ?>. <?= h($item['product_name']) ?><?= $item['variation_name'] ? ' ('.h($item['variation_name']).')' : '' ?></div>
            <div class="flex-between" style="font-size:10px; color:#555;">
                <span><?= $item['qty'] ?> x <?= formatRupiah($item['unit_price']) ?></span>
                <span class="text-bold" style="color:#000;"> <?= formatRupiah($item['subtotal']) ?></span>
            </div>
        </div>
    <?php endforeach; ?>
    <?php endif; ?>
    
    <div class="dashed-line"></div>
    
    <?php if (!$editHistory && $totalRefund > 0): ?>
    <div class="mb-2 text-bold text-center" style="font-size:11px;">TRANSAKSI AWAL / RETUR</div>
    <?php foreach ($returnedItems as $ri): ?>
        <div class="mb-2" style="font-size:11px;">
            <div style="margin-bottom: 3px; text-align: left;"><?= h($ri['product_name']) ?><?= $ri['variation_name'] ? ' ('.h($ri['variation_name']).')' : '' ?></div>
            <div style="font-size:10px; color:#555;">Awal: <?= (int)$ri['qty'] + (int)$ri['qty_returned'] ?> x <?= formatRupiah($ri['unit_price']) ?></div>
            <div style="font-size:10px; color:red;">Retur: -<?= $ri['qty_returned'] ?> x <?= formatRupiah($ri['unit_price']) ?></div>
            <div class="text-right text-bold" style="color:red;">-<?= formatRupiah($ri['refund_subtotal']) ?></div>
        </div>
    <?php endforeach; ?>
    <div class="dashed-line"></div>
    <?php endif; ?>
    
    <div style="font-size:11px;">
        <?php if ($editHistory || $sale['discount_amount'] > 0 || $totalRefund > 0): ?>
        <?php if ($editHistory): ?>
        <div class="flex-between mb-2"><span>Total Awal</span><span><?= formatRupiah($editHistory['original_total']) ?></span></div>
        <div class="flex-between mb-2"><span>Total Selisih</span><span style="color:<?= $editHistory['difference'] < 0 ? 'red' : '#000' ?>;"><?= $editHistory['difference'] >= 0 ? '+' : '-' ?><?= formatRupiah(abs($editHistory['difference'])) ?></span></div>
        <?php endif; ?>
        <div class="flex-between mb-2">
            <span>Subtotal</span>
            <span><?= formatRupiah($sale['total_amount']) ?></span>
        </div>
        <?php if ($sale['discount_amount'] > 0): ?>
        <div class="flex-between mb-2">
            <span>Diskon</span>
            <span>-<?= formatRupiah($sale['discount_amount']) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($totalRefund > 0): ?>
        <div class="flex-between mb-2">
            <span>Total Retur</span>
            <span style="color:red;">-<?= formatRupiah($totalRefund) ?></span>
        </div>
        <?php endif; ?>
        <?php endif; ?>
        <div class="flex-between mb-4">
            <span class="text-bold" style="font-size:13px;">TOTAL</span>
            <span class="text-bold" style="font-size:13px;"><?= formatRupiah($sale['grand_total']) ?></span>
        </div>
        
        <?php
        $stmtPay = $db->prepare("SELECT SUM(amount) as paid, payment_method FROM payments WHERE sale_id = ? AND payment_type='Incoming' GROUP BY payment_method LIMIT 1");
        $stmtPay->execute([$sale['id']]);
        $paymentInfo = $stmtPay->fetch();
        $paid = $paymentInfo['paid'] ?? 0;
        $method = $paymentInfo['payment_method'] ?? 'Cash';
        $kembali = $paid - $sale['grand_total'];
        if($kembali < 0) $kembali = 0;
        ?>
        <div class="flex-between mb-2">
            <span>Bayar (<?= h($method) ?>)</span>
            <span><?= formatRupiah($paid) ?></span>
        </div>
        <div class="flex-between text-bold mb-4">
            <span>Kembalian</span>
            <span><?= formatRupiah($kembali) ?></span>
        </div>
    </div>
    
    <div class="dashed-line"></div>
    
    <?php if (!empty($sale['notes'])): ?>
    <div style="font-size:10px; margin-bottom:10px; text-align: left;">
        <strong>Catatan:</strong><br>
        <?= nl2br(h($sale['notes'])) ?>
    </div>
    <div class="dashed-line"></div>
    <?php endif; ?>
    
    <div class="text-center" style="font-size:10px; margin-top:10px;">
        <?= nl2br(htmlspecialchars($receiptFooter)) ?><br>
        Cetak : <?= date('d/m/Y, H.i.s') ?>
    </div>
    </div> <!-- end thermal-wrapper -->

<?php else: ?>
    <!-- A4 LAYOUT -->
    <div class="invoice-box">
        <!-- HEADER INFO -->
        <div style="display:flex; justify-content:space-between; margin-bottom: 15px; border-bottom: 2px solid #ddd; padding-bottom: 15px;">
            <div style="flex: 2; margin-right: 20px;">
                <?php if ($storeLogo): ?>
                    <img src="<?= BASE_URL . '/' . htmlspecialchars($storeLogo) ?>" style="max-height: 50px; object-fit: contain; margin-bottom: 5px;"><br>
                <?php endif; ?>
                <div style="font-size: 22px; font-weight: bold; color: #333; margin-bottom: 5px;">INVOICE</div>
                <div style="font-weight: bold; font-size: 14px;"><?= h($storeName) ?></div>
                <div><?= nl2br(h($storeAddress)) ?></div>
                <div>Telp: <?= h($storePhone) ?></div>
            </div>
            <div style="text-align: right; flex:1;">
                <div style="margin-bottom: 10px;">
                    Invoice #: <strong style="font-size:14px;"><?= h($sale['invoice_number']) ?></strong><br>
                    Dibuat: <?= date('d/m/Y H:i', strtotime($sale['created_at'])) ?><br>
                    Status: <strong style="text-transform:uppercase;"><?= h($sale['status']) ?></strong>
                </div>
                <?php if ($isDropship): ?>
                <div><strong>PEMESAN:</strong></div>
                <div style="font-weight: bold;"><?= h($sale['display_customer_name']) ?></div>
                <?php endif; ?>
                <div style="margin-top: 8px;"><strong>PELANGGAN:</strong></div>
                <div style="font-weight: bold;"><?= h($sale['display_customer_name']) ?> <span style="font-size:12px; font-weight:normal; color:#666;">(<?= h($customerPriceType) ?>)</span></div>
                <div style="font-size:12px; color:#555; margin-bottom: 6px;">Tipe Harga: <strong><?= h($salePriceType) ?></strong></div>
                <?php if ($shipping): ?>
                <div style="margin-top: 6px;"><strong>ALAMAT PENGIRIMAN:</strong></div>
                <div style="font-weight: bold;"><?= h($shipping['recipient_name'] ?? $sale['display_customer_name']) ?></div>
                <div><?= h($shipping['phone'] ?? $displayPhone) ?></div>
                <?php
                $formattedAddress = h($shippingAddress ?: '-');
                $formattedAddress = preg_replace('/,\s*(Kabupaten|Kota)\s/i', ',<br>$1 ', $formattedAddress);
                ?>
                <div><?= $formattedAddress ?></div>
                <div>Kurir: <?= h(trim(($shipping['courier_name'] ?? '') . ' ' . ($shipping['courier_service'] ?? ''))) ?></div>
                
                <?php else: ?>
                    <div><?= h($sale['customer_address'] ?? '-') ?></div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- ITEMS TABLE -->
        <table class="invoice-table">
            <thead>
                <tr>
                    <th style="text-align:center; width:30px;">No</th>
                    <th style="text-align:left;">Barang</th>
                    <th style="text-align:center; width:100px;">Harga</th>
                    <th style="text-align:center; width:50px;">Qty</th>
                    <th style="text-align:right; width:120px;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $no = 1;
                foreach ($items as $item): 
                ?>
                <tr>
                    <td style="text-align:center;"><?= $no++ ?></td>
                    <td style="text-align:left;">
                        <?= h($item['product_name']) ?>
                        <?= $item['variation_name'] ? ' <small style="color:#666;">('.h($item['variation_name']).')</small>' : '' ?>
                        <?= (!empty($item['price_type']) && $item['price_type'] !== $salePriceType) ? ' <small style="background:#e0f2fe; color:#0369a1; padding:1px 4px; border-radius:3px;">['.h($item['price_type']).']</small>' : '' ?>
                    </td>
                    <td style="text-align:center;"><?= formatRupiah($item['unit_price']) ?></td>
                    <td style="text-align:center;"><?= $item['qty'] ?></td>
                    <td style="text-align:right;"><?= formatRupiah($item['subtotal']) ?></td>
                </tr>
                <?php endforeach; ?>
                
                <?php if ($totalRefund > 0): ?>
                <tr>
                    <td colspan="5" style="text-align:left; background: #fef2f2; color: #b91c1c; font-weight: bold; padding: 10px 6px;">RETUR PRODUK</td>
                </tr>
                <?php foreach ($returnedItems as $ri): ?>
                <tr style="background: #fef2f2; color: #b91c1c;">
                    <td style="text-align:center;">-</td>
                    <td style="text-align:left;">
                        <?= h($ri['product_name']) ?>
                        <?= $ri['variation_name'] ? ' <small>('.h($ri['variation_name']).')</small>' : '' ?>
                    </td>
                    <td style="text-align:center;"><?= formatRupiah($ri['unit_price']) ?></td>
                    <td style="text-align:center;">-<?= $ri['qty_returned'] ?></td>
                    <td style="text-align:right;">-<?= formatRupiah($ri['refund_subtotal']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
                
                <?php if ($shipping && $shipping['shipping_cost'] > 0): ?>
                <tr>
                    <td style="text-align:center;"><?= $no++ ?></td>
                    <td style="text-align:left;">Ongkos Kirim (<?= h($shipping['courier_name'] . ' ' . $shipping['courier_service']) ?>)</td>
                    <td style="text-align:center;"></td>
                    <td style="text-align:center;"></td>
                    <td style="text-align:right;"><?= formatRupiah($shipping['shipping_cost']) ?></td>
                </tr>
                <?php endif; ?>
                
                <?php if ($sale['discount_amount'] > 0 || $totalRefund > 0): ?>
                <tr>
                    <td colspan="5" style="text-align:right; border-top: 2px solid #ddd; padding-top: 10px; font-size: 13px;">
                        Subtotal: <?= formatRupiah($sale['total_amount']) ?><br>
                        <?php if ($sale['discount_amount'] > 0): ?>Diskon: -<?= formatRupiah($sale['discount_amount']) ?><br><?php endif; ?>
                        <?php if ($totalRefund > 0): ?><span style="color:red;">Total Retur: -<?= formatRupiah($totalRefund) ?></span><br><?php endif; ?>
                    </td>
                </tr>
                <?php endif; ?>
                <tr>
                    <td colspan="5" style="text-align:right; <?= empty($sale['discount_amount']) ? 'border-top: 2px solid #ddd; padding-top: 10px;' : '' ?> font-size: 14px;">
                        <strong>Total Tagihan: <?= formatRupiah($sale['grand_total']) ?></strong>
                    </td>
                </tr>
            </tbody>
        </table>
        
        <?php if ($sale['notes']): ?>
        <div style="margin-top: 15px; background: #f9fafb; padding: 10px; border-radius: 4px; border: 1px solid #eee;">
            <strong>Catatan:</strong><br>
            <?= nl2br(h($sale['notes'])) ?>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($type === 'thermal'): ?>
<script src="<?= ASSETS_URL ?>/js/bluetooth-printer.js?v=<?= time() ?>"></script>
<script>
const invoiceThermalData = <?= json_encode([
    'invoice_number' => $sale['invoice_number'],
    'store_name' => $storeName,
    'store_tagline' => $storeTagline,
    'store_address' => $storeAddress,
    'store_phone' => $storePhone,
    'cashier_name' => $cashierName,
    'date' => $sale['created_at'],
    'customer_name' => $shipping ? $shipping['recipient_name'] : $sale['display_customer_name'],
    'customer_type' => $customerPriceType,
    'price_type_name' => $salePriceType,
    'items' => array_map(function($i) {
        return [
            'product_name' => $i['product_name'],
            'variation_name' => $i['variation_name'],
            'price_type' => $i['price_type'] ?? '',
            'qty' => (int)$i['qty'],
            'unit_price' => (float)$i['unit_price'],
            'subtotal' => (float)$i['subtotal'],
            'discount_amount' => 0
        ];
    }, $items),
    'total_amount' => (float)$sale['total_amount'],
    'discount_amount' => (float)($sale['discount_amount'] ?? 0),
    'grand_total' => (float)$sale['grand_total'],
    'paid_amount' => (float)$bayar,
    'change' => (float)$kembali,
    'payment_method' => $sale['payment_method'] ?? 'Tunai',
    'is_debt' => $sale['status'] === 'Debt',
    'debt_amount' => (float)($sale['grand_total'] - $bayar),
    'receipt_footer' => $receiptFooter,
    'notes' => $sale['notes']
]) ?>;

async function printBluetoothInvoice() {
    if (!navigator.bluetooth) {
        alert('Browser Anda belum mendukung Web Bluetooth API. Silakan gunakan Google Chrome di PC (Windows/Mac) atau Android.');
        return;
    }
    const btn = document.getElementById('btnBtInvoice');
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Menghubungkan...';
    }
    try {
        await window.btPrinter.printReceipt(invoiceThermalData);
        alert('Struk berhasil dicetak ke printer Bluetooth!');
    } catch (err) {
        console.error(err);
        alert('Gagal cetak Bluetooth: ' + (err.message || err));
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = origHtml;
        }
    }
}

function printRawBtInvoice() {
    try {
        window.btPrinter.printRawBt(invoiceThermalData);
    } catch (err) {
        alert('Gagal membuka RawBT: ' + (err.message || err));
    }
}
</script>
<?php endif; ?>

</body>
</html>
