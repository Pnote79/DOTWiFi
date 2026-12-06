<?php
declare(strict_types=1);

/**
 * Konfigurasi QRIS Traktir Coffee untuk Wizard Instalasi DOiTWiFi.
 * Pembayaran diverifikasi otomatis lewat endpoint PayHook di server developer.
 */
return [
    'merchant_name' => 'Toko KWHotspot',
    'qris_static'   => '00020101021126570011ID.DANA.WWW011893600915397100834302099710083430303UMI51440014ID.CO.QRIS.WWW0215ID10254239906500303UMI5204481453033605802ID5915Toko KWHotspot 6015Kab. Gunung Kid6105558636304F111',
    'verify_url'    => 'https://info.kwhotspot.online/shop/coffee_check.php',
    'min_amount'    => 20000,
    'max_amount'    => 50000,
    'ttl_seconds'   => 1800,
];
