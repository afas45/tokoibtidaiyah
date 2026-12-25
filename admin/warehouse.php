<?php
/**
 * Kasir Ibtidaiyah - Menu Gudang
 * Manajemen stok Gudang vs Rak Toko & mutasi antar lokasi
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);

$db = Database::conn();
ensureWarehouseSchema($db);

$pageTitle = 'Gudang';
$breadcrumbs = [['label' => 'Gudang']];

// =============================================
// GET: Download Template CSV Pindah Stok Massal
// =============================================
if (isset($_GET['action']) && $_GET['action'] === 'download_transfer_template') {
    $categoryId = (int)($_GET['category'] ?? 0);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=template_pindah_stok_' . date('Ymd_His') . '.csv');

    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($output, ['SKU', 'Nama Produk', 'Stok Gudang', 'Stok Rak Toko', 'Qty Pindah']);

    $whereTpl = "WHERE p.is_active = 1 AND pv.is_active = 1";
    $paramsTpl = [];
    if ($categoryId > 0) {
        $whereTpl .= " AND p.category_id = ?";
        $paramsTpl[] = $categoryId;
    }

    $stmtTpl = $db->prepare("
        SELECT pv.sku, pv.variation_name, COALESCE(pv.warehouse_stock, 0) AS warehouse_stock, pv.stock_qty,
               p.name AS product_name
        FROM product_variations pv
        JOIN products p ON p.id = pv.product_id
        $whereTpl
        ORDER BY p.name ASC, pv.id ASC
    ");
    $stmtTpl->execute($paramsTpl);
    while ($row = $stmtTpl->fetch()) {
        $showVar = !empty($row['variation_name']) && !in_array(strtolower($row['variation_name']), ['random', 'default'], true);
        $name = $row['product_name'] . ($showVar ? ' - ' . $row['variation_name'] : '');
        fputcsv($output, [$row['sku'], $name, (int)$row['warehouse_stock'], (int)$row['stock_qty'], '0']);
    }
    fclose($output);
    exit;
}

// =============================================
// AJAX: Detail Riwayat Mutasi
// =============================================
if (isset($_GET['action']) && $_GET['action'] === 'transfer_detail') {
    $transferId = (int)($_GET['id'] ?? 0);
    $stmt = $db->prepare("
        SELECT wti.*, pv.sku, pv.variation_name, p.name AS product_name
        FROM warehouse_transfer_items wti
        JOIN product_variations pv ON wti.product_variation_id = pv.id
        JOIN products p ON pv.product_id = p.id
        WHERE wti.transfer_id = ?
        ORDER BY p.name ASC, pv.id ASC
    ");
    $stmt->execute([$transferId]);
    jsonResponse(['success' => true, 'items' => $stmt->fetchAll()]);
}

// =============================================
// HANDLE POST ACTIONS
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $userId = $_SESSION['user_id'] ?? null;
    $returnTab = in_array($_POST['return_tab'] ?? '', ['stock', 'batch', 'history'], true) ? $_POST['return_tab'] : 'stock';

    if ($action === 'single_transfer') {
        $variationId = (int)($_POST['variation_id'] ?? 0);
        $direction = $_POST['direction'] ?? '';
        $qty = (int)($_POST['qty'] ?? 0);
        $note = sanitize($_POST['note'] ?? '');

        try {
            $db->beginTransaction();
            $transferNumber = generateTransferNumber();
            $db->prepare("INSERT INTO warehouse_transfers (transfer_number, direction, user_id, notes) VALUES (?, ?, ?, ?)")
               ->execute([$transferNumber, $direction, $userId, $note]);
            $transferId = (int)$db->lastInsertId();

            $res = transferStockItem($db, $variationId, $qty, $direction, $userId, $note, $transferId);
            $db->commit();

            $dirText = $direction === 'warehouse_to_shelf' ? 'Gudang → Rak Toko' : 'Rak Toko → Gudang';
            flashMessage('success', "Mutasi {$transferNumber} ({$dirText}) berhasil: {$res['label']} sebanyak {$qty} pcs.");
            logActivity('Mutasi Stok', 'Gudang', "{$transferNumber}: {$dirText} {$res['label']} ({$qty} pcs)");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flashMessage('error', $e->getMessage());
        }
        redirect(BASE_URL . '/admin/warehouse.php?tab=' . $returnTab);
    }

    if ($action === 'batch_transfer') {
        $direction = $_POST['direction'] ?? '';
        $note = sanitize($_POST['note'] ?? '');
        $qtyMap = $_POST['transfer_qty'] ?? [];

        try {
            if (!in_array($direction, ['warehouse_to_shelf', 'shelf_to_warehouse'], true)) {
                throw new Exception('Arah pemindahan stok tidak valid.');
            }

            $itemsToMove = [];
            foreach ($qtyMap as $varId => $rawQty) {
                $varId = (int)$varId;
                $q = (int)$rawQty;
                if ($varId > 0 && $q > 0) {
                    $itemsToMove[$varId] = $q;
                }
            }

            if (empty($itemsToMove)) {
                throw new Exception('Masukkan minimal 1 produk dengan jumlah pindah lebih dari 0.');
            }

            $db->beginTransaction();
            $transferNumber = generateTransferNumber();
            $db->prepare("INSERT INTO warehouse_transfers (transfer_number, direction, user_id, notes) VALUES (?, ?, ?, ?)")
               ->execute([$transferNumber, $direction, $userId, $note]);
            $transferId = (int)$db->lastInsertId();

            $totalMovedQty = 0;
            foreach ($itemsToMove as $varId => $q) {
                transferStockItem($db, $varId, $q, $direction, $userId, $note, $transferId);
                $totalMovedQty += $q;
            }
            $db->commit();

            $dirText = $direction === 'warehouse_to_shelf' ? 'Gudang → Rak Toko' : 'Rak Toko → Gudang';
            $itemCount = count($itemsToMove);
            flashMessage('success', "Mutasi massal {$transferNumber} ({$dirText}) berhasil: {$itemCount} item, total {$totalMovedQty} pcs.");
            logActivity('Mutasi Massal', 'Gudang', "{$transferNumber}: {$dirText} {$itemCount} item ({$totalMovedQty} pcs)");
            redirect(BASE_URL . '/admin/warehouse.php?tab=history');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flashMessage('error', $e->getMessage());
            redirect(BASE_URL . '/admin/warehouse.php?tab=batch');
        }
    }

    if ($action === 'import_batch_transfer') {
        $direction = $_POST['direction'] ?? '';
        $note = sanitize($_POST['note'] ?? '');

        try {
            if (!in_array($direction, ['warehouse_to_shelf', 'shelf_to_warehouse'], true)) {
                throw new Exception('Arah pemindahan stok tidak valid.');
            }
            if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Silakan pilih file CSV yang valid.');
            }

            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$handle) {
                throw new Exception('Gagal membaca file CSV.');
            }

            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            $firstLine = fgets($handle);
            if ($firstLine === false) {
                fclose($handle);
                throw new Exception('File CSV kosong.');
            }

            $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';
            rewind($handle);
            if ($bom === "\xEF\xBB\xBF") {
                fread($handle, 3);
            }

            $headers = fgetcsv($handle, 0, $delimiter);
            if ($headers === false) {
                fclose($handle);
                throw new Exception('Header CSV tidak terbaca.');
            }

            // Deteksi kolom SKU dan Qty Pindah secara fleksibel
            $skuCol = 0;
            $qtyCol = null;
            foreach ($headers as $idx => $colName) {
                $norm = strtolower(trim((string)$colName));
                if (in_array($norm, ['sku', 'sku varian', 'sku induk', 'kode'], true)) {
                    $skuCol = $idx;
                }
                if (strpos($norm, 'qty') !== false || strpos($norm, 'jumlah') !== false || strpos($norm, 'pindah') !== false) {
                    $qtyCol = $idx;
                }
            }
            if ($qtyCol === null) {
                // Fallback: template punya 5 kolom (SKU, Nama, Gudang, Rak, Qty Pindah) atau format singkat 2 kolom (SKU, Qty)
                $qtyCol = count($headers) >= 5 ? 4 : (count($headers) - 1);
            }

            $stmtFindVarSku = $db->prepare("
                SELECT pv.id
                FROM product_variations pv
                JOIN products p ON p.id = pv.product_id
                WHERE LOWER(TRIM(pv.sku)) = LOWER(TRIM(?)) AND pv.is_active = 1 AND p.is_active = 1
                LIMIT 1
            ");
            $stmtFindParentSku = $db->prepare("
                SELECT pv.id
                FROM product_variations pv
                JOIN products p ON p.id = pv.product_id
                WHERE LOWER(TRIM(p.sku)) = LOWER(TRIM(?)) AND pv.is_active = 1 AND p.is_active = 1
            ");

            $itemsToMove = [];
            $lineNum = 1;
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $lineNum++;
                if (empty($row) || (count($row) === 1 && trim((string)$row[0]) === '')) {
                    continue;
                }
                $sku = trim((string)($row[$skuCol] ?? ''));
                if ($sku === '' || strtolower($sku) === 'sku') {
                    continue;
                }

                $rawQty = trim((string)($row[$qtyCol] ?? ''));
                if ($rawQty === '') {
                    continue;
                }
                $qty = (int)str_replace(['.', ',', ' '], '', $rawQty);
                if ($qty <= 0) {
                    continue;
                }

                $stmtFindVarSku->execute([$sku]);
                $varId = $stmtFindVarSku->fetchColumn();
                if (!$varId) {
                    $stmtFindParentSku->execute([$sku]);
                    $matches = $stmtFindParentSku->fetchAll(PDO::FETCH_COLUMN);
                    if (count($matches) === 1) {
                        $varId = (int)$matches[0];
                    } elseif (count($matches) > 1) {
                        fclose($handle);
                        throw new Exception("Baris {$lineNum}: SKU '{$sku}' memiliki lebih dari 1 varian, gunakan SKU varian spesifik.");
                    }
                }

                if (!$varId) {
                    fclose($handle);
                    throw new Exception("Baris {$lineNum}: Produk dengan SKU '{$sku}' tidak ditemukan atau nonaktif.");
                }

                $varId = (int)$varId;
                $itemsToMove[$varId] = ($itemsToMove[$varId] ?? 0) + $qty;
            }
            fclose($handle);

            if (empty($itemsToMove)) {
                throw new Exception('Tidak ada baris dengan Qty Pindah lebih dari 0 pada file CSV.');
            }

            $db->beginTransaction();
            $transferNumber = generateTransferNumber();
            $finalNote = $note !== '' ? $note : 'Import CSV mutasi massal';
            $db->prepare("INSERT INTO warehouse_transfers (transfer_number, direction, user_id, notes) VALUES (?, ?, ?, ?)")
               ->execute([$transferNumber, $direction, $userId, $finalNote]);
            $transferId = (int)$db->lastInsertId();

            $totalMovedQty = 0;
            foreach ($itemsToMove as $varId => $q) {
                transferStockItem($db, $varId, $q, $direction, $userId, $finalNote, $transferId);
                $totalMovedQty += $q;
            }
            $db->commit();

            $dirText = $direction === 'warehouse_to_shelf' ? 'Gudang → Rak Toko' : 'Rak Toko → Gudang';
            $itemCount = count($itemsToMove);
            flashMessage('success', "Import mutasi {$transferNumber} ({$dirText}) berhasil: {$itemCount} item, total {$totalMovedQty} pcs.");
            logActivity('Import Mutasi', 'Gudang', "{$transferNumber}: {$dirText} {$itemCount} item ({$totalMovedQty} pcs)");
            redirect(BASE_URL . '/admin/warehouse.php?tab=history');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flashMessage('error', $e->getMessage());
            redirect(BASE_URL . '/admin/warehouse.php?tab=batch');
        }
    }

    if ($action === 'adjust_warehouse') {
        $variationId = (int)($_POST['variation_id'] ?? 0);
        $adjustMode = $_POST['adjust_mode'] ?? 'add';
        $qty = max(0, (int)($_POST['qty'] ?? 0));
        $note = sanitize($_POST['note'] ?? '');

        try {
            $db->beginTransaction();
            $stmt = $db->prepare("
                SELECT pv.id, COALESCE(pv.warehouse_stock, 0) AS warehouse_stock, p.name AS product_name, pv.variation_name
                FROM product_variations pv
                JOIN products p ON p.id = pv.product_id
                WHERE pv.id = ?
                FOR UPDATE
            ");
            $stmt->execute([$variationId]);
            $var = $stmt->fetch();
            if (!$var) {
                throw new Exception('Produk tidak ditemukan.');
            }

            $whBefore = (int)$var['warehouse_stock'];
            if ($adjustMode === 'add') {
                if ($qty <= 0) throw new Exception('Jumlah penambahan harus lebih dari 0.');
                $whAfter = $whBefore + $qty;
                $changeType = 'restok';
                $defaultNote = 'Tambah stok gudang';
            } elseif ($adjustMode === 'sub') {
                if ($qty <= 0) throw new Exception('Jumlah pengurangan harus lebih dari 0.');
                if ($qty > $whBefore) throw new Exception("Jumlah pengurangan melebihi stok gudang saat ini ({$whBefore}).");
                $whAfter = $whBefore - $qty;
                $changeType = 'adjustment';
                $defaultNote = 'Pengurangan stok gudang';
            } else {
                $whAfter = $qty;
                $changeType = 'opname';
                $defaultNote = 'Penyesuaian stok gudang';
            }

            $db->prepare("UPDATE product_variations SET warehouse_stock = ? WHERE id = ?")
               ->execute([$whAfter, $variationId]);

            $diff = $whAfter - $whBefore;
            if ($diff !== 0) {
                $db->prepare("
                    INSERT INTO stock_logs (product_variation_id, location, qty_change, qty_before, qty_after, change_type, note, created_by)
                    VALUES (?, 'gudang', ?, ?, ?, ?, ?, ?)
                ")->execute([$variationId, $diff, $whBefore, $whAfter, $changeType, $note ?: $defaultNote, $userId]);
            }

            $db->commit();
            $label = $var['product_name'] . ($var['variation_name'] ? ' (' . $var['variation_name'] . ')' : '');
            flashMessage('success', "Stok gudang {$label} diperbarui: {$whBefore} → {$whAfter} pcs.");
            logActivity('Atur Stok Gudang', 'Gudang', "{$label}: {$whBefore} -> {$whAfter}");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            flashMessage('error', $e->getMessage());
        }
        redirect(BASE_URL . '/admin/warehouse.php?tab=stock');
    }
}

// =============================================
// QUERY STATS & DATA
// =============================================
$tab = in_array($_GET['tab'] ?? '', ['stock', 'batch', 'history'], true) ? $_GET['tab'] : 'stock';
$search = sanitize($_GET['search'] ?? '');
$filterCategory = (int)($_GET['category'] ?? 0);
$stockFilter = sanitize($_GET['stock_filter'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, (int)($_GET['limit'] ?? 20));

$stats = $db->query("
    SELECT
        COALESCE(SUM(COALESCE(pv.warehouse_stock, 0)), 0) AS total_warehouse,
        COALESCE(SUM(pv.stock_qty), 0) AS total_shelf,
        COALESCE(SUM(COALESCE(pv.warehouse_stock, 0) + pv.stock_qty), 0) AS total_ecommerce,
        (SELECT COUNT(*) FROM warehouse_transfers WHERE DATE(created_at) = CURDATE()) AS today_transfers
    FROM product_variations pv
    JOIN products p ON p.id = pv.product_id
    WHERE p.is_active = 1 AND pv.is_active = 1
")->fetch();

$categories = $db->query("SELECT id, name, parent_id FROM categories ORDER BY sort_order ASC, name ASC")->fetchAll();

// Filter untuk tab stock & batch
$where = "WHERE p.is_active = 1 AND pv.is_active = 1";
$params = [];
if ($search && $tab === 'stock') {
    $where .= " AND (p.name LIKE ? OR p.sku LIKE ? OR pv.sku LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
if ($filterCategory > 0 && in_array($tab, ['stock', 'batch'], true)) {
    $where .= " AND p.category_id = ?";
    $params[] = $filterCategory;
}
if ($tab === 'stock') {
    if ($stockFilter === 'wh_available') {
        $where .= " AND COALESCE(pv.warehouse_stock, 0) > 0";
    } elseif ($stockFilter === 'wh_empty') {
        $where .= " AND COALESCE(pv.warehouse_stock, 0) <= 0";
    } elseif ($stockFilter === 'rack_low') {
        $where .= " AND pv.stock_qty < 5";
    } elseif ($stockFilter === 'rack_empty') {
        $where .= " AND pv.stock_qty <= 0";
    }
}

$rows = [];
$pagination = null;
$totalItems = 0;

if ($tab === 'stock') {
    $cntStmt = $db->prepare("
        SELECT COUNT(*)
        FROM product_variations pv
        JOIN products p ON pv.product_id = p.id
        $where
    ");
    $cntStmt->execute($params);
    $totalItems = (int)$cntStmt->fetchColumn();
    $pagination = getPagination($totalItems, $page, $perPage);

    $stmt = $db->prepare("
        SELECT pv.id AS var_id, pv.sku AS var_sku, pv.variation_name, pv.stock_qty,
               COALESCE(pv.warehouse_stock, 0) AS warehouse_stock, pv.image AS var_image,
               p.id AS product_id, p.name AS product_name, p.sku AS parent_sku, p.image AS product_image,
               c.name AS category_name
        FROM product_variations pv
        JOIN products p ON pv.product_id = p.id
        LEFT JOIN categories c ON p.category_id = c.id
        $where
        ORDER BY p.name ASC, pv.id ASC
        LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} elseif ($tab === 'batch') {
    $stmt = $db->prepare("
        SELECT pv.id AS var_id, pv.sku AS var_sku, pv.variation_name, pv.stock_qty,
               COALESCE(pv.warehouse_stock, 0) AS warehouse_stock,
               p.name AS product_name, p.sku AS parent_sku,
               c.name AS category_name
        FROM product_variations pv
        JOIN products p ON pv.product_id = p.id
        LEFT JOIN categories c ON p.category_id = c.id
        $where
        ORDER BY p.name ASC, pv.id ASC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$transfers = [];
if ($tab === 'history') {
    $transfers = $db->query("
        SELECT wt.*, u.full_name AS user_name,
               (SELECT COUNT(*) FROM warehouse_transfer_items wti WHERE wti.transfer_id = wt.id) AS item_count,
               (SELECT COALESCE(SUM(qty), 0) FROM warehouse_transfer_items wti WHERE wti.transfer_id = wt.id) AS total_qty
        FROM warehouse_transfers wt
        LEFT JOIN users u ON wt.user_id = u.id
        ORDER BY wt.created_at DESC
        LIMIT 100
    ")->fetchAll();
}

include INCLUDES_PATH . '/header.php';
?>

<style>
.wh-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 10px;
    border-radius: 999px;
    font-weight: 700;
    font-size: 0.8rem;
}
.wh-pill-gudang { background: #eff6ff; color: #1d4ed8; }
.wh-pill-rak { background: #f0fdf4; color: #15803d; }
.wh-pill-rak-low { background: #fef3c7; color: #b45309; }
.wh-pill-rak-empty { background: #fef2f2; color: #dc2626; }
.wh-pill-total { background: #f3f4f6; color: #1f2937; }
.dir-card {
    flex: 1;
    min-width: 220px;
    border: 2px solid var(--border-color);
    border-radius: var(--border-radius);
    padding: 12px 16px;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 10px;
    background: #fff;
    transition: all 0.2s;
}
.dir-card.active {
    border-color: var(--primary-600);
    background: var(--primary-50);
}
</style>

<!-- Summary Cards -->
<div class="stats-grid" style="margin-bottom: 20px;">
    <div class="stat-card info">
        <div class="stat-icon info">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21V8l9-4 9 4v13"/><path d="M13 13h4v8H7v-6h6"/><path d="M7 21v-4"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Stok Gudang</div>
            <div class="stat-value"><?= formatNumber($stats['total_warehouse']) ?></div>
            <div class="stat-change">pcs tersimpan</div>
        </div>
    </div>

    <div class="stat-card success">
        <div class="stat-icon success">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3h18v18H3z"/><path d="M3 9h18"/><path d="M3 15h18"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Stok Rak Toko (Kasir)</div>
            <div class="stat-value"><?= formatNumber($stats['total_shelf']) ?></div>
            <div class="stat-change">pcs siap jual di toko</div>
        </div>
    </div>

    <div class="stat-card primary">
        <div class="stat-icon primary">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Stok E-Commerce</div>
            <div class="stat-value"><?= formatNumber($stats['total_ecommerce']) ?></div>
            <div class="stat-change">Gudang + Rak Toko</div>
        </div>
    </div>

    <div class="stat-card gold">
        <div class="stat-icon gold">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Mutasi Hari Ini</div>
            <div class="stat-value"><?= formatNumber($stats['today_transfers']) ?></div>
            <div class="stat-change">transaksi pindah stok</div>
        </div>
    </div>
</div>

<!-- Tabs -->
<div class="chart-tabs mb-16" style="display:inline-flex; flex-wrap:wrap;">
    <a href="?tab=stock" class="chart-tab <?= $tab === 'stock' ? 'active' : '' ?>" style="text-decoration:none;">Stok Gudang & Rak</a>
    <a href="?tab=batch" class="chart-tab <?= $tab === 'batch' ? 'active' : '' ?>" style="text-decoration:none;">Pindah Stok Massal</a>
    <a href="?tab=history" class="chart-tab <?= $tab === 'history' ? 'active' : '' ?>" style="text-decoration:none;">Riwayat Mutasi</a>
</div>

<?php if ($tab === 'stock'): ?>
<!-- ========================= -->
<!-- TAB 1: STOK GUDANG & RAK -->
<!-- ========================= -->
<div class="toolbar">
    <form method="GET" style="display:flex; gap:8px; align-items:center; flex:1; flex-wrap:wrap;">
        <input type="hidden" name="tab" value="stock">
        <div class="search-box" style="flex:1; min-width:200px; max-width:280px;">
            <svg class="search-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
            <input type="text" name="search" class="form-control" placeholder="Cari produk atau SKU..." value="<?= htmlspecialchars($search) ?>" onchange="this.form.submit()">
        </div>
        <select name="category" class="form-control" style="width:180px;" onchange="this.form.submit()">
            <option value="0">Semua Kategori</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= $cat['id'] ?>" <?= $filterCategory === (int)$cat['id'] ? 'selected' : '' ?>>
                    <?= $cat['parent_id'] ? '&nbsp;&nbsp;— ' : '' ?><?= htmlspecialchars($cat['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="stock_filter" class="form-control" style="width:180px;" onchange="this.form.submit()">
            <option value="">Semua Kondisi Stok</option>
            <option value="wh_available" <?= $stockFilter === 'wh_available' ? 'selected' : '' ?>>Ada Stok di Gudang</option>
            <option value="wh_empty" <?= $stockFilter === 'wh_empty' ? 'selected' : '' ?>>Stok Gudang Kosong</option>
            <option value="rack_low" <?= $stockFilter === 'rack_low' ? 'selected' : '' ?>>Rak Menipis (&lt; 5)</option>
            <option value="rack_empty" <?= $stockFilter === 'rack_empty' ? 'selected' : '' ?>>Rak Toko Kosong</option>
        </select>
        <?php if ($search || $filterCategory || $stockFilter): ?>
            <a href="?tab=stock" class="btn btn-outline">Reset</a>
        <?php endif; ?>
        <noscript><button type="submit" class="btn btn-primary">Filter</button></noscript>
    </form>
</div>

<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Produk</th>
                        <th>SKU</th>
                        <th>Kategori</th>
                        <th style="text-align:center;">Stok Gudang</th>
                        <th style="text-align:center;">Stok Rak Toko</th>
                        <th style="text-align:center;">Total (E-Commerce)</th>
                        <th style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="7" class="text-center text-muted" style="padding:40px;">Tidak ada data produk.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r):
                            $wh = (int)$r['warehouse_stock'];
                            $rak = (int)$r['stock_qty'];
                            $total = $wh + $rak;
                            $rakClass = $rak <= 0 ? 'wh-pill-rak-empty' : ($rak < 5 ? 'wh-pill-rak-low' : 'wh-pill-rak');
                            $dispImg = !empty($r['var_image']) ? $r['var_image'] : $r['product_image'];
                            $showVar = !empty($r['variation_name']) && !in_array(strtolower($r['variation_name']), ['random', 'default'], true);
                            $payload = [
                                'var_id' => (int)$r['var_id'],
                                'name' => $r['product_name'] . ($showVar ? ' (' . $r['variation_name'] . ')' : ''),
                                'sku' => $r['var_sku'],
                                'wh' => $wh,
                                'rak' => $rak,
                            ];
                        ?>
                        <tr>
                            <td>
                                <div class="product-cell">
                                    <?php if ($dispImg): ?>
                                        <img src="<?= BASE_URL . '/' . htmlspecialchars($dispImg) ?>" class="product-img" alt="">
                                    <?php else: ?>
                                        <div class="product-img" style="display:flex;align-items:center;justify-content:center;background:var(--primary-50);color:var(--primary-400);">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                        </div>
                                    <?php endif; ?>
                                    <div>
                                        <div class="text-bold"><?= htmlspecialchars($r['product_name']) ?></div>
                                        <?php if ($showVar): ?>
                                            <div class="text-xs text-muted"><?= htmlspecialchars($r['variation_name']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td><code><?= htmlspecialchars($r['parent_sku'] ?: $r['var_sku']) ?></code></td>
                            <td><?= htmlspecialchars($r['category_name'] ?? '-') ?></td>
                            <td style="text-align:center;">
                                <span class="wh-pill wh-pill-gudang"><?= formatNumber($wh) ?> pcs</span>
                            </td>
                            <td style="text-align:center;">
                                <span class="wh-pill <?= $rakClass ?>"><?= formatNumber($rak) ?> pcs</span>
                            </td>
                            <td style="text-align:center;">
                                <span class="wh-pill wh-pill-total"><?= formatNumber($total) ?> pcs</span>
                            </td>
                            <td style="text-align:center;">
                                <div style="display:flex; gap:6px; justify-content:center; flex-wrap:nowrap;">
                                    <button type="button" class="btn btn-sm btn-primary"
                                        title="Pindahkan stok dari Gudang ke Rak Toko"
                                        <?= $wh <= 0 ? 'disabled' : '' ?>
                                        onclick='openSingleTransfer(<?= htmlspecialchars(json_encode($payload), ENT_QUOTES) ?>, "warehouse_to_shelf")'>
                                        → Rak
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline"
                                        title="Tarik stok dari Rak Toko ke Gudang"
                                        <?= $rak <= 0 ? 'disabled' : '' ?>
                                        onclick='openSingleTransfer(<?= htmlspecialchars(json_encode($payload), ENT_QUOTES) ?>, "shelf_to_warehouse")'>
                                        → Gudang
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline"
                                        title="Tambah / Sesuaikan Stok Gudang"
                                        onclick='openAdjustWarehouse(<?= htmlspecialchars(json_encode($payload), ENT_QUOTES) ?>)'>
                                        Atur Gudang
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($pagination): ?>
    <div class="card-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <div class="text-sm text-muted">
            Menampilkan <strong><?= count($rows) ?></strong> dari <strong><?= number_format($totalItems) ?></strong> item
        </div>
        <?= renderPagination($pagination, BASE_URL . '/admin/warehouse.php') ?>
    </div>
    <?php endif; ?>
</div>

<?php elseif ($tab === 'batch'): ?>
<!-- ========================= -->
<!-- TAB 2: PINDAH STOK MASSAL -->
<!-- ========================= -->
<div class="card mb-16">
    <div class="card-body" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <form method="GET" style="display:flex; gap:10px; align-items:center; flex:1; flex-wrap:wrap;">
            <input type="hidden" name="tab" value="batch">
            <select name="category" class="form-control" style="max-width:240px;" onchange="this.form.submit()">
                <option value="0">Semua Kategori</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= $cat['id'] ?>" <?= $filterCategory === (int)$cat['id'] ? 'selected' : '' ?>>
                        <?= $cat['parent_id'] ? '&nbsp;&nbsp;— ' : '' ?><?= htmlspecialchars($cat['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="text" id="batchSearchInput" class="form-control" placeholder="Ketik nama produk atau SKU untuk menyaring..." style="max-width:320px;" oninput="filterBatchRows(this.value)">
        </form>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="?action=download_transfer_template<?= $filterCategory ? '&category=' . $filterCategory : '' ?>" class="btn btn-outline" title="Download Template CSV Pindah Stok">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Template CSV
            </a>
            <button type="button" class="btn btn-primary" onclick="openImportBatchModal()">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                Import CSV
            </button>
        </div>
    </div>
</div>

<form method="POST" onsubmit="return validateBatchTransfer()">
    <input type="hidden" name="action" value="batch_transfer">
    <input type="hidden" name="return_tab" value="batch">

    <div class="card mb-16">
        <div class="card-body">
            <div class="form-label" style="margin-bottom:8px;">Pilih Arah Pemindahan Stok</div>
            <div style="display:flex; gap:12px; flex-wrap:wrap; margin-bottom:14px;">
                <label class="dir-card active" id="dirCardToShelf">
                    <input type="radio" name="direction" value="warehouse_to_shelf" checked onchange="updateBatchDirection()">
                    <div>
                        <div class="text-bold">Gudang → Rak Toko</div>
                        <div class="text-xs text-muted">Ambil stok dari gudang untuk mengisi rak kasir</div>
                    </div>
                </label>
                <label class="dir-card" id="dirCardToWarehouse">
                    <input type="radio" name="direction" value="shelf_to_warehouse" onchange="updateBatchDirection()">
                    <div>
                        <div class="text-bold">Rak Toko → Gudang</div>
                        <div class="text-xs text-muted">Kembalikan kelebihan stok rak kasir ke gudang</div>
                    </div>
                </label>
            </div>
            <div class="form-group mb-0">
                <label class="form-label">Catatan Mutasi (Opsional)</label>
                <input type="text" name="note" class="form-control" placeholder="Contoh: Isi ulang rak pagi / Retur rak ke gudang">
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <h3 class="card-title">Daftar Produk</h3>
            <button type="submit" class="btn btn-primary">Proses Pemindahan Stok</button>
        </div>
        <div class="card-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table" id="batchTable">
                    <thead>
                        <tr>
                            <th>Produk</th>
                            <th>SKU</th>
                            <th style="text-align:center;">Stok Gudang</th>
                            <th style="text-align:center;">Stok Rak Toko</th>
                            <th style="text-align:center; width:140px;">Qty Pindah</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r):
                            $wh = (int)$r['warehouse_stock'];
                            $rak = (int)$r['stock_qty'];
                            $showVar = !empty($r['variation_name']) && !in_array(strtolower($r['variation_name']), ['random', 'default'], true);
                            $searchKey = strtolower(($r['parent_sku'] ?: $r['var_sku']) . ' ' . $r['product_name'] . ' ' . ($r['variation_name'] ?? ''));
                        ?>
                        <tr data-search="<?= htmlspecialchars($searchKey) ?>">
                            <td>
                                <span class="text-bold"><?= htmlspecialchars($r['product_name']) ?></span>
                                <?php if ($showVar): ?>
                                    <span class="text-muted"> — <?= htmlspecialchars($r['variation_name']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><code><?= htmlspecialchars($r['parent_sku'] ?: $r['var_sku']) ?></code></td>
                            <td style="text-align:center;"><span class="wh-pill wh-pill-gudang"><?= formatNumber($wh) ?></span></td>
                            <td style="text-align:center;"><span class="wh-pill wh-pill-rak"><?= formatNumber($rak) ?></span></td>
                            <td style="text-align:center;">
                                <input type="number"
                                       name="transfer_qty[<?= (int)$r['var_id'] ?>]"
                                       class="form-control batch-qty-input"
                                       value="0"
                                       min="0"
                                       max="<?= $wh ?>"
                                       data-wh="<?= $wh ?>"
                                       data-rak="<?= $rak ?>"
                                       style="width:100px; text-align:center; margin:0 auto;"
                                       <?= $wh <= 0 ? 'disabled' : '' ?>>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer" style="display:flex; justify-content:flex-end;">
            <button type="submit" class="btn btn-primary">Proses Pemindahan Stok</button>
        </div>
    </div>
</form>

<?php else: ?>
<!-- ========================= -->
<!-- TAB 3: RIWAYAT MUTASI -->
<!-- ========================= -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Riwayat Mutasi Gudang ↔ Rak Toko</h3>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>No. Mutasi</th>
                        <th>Tanggal</th>
                        <th>Arah</th>
                        <th style="text-align:center;">Jumlah Item</th>
                        <th style="text-align:center;">Total Qty</th>
                        <th>Petugas</th>
                        <th>Catatan</th>
                        <th style="text-align:center;">Detail</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($transfers)): ?>
                        <tr><td colspan="8" class="text-center text-muted" style="padding:40px;">Belum ada riwayat mutasi stok.</td></tr>
                    <?php else: ?>
                        <?php foreach ($transfers as $tr): ?>
                        <tr>
                            <td><code class="text-bold"><?= htmlspecialchars($tr['transfer_number']) ?></code></td>
                            <td class="text-sm"><?= formatTanggal($tr['created_at'], true) ?></td>
                            <td>
                                <?php if ($tr['direction'] === 'warehouse_to_shelf'): ?>
                                    <span class="badge badge-success">Gudang → Rak Toko</span>
                                <?php else: ?>
                                    <span class="badge badge-info">Rak Toko → Gudang</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;"><?= (int)$tr['item_count'] ?> item</td>
                            <td style="text-align:center;" class="text-bold"><?= formatNumber($tr['total_qty']) ?> pcs</td>
                            <td><?= htmlspecialchars($tr['user_name'] ?? 'Sistem') ?></td>
                            <td class="text-sm text-muted"><?= htmlspecialchars($tr['notes'] ?: '-') ?></td>
                            <td style="text-align:center;">
                                <button type="button" class="btn btn-sm btn-outline" onclick='openTransferDetail(<?= (int)$tr["id"] ?>, <?= json_encode($tr["transfer_number"]) ?>, <?= json_encode($tr["direction"]) ?>)'>
                                    Lihat
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Single Transfer -->
<div class="modal-overlay" id="modalSingleTransfer">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header">
            <h3 class="modal-title" id="singleTransferTitle">Pindah Stok</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalSingleTransfer')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="single_transfer">
            <input type="hidden" name="return_tab" value="stock">
            <input type="hidden" name="variation_id" id="stVarId">
            <input type="hidden" name="direction" id="stDirection">
            <div class="modal-body">
                <div style="background:var(--gray-50); border:1px solid var(--border-color); border-radius:8px; padding:12px; margin-bottom:14px;">
                    <div class="text-bold" id="stProdName"></div>
                    <div style="display:flex; gap:12px; margin-top:8px; font-size:0.85rem;">
                        <span>Gudang: <strong id="stWhStock">0</strong> pcs</span>
                        <span>Rak Toko: <strong id="stRakStock">0</strong> pcs</span>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Jumlah Pindah <span class="required">*</span></label>
                    <input type="number" name="qty" id="stQty" class="form-control" min="1" value="1" required>
                    <span class="form-hint" id="stQtyHint"></span>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label">Catatan (Opsional)</label>
                    <input type="text" name="note" class="form-control" placeholder="Contoh: Pengisian rak display">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalSingleTransfer')">Batal</button>
                <button type="submit" class="btn btn-primary">Pindahkan Stok</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Adjust Warehouse Stock -->
<div class="modal-overlay" id="modalAdjustWarehouse">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header">
            <h3 class="modal-title">Atur Stok Gudang</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalAdjustWarehouse')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="adjust_warehouse">
            <input type="hidden" name="variation_id" id="adjVarId">
            <div class="modal-body">
                <div style="background:var(--gray-50); border:1px solid var(--border-color); border-radius:8px; padding:12px; margin-bottom:14px;">
                    <div class="text-bold" id="adjProdName"></div>
                    <div class="text-sm text-muted" style="margin-top:4px;">
                        Stok Gudang Saat Ini: <strong id="adjCurrentWh">0</strong> pcs
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Jenis Penyesuaian</label>
                    <select name="adjust_mode" id="adjMode" class="form-control" onchange="updateAdjustHint()">
                        <option value="add">Tambah Stok Gudang (+)</option>
                        <option value="sub">Kurangi Stok Gudang (-)</option>
                        <option value="set">Atur Stok Aktual (Opname Gudang)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Jumlah (pcs) <span class="required">*</span></label>
                    <input type="number" name="qty" id="adjQty" class="form-control" min="0" value="0" required>
                    <span class="form-hint" id="adjHint">Stok akan ditambahkan ke stok gudang saat ini.</span>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label">Keterangan</label>
                    <input type="text" name="note" class="form-control" placeholder="Contoh: Stok awal gudang / Penyesuaian fisik">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalAdjustWarehouse')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Stok Gudang</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Import CSV Pindah Stok Massal -->
<div class="modal-overlay" id="modalImportBatchTransfer">
    <div class="modal" style="max-width:520px;">
        <div class="modal-header">
            <h3 class="modal-title">Import Pindah Stok Massal (CSV)</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalImportBatchTransfer')">&times;</button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="import_batch_transfer">
            <div class="modal-body">
                <div style="background:var(--info-bg); border-radius:var(--border-radius-sm); padding:12px 14px; margin-bottom:16px; border-left:3px solid var(--info); font-size:0.82rem;">
                    <strong style="color:var(--info);">Format CSV:</strong><br>
                    Gunakan kolom <code>SKU | Nama Produk | Stok Gudang | Stok Rak Toko | Qty Pindah</code> (atau cukup 2 kolom: <code>SKU | Qty Pindah</code>). Baris dengan <code>Qty Pindah</code> kosong atau <code>0</code> otomatis dilewati.<br>
                    <div style="margin-top:8px;">
                        <a href="?action=download_transfer_template<?= $filterCategory ? '&category=' . $filterCategory : '' ?>" style="color:var(--info); font-weight:600; display:inline-flex; align-items:center; gap:5px;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            Download Template CSV (Sudah Terisi Daftar Produk)
                        </a>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Arah Pemindahan Stok <span class="required">*</span></label>
                    <select name="direction" id="importBatchDirection" class="form-control" required>
                        <option value="warehouse_to_shelf">Gudang → Rak Toko</option>
                        <option value="shelf_to_warehouse">Rak Toko → Gudang</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Pilih File CSV (.csv) <span class="required">*</span></label>
                    <input type="file" name="csv_file" class="form-control" accept=".csv,text/csv" required>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label">Catatan Mutasi (Opsional)</label>
                    <input type="text" name="note" class="form-control" placeholder="Contoh: Import mutasi stok pagi">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalImportBatchTransfer')">Batal</button>
                <button type="submit" class="btn btn-primary">Proses Import &amp; Pindahkan</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Detail Mutasi -->
<div class="modal-overlay" id="modalTransferDetail">
    <div class="modal" style="max-width:650px;">
        <div class="modal-header">
            <h3 class="modal-title">Detail Mutasi: <span id="tdTitle"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('modalTransferDetail')">&times;</button>
        </div>
        <div class="modal-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table" style="margin:0;">
                    <thead>
                        <tr>
                            <th>Produk</th>
                            <th>SKU</th>
                            <th style="text-align:center;">Qty Pindah</th>
                            <th style="text-align:center;">Gudang</th>
                            <th style="text-align:center;">Rak Toko</th>
                        </tr>
                    </thead>
                    <tbody id="tdTbody"></tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('modalTransferDetail')">Tutup</button>
        </div>
    </div>
</div>

<script>
function openSingleTransfer(data, direction) {
    document.getElementById('stVarId').value = data.var_id;
    document.getElementById('stDirection').value = direction;
    document.getElementById('stProdName').textContent = data.name;
    document.getElementById('stWhStock').textContent = data.wh;
    document.getElementById('stRakStock').textContent = data.rak;

    const maxQty = direction === 'warehouse_to_shelf' ? data.wh : data.rak;
    const qtyInput = document.getElementById('stQty');
    qtyInput.max = maxQty;
    qtyInput.value = maxQty > 0 ? 1 : 0;

    if (direction === 'warehouse_to_shelf') {
        document.getElementById('singleTransferTitle').textContent = 'Pindah Stok: Gudang → Rak Toko';
        document.getElementById('stQtyHint').textContent = `Maksimal sesuai stok gudang: ${maxQty} pcs`;
    } else {
        document.getElementById('singleTransferTitle').textContent = 'Tarik Stok: Rak Toko → Gudang';
        document.getElementById('stQtyHint').textContent = `Maksimal sesuai stok rak toko: ${maxQty} pcs`;
    }
    openModal('modalSingleTransfer');
}

let _adjCurWh = 0;
function openAdjustWarehouse(data) {
    _adjCurWh = data.wh;
    document.getElementById('adjVarId').value = data.var_id;
    document.getElementById('adjProdName').textContent = data.name;
    document.getElementById('adjCurrentWh').textContent = data.wh;
    document.getElementById('adjMode').value = 'add';
    document.getElementById('adjQty').value = '';
    updateAdjustHint();
    openModal('modalAdjustWarehouse');
}

function updateAdjustHint() {
    const mode = document.getElementById('adjMode').value;
    const qtyEl = document.getElementById('adjQty');
    const hintEl = document.getElementById('adjHint');
    if (mode === 'add') {
        qtyEl.min = 1;
        qtyEl.removeAttribute('max');
        hintEl.textContent = 'Jumlah akan ditambahkan ke stok gudang saat ini.';
    } else if (mode === 'sub') {
        qtyEl.min = 1;
        qtyEl.max = _adjCurWh;
        hintEl.textContent = `Maksimal pengurangan: ${_adjCurWh} pcs.`;
    } else {
        qtyEl.min = 0;
        qtyEl.removeAttribute('max');
        qtyEl.value = _adjCurWh;
        hintEl.textContent = 'Stok gudang akan diset menjadi angka yang dimasukkan.';
    }
}

function updateBatchDirection() {
    const dir = document.querySelector('input[name="direction"]:checked').value;
    document.getElementById('dirCardToShelf').classList.toggle('active', dir === 'warehouse_to_shelf');
    document.getElementById('dirCardToWarehouse').classList.toggle('active', dir === 'shelf_to_warehouse');

    document.querySelectorAll('.batch-qty-input').forEach(inp => {
        const max = dir === 'warehouse_to_shelf' ? parseInt(inp.dataset.wh || 0) : parseInt(inp.dataset.rak || 0);
        inp.max = max;
        inp.disabled = max <= 0;
        if (max <= 0 || parseInt(inp.value || 0) > max) {
            inp.value = 0;
        }
    });
}

function filterBatchRows(q) {
    const term = (q || '').trim().toLowerCase();
    document.querySelectorAll('#batchTable tbody tr[data-search]').forEach(tr => {
        tr.style.display = tr.dataset.search.includes(term) ? '' : 'none';
    });
}

function openImportBatchModal() {
    const activeDir = document.querySelector('input[name="direction"]:checked');
    const dirSelect = document.getElementById('importBatchDirection');
    if (activeDir && dirSelect) {
        dirSelect.value = activeDir.value;
    }
    openModal('modalImportBatchTransfer');
}

function validateBatchTransfer() {
    let total = 0;
    document.querySelectorAll('.batch-qty-input').forEach(inp => {
        if (!inp.disabled) total += parseInt(inp.value || 0);
    });
    if (total <= 0) {
        alert('Masukkan minimal 1 produk dengan Qty Pindah lebih dari 0.');
        return false;
    }
    return confirm(`Proses pemindahan stok total ${total} pcs?`);
}

async function openTransferDetail(id, number) {
    document.getElementById('tdTitle').textContent = number;
    const tbody = document.getElementById('tdTbody');
    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:24px;">Memuat...</td></tr>';
    openModal('modalTransferDetail');

    try {
        const res = await fetch(`?action=transfer_detail&id=${id}`);
        const data = await res.json();
        if (!data.success || !data.items.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted" style="padding:24px;">Tidak ada item.</td></tr>';
            return;
        }
        tbody.innerHTML = data.items.map(it => {
            const vName = it.variation_name && !['random', 'default'].includes(it.variation_name.toLowerCase())
                ? ` (${it.variation_name})` : '';
            return `<tr>
                <td class="text-bold">${it.product_name}${vName}</td>
                <td><code>${it.sku || '-'}</code></td>
                <td style="text-align:center;" class="text-bold">${it.qty} pcs</td>
                <td style="text-align:center;">${it.warehouse_before} → <strong>${it.warehouse_after}</strong></td>
                <td style="text-align:center;">${it.shelf_before} → <strong>${it.shelf_after}</strong></td>
            </tr>`;
        }).join('');
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center text-danger" style="padding:24px;">Gagal memuat detail.</td></tr>';
    }
}
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
