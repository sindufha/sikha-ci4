<?php
require_once '../config/database.php';
require_once '../includes/functions.php';
requireRole('ADMIN');

$kelas_id = getString('kelas_id', 36);
$periode = reportRange();
['bulan' => $bulan, 'tahun' => $tahun, 'start' => $startDate, 'end' => $endDate] = $periode;
$status = getString('status', 20);
$export = getString('export', 20);
if (!in_array($status, ['', 'HADIR', 'TERLAMBAT', 'IZIN', 'SAKIT', 'ALFA'], true)) $status = '';

$where = ["p.tanggal BETWEEN ? AND ?"];
$params = [$startDate, $endDate];
if ($kelas_id) { $where[] = "s.kelas_id = ?"; $params[] = $kelas_id; }
if ($status) { $where[] = "p.status = ?"; $params[] = $status; }
$whereClause = implode(" AND ", $where);

if ($export === 'excel') {
    $stmt = $pdo->prepare("SELECT p.*, s.nama, s.nis, k.nama as nama_kelas FROM presensi p JOIN siswa s ON p.siswa_id = s.id JOIN kelas k ON s.kelas_id = k.id WHERE $whereClause ORDER BY p.tanggal DESC, s.nama");
    $stmt->execute($params);
    $rows = [];
    $no = 0;
    while ($r = $stmt->fetch()) {
        $rows[] = [++$no, date('d/m/Y', strtotime($r['tanggal'])), spreadsheetSafe($r['nis']), spreadsheetSafe($r['nama']), spreadsheetSafe($r['nama_kelas']), $r['status'],
            $r['jam_datang'] ? date('H:i', strtotime($r['jam_datang'])) : '', $r['jam_pulang'] ? date('H:i', strtotime($r['jam_pulang'])) : '',
            strtoupper((string)$r['metode']) === 'QR' ? 'QR' : 'Manual', spreadsheetSafe($r['keterangan'] ?? '')];
    }
    logAudit($pdo, 'EXPORT_LAPORAN', 'Mengekspor laporan presensi ' . $periode['label']);
    $xlsx = buildXlsx(['No', 'Tanggal', 'NIS', 'Nama', 'Kelas', 'Status', 'Jam Datang', 'Jam Pulang', 'Metode', 'Keterangan'], $rows, 'Laporan Presensi',
        ['Laporan Presensi Siswa - ' . sekolahNama($pdo), 'Periode: ' . $periode['label']]);
    sendXlsx('laporan_presensi_' . str_replace(['/', ' '], ['-', '_'], $periode['is_range'] ? $startDate . '_' . $endDate : $bulan . '_' . $tahun) . '.xlsx', $xlsx);
}

$kelasList = $pdo->query("SELECT id, nama as nama_kelas FROM kelas ORDER BY nama")->fetchAll();
$stmt = $pdo->prepare("SELECT p.*, s.nama, s.nis, k.nama as nama_kelas FROM presensi p JOIN siswa s ON p.siswa_id = s.id JOIN kelas k ON s.kelas_id = k.id WHERE $whereClause ORDER BY p.tanggal DESC, s.nama LIMIT 500");
$stmt->execute($params);
$presensiList = $stmt->fetchAll();
include '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Laporan Presensi</h1>
        <p class="page-desc"><?= count($presensiList) ?> data presensi | <?= escape($periode['label']) ?></p>
    </div>
    <?php if (count($presensiList) > 0): ?>
    <div class="flex gap-2 d-print-none">
    <button type="button" class="btn h-10 px-4 text-sm rounded-lg gap-2" onclick="window.print()">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
        Cetak Laporan
    </button>
    <a href="?<?= escape(http_build_query(['export' => 'excel', 'bulan' => $bulan, 'tahun' => $tahun, 'tanggal_mulai' => $periode['tgl_mulai'], 'tanggal_selesai' => $periode['tgl_selesai'], 'kelas_id' => $kelas_id, 'status' => $status])) ?>" class="btn btn-success h-10 px-4 text-sm rounded-lg gap-2">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
        Export Excel
    </a>
    </div>
    <?php endif; ?>
</div>

<div class="card animate-in d-print-none">
    <div class="card-body">
        <form method="GET" action="" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3 items-end">
            <div>
                <label class="label">Kelas</label>
                <select name="kelas_id" class="input">
                    <option value="">Semua Kelas</option>
                    <?php foreach ($kelasList as $k): ?>
                    <option value="<?= escape($k['id']) ?>" <?= $kelas_id === $k['id'] ? 'selected' : '' ?>><?= escape($k['nama_kelas']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                    <?php for ($i=1; $i<=12; $i++): $b = str_pad($i, 2, '0', STR_PAD_LEFT); ?>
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
                    <option value="HADIR" <?= $status === 'HADIR' ? 'selected' : '' ?>>Hadir</option>
                    <option value="TERLAMBAT" <?= $status === 'TERLAMBAT' ? 'selected' : '' ?>>Terlambat</option>
                    <option value="IZIN" <?= $status === 'IZIN' ? 'selected' : '' ?>>Izin</option>
                    <option value="SAKIT" <?= $status === 'SAKIT' ? 'selected' : '' ?>>Sakit</option>
                    <option value="ALFA" <?= $status === 'ALFA' ? 'selected' : '' ?>>Alfa</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary w-full h-10 px-4 text-sm rounded-lg">Filter</button>
            </div>
        </form>
        <p class="text-muted" style="margin-top:0.5rem;font-size:0.75rem;">Isi Tgl Mulai dan Tgl Selesai untuk rentang tanggal tertentu; kosongkan untuk memakai Bulan dan Tahun.</p>
        <?php if ($periode['error'] !== ''): ?>
        <p class="text-error" style="margin-top:0.25rem;font-size:0.8125rem;"><?= escape($periode['error']) ?></p>
        <?php endif; ?>
    </div>
</div>

<div class="card animate-in">
    <div class="card-body p-0">
        <table class="table">
            <thead>
                <tr>
                    <th>Tanggal</th>
                    <th>NIS</th>
                    <th>Nama</th>
                    <th>Kelas</th>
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
                        <td class="font-semibold"><?= escape($p['nama']) ?></td>
                        <td><?= escape($p['nama_kelas']) ?></td>
                        <td>
                            <?php $bc = match($p['status']) { 'HADIR' => 'badge-success', 'IZIN' => 'badge-info', 'SAKIT' => 'badge-warning', 'ALFA' => 'badge-error', 'TERLAMBAT' => 'badge-warning', default => 'badge-secondary' }; ?>
                            <span class="badge <?= $bc ?>"><?= escape($p['status']) ?></span>
                        </td>
                        <td><?= $p['jam_datang'] ? date('H:i', strtotime($p['jam_datang'])) : '-' ?></td>
                        <td><?= $p['jam_pulang'] ? date('H:i', strtotime($p['jam_pulang'])) : '-' ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="text-center py-4 text-muted">Belum ada data presensi pada periode ini.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
