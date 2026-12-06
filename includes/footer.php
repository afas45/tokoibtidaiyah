            </main>
        </div><!-- .main-content -->
    </div><!-- .admin-layout -->

    <!-- Toast Container -->
    <div class="toast-container" id="toastContainer"></div>

    <!-- Admin Mobile Bottom Navigation -->
    <nav class="admin-bottom-nav" id="adminBottomNav" aria-label="Navigasi Bawah">
        <a href="<?= BASE_URL ?>/admin/index.php" class="admin-bottom-nav-item <?= ($currentPage === 'index.php') ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
            <span>Beranda</span>
        </a>
        <?php if (hasPermission('menu_pos')): ?>
        <a href="<?= BASE_URL ?>/pos/index.php" class="admin-bottom-nav-item">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
            <span>Kasir</span>
        </a>
        <?php endif; ?>
        <?php if (hasPermission('menu_produk')): ?>
        <a href="<?= BASE_URL ?>/admin/products.php" class="admin-bottom-nav-item <?= in_array($currentPage, ['products.php', 'variations.php', 'prices.php']) ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="16.5" y1="9.4" x2="7.5" y2="4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
            <span>Produk</span>
        </a>
        <?php endif; ?>
        <?php if (hasPermission('menu_laporan_penjualan')): ?>
        <a href="<?= BASE_URL ?>/admin/sales_report.php" class="admin-bottom-nav-item <?= in_array($currentPage, ['sales_report.php', 'cash_flow.php']) ? 'active' : '' ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
            <span>Laporan</span>
        </a>
        <?php endif; ?>
        <button type="button" class="admin-bottom-nav-item" onclick="toggleSidebar()" aria-label="Buka Menu">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            <span>Menu</span>
        </button>
    </nav>

    <!-- Core JavaScript -->
    <script src="<?= ASSETS_URL ?>/js/app.js?v=<?= time() ?>"></script>
    <script src="<?= ASSETS_URL ?>/js/mobile-helpers.js?v=<?= time() ?>"></script>
    
    <?php if (isset($extraJs)): ?>
        <?php foreach ((array)$extraJs as $js): ?>
            <script src="<?= ASSETS_URL ?>/js/<?= $js ?>?v=<?= time() ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>
    
    <?php if (isset($inlineJs)): ?>
        <script><?= $inlineJs ?></script>
    <?php endif; ?>
    
    <script>
        if (typeof lucide !== 'undefined') {
            lucide.createIcons();
        }
    </script>
</body>
</html>
