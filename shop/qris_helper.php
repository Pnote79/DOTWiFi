<?php
declare(strict_types=1);

if (!defined('UNIQUE_AMOUNT_THRESHOLD')) {
    define('UNIQUE_AMOUNT_THRESHOLD', 30000);
}

/**
 * Nominal QRIS unik.
 *   - Tagihan < 30.000  : dikurangi acak 1–499  (mis. 15.000 → 14.6xx)
 *   - Tagihan >= 30.000 : ditambah acak 1–999   (mis. 50.000 → 50.5xx)
 * Nominal bawah dijaga agar tidak kurang dari 1.000.
 */
function uniqueQrisAmount(int $base): int
{
    if ($base < UNIQUE_AMOUNT_THRESHOLD) {
        $result = $base - random_int(1, 299);
        return max(1000, $result);
    }

    return $base + random_int(1, 999);
}

/**
 * Menghitung CRC16 CCITT-FALSE untuk string QRIS.
 */
function calculateCRC16(string $payload): string
{
    $crc = 0xFFFF;
    for ($i = 0; $i < strlen($payload); $i++) {
        $crc ^= (ord($payload[$i]) << 8);
        for ($j = 0; $j < 8; $j++) {
            if (($crc & 0x8000) !== 0) {
                $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
            } else {
                $crc = ($crc << 1) & 0xFFFF;
            }
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

/**
 * Mengubah QRIS statis menjadi QRIS dinamis dengan menyisipkan nominal.
 */
function makeDynamicQris(string $staticQris, int $amount): string
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Nominal harus lebih dari 0.');
    }

    $qris = trim($staticQris);

    // 1. PERBAIKAN: Buang 8 karakter terakhir, bukan 4.
    // 8 karakter = "6304" + 4 digit CRC lama.
    // Kalau cuma buang 4, tag "6304" lama masih ketinggalan dan nanti jadi dobel.
    if (substr($qris, -8, 4) !== '6304') {
        throw new InvalidArgumentException('QRIS statis tidak valid, tidak ada tag 6304.');
    }
    $qris = substr($qris, 0, -8);

    // 2. PERBAIKAN: Ubah Point of Initiation Method (Tag 01) dari '11' jadi '12'.
    // Struktur: 000201 | 010211 | ...
    // Tag 00 = 6 karakter pertama, Tag 01 = 6 karakter berikutnya (posisi 6).
    // Jangan pakai str_replace, bisa kena angka yang sama di tempat lain.
    $tag01 = substr($qris, 6, 6);
    if ($tag01 === '010211') {
        $qris = substr($qris, 0, 6) . '010212' . substr($qris, 12);
    } elseif ($tag01 !== '010212') {
        throw new InvalidArgumentException('Tag 01 tidak ditemukan di awal QRIS. Isi: ' . $tag01);
    }

    // 3. Format Tag 54 untuk nominal (Format: 54{panjang}{nominal})
    $amountStr = (string)$amount;
    $amountLen = str_pad((string)strlen($amountStr), 2, '0', STR_PAD_LEFT);
    $tag54 = "54" . $amountLen . $amountStr;

    // 4. PERBAIKAN: Cari posisi Tag 58 (5802ID) saja sebagai patokan.
    // Jangan pakai strpos($qris, '59'), karena angka '59' bisa muncul di mana saja.
    $pos = strpos($qris, '5802ID');
    if ($pos === false) {
        throw new InvalidArgumentException('Tag 58 (5802ID) tidak ditemukan.');
    }

    // PERBAIKAN: Hapus Tag 54 lama jika sudah ada, biar tidak dobel.
    $before58 = substr($qris, 0, $pos);
    if (preg_match('/54(\d{2})(\d+)$/', $before58, $m)) {
        $before58 = substr($before58, 0, -strlen($m[0]));
        $qris = $before58 . substr($qris, $pos);
        $pos = strlen($before58);
    }

    // Sisipkan Tag 54 baru sebelum Tag 58
    $qris = substr_replace($qris, $tag54, $pos, 0);

    // 5. Tambahkan kembali Tag CRC16 (Tag 63, panjang 04)
    $qrisWithCrcTag = $qris . "6304";
    $crc = calculateCRC16($qrisWithCrcTag);

    return $qrisWithCrcTag . $crc;
}