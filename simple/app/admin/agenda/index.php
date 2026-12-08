<?php
/**
 * ==========================================================================
 * simple/app/admin/agenda/index.php — Manajemen Agenda PSB & Trouble/Gangguan
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/agenda.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['agenda_csrf'])) {
    $_SESSION['agenda_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['agenda_csrf'];

function agEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function agRp(int $n): string
{
    return $n > 0 ? 'Rp ' . number_format($n, 0, ',', '.') : '-';
}

$flashOk  = '';
$flashErr = '';

/* ---------- HANDLE POST ACTIONS ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $postedCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman.');
        }

        $act = trim((string) ($_POST['action'] ?? ''));

        if ($act === 'create') {
            $type = strtolower(trim((string) ($_POST['type'] ?? 'psb')));
            $name = trim((string) ($_POST['customer_name'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $address = trim((string) ($_POST['address'] ?? ''));
            $pkgName = trim((string) ($_POST['package_name'] ?? ''));
            $pkgAmt  = max(0, (int) preg_replace('/\D+/', '', (string) ($_POST['package_amount'] ?? '0')));
            $desc    = trim((string) ($_POST['description'] ?? ''));
            $sched   = trim((string) ($_POST['schedule_date'] ?? ''));
            $tech    = trim((string) ($_POST['technician'] ?? ''));

            if ($name === '') {
                throw new RuntimeException('Nama pelanggan wajib diisi.');
            }

            $created = agendaCreateTicket([
                'type'           => $type,
                'customer_name'  => $name,
                'phone'          => $phone,
                'address'        => $address,
                'package_name'   => $pkgName,
                'package_amount' => $pkgAmt,
                'description'    => $desc,
                'schedule_date'  => $sched,
                'technician'     => $tech,
                'source'         => 'admin',
            ]);
            $flashOk = 'Agenda ' . $created['ticket_no'] . ' berhasil ditambahkan.';
        } elseif ($act === 'set_status') {
            $id = (int) ($_POST['id'] ?? 0);
            $status = strtolower(trim((string) ($_POST['status'] ?? '')));
            if (!agendaUpdateTicket($id, ['status' => $status])) {
                throw new RuntimeException('Gagal memperbarui status agenda.');
            }
            $flashOk = 'Status agenda berhasil diubah ke ' . strtoupper($status) . '.';
        } elseif ($act === 'update') {
            $id = (int) ($_POST['id'] ?? 0);
            $ok = agendaUpdateTicket($id, [
                'status'         => (string) ($_POST['status'] ?? 'baru'),
                'schedule_date'  => (string) ($_POST['schedule_date'] ?? ''),
                'technician'     => (string) ($_POST['technician'] ?? ''),
                'package_name'   => (string) ($_POST['package_name'] ?? ''),
                'package_amount' => (int) preg_replace('/\D+/', '', (string) ($_POST['package_amount'] ?? '0')),
                'address'        => (string) ($_POST['address'] ?? ''),
                'phone'          => (string) ($_POST['phone'] ?? ''),
                'description'    => (string) ($_POST['description'] ?? ''),
            ]);
            if (!$ok) {
                throw new RuntimeException('Gagal menyimpan perubahan agenda.');
            }
            $flashOk = 'Detail agenda berhasil diperbarui.';
        } elseif ($act === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if (!agendaDeleteTicket($id)) {
                throw new RuntimeException('Gagal menghapus agenda.');
            }
            $flashOk = 'Agenda berhasil dihapus.';
        }

        // Redirect kembali jika berasal dari Dashboard Home
        if (!empty($_POST['return_to']) && $_POST['return_to'] === 'home') {
            header('Location: ' . URL_HOME);
            exit;
        }
    } catch (Throwable $e) {
        $flashErr = $e->getMessage();
    }
}

$filterType   = strtolower(trim((string) ($_GET['type'] ?? '')));
$filterStatus = strtolower(trim((string) ($_GET['status'] ?? 'aktif')));
$filterQ      = trim((string) ($_GET['q'] ?? ''));

if (!in_array($filterType, ['', 'psb', 'trouble'], true)) {
    $filterType = '';
}
if (!in_array($filterStatus, ['', 'aktif', 'baru', 'proses', 'selesai', 'batal'], true)) {
    $filterStatus = 'aktif';
}

$summary = agendaSummaryCounts();
$tickets = agendaListTickets([
    'type'   => $filterType,
    'status' => $filterStatus === '' ? '' : $filterStatus,
    'q'      => $filterQ,
    'limit'  => 200,
]);

// Ambil daftar paket bulanan dari DB (profiles) untuk pilihan cepat saat tambah PSB
$memberPakets = [];
try {
    $memberPakets = db()->query("SELECT name, amount FROM profiles WHERE type = 'member' ORDER BY amount ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable) {
    $memberPakets = [];
}

$pageTitle = 'Agenda PSB & Trouble';
$bodyClass = 'light';
$extraHead = <<<'CSS'
.ag-wrap { padding: 18px 20px 36px; max-width: 1360px; margin: 0 auto; }
.ag-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:18px; }
.ag-head h2 { margin:0; font-size:1.35rem; font-weight:800; color:#0f172a; }
.ag-head small { color:#64748b; }
.ag-kpis { display:grid; grid-template-columns:repeat(4, minmax(0,1fr)); gap:12px; margin-bottom:18px; }
@media (max-width:900px){ .ag-kpis { grid-template-columns:repeat(2, minmax(0,1fr)); } }
@media (max-width:480px){ .ag-kpis { grid-template-columns:1fr; } }
.ag-kpi { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:15px 16px; box-shadow:0 4px 14px rgba(15,23,42,.04); }
.ag-kpi .k-lbl { font-size:12px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:.4px; }
.ag-kpi .k-val { font-size:26px; font-weight:900; color:#0f172a; margin:4px 0 2px; line-height:1.1; }
.ag-kpi .k-sub { font-size:12px; color:#64748b; }
.ag-kpi.psb { border-left:4px solid #10b981; }
.ag-kpi.trb { border-left:4px solid #ef4444; }
.ag-kpi.done { border-left:4px solid #2563eb; }
.ag-kpi.all { border-left:4px solid #f59e0b; }

.ag-card { background:#fff; border:1px solid #e2e8f0; border-radius:16px; overflow:hidden; box-shadow:0 6px 20px rgba(15,23,42,.05); }
.ag-bar { padding:14px 16px; border-bottom:1px solid #e2e8f0; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px; background:#f8fafc; }
.ag-tabs { display:flex; gap:6px; flex-wrap:wrap; }
.ag-tab { padding:7px 13px; border-radius:10px; font-size:13px; font-weight:700; color:#475569; background:#e2e8f0; text-decoration:none !important; }
.ag-tab.active { background:#0f172a; color:#fff; }
.ag-tab.psb.active { background:#059669; color:#fff; }
.ag-tab.trb.active { background:#dc2626; color:#fff; }

.ag-table th { font-size:11.5px; text-transform:uppercase; letter-spacing:.4px; color:#64748b; background:#f8fafc; border-top:0 !important; white-space:nowrap; }
.ag-table td { vertical-align:middle !important; font-size:13px; }
.badge-type-psb { background:#dcfce7; color:#15803d; font-weight:800; padding:4px 9px; border-radius:999px; font-size:11px; }
.badge-type-trouble { background:#fee2e2; color:#b91c1c; font-weight:800; padding:4px 9px; border-radius:999px; font-size:11px; }
.st-baru { background:#fef3c7; color:#b45309; }
.st-proses { background:#dbeafe; color:#1d4ed8; }
.st-selesai { background:#dcfce7; color:#15803d; }
.st-batal { background:#f1f5f9; color:#64748b; }
.ag-st { display:inline-block; padding:4px 9px; border-radius:999px; font-size:11px; font-weight:800; text-transform:uppercase; }
CSS;

include __DIR__ . '/../../../partials/layout.php';
?>

<div class="ag-wrap">
    <div class="ag-head">
        <div>
            <h2>📋 Agenda PSB &amp; Trouble / Gangguan</h2>
            <small>Kelola antrean order pasang baru (PSB), laporan gangguan pelanggan, jadwal teknisi, dan tindak lanjut WhatsApp.</small>
        </div>
        <div class="d-flex flex-wrap" style="gap:8px;">
            <button type="button" class="btn btn-success btn-sm font-weight-bold" onclick="openAddModal('psb')">🏠 + Tambah PSB</button>
            <button type="button" class="btn btn-danger btn-sm font-weight-bold" onclick="openAddModal('trouble')">🛠️ + Tambah Trouble</button>
            <a href="<?= agEsc(URL_HOME) ?>" class="btn btn-outline-secondary btn-sm font-weight-bold">← Dashboard</a>
        </div>
    </div>

    <?php if ($flashOk !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 px-3" role="alert">
            ✅ <?= agEsc($flashOk) ?>
            <button type="button" class="close py-2" data-dismiss="alert">&times;</button>
        </div>
    <?php endif; ?>
    <?php if ($flashErr !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 px-3" role="alert">
            ⚠️ <?= agEsc($flashErr) ?>
            <button type="button" class="close py-2" data-dismiss="alert">&times;</button>
        </div>
    <?php endif; ?>

    <!-- KPI SUMMARY -->
    <div class="ag-kpis">
        <div class="ag-kpi psb">
            <div class="k-lbl">🏠 Agenda PSB Aktif</div>
            <div class="k-val"><?= $summary['psb_open'] ?></div>
            <div class="k-sub">Baru: <?= $summary['psb_baru'] ?> · Proses: <?= $summary['psb_proses'] ?> (Total <?= $summary['psb_total'] ?>)</div>
        </div>
        <div class="ag-kpi trb">
            <div class="k-lbl">🛠️ Trouble / Gangguan Aktif</div>
            <div class="k-val"><?= $summary['trouble_open'] ?></div>
            <div class="k-sub">Baru: <?= $summary['trouble_baru'] ?> · Proses: <?= $summary['trouble_proses'] ?> (Total <?= $summary['trouble_total'] ?>)</div>
        </div>
        <div class="ag-kpi all">
            <div class="k-lbl">⏳ Total Antrean Aktif</div>
            <div class="k-val"><?= $summary['open_total'] ?></div>
            <div class="k-sub">Menunggu jadwal &amp; pengerjaan teknisi</div>
        </div>
        <div class="ag-kpi done">
            <div class="k-lbl">✅ Selesai Dikerjakan</div>
            <div class="k-val"><?= $summary['done_total'] ?></div>
            <div class="k-sub">Riwayat PSB &amp; Trouble tuntas</div>
        </div>
    </div>

    <!-- TABLE CARD -->
    <div class="ag-card">
        <div class="ag-bar">
            <div class="ag-tabs">
                <a class="ag-tab <?= $filterType === '' ? 'active' : '' ?>" href="<?= agEsc(URL_AGENDA . '?status=' . urlencode($filterStatus)) ?>">
                    Semua (<?= $summary['psb_total'] + $summary['trouble_total'] ?>)
                </a>
                <a class="ag-tab psb <?= $filterType === 'psb' ? 'active' : '' ?>" href="<?= agEsc(URL_AGENDA . '?type=psb&status=' . urlencode($filterStatus)) ?>">
                    🏠 PSB (<?= $summary['psb_open'] ?> aktif)
                </a>
                <a class="ag-tab trb <?= $filterType === 'trouble' ? 'active' : '' ?>" href="<?= agEsc(URL_AGENDA . '?type=trouble&status=' . urlencode($filterStatus)) ?>">
                    🛠️ Trouble (<?= $summary['trouble_open'] ?> aktif)
                </a>
            </div>

            <form method="get" action="<?= agEsc(URL_AGENDA) ?>" class="form-inline" style="gap:6px;">
                <input type="hidden" name="type" value="<?= agEsc($filterType) ?>">
                <select name="status" class="form-control form-control-sm" onchange="this.form.submit()">
                    <option value="aktif" <?= $filterStatus === 'aktif' ? 'selected' : '' ?>>Status: Aktif (Baru &amp; Proses)</option>
                    <option value="" <?= $filterStatus === '' ? 'selected' : '' ?>>Semua Status</option>
                    <option value="baru" <?= $filterStatus === 'baru' ? 'selected' : '' ?>>Baru</option>
                    <option value="proses" <?= $filterStatus === 'proses' ? 'selected' : '' ?>>Proses</option>
                    <option value="selesai" <?= $filterStatus === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                    <option value="batal" <?= $filterStatus === 'batal' ? 'selected' : '' ?>>Batal</option>
                </select>
                <input type="text" name="q" value="<?= agEsc($filterQ) ?>" class="form-control form-control-sm" placeholder="Cari nama, tiket, WA, alamat...">
                <button type="submit" class="btn btn-primary btn-sm">Cari</button>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover ag-table mb-0">
                <thead>
                    <tr>
                        <th>Tiket &amp; Jenis</th>
                        <th>Pelanggan &amp; Kontak</th>
                        <th>Paket / Detail Agenda</th>
                        <th>Jadwal &amp; Teknisi</th>
                        <th>Status</th>
                        <th class="text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($tickets === []): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">
                            Belum ada agenda PSB atau Trouble pada filter ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($tickets as $t):
                        $isPsb   = ($t['type'] ?? '') === 'psb';
                        $st      = (string) ($t['status'] ?? 'baru');
                        $waNum   = agendaNormalizePhone((string) ($t['phone'] ?? ''));
                        $waText  = $isPsb
                            ? "Halo {$t['customer_name']}, order Pasang Baru Wi-Fi ({$t['ticket_no']}) paket {$t['package_name']} sudah kami terima." . ($t['schedule_date'] !== '' ? " Jadwal pemasangan: {$t['schedule_date']}." : ' Mohon konfirmasi waktu pemasangan.')
                            : "Halo {$t['customer_name']}, laporan gangguan ({$t['ticket_no']}) sudah kami terima dan sedang dijadwalkan pengecekan oleh teknisi.";
                        $waHref  = $waNum !== '' ? ('https://wa.me/' . $waNum . '?text=' . rawurlencode($waText)) : '';
                    ?>
                    <tr>
                        <td>
                            <span class="<?= $isPsb ? 'badge-type-psb' : 'badge-type-trouble' ?>">
                                <?= $isPsb ? '🏠 PSB' : '🛠️ TROUBLE' ?>
                            </span>
                            <div class="font-weight-bold text-monospace small mt-1"><?= agEsc($t['ticket_no']) ?></div>
                            <small class="text-muted"><?= agEsc(substr((string) $t['created_at'], 0, 16)) ?></small>
                        </td>
                        <td>
                            <div class="font-weight-bold"><?= agEsc($t['customer_name']) ?></div>
                            <div class="small text-muted">📱 <?= agEsc($t['phone'] ?: '-') ?></div>
                            <?php if (trim((string) $t['address']) !== ''): ?>
                                <div class="small text-secondary">📍 <?= agEsc($t['address']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="max-width:300px;">
                            <?php if ($isPsb && trim((string) $t['package_name']) !== ''): ?>
                                <div class="font-weight-bold text-success">
                                    📦 <?= agEsc($t['package_name']) ?>
                                    <?php if ((int) $t['package_amount'] > 0): ?>
                                        (<?= agEsc(agRp((int) $t['package_amount'])) ?>/bln)
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if (trim((string) $t['description']) !== ''): ?>
                                <div class="small"><?= nl2br(agEsc($t['description'])) ?></div>
                            <?php elseif (!$isPsb): ?>
                                <span class="text-muted small">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="small">📅 <strong><?= agEsc($t['schedule_date'] ?: 'Belum dijadwalkan') ?></strong></div>
                            <div class="small text-muted">👷 <?= agEsc($t['technician'] ?: '-') ?></div>
                        </td>
                        <td>
                            <span class="ag-st st-<?= agEsc($st) ?>"><?= agEsc($st) ?></span>
                        </td>
                        <td class="text-right text-nowrap">
                            <?php if ($st === 'baru'): ?>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf" value="<?= agEsc($csrfToken) ?>">
                                    <input type="hidden" name="action" value="set_status">
                                    <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                    <input type="hidden" name="status" value="proses">
                                    <button type="submit" class="btn btn-outline-primary btn-sm py-0 px-2" title="Tandai Sedang Diproses">▶ Proses</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($st !== 'selesai'): ?>
                                <form method="post" class="d-inline">
                                    <input type="hidden" name="csrf" value="<?= agEsc($csrfToken) ?>">
                                    <input type="hidden" name="action" value="set_status">
                                    <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                    <input type="hidden" name="status" value="selesai">
                                    <button type="submit" class="btn btn-outline-success btn-sm py-0 px-2" title="Tandai Selesai">✅ Selesai</button>
                                </form>
                            <?php endif; ?>
                            <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2"
                                onclick='openEditModal(<?= json_encode($t, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
                                title="Edit Jadwal &amp; Teknisi">✏️</button>
                            <?php if ($waHref !== ''): ?>
                                <a href="<?= agEsc($waHref) ?>" target="_blank" rel="noopener" class="btn btn-success btn-sm py-0 px-2" title="Chat WhatsApp Pelanggan">💬 WA</a>
                            <?php endif; ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Hapus agenda <?= agEsc($t['ticket_no']) ?>?');">
                                <input type="hidden" name="csrf" value="<?= agEsc($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Hapus">🗑️</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL TAMBAH AGENDA -->
<div class="modal fade" id="addAgendaModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <input type="hidden" name="csrf" value="<?= agEsc($csrfToken) ?>">
            <input type="hidden" name="action" value="create">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold" id="addModalTitle">Tambah Agenda</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label class="small font-weight-bold">Jenis Agenda</label>
                    <select name="type" id="addType" class="form-control form-control-sm" onchange="toggleAddPkg()">
                        <option value="psb">🏠 PSB (Order Pasang Baru)</option>
                        <option value="trouble">🛠️ Trouble / Gangguan</option>
                    </select>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Nama Pelanggan</label>
                        <input type="text" name="customer_name" class="form-control form-control-sm" required>
                    </div>
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">No. WhatsApp</label>
                        <input type="text" name="phone" class="form-control form-control-sm" placeholder="08xxxxxxxxxx">
                    </div>
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold">Alamat / Lokasi</label>
                    <input type="text" name="address" class="form-control form-control-sm" placeholder="Dusun / RT-RW / Patokan">
                </div>
                <div id="addPkgWrap" class="form-row">
                    <div class="form-group col-md-7">
                        <label class="small font-weight-bold">Paket Pilihan (PSB)</label>
                        <input type="text" name="package_name" id="addPkgName" list="memberPaketList" class="form-control form-control-sm" placeholder="Contoh: HEMAT / SILVER">
                        <datalist id="memberPaketList">
                            <?php foreach ($memberPakets as $mp): ?>
                                <option value="<?= agEsc($mp['name']) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="form-group col-md-5">
                        <label class="small font-weight-bold">Harga / Bulan (Rp)</label>
                        <input type="number" name="package_amount" class="form-control form-control-sm" min="0" step="1000" placeholder="100000">
                    </div>
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold" id="addDescLabel">Catatan / Keluhan</label>
                    <textarea name="description" rows="2" class="form-control form-control-sm" placeholder="Detail pemasangan atau keluhan gangguan..."></textarea>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Tanggal Jadwal</label>
                        <input type="date" name="schedule_date" value="<?= date('Y-m-d') ?>" class="form-control form-control-sm">
                    </div>
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Teknisi</label>
                        <input type="text" name="technician" class="form-control form-control-sm" placeholder="Nama teknisi">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm font-weight-bold">Simpan Agenda</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT AGENDA -->
<div class="modal fade" id="editAgendaModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <input type="hidden" name="csrf" value="<?= agEsc($csrfToken) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="editId" value="0">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold" id="editModalTitle">Edit Agenda</h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Status</label>
                        <select name="status" id="editStatus" class="form-control form-control-sm">
                            <option value="baru">Baru</option>
                            <option value="proses">Proses</option>
                            <option value="selesai">Selesai</option>
                            <option value="batal">Batal</option>
                        </select>
                    </div>
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Tanggal Jadwal</label>
                        <input type="date" name="schedule_date" id="editSchedule" class="form-control form-control-sm">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">Teknisi</label>
                        <input type="text" name="technician" id="editTech" class="form-control form-control-sm" placeholder="Nama teknisi">
                    </div>
                    <div class="form-group col-md-6">
                        <label class="small font-weight-bold">No. WhatsApp</label>
                        <input type="text" name="phone" id="editPhone" class="form-control form-control-sm">
                    </div>
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold">Alamat / Lokasi</label>
                    <input type="text" name="address" id="editAddress" class="form-control form-control-sm">
                </div>
                <div id="editPkgWrap" class="form-row">
                    <div class="form-group col-md-7">
                        <label class="small font-weight-bold">Paket Pilihan</label>
                        <input type="text" name="package_name" id="editPkgName" class="form-control form-control-sm">
                    </div>
                    <div class="form-group col-md-5">
                        <label class="small font-weight-bold">Harga / Bln (Rp)</label>
                        <input type="number" name="package_amount" id="editPkgAmt" class="form-control form-control-sm" min="0" step="1000">
                    </div>
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold">Catatan / Detail Penanganan</label>
                    <textarea name="description" id="editDesc" rows="3" class="form-control form-control-sm"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm font-weight-bold">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

</div><!-- /#main-content dari partials/layout.php -->

<script>
function toggleAddPkg() {
    var isPsb = document.getElementById('addType').value === 'psb';
    document.getElementById('addPkgWrap').style.display = isPsb ? '' : 'none';
    document.getElementById('addDescLabel').textContent = isPsb ? 'Catatan Pemasangan' : 'Detail Gangguan / Keluhan';
}
function openAddModal(type) {
    document.getElementById('addType').value = type === 'trouble' ? 'trouble' : 'psb';
    document.getElementById('addModalTitle').textContent = type === 'trouble' ? '🛠️ Tambah Agenda Trouble / Gangguan' : '🏠 Tambah Agenda PSB (Pasang Baru)';
    toggleAddPkg();
    $('#addAgendaModal').modal('show');
}
function openEditModal(t) {
    document.getElementById('editId').value = t.id || 0;
    document.getElementById('editModalTitle').textContent = 'Edit ' + (t.ticket_no || 'Agenda') + ' — ' + (t.customer_name || '');
    document.getElementById('editStatus').value = t.status || 'baru';
    document.getElementById('editSchedule').value = t.schedule_date || '';
    document.getElementById('editTech').value = t.technician || '';
    document.getElementById('editPhone').value = t.phone || '';
    document.getElementById('editAddress').value = t.address || '';
    document.getElementById('editPkgName').value = t.package_name || '';
    document.getElementById('editPkgAmt').value = t.package_amount || 0;
    document.getElementById('editDesc').value = t.description || '';
    document.getElementById('editPkgWrap').style.display = (t.type === 'psb') ? '' : 'none';
    $('#editAgendaModal').modal('show');
}
</script>
</body>
</html>
