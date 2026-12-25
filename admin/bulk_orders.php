<?php
/**
 * Kasir Ibtidaiyah - Menu Pesanan Massal
 * Pemesanan banyak pelanggan sekaligus via Import CSV maupun Input Manual
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);

$db = Database::conn();
ensureWarehouseSchema($db);

$pageTitle = 'Pesanan Massal';
$breadcrumbs = [['label' => 'Pesanan Massal']];

/**
 * Resolve SKU (varian atau induk) menjadi product_variation_id aktif.
 */
function resolveVariationIdBySku(PDO $db, string $sku, ?int $lineNum = null): int {
    static $stmtVar = null;
    static $stmtParent = null;
    if ($stmtVar === null) {
        $stmtVar = $db->prepare("
            SELECT pv.id
            FROM product_variations pv
            JOIN products p ON p.id = pv.product_id
            WHERE LOWER(TRIM(pv.sku)) = LOWER(TRIM(?)) AND pv.is_active = 1 AND p.is_active = 1
            LIMIT 1
        ");
        $stmtParent = $db->prepare("
            SELECT pv.id
            FROM product_variations pv
            JOIN products p ON p.id = pv.product_id
            WHERE LOWER(TRIM(p.sku)) = LOWER(TRIM(?)) AND pv.is_active = 1 AND p.is_active = 1
        ");
    }

    $prefix = $lineNum !== null ? "Baris {$lineNum}: " : '';
    $stmtVar->execute([$sku]);
    $varId = $stmtVar->fetchColumn();
    if ($varId) {
        return (int)$varId;
    }

    $stmtParent->execute([$sku]);
    $matches = $stmtParent->fetchAll(PDO::FETCH_COLUMN);
    if (count($matches) === 1) {
        return (int)$matches[0];
    }
    if (count($matches) > 1) {
        throw new Exception("{$prefix}SKU '{$sku}' memiliki lebih dari 1 varian, gunakan SKU varian spesifik.");
    }
    throw new Exception("{$prefix}Produk dengan SKU '{$sku}' tidak ditemukan atau nonaktif.");
}

/**
 * Proses pembuatan batch pesanan massal untuk banyak pelanggan dalam 1 transaksi atomik.
 *
 * @param array $customerOrders Array of [
 *   'customer_id' => ?int,
 *   'customer_name' => string,
 *   'customer_phone' => string,
 *   'status' => 'Paid'|'Debt',
 *   'payment_method' => string,
 *   'notes' => string,
 *   'items' => [['variation_id' => int, 'qty' => int, 'unit_price' => ?float], ...]
 * ]
 */
function processBulkOrders(
    PDO $db,
    array $customerOrders,
    string $sourceType,
    string $stockSource,
    bool $autoCreateCustomer,
    int $defaultNewCustomerPriceTypeId,
    string $batchNote,
    ?int $userId
): array {
    if (empty($customerOrders)) {
        throw new Exception('Tidak ada data pesanan yang valid.');
    }
    if (!in_array($stockSource, ['auto_gudang', 'gudang', 'rak'], true)) {
        $stockSource = 'auto_gudang';
    }

    $db->beginTransaction();
    try {
        $batchNumber = generateBulkOrderNumber();
        $db->prepare("
            INSERT INTO bulk_orders (batch_number, source_type, stock_source, customer_count, total_qty, total_amount, notes, created_by)
            VALUES (?, ?, ?, 0, 0, 0, ?, ?)
        ")->execute([$batchNumber, $sourceType, $stockSource, $batchNote, $userId]);
        $bulkOrderId = (int)$db->lastInsertId();

        $stmtFindCustById = $db->prepare("
            SELECT c.id, c.name, c.phone, COALESCE(pt.name, 'Umum') AS price_type_name
            FROM customers c
            LEFT JOIN price_types pt ON c.price_type_id = pt.id
            WHERE c.id = ?
            LIMIT 1
        ");
        $stmtFindCustByPhone = $db->prepare("
            SELECT c.id, c.name, c.phone, COALESCE(pt.name, 'Umum') AS price_type_name
            FROM customers c
            LEFT JOIN price_types pt ON c.price_type_id = pt.id
            WHERE REPLACE(REPLACE(c.phone, '-', ''), ' ', '') = ? AND c.phone != ''
            LIMIT 1
        ");
        $stmtFindCustByName = $db->prepare("
            SELECT c.id, c.name, c.phone, COALESCE(pt.name, 'Umum') AS price_type_name
            FROM customers c
            LEFT JOIN price_types pt ON c.price_type_id = pt.id
            WHERE LOWER(TRIM(c.name)) = LOWER(TRIM(?))
            LIMIT 1
        ");
        $stmtPtName = $db->prepare("SELECT name FROM price_types WHERE id = ?");
        $stmtPtName->execute([$defaultNewCustomerPriceTypeId]);
        $defaultNewCustPriceTypeName = $stmtPtName->fetchColumn() ?: 'Umum';

        $createdCount = 0;
        $totalBatchQty = 0;
        $totalBatchAmount = 0.0;
        $createdInvoices = [];

        foreach ($customerOrders as $order) {
            $items = $order['items'] ?? [];
            if (empty($items)) continue;

            $custId = !empty($order['customer_id']) ? (int)$order['customer_id'] : null;
            $custName = trim((string)($order['customer_name'] ?? ''));
            $custPhone = formatPhoneNumber(trim((string)($order['customer_phone'] ?? '')));
            $status = ($order['status'] ?? 'Paid') === 'Debt' ? 'Debt' : 'Paid';
            $paymentMethod = trim((string)($order['payment_method'] ?? 'Tunai')) ?: 'Tunai';
            $orderNote = trim((string)($order['notes'] ?? ''));
            $priceType = 'Umum';

            $custRow = null;
            if ($custId) {
                $stmtFindCustById->execute([$custId]);
                $custRow = $stmtFindCustById->fetch();
            }
            if (!$custRow && $custPhone !== '') {
                $normPhone = str_replace(['-', ' '], '', $custPhone);
                $stmtFindCustByPhone->execute([$normPhone]);
                $custRow = $stmtFindCustByPhone->fetch();
            }
            if (!$custRow && $custName !== '') {
                $stmtFindCustByName->execute([$custName]);
                $custRow = $stmtFindCustByName->fetch();
            }

            if ($custRow) {
                $custId = (int)$custRow['id'];
                $custName = $custRow['name'];
                $priceType = $custRow['price_type_name'] ?: 'Umum';
            } else {
                if ($custName === '') {
                    throw new Exception('Nama pelanggan harus diisi pada setiap pesanan.');
                }
                if ($autoCreateCustomer || $status === 'Debt') {
                    $db->prepare("INSERT INTO customers (price_type_id, name, phone) VALUES (?, ?, ?)")
                       ->execute([$defaultNewCustomerPriceTypeId, $custName, $custPhone ?: null]);
                    $custId = (int)$db->lastInsertId();
                    $priceType = $defaultNewCustPriceTypeName;
                } else {
                    $custId = null;
                    $priceType = 'Umum';
                }
            }

            // Gabungkan item duplikat untuk variation_id + custom price yang sama
            $mergedItems = [];
            foreach ($items as $it) {
                $vid = (int)$it['variation_id'];
                $q = (int)$it['qty'];
                if ($vid <= 0 || $q <= 0) continue;
                $customPrice = isset($it['unit_price']) && (float)$it['unit_price'] > 0 ? (float)$it['unit_price'] : null;
                $mKey = $vid . '_' . ($customPrice !== null ? (string)$customPrice : 'auto');
                if (!isset($mergedItems[$mKey])) {
                    $mergedItems[$mKey] = [
                        'variation_id' => $vid,
                        'qty' => 0,
                        'custom_price' => $customPrice,
                    ];
                }
                $mergedItems[$mKey]['qty'] += $q;
            }
            if (empty($mergedItems)) continue;

            $invoiceNumber = generateInvoiceNumber();
            $saleTotal = 0.0;
            $saleQty = 0;
            $preparedDetails = [];

            foreach ($mergedItems as $mi) {
                $vid = $mi['variation_id'];
                $q = $mi['qty'];
                $unitPrice = $mi['custom_price'] !== null
                    ? $mi['custom_price']
                    : (float)getSellingPrice($vid, $q, $priceType);

                $deductRes = deductStockBySource($db, $vid, $q, $stockSource, $userId, "Pesanan Massal {$batchNumber} ({$invoiceNumber})");
                $lineSubtotal = $unitPrice * $q;
                $saleTotal += $lineSubtotal;
                $saleQty += $q;

                $preparedDetails[] = [
                    'variation_id' => $vid,
                    'product_name' => $deductRes['product_name'],
                    'variation_name' => $deductRes['variation_name'],
                    'price_type' => $priceType,
                    'qty' => $q,
                    'deducted_rack_qty' => $deductRes['deducted_rack_qty'],
                    'deducted_warehouse_qty' => $deductRes['deducted_warehouse_qty'],
                    'unit_price' => $unitPrice,
                ];
            }

            $finalNote = trim("Pesanan Massal {$batchNumber}" . ($orderNote !== '' ? " - {$orderNote}" : ''));
            $stmtSale = $db->prepare("
                INSERT INTO sales
                (invoice_number, customer_id, customer_name, price_type_name, cashier_id, bulk_order_id, sale_source, total_amount, discount_amount, grand_total, payment_method, status, notes)
                VALUES (?, ?, ?, ?, ?, ?, 'POS', ?, 0, ?, ?, ?, ?)
            ");
            $stmtSale->execute([
                $invoiceNumber,
                $custId,
                $custName,
                $priceType,
                $userId,
                $bulkOrderId,
                $saleTotal,
                $saleTotal,
                $status === 'Debt' ? 'Kasbon' : $paymentMethod,
                $status,
                $finalNote
            ]);
            $saleId = (int)$db->lastInsertId();

            $stmtDetail = $db->prepare("
                INSERT INTO sale_details
                (sale_id, product_variation_id, product_name, variation_name, price_type, qty, deducted_rack_qty, deducted_warehouse_qty, unit_price)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($preparedDetails as $pd) {
                $stmtDetail->execute([
                    $saleId,
                    $pd['variation_id'],
                    $pd['product_name'],
                    $pd['variation_name'],
                    $pd['price_type'],
                    $pd['qty'],
                    $pd['deducted_rack_qty'],
                    $pd['deducted_warehouse_qty'],
                    $pd['unit_price'],
                ]);
            }

            if ($status === 'Paid' && $saleTotal > 0) {
                $db->prepare("INSERT INTO payments (sale_id, payment_type, payment_method, amount, notes, created_by) VALUES (?, 'Incoming', ?, ?, ?, ?)")
                   ->execute([$saleId, $paymentMethod, $saleTotal, "Pesanan Massal {$batchNumber}", $userId]);
            } elseif ($status === 'Debt') {
                $dueDate = date('Y-m-d', strtotime('+30 days'));
                $db->prepare("INSERT INTO receivables (customer_id, sale_id, total_debt, paid_amount, due_date, notes, status) VALUES (?, ?, ?, 0, ?, ?, 'Unpaid')")
                   ->execute([$custId, $saleId, $saleTotal, $dueDate, "Pesanan Massal {$batchNumber}"]);
            }

            $createdCount++;
            $totalBatchQty += $saleQty;
            $totalBatchAmount += $saleTotal;
            $createdInvoices[] = $invoiceNumber;
        }

        if ($createdCount === 0) {
            throw new Exception('Tidak ada pesanan valid yang dapat diproses.');
        }

        $db->prepare("UPDATE bulk_orders SET customer_count = ?, total_qty = ?, total_amount = ? WHERE id = ?")
           ->execute([$createdCount, $totalBatchQty, $totalBatchAmount, $bulkOrderId]);

        $db->commit();

        return [
            'bulk_order_id' => $bulkOrderId,
            'batch_number' => $batchNumber,
            'customer_count' => $createdCount,
            'total_qty' => $totalBatchQty,
            'total_amount' => $totalBatchAmount,
            'invoices' => $createdInvoices,
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

// =============================================
// GET ENDPOINTS (Template CSV, Referensi, AJAX Price, Detail Batch)
// =============================================
if (isset($_GET['action'])) {
    $getAction = $_GET['action'];

    if ($getAction === 'download_template') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=template_pesanan_massal_' . date('Ymd') . '.csv');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['Nama Pelanggan', 'No HP', 'SKU', 'Qty', 'Status (Lunas/Kasbon)', 'Metode Bayar', 'Harga Satuan (Opsional)', 'Catatan']);

        // Ambil 2 sampel SKU dan pelanggan nyata dari database agar mudah diikuti
        $sampleSkus = $db->query("SELECT pv.sku FROM product_variations pv JOIN products p ON p.id = pv.product_id WHERE pv.is_active = 1 AND p.is_active = 1 ORDER BY pv.id ASC LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
        $sampleCusts = $db->query("SELECT name, phone FROM customers ORDER BY id ASC LIMIT 2")->fetchAll();

        $c1Name = $sampleCusts[0]['name'] ?? 'Ranting Contoh 1';
        $c1Phone = $sampleCusts[0]['phone'] ?? '081234567890';
        $c2Name = $sampleCusts[1]['name'] ?? 'Ranting Contoh 2';
        $c2Phone = $sampleCusts[1]['phone'] ?? '081298765432';
        $sku1 = $sampleSkus[0] ?? '1';
        $sku2 = $sampleSkus[1] ?? $sku1;

        fputcsv($out, [$c1Name, $c1Phone, $sku1, '20', 'Lunas', 'Tunai', '', 'Pesanan gelombang 1']);
        fputcsv($out, [$c1Name, $c1Phone, $sku2, '15', 'Lunas', 'Tunai', '', 'Pesanan gelombang 1']);
        fputcsv($out, [$c2Name, $c2Phone, $sku1, '30', 'Kasbon', 'Kasbon', '', 'Kirim via kurir']);
        fclose($out);
        exit;
    }

    if ($getAction === 'download_reference') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=referensi_sku_pelanggan_' . date('Ymd') . '.csv');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['SKU', 'Nama Produk', 'Stok Gudang', 'Stok Rak Toko', 'Total Stok', 'Daftar Pelanggan (Nama | No HP | Tipe Harga)']);

        $prods = $db->query("
            SELECT pv.sku, p.name, pv.variation_name, COALESCE(pv.warehouse_stock, 0) AS wh, pv.stock_qty AS rak
            FROM product_variations pv
            JOIN products p ON p.id = pv.product_id
            WHERE pv.is_active = 1 AND p.is_active = 1
            ORDER BY p.name ASC, pv.id ASC
        ")->fetchAll();
        $custs = $db->query("
            SELECT c.name, c.phone, COALESCE(pt.name, 'Umum') AS price_type
            FROM customers c
            LEFT JOIN price_types pt ON c.price_type_id = pt.id
            ORDER BY c.name ASC
        ")->fetchAll();

        $maxRows = max(count($prods), count($custs));
        for ($i = 0; $i < $maxRows; $i++) {
            $p = $prods[$i] ?? null;
            $c = $custs[$i] ?? null;
            $pName = '';
            if ($p) {
                $showVar = !empty($p['variation_name']) && !in_array(strtolower($p['variation_name']), ['random', 'default'], true);
                $pName = $p['name'] . ($showVar ? ' - ' . $p['variation_name'] : '');
            }
            $cStr = $c ? ($c['name'] . ' | ' . ($c['phone'] ?: '-') . ' | ' . $c['price_type']) : '';
            fputcsv($out, [
                $p['sku'] ?? '',
                $pName,
                $p ? (int)$p['wh'] : '',
                $p ? (int)$p['rak'] : '',
                $p ? ((int)$p['wh'] + (int)$p['rak']) : '',
                $cStr,
            ]);
        }
        fclose($out);
        exit;
    }

    if ($getAction === 'get_item_price') {
        $varId = (int)($_GET['variation_id'] ?? 0);
        $qty = max(1, (int)($_GET['qty'] ?? 1));
        $custId = (int)($_GET['customer_id'] ?? 0);
        $priceType = 'Umum';
        if ($custId > 0) {
            $stPt = $db->prepare("SELECT COALESCE(pt.name, 'Umum') FROM customers c LEFT JOIN price_types pt ON c.price_type_id = pt.id WHERE c.id = ?");
            $stPt->execute([$custId]);
            $pt = $stPt->fetchColumn();
            if ($pt) $priceType = $pt;
        }
        $price = $varId > 0 ? getSellingPrice($varId, $qty, $priceType) : 0;
        jsonResponse(['success' => true, 'price' => (float)$price, 'price_type' => $priceType]);
    }

    if ($getAction === 'batch_detail') {
        $batchId = (int)($_GET['id'] ?? 0);
        $st = $db->prepare("
            SELECT s.id, s.invoice_number, COALESCE(c.name, s.customer_name, 'Umum') AS customer_name,
                   s.price_type_name, s.grand_total, s.payment_method, s.status,
                   (SELECT COALESCE(SUM(qty), 0) FROM sale_details WHERE sale_id = s.id) AS total_qty
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            WHERE s.bulk_order_id = ?
            ORDER BY s.id ASC
        ");
        $st->execute([$batchId]);
        jsonResponse(['success' => true, 'sales' => $st->fetchAll()]);
    }
}

// =============================================
// HANDLE POST ACTIONS
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $userId = $_SESSION['user_id'] ?? null;

    if ($action === 'import_bulk_csv') {
        $stockSource = $_POST['stock_source'] ?? 'auto_gudang';
        $defaultStatus = ($_POST['default_status'] ?? 'Paid') === 'Debt' ? 'Debt' : 'Paid';
        $defaultMethod = sanitize($_POST['default_payment_method'] ?? 'Tunai') ?: 'Tunai';
        $autoCreateCust = isset($_POST['auto_create_customer']);
        $defaultCustPtId = (int)($_POST['default_price_type_id'] ?? 1);
        $batchNote = sanitize($_POST['batch_note'] ?? '');

        try {
            if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Silakan pilih file CSV yang valid.');
            }

            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$handle) {
                throw new Exception('Gagal membaca file CSV.');
            }

            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") rewind($handle);

            $firstLine = fgets($handle);
            if ($firstLine === false) {
                fclose($handle);
                throw new Exception('File CSV kosong.');
            }
            $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';
            rewind($handle);
            if ($bom === "\xEF\xBB\xBF") fread($handle, 3);

            $headers = fgetcsv($handle, 0, $delimiter);
            if ($headers === false) {
                fclose($handle);
                throw new Exception('Header CSV tidak terbaca.');
            }

            // Mapping indeks kolom secara fleksibel
            $colMap = [
                'customer' => 0,
                'phone' => 1,
                'sku' => 2,
                'qty' => 3,
                'status' => 4,
                'method' => 5,
                'price' => 6,
                'note' => 7,
            ];
            foreach ($headers as $idx => $rawH) {
                $h = strtolower(trim((string)$rawH));
                if (strpos($h, 'pelanggan') !== false || strpos($h, 'customer') !== false || $h === 'nama') {
                    $colMap['customer'] = $idx;
                } elseif (strpos($h, 'hp') !== false || strpos($h, 'telp') !== false || strpos($h, 'phone') !== false) {
                    $colMap['phone'] = $idx;
                } elseif (strpos($h, 'sku') !== false || $h === 'kode') {
                    $colMap['sku'] = $idx;
                } elseif (strpos($h, 'qty') !== false || strpos($h, 'jumlah') !== false) {
                    $colMap['qty'] = $idx;
                } elseif (strpos($h, 'status') !== false) {
                    $colMap['status'] = $idx;
                } elseif (strpos($h, 'metode') !== false || strpos($h, 'bayar') !== false) {
                    $colMap['method'] = $idx;
                } elseif (strpos($h, 'harga') !== false || strpos($h, 'price') !== false) {
                    $colMap['price'] = $idx;
                } elseif (strpos($h, 'catatan') !== false || strpos($h, 'note') !== false) {
                    $colMap['note'] = $idx;
                }
            }

            $groupedOrders = [];
            $lineNum = 1;

            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $lineNum++;
                if (empty($row) || (count($row) === 1 && trim((string)$row[0]) === '')) continue;

                $custName = trim((string)($row[$colMap['customer']] ?? ''));
                $custPhone = trim((string)($row[$colMap['phone']] ?? ''));
                $sku = trim((string)($row[$colMap['sku']] ?? ''));
                $rawQty = trim((string)($row[$colMap['qty']] ?? ''));

                if ($custName === '' && $sku === '') continue;
                if (strtolower($custName) === 'nama pelanggan' && strtolower($sku) === 'sku') continue;

                if ($custName === '' && $custPhone === '') {
                    fclose($handle);
                    throw new Exception("Baris {$lineNum}: Nama Pelanggan atau No HP wajib diisi.");
                }
                if ($sku === '') {
                    fclose($handle);
                    throw new Exception("Baris {$lineNum}: Kolom SKU wajib diisi.");
                }

                $qty = (int)str_replace(['.', ',', ' '], '', $rawQty);
                if ($qty <= 0) {
                    continue;
                }

                $varId = resolveVariationIdBySku($db, $sku, $lineNum);

                $rawStatus = strtolower(trim((string)($row[$colMap['status']] ?? '')));
                $rowStatus = $defaultStatus;
                if ($rawStatus !== '') {
                    if (in_array($rawStatus, ['kasbon', 'debt', 'kredit', 'utang', 'hutang'], true)) {
                        $rowStatus = 'Debt';
                    } elseif (in_array($rawStatus, ['lunas', 'paid', 'tunai'], true)) {
                        $rowStatus = 'Paid';
                    }
                }

                $rowMethod = trim((string)($row[$colMap['method']] ?? ''));
                if ($rowMethod === '') {
                    $rowMethod = $rowStatus === 'Debt' ? 'Kasbon' : $defaultMethod;
                }

                $rawPrice = trim((string)($row[$colMap['price']] ?? ''));
                $customPrice = $rawPrice !== '' ? parseRupiah($rawPrice) : null;
                if ($customPrice !== null && $customPrice <= 0) {
                    $customPrice = null;
                }

                $rowNote = trim((string)($row[$colMap['note']] ?? ''));

                // Kunci pengelompokan pelanggan agar 1 pelanggan dengan beberapa baris kitab masuk 1 invoice
                $normPhone = $custPhone !== '' ? preg_replace('/\D+/', '', formatPhoneNumber($custPhone)) : '';
                $groupKey = $normPhone !== ''
                    ? 'P:' . $normPhone
                    : 'N:' . strtolower($custName);

                if (!isset($groupedOrders[$groupKey])) {
                    $groupedOrders[$groupKey] = [
                        'customer_id' => null,
                        'customer_name' => $custName,
                        'customer_phone' => $custPhone,
                        'status' => $rowStatus,
                        'payment_method' => $rowMethod,
                        'notes' => $rowNote,
                        'items' => [],
                    ];
                } else {
                    if ($rowNote !== '' && $groupedOrders[$groupKey]['notes'] === '') {
                        $groupedOrders[$groupKey]['notes'] = $rowNote;
                    }
                }

                $groupedOrders[$groupKey]['items'][] = [
                    'variation_id' => $varId,
                    'qty' => $qty,
                    'unit_price' => $customPrice,
                ];
            }
            fclose($handle);

            if (empty($groupedOrders)) {
                throw new Exception('Tidak ada baris pesanan valid (Qty > 0) pada file CSV.');
            }

            $res = processBulkOrders(
                $db,
                array_values($groupedOrders),
                'import',
                $stockSource,
                $autoCreateCust,
                $defaultCustPtId,
                $batchNote ?: 'Import CSV Pesanan Massal',
                $userId
            );

            flashMessage(
                'success',
                "Import Pesanan Massal {$res['batch_number']} berhasil: {$res['customer_count']} pelanggan/invoice, {$res['total_qty']} pcs, total " . formatRupiah($res['total_amount']) . "."
            );
            logActivity('Import Pesanan Massal', 'Sales', "{$res['batch_number']}: {$res['customer_count']} invoice, {$res['total_qty']} pcs");
            redirect(BASE_URL . '/admin/bulk_orders.php?tab=history');
        } catch (Exception $e) {
            flashMessage('error', $e->getMessage());
            redirect(BASE_URL . '/admin/bulk_orders.php?tab=import');
        }
    }

    if ($action === 'manual_bulk_order') {
        $stockSource = $_POST['stock_source'] ?? 'auto_gudang';
        $batchNote = sanitize($_POST['batch_note'] ?? '');
        $ordersPayload = json_decode($_POST['orders_json'] ?? '[]', true);

        try {
            if (!is_array($ordersPayload) || empty($ordersPayload)) {
                throw new Exception('Tambahkan minimal 1 pelanggan dan 1 produk.');
            }

            $normalizedOrders = [];
            foreach ($ordersPayload as $ord) {
                $items = [];
                foreach ($ord['items'] ?? [] as $it) {
                    $vid = (int)($it['variation_id'] ?? 0);
                    $qty = (int)($it['qty'] ?? 0);
                    $price = isset($it['unit_price']) && (float)$it['unit_price'] > 0 ? (float)$it['unit_price'] : null;
                    if ($vid > 0 && $qty > 0) {
                        $items[] = [
                            'variation_id' => $vid,
                            'qty' => $qty,
                            'unit_price' => $price,
                        ];
                    }
                }
                if (empty($items)) continue;
                $normalizedOrders[] = [
                    'customer_id' => !empty($ord['customer_id']) ? (int)$ord['customer_id'] : null,
                    'customer_name' => sanitize($ord['customer_name'] ?? ''),
                    'customer_phone' => sanitize($ord['customer_phone'] ?? ''),
                    'status' => ($ord['status'] ?? 'Paid') === 'Debt' ? 'Debt' : 'Paid',
                    'payment_method' => sanitize($ord['payment_method'] ?? 'Tunai') ?: 'Tunai',
                    'notes' => sanitize($ord['notes'] ?? ''),
                    'items' => $items,
                ];
            }

            $res = processBulkOrders(
                $db,
                $normalizedOrders,
                'manual',
                $stockSource,
                true,
                1,
                $batchNote ?: 'Input Manual Pesanan Massal',
                $userId
            );

            flashMessage(
                'success',
                "Pesanan Massal {$res['batch_number']} berhasil dibuat: {$res['customer_count']} invoice, {$res['total_qty']} pcs, total " . formatRupiah($res['total_amount']) . "."
            );
            logActivity('Pesanan Massal Manual', 'Sales', "{$res['batch_number']}: {$res['customer_count']} invoice, {$res['total_qty']} pcs");
            redirect(BASE_URL . '/admin/bulk_orders.php?tab=history');
        } catch (Exception $e) {
            flashMessage('error', $e->getMessage());
            redirect(BASE_URL . '/admin/bulk_orders.php?tab=manual');
        }
    }
}

// =============================================
// FETCH DATA UNTUK TAMPILAN
// =============================================
$tab = in_array($_GET['tab'] ?? '', ['import', 'manual', 'history'], true) ? $_GET['tab'] : 'import';

$stats = $db->query("
    SELECT
        COUNT(*) AS total_batches,
        COALESCE(SUM(customer_count), 0) AS total_invoices,
        COALESCE(SUM(total_qty), 0) AS total_qty,
        COALESCE(SUM(total_amount), 0) AS total_revenue
    FROM bulk_orders
")->fetch();

$priceTypes = $db->query("SELECT id, name FROM price_types ORDER BY id ASC")->fetchAll();
$customersList = $db->query("
    SELECT c.id, c.name, c.phone, COALESCE(pt.name, 'Umum') AS price_type_name
    FROM customers c
    LEFT JOIN price_types pt ON c.price_type_id = pt.id
    ORDER BY c.name ASC
")->fetchAll();

$productsList = $db->query("
    SELECT pv.id AS variation_id, pv.sku, pv.variation_name,
           pv.stock_qty AS rack_stock, COALESCE(pv.warehouse_stock, 0) AS warehouse_stock,
           p.name AS product_name
    FROM product_variations pv
    JOIN products p ON p.id = pv.product_id
    WHERE p.is_active = 1 AND pv.is_active = 1
    ORDER BY p.name ASC, pv.id ASC
")->fetchAll();

$batches = [];
if ($tab === 'history') {
    $batches = $db->query("
        SELECT bo.*, u.full_name AS user_name
        FROM bulk_orders bo
        LEFT JOIN users u ON bo.created_by = u.id
        ORDER BY bo.created_at DESC
        LIMIT 100
    ")->fetchAll();
}

include INCLUDES_PATH . '/header.php';
?>

<style>
.bulk-order-card {
    border: 1.5px solid var(--border-color);
    border-radius: var(--border-radius);
    background: #fff;
    margin-bottom: 14px;
    overflow: hidden;
}
.bulk-order-card-head {
    background: var(--gray-50);
    padding: 12px 16px;
    border-bottom: 1px solid var(--border-color);
    display: flex;
    gap: 10px;
    align-items: center;
    flex-wrap: wrap;
}
.bulk-order-card-body {
    padding: 12px 16px;
}
.bulk-item-row {
    display: grid;
    grid-template-columns: 2fr 100px 140px 130px 40px;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}
@media (max-width: 768px) {
    .bulk-item-row {
        grid-template-columns: 1fr 1fr;
        padding-bottom: 10px;
        border-bottom: 1px dashed var(--border-color);
    }
    .bulk-item-row .item-prod-col { grid-column: 1 / -1; }
}
</style>

<!-- Stats Overview -->
<div class="stats-grid" style="margin-bottom: 20px;">
    <div class="stat-card primary">
        <div class="stat-icon primary">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Batch Massal</div>
            <div class="stat-value"><?= formatNumber($stats['total_batches']) ?></div>
            <div class="stat-change"><?= formatNumber($stats['total_invoices']) ?> invoice dibuat</div>
        </div>
    </div>

    <div class="stat-card info">
        <div class="stat-icon info">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Barang Terpesan</div>
            <div class="stat-value"><?= formatNumber($stats['total_qty']) ?></div>
            <div class="stat-change">pcs terjual massal</div>
        </div>
    </div>

    <div class="stat-card success">
        <div class="stat-icon success">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Nilai Pesanan Massal</div>
            <div class="stat-value"><?= formatRupiah($stats['total_revenue']) ?></div>
            <div class="stat-change">tercatat di laporan</div>
        </div>
    </div>
</div>

<!-- Tabs -->
<div class="chart-tabs mb-16" style="display:inline-flex; flex-wrap:wrap;">
    <a href="?tab=import" class="chart-tab <?= $tab === 'import' ? 'active' : '' ?>" style="text-decoration:none;">Import CSV Massal</a>
    <a href="?tab=manual" class="chart-tab <?= $tab === 'manual' ? 'active' : '' ?>" style="text-decoration:none;">Input Manual Massal</a>
    <a href="?tab=history" class="chart-tab <?= $tab === 'history' ? 'active' : '' ?>" style="text-decoration:none;">Riwayat Pesanan Massal</a>
</div>

<?php if ($tab === 'import'): ?>
<!-- ========================= -->
<!-- TAB 1: IMPORT CSV MASSAL -->
<!-- ========================= -->
<div class="card">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <h3 class="card-title">Import Pesanan Banyak Pelanggan Sekaligus (CSV)</h3>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="?action=download_reference" class="btn btn-outline btn-sm">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Daftar SKU &amp; Pelanggan
            </a>
            <a href="?action=download_template" class="btn btn-primary btn-sm">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Download Template CSV
            </a>
        </div>
    </div>
    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="import_bulk_csv">
        <div class="card-body">
            <div style="background:var(--info-bg); border-radius:var(--border-radius-sm); padding:14px 16px; margin-bottom:18px; border-left:4px solid var(--info); font-size:0.84rem;">
                <strong style="color:var(--info);">Cara Mengisi File CSV Pesanan Massal:</strong>
                <ul style="margin:6px 0 0 18px; padding:0; line-height:1.6;">
                    <li>Kolom: <code>Nama Pelanggan | No HP | SKU | Qty | Status (Lunas/Kasbon) | Metode Bayar | Harga Satuan (Opsional) | Catatan</code></li>
                    <li>Jika 1 pelanggan memesan beberapa kitab, tulis di beberapa baris dengan <strong>Nama Pelanggan / No HP</strong> yang sama — sistem otomatis menggabungkannya ke dalam <strong>1 Invoice</strong>.</li>
                    <li>Jika <strong>Harga Satuan</strong> dikosongkan, harga otomatis dihitung sesuai <strong>Tipe Harga</strong> pelanggan (mis. Ranting/Umum) dan jumlah qty grosir.</li>
                    <li>Semua pesanan masuk ke Laporan Penjualan dan Piutang (jika Kasbon).</li>
                </ul>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Pilih File CSV (.csv) <span class="required">*</span></label>
                    <input type="file" name="csv_file" class="form-control" accept=".csv,text/csv" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Ambil Stok Dari <span class="required">*</span></label>
                    <select name="stock_source" class="form-control">
                        <option value="auto_gudang" selected>Gudang dulu, sisanya Rak Toko (Rekomendasi)</option>
                        <option value="gudang">Stok Gudang saja</option>
                        <option value="rak">Stok Rak Toko saja</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Status Default (jika kolom Status di CSV kosong)</label>
                    <select name="default_status" class="form-control">
                        <option value="Paid">Lunas (Paid)</option>
                        <option value="Debt">Kasbon (Masuk Piutang)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Metode Pembayaran Default</label>
                    <select name="default_payment_method" class="form-control">
                        <option value="Tunai">Tunai</option>
                        <option value="Transfer Bank">Transfer Bank</option>
                        <option value="QRIS">QRIS</option>
                        <option value="E-Wallet">E-Wallet</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Tipe Harga Pelanggan Baru</label>
                    <select name="default_price_type_id" class="form-control">
                        <?php foreach ($priceTypes as $pt): ?>
                            <option value="<?= (int)$pt['id'] ?>" <?= strtolower($pt['name']) === 'ranting' ? 'selected' : '' ?>><?= htmlspecialchars($pt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">Catatan Batch (Opsional)</label>
                    <input type="text" name="batch_note" class="form-control" placeholder="Contoh: Pengiriman Ranting Bulan Desember">
                </div>
            </div>

            <div class="form-group mb-0">
                <label class="form-check">
                    <input type="checkbox" name="auto_create_customer" value="1" checked>
                    <span>Daftarkan pelanggan baru secara otomatis jika Nama / No HP belum ada di database pelanggan</span>
                </label>
            </div>
        </div>
        <div class="card-footer" style="display:flex; justify-content:flex-end;">
            <button type="submit" class="btn btn-primary btn-lg">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                Import &amp; Buat Semua Pesanan
            </button>
        </div>
    </form>
</div>

<?php elseif ($tab === 'manual'): ?>
<!-- ========================= -->
<!-- TAB 2: INPUT MANUAL MASSAL -->
<!-- ========================= -->
<form method="POST" id="manualBulkForm" onsubmit="return submitManualBulkOrder()">
    <input type="hidden" name="action" value="manual_bulk_order">
    <input type="hidden" name="orders_json" id="ordersJsonInput">

    <div class="card mb-16">
        <div class="card-body">
            <div class="form-row">
                <div class="form-group mb-0">
                    <label class="form-label">Ambil Stok Dari</label>
                    <select name="stock_source" class="form-control">
                        <option value="auto_gudang" selected>Gudang dulu, sisanya Rak Toko</option>
                        <option value="gudang">Stok Gudang saja</option>
                        <option value="rak">Stok Rak Toko saja</option>
                    </select>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label">Catatan Batch (Opsional)</label>
                    <input type="text" name="batch_note" class="form-control" placeholder="Contoh: Pesanan Ranting Gelombang 1">
                </div>
            </div>
        </div>
    </div>

    <div id="manualCustomerContainer"></div>

    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:12px;">
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn btn-outline" onclick="addCustomerOrderCard()">+ Tambah Pelanggan</button>
            <button type="button" class="btn btn-outline" onclick="copyFirstCustomerItems()" title="Salin daftar item pelanggan pertama ke semua pelanggan lainnya">Salin Item ke Semua Pelanggan</button>
        </div>
        <button type="submit" class="btn btn-primary btn-lg">Proses Semua Pesanan (<span id="manualTotalCount">1</span> Pelanggan)</button>
    </div>
</form>

<?php else: ?>
<!-- ========================= -->
<!-- TAB 3: RIWAYAT PESANAN MASSAL -->
<!-- ========================= -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title">Riwayat Batch Pesanan Massal</h3>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>No. Batch</th>
                        <th>Tanggal</th>
                        <th>Metode Input</th>
                        <th>Sumber Stok</th>
                        <th style="text-align:center;">Pelanggan / Inv</th>
                        <th style="text-align:center;">Total Qty</th>
                        <th style="text-align:right;">Total Nilai</th>
                        <th>Petugas</th>
                        <th>Catatan</th>
                        <th style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($batches)): ?>
                        <tr><td colspan="10" class="text-center text-muted" style="padding:40px;">Belum ada pesanan massal.</td></tr>
                    <?php else: ?>
                        <?php foreach ($batches as $b):
                            $srcLabel = $b['stock_source'] === 'gudang' ? 'Gudang' : ($b['stock_source'] === 'rak' ? 'Rak Toko' : 'Gudang + Rak');
                        ?>
                        <tr>
                            <td><code class="text-bold"><?= htmlspecialchars($b['batch_number']) ?></code></td>
                            <td class="text-sm"><?= formatTanggal($b['created_at'], true) ?></td>
                            <td>
                                <span class="badge <?= $b['source_type'] === 'import' ? 'badge-info' : 'badge-gray' ?>">
                                    <?= $b['source_type'] === 'import' ? 'Import CSV' : 'Manual' ?>
                                </span>
                            </td>
                            <td><span class="badge badge-primary"><?= $srcLabel ?></span></td>
                            <td style="text-align:center;" class="text-bold"><?= (int)$b['customer_count'] ?></td>
                            <td style="text-align:center;"><?= formatNumber($b['total_qty']) ?> pcs</td>
                            <td style="text-align:right;" class="text-bold"><?= formatRupiah($b['total_amount']) ?></td>
                            <td><?= htmlspecialchars($b['user_name'] ?? 'Sistem') ?></td>
                            <td class="text-sm text-muted"><?= htmlspecialchars($b['notes'] ?: '-') ?></td>
                            <td style="text-align:center;">
                                <button type="button" class="btn btn-sm btn-outline" onclick='openBatchDetail(<?= (int)$b["id"] ?>, <?= json_encode($b["batch_number"]) ?>)'>
                                    Lihat Invoice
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

<!-- Modal: Detail Invoice dalam Batch -->
<div class="modal-overlay" id="modalBatchDetail">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title">Daftar Invoice Batch: <span id="bdTitle"></span></h3>
            <button type="button" class="modal-close" onclick="closeModal('modalBatchDetail')">&times;</button>
        </div>
        <div class="modal-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table" style="margin:0;">
                    <thead>
                        <tr>
                            <th>No. Invoice</th>
                            <th>Pelanggan</th>
                            <th>Tipe Harga</th>
                            <th style="text-align:center;">Qty</th>
                            <th style="text-align:right;">Total</th>
                            <th style="text-align:center;">Status</th>
                            <th style="text-align:center;">Cetak</th>
                        </tr>
                    </thead>
                    <tbody id="bdTbody"></tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('modalBatchDetail')">Tutup</button>
        </div>
    </div>
</div>

<script>
const bulkCustomers = <?= json_encode($customersList) ?>;
const bulkProducts = <?= json_encode($productsList) ?>;
const BASE_URL_JS = <?= json_encode(BASE_URL) ?>;

function formatRpSimple(num) {
    return 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(Number(num) || 0));
}

function buildCustomerOptionsHtml() {
    let html = '<option value="">— Pelanggan Baru / Ketik Nama —</option>';
    bulkCustomers.forEach(c => {
        html += `<option value="${c.id}" data-name="${c.name.replace(/"/g, '&quot;')}" data-phone="${(c.phone || '').replace(/"/g, '&quot;')}">${c.name} (${c.price_type_name})</option>`;
    });
    return html;
}

function buildProductOptionsHtml() {
    let html = '<option value="">— Pilih Produk —</option>';
    bulkProducts.forEach(p => {
        const showVar = p.variation_name && !['random', 'default'].includes(p.variation_name.toLowerCase());
        const label = `${p.product_name}${showVar ? ' - ' + p.variation_name : ''} [${p.sku}] (Gdg:${p.warehouse_stock} | Rak:${p.rack_stock})`;
        html += `<option value="${p.variation_id}">${label}</option>`;
    });
    return html;
}

let cardSeq = 0;
function addCustomerOrderCard() {
    const container = document.getElementById('manualCustomerContainer');
    if (!container) return;
    cardSeq++;
    const cid = 'custCard_' + cardSeq;

    const div = document.createElement('div');
    div.className = 'bulk-order-card';
    div.id = cid;
    div.innerHTML = `
        <div class="bulk-order-card-head">
            <strong style="min-width:95px;">Pelanggan #${cardSeq}</strong>
            <select class="form-control cust-select" style="flex:1.5; min-width:200px;" onchange="onCustSelectChange(this)">
                ${buildCustomerOptionsHtml()}
            </select>
            <input type="text" class="form-control cust-name-input" placeholder="Nama Pelanggan*" style="flex:1.2; min-width:160px;" required>
            <input type="text" class="form-control cust-phone-input" placeholder="No HP (opsional)" style="flex:1; min-width:130px;">
            <select class="form-control cust-status" style="width:120px;">
                <option value="Paid">Lunas</option>
                <option value="Debt">Kasbon</option>
            </select>
            <select class="form-control cust-method" style="width:140px;">
                <option value="Tunai">Tunai</option>
                <option value="Transfer Bank">Transfer Bank</option>
                <option value="QRIS">QRIS</option>
            </select>
            <button type="button" class="btn btn-sm btn-outline" style="color:var(--danger);" onclick="removeCustomerCard('${cid}')" title="Hapus Pelanggan">&times;</button>
        </div>
        <div class="bulk-order-card-body">
            <div class="items-wrap"></div>
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-top:8px;">
                <button type="button" class="btn btn-sm btn-outline" onclick="addItemRowToCard('${cid}')">+ Tambah Produk</button>
                <div class="text-bold">Subtotal Pelanggan: <span class="card-subtotal">Rp 0</span></div>
            </div>
        </div>
    `;
    container.appendChild(div);
    addItemRowToCard(cid);
    updateManualCount();
}

function removeCustomerCard(cid) {
    const cards = document.querySelectorAll('#manualCustomerContainer .bulk-order-card');
    if (cards.length <= 1) {
        alert('Minimal harus ada 1 pelanggan.');
        return;
    }
    document.getElementById(cid)?.remove();
    updateManualCount();
}

function onCustSelectChange(sel) {
    const card = sel.closest('.bulk-order-card');
    const opt = sel.options[sel.selectedIndex];
    const nameInp = card.querySelector('.cust-name-input');
    const phoneInp = card.querySelector('.cust-phone-input');
    if (sel.value) {
        nameInp.value = opt.dataset.name || '';
        phoneInp.value = opt.dataset.phone || '';
    }
    // Refresh semua harga item di kartu ini sesuai tipe harga pelanggan
    card.querySelectorAll('.bulk-item-row').forEach(row => fetchRowPrice(row));
}

function addItemRowToCard(cid, preset = null) {
    const card = document.getElementById(cid);
    if (!card) return;
    const wrap = card.querySelector('.items-wrap');
    const row = document.createElement('div');
    row.className = 'bulk-item-row';
    row.innerHTML = `
        <div class="item-prod-col">
            <select class="form-control item-var-select" onchange="fetchRowPrice(this.closest('.bulk-item-row'))" required>
                ${buildProductOptionsHtml()}
            </select>
        </div>
        <div>
            <input type="number" class="form-control item-qty-input" min="1" value="${preset?.qty || 1}" oninput="fetchRowPrice(this.closest('.bulk-item-row'))" required placeholder="Qty">
        </div>
        <div>
            <input type="number" class="form-control item-price-input" min="0" value="${preset?.unit_price || 0}" oninput="recalcCardSubtotal(this.closest('.bulk-order-card'))" placeholder="Harga">
        </div>
        <div class="text-right text-bold item-line-total" style="font-size:0.85rem;">Rp 0</div>
        <div style="text-align:center;">
            <button type="button" class="btn btn-sm btn-outline" style="color:var(--danger); padding:4px 8px;" onclick="removeItemRow(this)">&times;</button>
        </div>
    `;
    wrap.appendChild(row);
    if (preset?.variation_id) {
        row.querySelector('.item-var-select').value = String(preset.variation_id);
        if (!preset.unit_price) {
            fetchRowPrice(row);
        } else {
            recalcCardSubtotal(card);
        }
    }
}

function removeItemRow(btn) {
    const card = btn.closest('.bulk-order-card');
    const rows = card.querySelectorAll('.bulk-item-row');
    if (rows.length <= 1) {
        alert('Minimal 1 produk per pelanggan.');
        return;
    }
    btn.closest('.bulk-item-row').remove();
    recalcCardSubtotal(card);
}

async function fetchRowPrice(row) {
    const card = row.closest('.bulk-order-card');
    const varId = row.querySelector('.item-var-select').value;
    const qty = Math.max(1, parseInt(row.querySelector('.item-qty-input').value || 1));
    const custId = card.querySelector('.cust-select').value || 0;
    if (!varId) {
        row.querySelector('.item-price-input').value = 0;
        recalcCardSubtotal(card);
        return;
    }
    try {
        const res = await fetch(`?action=get_item_price&variation_id=${varId}&qty=${qty}&customer_id=${custId}`);
        const data = await res.json();
        if (data.success) {
            row.querySelector('.item-price-input').value = Math.round(data.price || 0);
        }
    } catch (e) {}
    recalcCardSubtotal(card);
}

function recalcCardSubtotal(card) {
    let total = 0;
    card.querySelectorAll('.bulk-item-row').forEach(row => {
        const qty = Math.max(0, parseInt(row.querySelector('.item-qty-input').value || 0));
        const price = Math.max(0, parseFloat(row.querySelector('.item-price-input').value || 0));
        const line = qty * price;
        row.querySelector('.item-line-total').textContent = formatRpSimple(line);
        total += line;
    });
    card.querySelector('.card-subtotal').textContent = formatRpSimple(total);
}

function copyFirstCustomerItems() {
    const cards = Array.from(document.querySelectorAll('#manualCustomerContainer .bulk-order-card'));
    if (cards.length < 2) {
        alert('Tambahkan minimal 2 pelanggan terlebih dahulu.');
        return;
    }
    const sourceItems = [];
    cards[0].querySelectorAll('.bulk-item-row').forEach(row => {
        const vid = row.querySelector('.item-var-select').value;
        const qty = parseInt(row.querySelector('.item-qty-input').value || 0);
        if (vid && qty > 0) {
            sourceItems.push({ variation_id: vid, qty: qty });
        }
    });
    if (!sourceItems.length) {
        alert('Isi minimal 1 produk pada Pelanggan #1.');
        return;
    }
    for (let i = 1; i < cards.length; i++) {
        const wrap = cards[i].querySelector('.items-wrap');
        wrap.innerHTML = '';
        sourceItems.forEach(it => addItemRowToCard(cards[i].id, it));
    }
}

function updateManualCount() {
    const el = document.getElementById('manualTotalCount');
    if (el) el.textContent = document.querySelectorAll('#manualCustomerContainer .bulk-order-card').length;
}

function submitManualBulkOrder() {
    const cards = document.querySelectorAll('#manualCustomerContainer .bulk-order-card');
    const orders = [];
    for (const card of cards) {
        const custId = card.querySelector('.cust-select').value || null;
        const custName = card.querySelector('.cust-name-input').value.trim();
        const custPhone = card.querySelector('.cust-phone-input').value.trim();
        const status = card.querySelector('.cust-status').value;
        const method = card.querySelector('.cust-method').value;
        if (!custName) {
            alert('Setiap pelanggan wajib memiliki nama.');
            return false;
        }
        const items = [];
        card.querySelectorAll('.bulk-item-row').forEach(row => {
            const vid = parseInt(row.querySelector('.item-var-select').value || 0);
            const qty = parseInt(row.querySelector('.item-qty-input').value || 0);
            const price = parseFloat(row.querySelector('.item-price-input').value || 0);
            if (vid > 0 && qty > 0) {
                items.push({ variation_id: vid, qty: qty, unit_price: price });
            }
        });
        if (!items.length) {
            alert(`Pelanggan "${custName}" belum memiliki item produk.`);
            return false;
        }
        orders.push({
            customer_id: custId ? parseInt(custId) : null,
            customer_name: custName,
            customer_phone: custPhone,
            status: status,
            payment_method: status === 'Debt' ? 'Kasbon' : method,
            items: items,
        });
    }
    if (!orders.length) return false;
    document.getElementById('ordersJsonInput').value = JSON.stringify(orders);
    return confirm(`Proses ${orders.length} pesanan pelanggan sekaligus?`);
}

async function openBatchDetail(batchId, batchNum) {
    document.getElementById('bdTitle').textContent = batchNum;
    const tbody = document.getElementById('bdTbody');
    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted" style="padding:24px;">Memuat...</td></tr>';
    openModal('modalBatchDetail');

    try {
        const res = await fetch(`?action=batch_detail&id=${batchId}`);
        const data = await res.json();
        if (!data.success || !data.sales.length) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted" style="padding:24px;">Tidak ada invoice.</td></tr>';
            return;
        }
        tbody.innerHTML = data.sales.map(s => `
            <tr>
                <td><code>${s.invoice_number}</code></td>
                <td class="text-bold">${s.customer_name}</td>
                <td><span class="badge badge-info">${s.price_type_name || 'Umum'}</span></td>
                <td style="text-align:center;">${s.total_qty} pcs</td>
                <td style="text-align:right;" class="text-bold">${formatRpSimple(s.grand_total)}</td>
                <td style="text-align:center;">
                    <span class="badge ${s.status === 'Paid' ? 'badge-success' : 'badge-warning'}">${s.status === 'Paid' ? 'Lunas' : 'Kasbon'}</span>
                </td>
                <td style="text-align:center;">
                    <div style="display:flex; gap:4px; justify-content:center;">
                        <a href="${BASE_URL_JS}/admin/print_invoice.php?id=${s.id}&type=a4" target="_blank" class="btn btn-sm btn-outline">A4</a>
                        <a href="${BASE_URL_JS}/admin/print_invoice.php?id=${s.id}&type=thermal" target="_blank" class="btn btn-sm btn-outline">Struk</a>
                    </div>
                </td>
            </tr>
        `).join('');
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="7" class="text-center text-danger" style="padding:24px;">Gagal memuat invoice.</td></tr>';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    if (document.getElementById('manualCustomerContainer')) {
        addCustomerOrderCard();
    }
});
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
