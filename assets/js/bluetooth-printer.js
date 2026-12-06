/**
 * KASIR IBTIDAIYAH - Web Bluetooth Printer for 58mm / 80mm Thermal Printers
 * ESC/POS Encoder & Connection Handler
 */

class BluetoothPrinter {
    constructor() {
        this.device = null;
        this.server = null;
        this.characteristic = null;
        this.maxChunk = 20; // Maximum MTU payload for standard BLE
        this.chunkDelay = 15; // Delay between chunks in ms to prevent buffer overflow
        this.paperWidthChars = 32; // 32 characters for standard 58mm thermal
    }

    // List of common 16-bit and 128-bit BLE service UUIDs used by generic thermal printers
    getServiceUUIDs() {
        return [
            '000018f0-0000-1000-8000-00805f9b34fb', // Generic thermal printer service
            '0000e781-0000-1000-8000-00805f9b34fb', // POS-58
            'e7810a71-73ae-499d-8c15-faa9aef0c3f2', 
            '49535343-fe7d-4ae5-8fa9-9fafd205e455', // ISSC transparent UART (Microchip)
            '0000fff0-0000-1000-8000-00805f9b34fb', // Generic Chinese thermal (MTP-II, PT-210, etc.)
            '0000ffe0-0000-1000-8000-00805f9b34fb', // HM-10 / CC2541 UART
            '0000ff00-0000-1000-8000-00805f9b34fb',
            '0000ae00-0000-1000-8000-00805f9b34fb',
            '0000ae30-0000-1000-8000-00805f9b34fb',
            '000018f1-0000-1000-8000-00805f9b34fb',
            '0000fee7-0000-1000-8000-00805f9b34fb'
        ];
    }

    async connect() {
        if (!navigator.bluetooth) {
            throw new Error("Browser Anda belum mendukung Web Bluetooth API. Gunakan Google Chrome di PC (Windows/Mac) atau Android.");
        }

        try {
            console.log('Mencari printer Bluetooth...');
            const services = this.getServiceUUIDs();

            // acceptAllDevices: true allows showing all nearby bluetooth devices
            this.device = await navigator.bluetooth.requestDevice({
                acceptAllDevices: true,
                optionalServices: services
            });

            if (!this.device) {
                throw new Error("Pemilihan printer dibatalkan.");
            }

            console.log('Menghubungkan ke GATT Server:', this.device.name);

            this.device.addEventListener('gattserverdisconnected', () => {
                console.log('Printer Bluetooth terputus.');
                this.server = null;
                this.characteristic = null;
            });

            this.server = await this.device.gatt.connect();

            let targetChar = null;

            // Step 1: Scan semua primary services yang ada
            try {
                const primaryServices = await this.server.getPrimaryServices();
                for (const s of primaryServices) {
                    try {
                        const chars = await s.getCharacteristics();
                        const writable = chars.find(c => c.properties.write || c.properties.writeWithoutResponse);
                        if (writable) {
                            targetChar = writable;
                            break;
                        }
                    } catch(e) {}
                }
            } catch(e) {
                console.log('Gagal scan otomatis getPrimaryServices, mencoba daftar UUID...', e);
            }

            // Step 2: Coba cari per service UUID dari daftar
            if (!targetChar) {
                for (const uuid of services) {
                    try {
                        const s = await this.server.getPrimaryService(uuid);
                        const chars = await s.getCharacteristics();
                        const writable = chars.find(c => c.properties.write || c.properties.writeWithoutResponse);
                        if (writable) {
                            targetChar = writable;
                            break;
                        }
                    } catch(e) {}
                }
            }

            if (!targetChar) {
                throw new Error("Tidak ditemukan jalur cetak (write characteristic) pada perangkat ini. Pastikan perangkat adalah Thermal Printer Bluetooth BLE.");
            }

            this.characteristic = targetChar;
            console.log('Printer Bluetooth berhasil terhubung!', this.device.name);
            return true;
        } catch (error) {
            console.error('Koneksi Bluetooth gagal:', error);
            if (error.name === 'NotFoundError') {
                throw new Error("Pencarian printer dibatalkan atau perangkat tidak dipilih.");
            } else if (error.name === 'SecurityError') {
                throw new Error("Akses Bluetooth diblokir oleh izin browser.");
            } else {
                throw error;
            }
        }
    }

    async disconnect() {
        if (this.device && this.device.gatt && this.device.gatt.connected) {
            this.device.gatt.disconnect();
        }
        this.device = null;
        this.server = null;
        this.characteristic = null;
    }

    isConnected() {
        return !!(this.device && this.server && this.device.gatt && this.device.gatt.connected && this.characteristic);
    }

    // --- ESC/POS Builder ---
    buildReceiptData(data) {
        const MAX_CHAR = this.paperWidthChars || 32;
        let buffer = [];

        // ESC/POS Commands
        const CMD_INIT = [0x1B, 0x40];
        const CMD_ALIGN_LEFT = [0x1B, 0x61, 0x00];
        const CMD_ALIGN_CENTER = [0x1B, 0x61, 0x01];
        const CMD_ALIGN_RIGHT = [0x1B, 0x61, 0x02];
        const CMD_BOLD_ON = [0x1B, 0x45, 0x01];
        const CMD_BOLD_OFF = [0x1B, 0x45, 0x00];
        const CMD_NEWLINE = [0x0A];

        const push = (arr) => { buffer.push(...arr); };
        const encoder = new TextEncoder();

        const unescapeHtml = (str) => {
            if (!str) return '';
            return String(str)
                .replace(/&amp;/g, '&')
                .replace(/&lt;/g, '<')
                .replace(/&gt;/g, '>')
                .replace(/&quot;/g, '"')
                .replace(/&#039;/g, "'")
                .replace(/&nbsp;/g, ' ');
        };

        const cleanText = (str) => {
            return unescapeHtml(str).replace(/[^\x20-\x7E\n]/g, '');
        };

        const text = (str) => {
            push(Array.from(encoder.encode(cleanText(str))));
        };
        const textLn = (str) => {
            text(str);
            push(CMD_NEWLINE);
        };

        const formatRupiah = (number) => {
            return 'Rp ' + Number(number || 0).toLocaleString('id-ID');
        };

        // Formatter 2 kolom kiri dan kanan
        const formatRowLn = (left, right) => {
            left = cleanText(String(left || ''));
            right = cleanText(String(right || ''));
            if (!right) {
                textLn(left);
                return;
            }
            if (!left) {
                textLn(" ".repeat(Math.max(0, MAX_CHAR - right.length)) + right);
                return;
            }
            if (left.length + right.length + 1 > MAX_CHAR) {
                textLn(left);
                textLn(" ".repeat(Math.max(0, MAX_CHAR - right.length)) + right);
            } else {
                let spaces = MAX_CHAR - left.length - right.length;
                textLn(left + " ".repeat(spaces) + right);
            }
        };

        const lineDashed = () => {
            textLn("-".repeat(MAX_CHAR));
        };

        // === MULAI FORMAT STRUK ESC/POS ===
        push(CMD_INIT);

        // Header Toko
        push(CMD_ALIGN_CENTER);
        push(CMD_BOLD_ON);
        textLn(data.store_name || 'Toko Ibtidaiyah');
        push(CMD_BOLD_OFF);

        if (data.store_tagline) {
            textLn(data.store_tagline);
        }
        if (data.store_address) {
            let addr = data.store_address.split('\n');
            addr.forEach(l => {
                if (l.trim()) textLn(l.trim());
            });
        }
        if (data.store_phone) {
            textLn("Telp: " + data.store_phone);
        }

        // Divider
        lineDashed();

        // Info Transaksi
        push(CMD_ALIGN_LEFT);
        formatRowLn(data.invoice_number || '-', "Ksr: " + (data.cashier_name || 'Owner'));

        let dateStr = "";
        if (data.date) {
            let d = new Date(data.date);
            if (!isNaN(d.getTime())) {
                dateStr = d.toLocaleDateString('id-ID', {day:'2-digit', month:'2-digit', year:'numeric'}) + ' ' + 
                          d.toLocaleTimeString('id-ID', {hour:'2-digit', minute:'2-digit'}).replace(/\./g, ':');
            } else {
                dateStr = String(data.date);
            }
        }
        let custName = data.customer_name || "Umum";
        if (data.customer_type) {
            custName += " (" + data.customer_type + ")";
        }
        formatRowLn(dateStr, "Plg: " + custName);

        if (data.price_type_name) {
            formatRowLn("Tipe Harga: " + data.price_type_name, "");
        }

        lineDashed();

        // Daftar Barang
        if (data.items && data.items.length > 0) {
            data.items.forEach((item, index) => {
                let name = (index + 1) + ". " + item.product_name;
                if (item.variation_name) {
                    name += " (" + item.variation_name + ")";
                }
                if (item.price_type && item.price_type !== (data.price_type_name || 'Umum') && item.price_type !== 'Default') {
                    name += " [" + item.price_type + "]";
                }
                textLn(name);

                let qtyPrice = "   " + item.qty + " x " + formatRupiah(item.unit_price);
                formatRowLn(qtyPrice, formatRupiah(item.subtotal));

                if (item.discount_amount && Number(item.discount_amount) > 0) {
                    formatRowLn("   (Diskon)", "-" + formatRupiah(item.discount_amount));
                }
            });
        }

        lineDashed();

        // Ringkasan Pembayaran
        if (data.discount_amount && Number(data.discount_amount) > 0) {
            formatRowLn("Subtotal", formatRupiah(data.total_amount || data.grand_total));
            formatRowLn("Diskon", "-" + formatRupiah(data.discount_amount));
        }

        push(CMD_BOLD_ON);
        formatRowLn("TOTAL", formatRupiah(data.grand_total || 0));
        push(CMD_BOLD_OFF);

        if (!data.is_debt) {
            let method = data.payment_method || 'Tunai';
            formatRowLn("Bayar (" + method + ")", formatRupiah(data.paid_amount || data.grand_total || 0));
            push(CMD_BOLD_ON);
            formatRowLn("Kembalian", formatRupiah(data.change || 0));
            push(CMD_BOLD_OFF);
        } else {
            push(CMD_BOLD_ON);
            formatRowLn("STATUS", "KASBON");
            push(CMD_BOLD_OFF);

            if (data.down_payment && Number(data.down_payment) > 0) {
                formatRowLn("Uang Muka (" + (data.payment_method || 'Tunai') + ")", formatRupiah(data.down_payment));
            }
            let remainingDebt = data.debt_amount != null ? data.debt_amount : (Number(data.grand_total || 0) - Number(data.down_payment || 0));
            formatRowLn("Sisa Tagihan", formatRupiah(remainingDebt));

            if (data.outstanding_debt != null) {
                formatRowLn("Total Kasbon Plg", formatRupiah(data.outstanding_debt));
            }
        }

        if (data.notes) {
            lineDashed();
            textLn("Catatan: " + data.notes);
        }

        // Footer
        push(CMD_NEWLINE);
        push(CMD_ALIGN_CENTER);
        let footer = data.receipt_footer || 'Terima kasih atas kunjungan Anda';
        let footerLines = footer.split('\n');
        footerLines.forEach(l => {
            if (l.trim()) textLn(l.trim());
        });

        // Blank lines untuk spasi sobek kertas
        push(CMD_NEWLINE);
        push(CMD_NEWLINE);
        push(CMD_NEWLINE);

        return new Uint8Array(buffer);
    }

    // Mengirim byte data ke printer melalui BLE dalam paket chunk
    async sendData(dataArray) {
        if (!this.characteristic) throw new Error("Printer belum terhubung.");

        console.log("Mengirim data ESC/POS, total byte:", dataArray.length);

        for (let i = 0; i < dataArray.length; i += this.maxChunk) {
            let chunk = dataArray.slice(i, i + this.maxChunk);
            try {
                if (this.characteristic.properties.writeWithoutResponse) {
                    await this.characteristic.writeValueWithoutResponse(chunk);
                } else {
                    await this.characteristic.writeValue(chunk);
                }
                // Delay 15ms antar paket agar buffer printer thermal tidak overflow
                await new Promise(r => setTimeout(r, this.chunkDelay));
            } catch (err) {
                console.error("Gagal mengirim chunk data ke printer:", err);
                throw err;
            }
        }
    }

    async printReceipt(data) {
        try {
            if (!this.isConnected()) {
                await this.connect();
            }
            const escPosData = this.buildReceiptData(data);
            await this.sendData(escPosData);
            return true;
        } catch (error) {
            throw error;
        }
    }

    // Support RawBT di Android (membuka intent RawBT untuk cetak Classic BT / BLE)
    getRawBtUrl(data) {
        const uint8 = this.buildReceiptData(data);
        let binary = '';
        for (let i = 0; i < uint8.byteLength; i++) {
            binary += String.fromCharCode(uint8[i]);
        }
        const base64 = btoa(binary);
        return "rawbt:data:application/octet-stream;base64," + base64;
    }

    printRawBt(data) {
        const url = this.getRawBtUrl(data);
        window.location.href = url;
    }
}

// Inisialisasi global instance
window.btPrinter = new BluetoothPrinter();
