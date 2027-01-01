<?php
require_once '../config/database.php';
require_once '../includes/functions.php';
requireRole('ADMIN');

$pesan = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $namaSekolah = postString('nama_sekolah', 150);
    $kepalaSekolah = postString('kepala_sekolah', 150);
    $nipKepala = postString('nip_kepala_sekolah', 30);
    $alamat = postString('alamat_sekolah', 255);
    if ($namaSekolah === '') abortRequest('Nama sekolah wajib diisi.');
    if ($nipKepala !== '' && !preg_match('/^[0-9 .\-]{5,30}$/', $nipKepala)) abortRequest('NIP kepala sekolah hanya boleh berisi angka.');
    $stmt = $pdo->prepare(
        'INSERT INTO pengaturan (id, nama_sekolah, kepala_sekolah, nip_kepala_sekolah, alamat_sekolah) VALUES (1, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE nama_sekolah = VALUES(nama_sekolah), kepala_sekolah = VALUES(kepala_sekolah),
         nip_kepala_sekolah = VALUES(nip_kepala_sekolah), alamat_sekolah = VALUES(alamat_sekolah)'
    );
    $stmt->execute([$namaSekolah, $kepalaSekolah ?: null, $nipKepala ?: null, $alamat ?: null]);
    logAudit($pdo, 'UPDATE_PENGATURAN', 'Mengubah informasi sekolah');
    redirect(appUrl('admin/pengaturan.php?saved=1'));
}

$row = $pdo->query('SELECT * FROM pengaturan WHERE id = 1')->fetch() ?: [];
$tahunAktif = $pdo->query("SELECT tahun, semester, tanggal_mulai, tanggal_selesai FROM tahun_ajaran WHERE is_active = 1 LIMIT 1")->fetch();
include '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Pengaturan Sekolah</h1>
        <p class="page-desc">Informasi sekolah yang tampil di halaman login, menu samping, dan laporan</p>
    </div>
</div>

<?php if (getString('saved', 1) === '1'): ?>
<div class="card animate-in mb-4" style="border-color:#BBF7D0;background:#F0FDF4;">
    <div class="card-body" style="color:#15803D;font-weight:600;font-size:0.875rem;">Pengaturan sekolah berhasil disimpan.</div>
</div>
<?php endif; ?>

<div class="card animate-in mb-4">
    <div class="card-body">
        <form method="POST" class="space-y-4">
            <?= csrfField() ?>
            <div class="form-row">
                <div>
                    <label class="label">Nama Sekolah <span class="required">*</span></label>
                    <input type="text" class="input" name="nama_sekolah" maxlength="150" required value="<?= escape($row['nama_sekolah'] ?? 'SDI Khadijah Sukorejo') ?>">
                </div>
                <div>
                    <label class="label">Alamat Sekolah</label>
                    <input type="text" class="input" name="alamat_sekolah" maxlength="255" value="<?= escape($row['alamat_sekolah'] ?? '') ?>">
                </div>
            </div>
            <div class="form-row">
                <div>
                    <label class="label">Kepala Sekolah</label>
                    <input type="text" class="input" name="kepala_sekolah" maxlength="150" value="<?= escape($row['kepala_sekolah'] ?? '') ?>">
                </div>
                <div>
                    <label class="label">NIP Kepala Sekolah</label>
                    <input type="text" class="input" name="nip_kepala_sekolah" maxlength="30" inputmode="numeric" value="<?= escape($row['nip_kepala_sekolah'] ?? '') ?>">
                </div>
            </div>
            <div>
                <button type="submit" class="btn btn-primary h-10 px-4 text-sm rounded-lg">Simpan</button>
            </div>
        </form>
    </div>
</div>

<div class="card animate-in">
    <div class="card-body">
        <h3 class="font-bold text-sm mb-2">Tahun Ajaran Aktif</h3>
        <?php if ($tahunAktif): ?>
        <p class="text-sm text-text-secondary"><?= escape($tahunAktif['tahun']) ?> semester <?= escape(ucfirst(strtolower($tahunAktif['semester']))) ?> (<?= date('d/m/Y', strtotime($tahunAktif['tanggal_mulai'])) ?> - <?= date('d/m/Y', strtotime($tahunAktif['tanggal_selesai'])) ?>)</p>
        <?php else: ?>
        <p class="text-sm text-text-secondary">Belum ada tahun ajaran aktif.</p>
        <?php endif; ?>
        <p class="text-xs text-muted mt-1">Tahun ajaran aktif diatur melalui menu <a href="<?= appUrl('admin/tahun_ajaran.php') ?>" class="text-primary">Tahun Ajaran</a>.</p>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
