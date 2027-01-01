<?php
require_once '../config/database.php';
require_once '../includes/functions.php';
requireRole('GURU');

$stmt = $pdo->prepare("SELECT id, nama FROM kelas WHERE wali_kelas_id = ? LIMIT 1");
$stmt->execute([$_SESSION['user_id']]);
$kelas = $stmt->fetch();

if (!$kelas) {
    die("<div style='padding:2rem;text-align:center;color:var(--color-error);font-weight:500;'>Anda belum terdaftar sebagai wali kelas.</div>");
}

$periode = reportRange();
['bulan' => $bulan, 'tahun' => $tahun, 'start' => $startDate, 'end' => $endDate] = $periode;
$status = getString('status', 20);
if (!in_array($status, ['', 'HADIR', 'TERLAMBAT', 'IZIN', 'SAKIT', 'ALFA'], true)) $status = '';

$sql = "
    SELECT p.*, s.nama as nama_siswa, s.nis
    FROM presensi p
    JOIN siswa s ON p.siswa_id = s.id
    WHERE s.kelas_id = ? AND p.tanggal BETWEEN ? AND ?" . ($status ? " AND p.status = ?" : "") . "
    ORDER BY p.tanggal DESC, s.nama ASC
";
$params = [$kelas['id'], $startDate, $endDate];
if ($status) $params[] = $status;
$presensiList = $pdo->prepare($sql);
$presensiList->execute($params);
$presensiList = $presensiList->fetchAll();

if (getString('export', 20) === 'excel') {
    $rows = [];
    foreach ($presensiList as $i => $r) {
        $rows[] = [$i + 1, date('d/m/Y', strtotime($r['tanggal'])), spreadsheetSafe($r['nis']), spreadsheetSafe($r['nama_siswa']), $r['status'],
            $r['jam_datang'] ? date('H:i', strtotime($r['jam_datang'])) : '', $r['jam_pulang'] ? date('H:i', strtotime($r['jam_pulang'])) : '',
            strtoupper((string)$r['metode']) === 'QR' ? 'QR' : 'Manual', spreadsheetSafe($r['keterangan'] ?? '')];
    }
    logAudit($pdo, 'EXPORT_LAPORAN', 'Mengekspor laporan presensi kelas ' . $kelas['nama'] . ' ' . $periode['label']);
    $xlsx = buildXlsx(['No', 'Tanggal', 'NIS', 'Nama', 'Status', 'Jam Datang', 'Jam Pulang', 'Metode', 'Keterangan'], $rows, 'Laporan Presensi',
        ['Laporan Presensi Kelas ' . $kelas['nama'] . ' - ' . sekolahNama($pdo), 'Periode: ' . $periode['label']]);
    sendXlsx('laporan_presensi_' . $kelas['nama'] . '_' . ($periode['is_range'] ? $startDate . '_' . $endDate : $bulan . '_' . $tahun) . '.xlsx', $xlsx);
}

include '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Laporan Presensi</h1>
        <p class="page-desc">Kelas <?= escape($kelas['nama']) ?> — <?= count($presensiList) ?> data | <?= escape($periode['label']) ?></p>
    </div>
    <?php if (count($presensiList) > 0): ?>
    <div class="flex gap-2 d-print-none">
        <button type="button" class="btn h-10 px-4 text-sm rounded-lg gap-2" onclick="window.print()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            Cetak Laporan
        </button>
        <a href="?<?= escape(http_build_query(['export' => 'excel', 'bulan' => $bulan, 'tahun' => $tahun, 'tanggal_mulai' => $periode['tgl_mulai'], 'tanggal_selesai' => $periode['tgl_selesai'], 'status' => $status])) ?>" class="btn btn-success h-10 px-4 text-sm rounded-lg gap-2">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            Export Excel
        </a>
    </div>
    <?php endif; ?>
</div>

<div class="card animate-in mb-4 d-print-none">
    <div class="card-body">
        <form method="GET" action="" class="flex items-end gap-3 flex-wrap">
            <div>
                <label class="label">Tgl Mulai</label>
                <input type="date" name="tanggal_mulai" class="input" value="<?= escape($periode['tgl_mulai']) ?>">
            </div>
            <div>
                <label class="label">Tgl Selesai</label>
                <input type="date" name="tanggal_selesai" class="input" value="<?= escape($periode['tgl_selesai']) ?>">
            </div>
            <div>
                <label class="label">Bulan</label>
                <select name="bulan" class="input">
                    <?php for($i=1; $i<=12; $i++): $b = str_pad($i, 2, '0', STR_PAD_LEFT); ?>
                        <option value="<?= $b ?>" <?= $bulan === $b ? 'selected' : '' ?>><?= monthNameIndonesian($i) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div>
                <label class="label">Tahun</label>
                <input type="number" name="tahun" class="input" value="<?= escape($tahun) ?>" min="2020" max="2099">
            </div>
            <div>
                <label class="label">Status</label>
                <select name="status" class="input">
                    <option value="">Semua</option>
                    <?php foreach (['HADIR' => 'Hadir', 'TERLAMBAT' => 'Terlambat', 'IZIN' => 'Izin', 'SAKIT' => 'Sakit', 'ALFA' => 'Alfa'] as $sv => $sl): ?>
                    <option value="<?= $sv ?>" <?= $status === $sv ? 'selected' : '' ?>><?= $sl ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary h-10 px-4 text-sm rounded-lg">Filter</button>
            </div>
        </form>
        <?php if ($periode['error'] !== ''): ?>
        <p class="text-error" style="margin-top:0.5rem;font-size:0.8125rem;"><?= escape($periode['error']) ?></p>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <table class="table">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>NIS</th>
                    <th>Nama</th>
                    <th>Status</th>
                    <th>Jam Datang</th>
                    <th>Jam Pulang</th>
                </tr>
            </thead>
            <tbody>
                <?php if (count($presensiList) > 0): ?>
                    <?php foreach ($presensiList as $p): ?>
                    <tr class="animate-in" style="animation-delay: 0ms;">
                        <td class="text-muted"><?= date('d/m/Y', strtotime($p['tanggal'])) ?></td>
                        <td class="font-mono text-xs font-medium"><?= escape($p['nis']) ?></td>
                        <td class="font-semibold"><?= escape($p['nama_siswa']) ?></td>
                        <td>
                            <span class="badge badge-<?= match($p['status']) { 'HADIR' => 'success', 'IZIN' => 'info', 'SAKIT' => 'warning', 'ALFA' => 'error', 'TERLAMBAT' => 'warning', default => 'secondary' } ?>">
                                <?= escape($p['status']) ?>
                            </span>
                        </td>
                        <td><?= $p['jam_datang'] ? date('H:i', strtotime($p['jam_datang'])) : '-' ?></td>
                        <td><?= $p['jam_pulang'] ? date('H:i', strtotime($p['jam_pulang'])) : '-' ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="text-center py-4 text-muted">Belum ada data presensi.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
