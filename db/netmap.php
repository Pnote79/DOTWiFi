<?php
declare(strict_types=1);

/**
 * netmap.php — Penyimpanan Peta Jaringan (Server, ODC, ODP, Tiang, AP, Pelanggan & Jalur Kabel)
 *              serta migrasi aman role 'teknisi' pada tabel users di SQLite (storage/app.sqlite).
 */

require_once __DIR__ . '/db.php';

if (!function_exists('usersEnsureTeknisiRole')) {
    /**
     * Pastikan tabel users menerima role 'teknisi' (migrasi otomatis dari CHECK (role IN ('admin','seller'))).
     */
    function usersEnsureTeknisiRole(?PDO $pdo = null): void
    {
        static $migrated = false;
        if ($migrated) {
            return;
        }
        $pdo = $pdo ?? db();
        try {
            $tblSql = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn() ?: '');
            if ($tblSql !== '' && str_contains($tblSql, 'CHECK') && !str_contains($tblSql, "'teknisi'")) {
                $pdo->beginTransaction();
                $pdo->exec('DROP TABLE IF EXISTS users_mig_teknisi');
                $pdo->exec("
                    CREATE TABLE users_mig_teknisi (
                        id            INTEGER PRIMARY KEY AUTOINCREMENT,
                        username      TEXT NOT NULL UNIQUE,
                        password_hash TEXT NOT NULL,
                        role          TEXT NOT NULL DEFAULT 'seller' CHECK (role IN ('admin','seller','teknisi')),
                        phone         TEXT NOT NULL DEFAULT '',
                        telegram      TEXT NOT NULL DEFAULT '',
                        chat_id       TEXT NOT NULL DEFAULT '',
                        balance       INTEGER NOT NULL DEFAULT 0,
                        is_active     INTEGER NOT NULL DEFAULT 1,
                        created_at    DATETIME DEFAULT (datetime('now', '+7 hours'))
                    )
                ");
                $pdo->exec('
                    INSERT INTO users_mig_teknisi
                        (id, username, password_hash, role, phone, telegram, chat_id, balance, is_active, created_at)
                    SELECT
                        id, username, password_hash, role, phone, telegram, chat_id, balance, is_active, created_at
                    FROM users
                ');
                $pdo->exec('DROP TABLE users');
                $pdo->exec('ALTER TABLE users_mig_teknisi RENAME TO users');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_role ON users(role)');
                $pdo->commit();
            }
            $migrated = true;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('usersEnsureTeknisiRole: ' . $e->getMessage());
        }
    }
}

if (!function_exists('netmapEnsureTables')) {
    /**
     * Pastikan tabel netmap_nodes dan netmap_links tersedia di SQLite.
     */
    function netmapEnsureTables(?PDO $pdo = null): PDO
    {
        static $ready = false;
        $pdo = $pdo ?? db();
        if (!$ready) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS netmap_nodes (
                    id          INTEGER PRIMARY KEY AUTOINCREMENT,
                    code        TEXT NOT NULL DEFAULT '',
                    name        TEXT NOT NULL,
                    type        TEXT NOT NULL CHECK (type IN ('server','odc','odp','tiang','ap','pelanggan')),
                    parent_id   INTEGER DEFAULT NULL,
                    lat         REAL NOT NULL,
                    lng         REAL NOT NULL,
                    capacity    INTEGER NOT NULL DEFAULT 0,
                    port_no     INTEGER NOT NULL DEFAULT 0,
                    splitter    TEXT NOT NULL DEFAULT '',
                    status      TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance','nonaktif')),
                    address     TEXT NOT NULL DEFAULT '',
                    phone       TEXT NOT NULL DEFAULT '',
                    ip_address  TEXT NOT NULL DEFAULT '',
                    pppoe_user  TEXT NOT NULL DEFAULT '',
                    optical_rx  TEXT NOT NULL DEFAULT '',
                    notes       TEXT NOT NULL DEFAULT '',
                    updated_by  TEXT NOT NULL DEFAULT '',
                    created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                    updated_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_type ON netmap_nodes(type, status)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_parent ON netmap_nodes(parent_id)');

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS netmap_links (
                    id           INTEGER PRIMARY KEY AUTOINCREMENT,
                    name         TEXT NOT NULL DEFAULT '',
                    link_type    TEXT NOT NULL DEFAULT 'distribusi' CHECK (link_type IN ('backbone','distribusi','dropcore','wireless')),
                    from_node_id INTEGER DEFAULT NULL,
                    to_node_id   INTEGER DEFAULT NULL,
                    points_json  TEXT NOT NULL DEFAULT '[]',
                    length_m     REAL NOT NULL DEFAULT 0,
                    core_info    TEXT NOT NULL DEFAULT '',
                    color        TEXT NOT NULL DEFAULT '',
                    status       TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance')),
                    notes        TEXT NOT NULL DEFAULT '',
                    updated_by   TEXT NOT NULL DEFAULT '',
                    created_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                    updated_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_links_type ON netmap_links(link_type, status)');
            $ready = true;
        }
        return $pdo;
    }
}

if (!function_exists('netmapHaversineMeters')) {
    /**
     * Hitung total panjang jalur polyline (array of [lat, lng]) dalam meter menggunakan Haversine.
     *
     * @param array<int, array{0:float,1:float}> $points
     */
    function netmapHaversineMeters(array $points): float
    {
        $n = count($points);
        if ($n < 2) {
            return 0.0;
        }
        $total = 0.0;
        $R     = 6371000.0;
        for ($i = 1; $i < $n; $i++) {
            $lat1 = deg2rad((float) $points[$i - 1][0]);
            $lon1 = deg2rad((float) $points[$i - 1][1]);
            $lat2 = deg2rad((float) $points[$i][0]);
            $lon2 = deg2rad((float) $points[$i][1]);
            $dLat = $lat2 - $lat1;
            $dLon = $lon2 - $lon1;
            $a    = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLon / 2) ** 2;
            $c    = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
            $total += $R * $c;
        }
        return round($total, 1);
    }
}

if (!function_exists('netmapNormalizePoints')) {
    /**
     * Validasi dan normalisasi daftar titik koordinat [[lat, lng], ...].
     *
     * @param mixed $raw
     * @return array<int, array{0:float,1:float}>
     */
    function netmapNormalizePoints(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $pt) {
            if (!is_array($pt) || count($pt) < 2) {
                continue;
            }
            $lat = is_numeric($pt[0] ?? ($pt['lat'] ?? null)) ? (float) ($pt[0] ?? $pt['lat']) : null;
            $lng = is_numeric($pt[1] ?? ($pt['lng'] ?? null)) ? (float) ($pt[1] ?? $pt['lng']) : null;
            if ($lat === null || $lng === null) {
                continue;
            }
            if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
                continue;
            }
            $clean[] = [round($lat, 7), round($lng, 7)];
        }
        return $clean;
    }
}

if (!function_exists('netmapDefaultLinkColor')) {
    function netmapDefaultLinkColor(string $linkType): string
    {
        return match ($linkType) {
            'backbone'   => '#dc2626',
            'distribusi' => '#2563eb',
            'dropcore'   => '#16a34a',
            'wireless'   => '#f59e0b',
            default      => '#2563eb',
        };
    }
}

if (!function_exists('netmapAutoCode')) {
    function netmapAutoCode(PDO $pdo, string $type): string
    {
        $prefix = match ($type) {
            'server'    => 'SRV',
            'odc'       => 'ODC',
            'odp'       => 'ODP',
            'tiang'     => 'TNG',
            'ap'        => 'AP',
            'pelanggan' => 'PLG',
            default     => 'NOD',
        };
        $st = $pdo->prepare('SELECT COUNT(*) FROM netmap_nodes WHERE type = :t');
        $st->execute([':t' => $type]);
        $next = ((int) $st->fetchColumn()) + 1;
        return sprintf('%s-%02d', $prefix, $next);
    }
}

if (!function_exists('netmapListAll')) {
    /**
     * Ambil seluruh node (lengkap dengan jumlah port terpakai & nama parent), jalur kabel, dan ringkasan statistik.
     *
     * @return array{nodes:array<int,array<string,mixed>>, links:array<int,array<string,mixed>>, summary:array<string,mixed>}
     */
    function netmapListAll(): array
    {
        $pdo   = netmapEnsureTables();
        $nodes = $pdo->query('SELECT * FROM netmap_nodes ORDER BY CASE type WHEN \'server\' THEN 0 WHEN \'odc\' THEN 1 WHEN \'odp\' THEN 2 WHEN \'tiang\' THEN 3 WHEN \'ap\' THEN 4 ELSE 5 END, id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $links = $pdo->query('SELECT * FROM netmap_links ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $byId      = [];
        $usedCount = [];
        foreach ($nodes as $n) {
            $nid        = (int) $n['id'];
            $byId[$nid] = $n;
            $pid        = (int) ($n['parent_id'] ?? 0);
            if ($pid > 0) {
                $usedCount[$pid] = ($usedCount[$pid] ?? 0) + 1;
            }
        }

        $summary = [
            'server'          => 0,
            'odc'             => 0,
            'odp'             => 0,
            'tiang'           => 0,
            'ap'              => 0,
            'pelanggan'       => 0,
            'gangguan'        => 0,
            'odp_ports_total' => 0,
            'odp_ports_used'  => 0,
            'links_count'     => count($links),
            'total_length_m'  => 0.0,
        ];

        $outNodes = [];
        foreach ($nodes as $n) {
            $nid  = (int) $n['id'];
            $pid  = $n['parent_id'] !== null && (int) $n['parent_id'] > 0 ? (int) $n['parent_id'] : null;
            $type = (string) $n['type'];
            $cap  = max(0, (int) ($n['capacity'] ?? 0));
            $used = (int) ($usedCount[$nid] ?? 0);

            if (isset($summary[$type])) {
                $summary[$type]++;
            }
            if ((string) ($n['status'] ?? '') === 'gangguan') {
                $summary['gangguan']++;
            }
            if ($type === 'odp') {
                $summary['odp_ports_total'] += $cap;
                $summary['odp_ports_used']  += $used;
            }

            $outNodes[] = [
                'id'          => $nid,
                'code'        => (string) ($n['code'] ?? ''),
                'name'        => (string) ($n['name'] ?? ''),
                'type'        => $type,
                'parent_id'   => $pid,
                'parent_name' => ($pid !== null && isset($byId[$pid])) ? (string) ($byId[$pid]['name'] ?? '') : '',
                'lat'         => (float) $n['lat'],
                'lng'         => (float) $n['lng'],
                'capacity'    => $cap,
                'used_ports'  => $used,
                'port_no'     => max(0, (int) ($n['port_no'] ?? 0)),
                'splitter'    => (string) ($n['splitter'] ?? ''),
                'status'      => (string) ($n['status'] ?? 'aktif'),
                'address'     => (string) ($n['address'] ?? ''),
                'phone'       => (string) ($n['phone'] ?? ''),
                'ip_address'  => (string) ($n['ip_address'] ?? ''),
                'pppoe_user'  => (string) ($n['pppoe_user'] ?? ''),
                'optical_rx'  => (string) ($n['optical_rx'] ?? ''),
                'notes'       => (string) ($n['notes'] ?? ''),
                'updated_by'  => (string) ($n['updated_by'] ?? ''),
                'created_at'  => (string) ($n['created_at'] ?? ''),
                'updated_at'  => (string) ($n['updated_at'] ?? ''),
            ];
        }

        $outLinks = [];
        foreach ($links as $l) {
            $pts = netmapNormalizePoints($l['points_json'] ?? '[]');
            $len = (float) ($l['length_m'] ?? 0);
            if ($len <= 0 && count($pts) >= 2) {
                $len = netmapHaversineMeters($pts);
            }
            $summary['total_length_m'] += $len;
            $lt = (string) ($l['link_type'] ?? 'distribusi');
            $col = trim((string) ($l['color'] ?? ''));
            if ($col === '' || !preg_match('/^#[0-9a-fA-F]{3,8}$/', $col)) {
                $col = netmapDefaultLinkColor($lt);
            }
            $fromId = $l['from_node_id'] !== null && (int) $l['from_node_id'] > 0 ? (int) $l['from_node_id'] : null;
            $toId   = $l['to_node_id'] !== null && (int) $l['to_node_id'] > 0 ? (int) $l['to_node_id'] : null;

            $outLinks[] = [
                'id'           => (int) $l['id'],
                'name'         => (string) ($l['name'] ?? ''),
                'link_type'    => $lt,
                'from_node_id' => $fromId,
                'to_node_id'   => $toId,
                'from_name'    => ($fromId !== null && isset($byId[$fromId])) ? (string) ($byId[$fromId]['name'] ?? '') : '',
                'to_name'      => ($toId !== null && isset($byId[$toId])) ? (string) ($byId[$toId]['name'] ?? '') : '',
                'points'       => $pts,
                'length_m'     => round($len, 1),
                'core_info'    => (string) ($l['core_info'] ?? ''),
                'color'        => $col,
                'status'       => (string) ($l['status'] ?? 'aktif'),
                'notes'        => (string) ($l['notes'] ?? ''),
                'updated_by'   => (string) ($l['updated_by'] ?? ''),
                'updated_at'   => (string) ($l['updated_at'] ?? ''),
            ];
        }
        $summary['total_length_m'] = round((float) $summary['total_length_m'], 1);

        return [
            'nodes'   => $outNodes,
            'links'   => $outLinks,
            'summary' => $summary,
        ];
    }
}

if (!function_exists('netmapSaveNode')) {
    /**
     * Tambah atau perbarui node peta (Server/ODC/ODP/Tiang/AP/Pelanggan).
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    function netmapSaveNode(array $in, string $actor = ''): array
    {
        $pdo  = netmapEnsureTables();
        $id   = max(0, (int) ($in['id'] ?? 0));
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Nama titik / lokasi wajib diisi.');
        }

        $type = strtolower(trim((string) ($in['type'] ?? 'odp')));
        if (!in_array($type, ['server', 'odc', 'odp', 'tiang', 'ap', 'pelanggan'], true)) {
            $type = 'odp';
        }

        $lat = isset($in['lat']) && is_numeric($in['lat']) ? (float) $in['lat'] : null;
        $lng = isset($in['lng']) && is_numeric($in['lng']) ? (float) $in['lng'] : null;
        if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new InvalidArgumentException('Koordinat GPS (Latitude & Longitude) tidak valid.');
        }

        $status = strtolower(trim((string) ($in['status'] ?? 'aktif')));
        if (!in_array($status, ['aktif', 'gangguan', 'maintenance', 'nonaktif'], true)) {
            $status = 'aktif';
        }

        $parentId = (isset($in['parent_id']) && (int) $in['parent_id'] > 0) ? (int) $in['parent_id'] : null;
        if ($id > 0 && $parentId === $id) {
            $parentId = null;
        }

        $code = trim((string) ($in['code'] ?? ''));
        if ($code === '' && $id === 0) {
            $code = netmapAutoCode($pdo, $type);
        }

        $capacity  = max(0, min(512, (int) ($in['capacity'] ?? ($type === 'odp' ? 8 : ($type === 'odc' ? 16 : 0)))));
        $portNo    = max(0, min(512, (int) ($in['port_no'] ?? 0)));
        $splitter  = mb_substr(trim((string) ($in['splitter'] ?? '')), 0, 40);
        $address   = mb_substr(trim((string) ($in['address'] ?? '')), 0, 260);
        $phone     = mb_substr(trim((string) ($in['phone'] ?? '')), 0, 32);
        $ipAddress = mb_substr(trim((string) ($in['ip_address'] ?? '')), 0, 64);
        $pppoeUser = mb_substr(trim((string) ($in['pppoe_user'] ?? '')), 0, 80);
        $opticalRx = mb_substr(trim((string) ($in['optical_rx'] ?? '')), 0, 32);
        $notes     = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500);
        $now       = date('Y-m-d H:i:s');

        if ($id > 0) {
            $st = $pdo->prepare('
                UPDATE netmap_nodes SET
                    code = :code, name = :name, type = :type, parent_id = :parent_id,
                    lat = :lat, lng = :lng, capacity = :capacity, port_no = :port_no,
                    splitter = :splitter, status = :status, address = :address, phone = :phone,
                    ip_address = :ip_address, pppoe_user = :pppoe_user, optical_rx = :optical_rx,
                    notes = :notes, updated_by = :updated_by, updated_at = :updated_at
                WHERE id = :id
            ');
            $st->execute([
                ':id'         => $id,
                ':code'       => mb_substr($code, 0, 40),
                ':name'       => mb_substr($name, 0, 120),
                ':type'       => $type,
                ':parent_id'  => $parentId,
                ':lat'        => round($lat, 7),
                ':lng'        => round($lng, 7),
                ':capacity'   => $capacity,
                ':port_no'    => $portNo,
                ':splitter'   => $splitter,
                ':status'     => $status,
                ':address'    => $address,
                ':phone'      => $phone,
                ':ip_address' => $ipAddress,
                ':pppoe_user' => $pppoeUser,
                ':optical_rx' => $opticalRx,
                ':notes'      => $notes,
                ':updated_by' => mb_substr($actor, 0, 60),
                ':updated_at' => $now,
            ]);
        } else {
            $st = $pdo->prepare('
                INSERT INTO netmap_nodes
                    (code, name, type, parent_id, lat, lng, capacity, port_no, splitter, status,
                     address, phone, ip_address, pppoe_user, optical_rx, notes, updated_by, created_at, updated_at)
                VALUES
                    (:code, :name, :type, :parent_id, :lat, :lng, :capacity, :port_no, :splitter, :status,
                     :address, :phone, :ip_address, :pppoe_user, :optical_rx, :notes, :updated_by, :created_at, :updated_at)
            ');
            $st->execute([
                ':code'       => mb_substr($code, 0, 40),
                ':name'       => mb_substr($name, 0, 120),
                ':type'       => $type,
                ':parent_id'  => $parentId,
                ':lat'        => round($lat, 7),
                ':lng'        => round($lng, 7),
                ':capacity'   => $capacity,
                ':port_no'    => $portNo,
                ':splitter'   => $splitter,
                ':status'     => $status,
                ':address'    => $address,
                ':phone'      => $phone,
                ':ip_address' => $ipAddress,
                ':pppoe_user' => $pppoeUser,
                ':optical_rx' => $opticalRx,
                ':notes'      => $notes,
                ':updated_by' => mb_substr($actor, 0, 60),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $id = (int) $pdo->lastInsertId();

            // Opsional: otomatis buat jalur kabel langsung ke parent bila diminta
            if (!empty($in['auto_link']) && $parentId !== null) {
                $pSt = $pdo->prepare('SELECT id, name, type, lat, lng FROM netmap_nodes WHERE id = :pid LIMIT 1');
                $pSt->execute([':pid' => $parentId]);
                $parent = $pSt->fetch(PDO::FETCH_ASSOC);
                if ($parent) {
                    $autoType = match ($type) {
                        'odc'       => 'backbone',
                        'odp'       => 'distribusi',
                        'pelanggan' => 'dropcore',
                        'ap'        => 'wireless',
                        default     => 'distribusi',
                    };
                    $pts = [
                        [round((float) $parent['lat'], 7), round((float) $parent['lng'], 7)],
                        [round($lat, 7), round($lng, 7)],
                    ];
                    netmapSaveLink([
                        'name'         => trim((string) $parent['name']) . ' → ' . $name,
                        'link_type'    => $autoType,
                        'from_node_id' => $parentId,
                        'to_node_id'   => $id,
                        'points'       => $pts,
                        'status'       => $status === 'gangguan' ? 'gangguan' : 'aktif',
                    ], $actor);
                }
            }
        }

        $row = $pdo->prepare('SELECT * FROM netmap_nodes WHERE id = :id LIMIT 1');
        $row->execute([':id' => $id]);
        return $row->fetch(PDO::FETCH_ASSOC) ?: ['id' => $id];
    }
}

if (!function_exists('netmapMoveNode')) {
    function netmapMoveNode(int $id, float $lat, float $lng, string $actor = ''): void
    {
        if ($id <= 0 || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw new InvalidArgumentException('Koordinat atau ID tidak valid.');
        }
        $pdo = netmapEnsureTables();
        $st  = $pdo->prepare('UPDATE netmap_nodes SET lat = :lat, lng = :lng, updated_by = :u, updated_at = :ts WHERE id = :id');
        $st->execute([
            ':id'  => $id,
            ':lat' => round($lat, 7),
            ':lng' => round($lng, 7),
            ':u'   => mb_substr($actor, 0, 60),
            ':ts'  => date('Y-m-d H:i:s'),
        ]);
    }
}

if (!function_exists('netmapDeleteNode')) {
    function netmapDeleteNode(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $pdo = netmapEnsureTables();
        $pdo->prepare('UPDATE netmap_nodes SET parent_id = NULL WHERE parent_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM netmap_links WHERE from_node_id = :id OR to_node_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM netmap_nodes WHERE id = :id')->execute([':id' => $id]);
    }
}

if (!function_exists('netmapSaveLink')) {
    /**
     * Tambah atau perbarui jalur kabel (polyline) di peta.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    function netmapSaveLink(array $in, string $actor = ''): array
    {
        $pdo = netmapEnsureTables();
        $id  = max(0, (int) ($in['id'] ?? 0));
        $pts = netmapNormalizePoints($in['points'] ?? ($in['points_json'] ?? []));
        if (count($pts) < 2) {
            throw new InvalidArgumentException('Jalur kabel minimal harus memiliki 2 titik koordinat.');
        }

        $linkType = strtolower(trim((string) ($in['link_type'] ?? 'distribusi')));
        if (!in_array($linkType, ['backbone', 'distribusi', 'dropcore', 'wireless'], true)) {
            $linkType = 'distribusi';
        }

        $status = strtolower(trim((string) ($in['status'] ?? 'aktif')));
        if (!in_array($status, ['aktif', 'gangguan', 'maintenance'], true)) {
            $status = 'aktif';
        }

        $color = trim((string) ($in['color'] ?? ''));
        if ($color === '' || !preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) {
            $color = netmapDefaultLinkColor($linkType);
        }

        $fromId = (isset($in['from_node_id']) && (int) $in['from_node_id'] > 0) ? (int) $in['from_node_id'] : null;
        $toId   = (isset($in['to_node_id']) && (int) $in['to_node_id'] > 0) ? (int) $in['to_node_id'] : null;
        $name   = mb_substr(trim((string) ($in['name'] ?? '')), 0, 140);
        if ($name === '') {
            $name = strtoupper($linkType) . ' #' . date('His');
        }
        $coreInfo = mb_substr(trim((string) ($in['core_info'] ?? '')), 0, 80);
        $notes    = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 400);
        $lengthM  = netmapHaversineMeters($pts);
        $ptsJson  = (string) json_encode($pts, JSON_UNESCAPED_SLASHES);
        $now      = date('Y-m-d H:i:s');

        if ($id > 0) {
            $st = $pdo->prepare('
                UPDATE netmap_links SET
                    name = :name, link_type = :lt, from_node_id = :fid, to_node_id = :tid,
                    points_json = :pts, length_m = :len, core_info = :core, color = :col,
                    status = :st, notes = :notes, updated_by = :u, updated_at = :ts
                WHERE id = :id
            ');
            $st->execute([
                ':id'    => $id,
                ':name'  => $name,
                ':lt'    => $linkType,
                ':fid'   => $fromId,
                ':tid'   => $toId,
                ':pts'   => $ptsJson,
                ':len'   => $lengthM,
                ':core'  => $coreInfo,
                ':col'   => $color,
                ':st'    => $status,
                ':notes' => $notes,
                ':u'     => mb_substr($actor, 0, 60),
                ':ts'    => $now,
            ]);
        } else {
            $st = $pdo->prepare('
                INSERT INTO netmap_links
                    (name, link_type, from_node_id, to_node_id, points_json, length_m, core_info, color, status, notes, updated_by, created_at, updated_at)
                VALUES
                    (:name, :lt, :fid, :tid, :pts, :len, :core, :col, :st, :notes, :u, :c, :ts)
            ');
            $st->execute([
                ':name'  => $name,
                ':lt'    => $linkType,
                ':fid'   => $fromId,
                ':tid'   => $toId,
                ':pts'   => $ptsJson,
                ':len'   => $lengthM,
                ':core'  => $coreInfo,
                ':col'   => $color,
                ':st'    => $status,
                ':notes' => $notes,
                ':u'     => mb_substr($actor, 0, 60),
                ':c'     => $now,
                ':ts'    => $now,
            ]);
            $id = (int) $pdo->lastInsertId();
        }

        $row = $pdo->prepare('SELECT * FROM netmap_links WHERE id = :id LIMIT 1');
        $row->execute([':id' => $id]);
        return $row->fetch(PDO::FETCH_ASSOC) ?: ['id' => $id];
    }
}

if (!function_exists('netmapDeleteLink')) {
    function netmapDeleteLink(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $pdo = netmapEnsureTables();
        $pdo->prepare('DELETE FROM netmap_links WHERE id = :id')->execute([':id' => $id]);
    }
}
