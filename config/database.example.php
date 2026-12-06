<?php
/**
 * Kasir Ibtidaiyah - Database Configuration Template
 * Salin file ini menjadi config/database.php dan sesuaikan kredensial database.
 */

class Database {
    private static $instance = null;
    private $pdo;

    // Konfigurasi Database
    private $host = 'localhost';
    private $dbname = 'nama_database';
    private $username = 'user_database';
    private $password = '';
    private $charset = 'utf8mb4';


    private function __construct() {
        try {
            $dsn = "mysql:host={$this->host};dbname={$this->dbname};charset={$this->charset}";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_PERSISTENT         => true,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$this->charset}",
            ];
            $this->pdo = new PDO($dsn, $this->username, $this->password, $options);
        } catch (PDOException $e) {
            die('<div style="font-family:sans-serif;padding:40px;text-align:center;">
                <h2 style="color:#dc3545;">Koneksi Database Gagal</h2>
                <p>Pastikan MySQL sudah berjalan dan database <strong>' . $this->dbname . '</strong> sudah dibuat.</p>
                <p style="color:#666;font-size:13px;">Error: ' . $e->getMessage() . '</p>
            </div>');
        }
    }

    /**
     * Mendapatkan instance koneksi (Singleton)
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Mendapatkan objek PDO
     */
    public function getConnection() {
        return $this->pdo;
    }

    /**
     * Shortcut: Mendapatkan PDO langsung
     */
    public static function conn() {
        $pdo = self::getInstance()->getConnection();
        self::runMigrations($pdo);
        return $pdo;
    }

    /**
     * Auto-migration: tambahkan kolom baru jika belum ada.
     * Dijalankan sekali per request (cached via static flag).
     */
    private static function runMigrations(PDO $pdo): void {
        static $migrated = false;
        if ($migrated) return;
        $migrated = true;

        try {
            // Cek kolom price_type_name di tabel sales
            $cols = $pdo->query("SHOW COLUMNS FROM sales LIKE 'price_type_name'")->fetchAll();
            if (empty($cols)) {
                $pdo->exec("ALTER TABLE sales ADD COLUMN price_type_name VARCHAR(50) DEFAULT 'Umum' AFTER customer_name");
                // Populate existing data dari customer price type
                $pdo->exec("UPDATE sales s LEFT JOIN customers c ON s.customer_id = c.id LEFT JOIN price_types pt ON c.price_type_id = pt.id SET s.price_type_name = COALESCE(pt.name, 'Umum') WHERE s.price_type_name IS NULL OR s.price_type_name = 'Umum'");
            }

            // Cek kolom price_type di tabel sale_details
            $cols2 = $pdo->query("SHOW COLUMNS FROM sale_details LIKE 'price_type'")->fetchAll();
            if (empty($cols2)) {
                $pdo->exec("ALTER TABLE sale_details ADD COLUMN price_type VARCHAR(50) DEFAULT 'Umum' AFTER variation_name");
            }
        } catch (PDOException $e) {
            // Jangan crash aplikasi kalau migrasi gagal
            error_log('Auto-migration warning: ' . $e->getMessage());
        }
    }

    // Cegah cloning & unserialization
    private function __clone() {}
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}
