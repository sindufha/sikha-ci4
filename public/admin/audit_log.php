<?php
require_once '../config/database.php';
require_once '../includes/functions.php';
requireRole('ADMIN');

$search = getString('q', 100);
$aksi = getString('aksi', 100);
$aksiList = $pdo->query("SELECT DISTINCT aksi FROM audit_log ORDER BY aksi")->fetchAll(PDO::FETCH_COLUMN);
if ($aksi !== '' && !in_array($aksi, $aksiList, true)) $aksi = '';

$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(a.deskripsi LIKE ? OR u.nama LIKE ? OR a.ip LIKE ?)";
    $like = '%' . addcslashes($search, '%_\\') . '%';
    array_push($params, $like, $like, $like);
}
if ($aksi !== '') {
    $where[] = "a.aksi = ?";
    $params[] = $aksi;
}
$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 50;
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log a LEFT JOIN users u ON a.user_id = u.id $whereClause");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));
$page = min($page, $totalPages);
$offset = ($page - 1) * $limit;
$stmt = $pdo->prepare("SELECT a.*, u.nama FROM audit_log a LEFT JOIN users u ON a.user_id = u.id $whereClause ORDER BY a.created_at DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$logs = $stmt->fetchAll();

function auditPageUrl(int $p, string $search, string $aksi): string
{
    return '?' . http_build_query(array_filter(['q' => $search, 'aksi' => $aksi, 'page' => $p], fn($v) => $v !== '' && $v !== null));
}

include '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">Log Aktivitas</h1>
        <p class="page-desc"><?= number_format($total) ?> aktivitas tercatat<?= ($search !== '' || $aksi !== '') ? ' sesuai filter' : '' ?></p>
    </div>
</div>

<div class="card animate-in mb-4">
    <div class="card-body">
        <form method="GET" action="" class="flex items-end gap-3 flex-wrap">
            <div class="flex-1" style="min-width:220px;">
                <label class="label">Cari</label>
                <input type="search" name="q" class="input" value="<?= escape($search) ?>" placeholder="Cari deskripsi, user, atau IP...">
            </div>
            <div style="min-width:200px;">
                <label class="label">Aksi</label>
                <select name="aksi" class="input">
                    <option value="">Semua Aksi</option>
                    <?php foreach ($aksiList as $a): ?>
                    <option value="<?= escape($a) ?>" <?= $aksi === $a ? 'selected' : '' ?>><?= escape($a) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary h-10 px-4 text-sm rounded-lg">Filter</button>
            </div>
            <?php if ($search !== '' || $aksi !== ''): ?>
            <div>
                <a href="audit_log.php" class="btn h-10 px-4 text-sm rounded-lg">Reset</a>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="card animate-in">
    <div class="card-body p-0">
        <table class="table">
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>User</th>
                    <th>Aksi</th>
                    <th>Deskripsi</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$logs): ?>
                <tr><td colspan="5" class="text-center py-4 text-muted">Tidak ada aktivitas yang sesuai.</td></tr>
                <?php endif; ?>
                <?php foreach ($logs as $l): ?>
                <tr class="animate-in" style="animation-delay: 0ms;">
                    <td class="text-muted"><?= date('d/m/Y H:i:s', strtotime($l['created_at'])) ?></td>
                    <td class="font-semibold"><?= escape($l['nama'] ?? 'Sistem') ?></td>
                    <td><span class="badge badge-info"><?= escape($l['aksi']) ?></span></td>
                    <td><?= escape($l['deskripsi'] ?? '-') ?></td>
                    <td class="text-muted font-mono"><?= escape($l['ip'] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($totalPages > 1): ?>
<div class="pagination">
    <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= escape(auditPageUrl(max(1, $page - 1), $search, $aksi)) ?>">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
    </a>
    <?php for ($i = max(1, $page - 3); $i <= min($totalPages, $page + 3); $i++): ?>
    <a class="page-link <?= $i === $page ? 'active' : '' ?>" href="<?= escape(auditPageUrl($i, $search, $aksi)) ?>"><?= $i ?></a>
    <?php endfor; ?>
    <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= escape(auditPageUrl(min($totalPages, $page + 1), $search, $aksi)) ?>">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
    </a>
</div>
<?php endif; ?>

<?php include '../includes/footer.php'; ?>
