<?php
/**
 * Kasir Ibtidaiyah - Cetak Purchase Order (Surat Pesanan Pembelian)
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);

$db = Database::conn();
$poId = (int)($_GET['id'] ?? 0);

$stmt = $db->prepare("
    SELECT p.*, s.name as supplier_name, s.address as supplier_address, s.phone as supplier_phone, 
           s.contact_person as supplier_pic, u.full_name as admin_name
    FROM purchases p
    JOIN suppliers s ON p.supplier_id = s.id
    JOIN users u ON p.admin_id = u.id
    WHERE p.id = ?
");
$stmt->execute([$poId]);
$po = $stmt->fetch();

if (!$po) {
    die("Purchase Order tidak ditemukan.");
}

if (!function_exists('h')) {
    function h($str) {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8', false);
    }
}

$stmt = $db->prepare("
    SELECT pd.*, pr.name as product_name, pr.sku
    FROM purchase_details pd
    JOIN products pr ON pd.product_id = pr.id
    WHERE pd.purchase_id = ?
");
$stmt->execute([$poId]);
$items = $stmt->fetchAll();

$storeName = getSetting('store_name', APP_NAME);
$storeAddress = getSetting('store_address', 'Jl. Raya Sidogiri');
$storePhone = getSetting('store_phone', '-');
$storeEmail = getSetting('store_email', '');

$sLabel = ['Pending'=>'Menunggu Konfirmasi','Partial'=>'Diterima Sebagian','Completed'=>'Selesai','Cancelled'=>'Dibatalkan'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Order <?= h($po['po_number']) ?></title>
    <style>
        body { 
            background: #f0f2f5; 
            padding: 20px; 
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; 
            color: #333; 
        }
        .page { 
            max-width: 800px; 
            margin: auto; 
            background: #fff; 
            padding: 35px; 
            border: 1px solid #ccc; 
            font-size: 13px; 
            line-height: 20px; 
        }
        .header { 
            display: flex; 
            justify-content: space-between; 
            margin-bottom: 25px; 
            border-bottom: 2px solid #2d3748; 
            padding-bottom: 12px; 
        }
        .title { 
            font-size: 22px; 
            font-weight: bold; 
            text-transform: uppercase; 
            color: #1a202c;
            letter-spacing: 1px;
        }
        .meta-box {
            display: flex;
            justify-content: space-between;
            margin-bottom: 20px;
            gap: 20px;
        }
        .meta-col {
            flex: 1;
            background: #f8fafc;
            padding: 12px 15px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }
        .table { 
            width: 100%; 
            border-collapse: collapse; 
            margin-top: 15px; 
        }
        .table th, .table td { 
            border: 1px solid #cbd5e1; 
            padding: 8px 10px; 
            text-align: left; 
        }
        .table th { 
            background: #e2e8f0; 
            font-weight: bold; 
            text-align: center; 
            color: #1e293b;
        }
        .table td.center { text-align: center; }
        .table td.right { text-align: right; }
        .summary-table {
            width: 320px;
            margin-left: auto;
            margin-top: 15px;
            border-collapse: collapse;
        }
        .summary-table td {
            padding: 6px 10px;
        }
        .signature { 
            margin-top: 45px; 
            display: flex; 
            justify-content: space-between; 
            text-align: center; 
        }
        .sig-box { width: 200px; }
        .sig-name { 
            margin-top: 65px; 
            border-bottom: 1px solid #333; 
            padding-bottom: 4px; 
            font-weight: bold; 
        }
        .notes-box {
            margin-top: 20px;
            padding: 10px 12px;
            background: #fffbeb;
            border: 1px solid #fef3c7;
            border-radius: 6px;
            font-size: 12px;
        }
        .no-print {
            max-width: 800px;
            margin: 0 auto 15px auto;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        .btn {
            padding: 8px 16px;
            background: #2563eb;
            color: #fff;
            border: none;
            border-radius: 4px;
            font-weight: bold;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-secondary {
            background: #64748b;
        }
        @media print { 
            body { background: none; padding: 0; } 
            .page { border: none; padding: 0; } 
            .no-print { display: none; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <a href="javascript:window.close()" class="btn btn-secondary">Tutup</a>
        <button onclick="window.print()" class="btn">🖨️ Cetak / Simpan PDF</button>
    </div>

    <div class="page">
        <div class="header">
            <div>
                <strong style="font-size:16px; color:#0f172a;"><?= h($storeName) ?></strong><br>
                <?= nl2br(h($storeAddress)) ?><br>
                Telp: <?= h($storePhone) ?>
                <?php if ($storeEmail): ?> | Email: <?= h($storeEmail) ?><?php endif; ?>
            </div>
            <div style="text-align:right;">
                <div class="title">PURCHASE ORDER</div>
                <div style="font-size:12px; color:#64748b; margin-top:2px;">(Surat Pesanan Barang)</div>
                No. PO: <strong style="font-size:14px;"><?= h($po['po_number']) ?></strong><br>
                Tanggal: <strong><?= date('d/m/Y', strtotime($po['date'])) ?></strong><br>
                Status: <strong><?= $sLabel[$po['status']] ?? $po['status'] ?></strong>
            </div>
        </div>
        
        <div class="meta-box">
            <div class="meta-col">
                <strong style="color:#0f172a; text-transform:uppercase; font-size:11px;">Kepada (Supplier):</strong><br>
                <strong style="font-size:14px;"><?= h($po['supplier_name']) ?></strong><br>
                <?php if (!empty($po['supplier_pic'])): ?>
                    U.P.: <?= h($po['supplier_pic']) ?><br>
                <?php endif; ?>
                <?= nl2br(h($po['supplier_address'] ?? '-')) ?><br>
                Telp: <?= h($po['supplier_phone'] ?? '-') ?>
            </div>
            <div class="meta-col">
                <strong style="color:#0f172a; text-transform:uppercase; font-size:11px;">Informasi Pengiriman & Pembayaran:</strong><br>
                Alamat Kirim: <strong><?= h($storeName) ?></strong><br>
                Metode Bayar: <strong><?= h($po['payment_method'] ?? 'Tunai') ?></strong><br>
                Status Bayar: <strong><?= $po['payment_status'] === 'Paid' ? 'Lunas' : ($po['payment_status'] === 'Partial' ? 'DP / Sebagian' : 'Hutang / Belum Bayar') ?></strong><br>
                Dibuat Oleh: <?= h($po['admin_name']) ?>
            </div>
        </div>
        
        <table class="table">
            <thead>
                <tr>
                    <th width="5%">No</th>
                    <th width="20%">SKU</th>
                    <th width="45%">Nama Barang</th>
                    <th width="10%">Qty</th>
                    <th width="20%">Harga Satuan</th>
                    <th width="20%">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $grandTotal = 0;
                foreach ($items as $index => $item): 
                    $subtotal = $item['qty'] * $item['unit_cost'];
                    $grandTotal += $subtotal;
                ?>
                <tr>
                    <td class="center"><?= $index + 1 ?></td>
                    <td class="center"><code><?= h($item['sku']) ?></code></td>
                    <td><b><?= h($item['product_name']) ?></b></td>
                    <td class="center"><b><?= $item['qty'] ?></b></td>
                    <td class="right"><?= formatRupiah($item['unit_cost']) ?></td>
                    <td class="right"><b><?= formatRupiah($subtotal) ?></b></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <table class="summary-table">
            <tr style="border-top:2px solid #cbd5e1;">
                <td><strong>Total Pemesanan:</strong></td>
                <td class="right" style="font-size:15px; font-weight:bold; color:#0f172a;"><?= formatRupiah($grandTotal) ?></td>
            </tr>
            <?php if (($po['paid_amount'] ?? 0) > 0): ?>
            <tr>
                <td>Telah Dibayar (<?= h($po['payment_method'] ?? 'Tunai') ?>):</td>
                <td class="right" style="color:#16a34a; font-weight:bold;"><?= formatRupiah($po['paid_amount']) ?></td>
            </tr>
            <tr>
                <td><strong>Sisa Hutang:</strong></td>
                <td class="right" style="color:#dc2626; font-weight:bold;"><?= formatRupiah(max(0, $grandTotal - $po['paid_amount'])) ?></td>
            </tr>
            <?php endif; ?>
        </table>

        <?php if (!empty($po['notes'])): ?>
        <div class="notes-box">
            <strong>Catatan:</strong> <?= nl2br(h($po['notes'])) ?>
        </div>
        <?php endif; ?>
        
        <div class="signature">
            <div class="sig-box">
                Dibuat Oleh,<br>
                <strong><?= h($storeName) ?></strong>
                <div class="sig-name"><?= h($po['admin_name']) ?></div>
            </div>
            <div class="sig-box">
                Disetujui / Diterima Oleh,<br>
                <strong><?= h($po['supplier_name']) ?></strong>
                <div class="sig-name"><?= !empty($po['supplier_pic']) ? h($po['supplier_pic']) : '( .................................... )' ?></div>
            </div>
        </div>
    </div>
</body>
</html>
