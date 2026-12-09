<?php
declare(strict_types=1);

/**
 * Konfigurasi Aktivasi QRIS Wizard Instalasi DOiTWiFi.
 * QRIS dinamis (GoPay/DANA/Merchant aktif) diambil LIVE langsung dari database
 * server pusat (https://info.kwhotspot.online/shop/coffee_check.php) — tidak lagi
 * disimpan statis di file ini agar selalu mengikuti QRIS terbaru di database pusat.
 */
return [
    'merchant_name' => 'KWHotspot',
    'qris_static'   => '',
    'verify_url'    => 'https://info.kwhotspot.online/shop/coffee_check.php',
    'min_amount'    => 20000,
    'max_amount'    => 50000,
    'ttl_seconds'   => 1800,
];
