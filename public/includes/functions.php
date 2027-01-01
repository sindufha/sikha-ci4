<?php
declare(strict_types=1);

final class DatabaseSessionHandler implements SessionHandlerInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT data FROM sessions WHERE id = ? AND expires_at > CURRENT_TIMESTAMP LIMIT 1'
        );
        $stmt->execute([$id]);
        $data = $stmt->fetchColumn();
        return $data === false ? '' : (string)$data;
    }

    public function write(string $id, string $data): bool
    {
        $lifetime = max(1, (int)ini_get('session.gc_maxlifetime'));
        $expiresAt = date('Y-m-d H:i:s', time() + $lifetime);
        $stmt = $this->pdo->prepare(
            'INSERT INTO sessions (id, data, expires_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data), expires_at = VALUES(expires_at)'
        );
        return $stmt->execute([$id, $data, $expiresAt]);
    }

    public function destroy(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE id = ?');
        return $stmt->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= CURRENT_TIMESTAMP');
        $stmt->execute();
        return $stmt->rowCount();
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $useDatabaseSessions = getenv('SESSION_DRIVER') === 'database' || getenv('VERCEL') === '1';
    if ($useDatabaseSessions && isset($pdo) && $pdo instanceof PDO) {
        session_set_save_handler(new DatabaseSessionHandler($pdo), true);
    }
    session_start();
}

function appBasePath(): string
{
    static $basePath = null;
    if ($basePath !== null) return $basePath;

    $configured = getenv('APP_BASE_PATH');
    if ($configured !== false) {
        $configured = '/' . trim(str_replace('\\', '/', $configured), '/');
        return $basePath = ($configured === '/' ? '' : $configured);
    }

    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $basePath = preg_replace('#/(?:admin|guru|api|siswa)/[^/]+$#', '', $script) ?? '';
    if ($basePath === $script) {
        $basePath = rtrim(str_replace('\\', '/', dirname($script)), '/.');
    }
    return $basePath === '/' ? '' : rtrim($basePath, '/');
}

function appUrl(string $path = ''): string
{
    $path = ltrim($path, '/');
    return appBasePath() . ($path === '' ? '/' : '/' . $path);
}

function qrAssetUrl(string $code): string
{
    $code = preg_replace('/[^a-f0-9]/i', '', $code) ?? '';
    if ($code === '') {
        return '';
    }

    $dir = __DIR__ . '/../assets/qr';
    $file = $dir . '/' . $code . '.png';

    if (!is_file($file)) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        require_once __DIR__ . '/../../third_party/phpqrcode/qrlib.php';
        $tmp = $file . '.' . getmypid() . '.tmp';
        QRcode::png($code, $tmp, QR_ECLEVEL_H, 10, 1);
        @rename($tmp, $file);
    }

    return appUrl('assets/qr/' . $code . '.png');
}

function isLoggedIn(): bool
{
    return isset($_SESSION['user_id']);
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function destroySession(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function requireLogin(): void
{
    if (!isLoggedIn()) redirect(appUrl('login.php'));

    global $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        $checkedAt = (int)($_SESSION['_auth_checked_at'] ?? 0);
        if ($checkedAt > time() - 60 && isset($_SESSION['role'], $_SESSION['username'], $_SESSION['nama'])) {
            return;
        }
        $stmt = $pdo->prepare('SELECT username, nama, role, is_active FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user || !(int)$user['is_active'] || !in_array($user['role'], ['ADMIN', 'GURU'], true)) {
            destroySession();
            redirect(appUrl('login.php'));
        }
        $_SESSION['username'] = $user['username'];
        $_SESSION['nama'] = $user['nama'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['_auth_checked_at'] = time();
    }
}

function hasRole(string $role): bool
{
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

function dashboardUrl(): string
{
    if (hasRole('ADMIN')) return appUrl('admin/dashboard.php');
    if (hasRole('GURU')) return appUrl('guru/dashboard.php');
    return appUrl('login.php');
}

function requireRole(string $role): void
{
    requireLogin();
    if (!hasRole($role)) redirect(dashboardUrl());
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . escape(csrfToken()) . '">';
}

function verifyCsrf(?string $token = null): void
{
    $token ??= $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!isCsrfValid($token)) {
        http_response_code(419);
        exit('Sesi formulir telah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    }
}

function isCsrfValid(mixed $token): bool
{
    return is_string($token) && hash_equals(csrfToken(), $token);
}

function logAudit(PDO $pdo, string $aksi, ?string $deskripsi = null, ?array $detail = null): void
{
    $detailJson = $detail === null ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $pdo->prepare('INSERT INTO audit_log (id, user_id, aksi, deskripsi, detail, ip, user_agent) VALUES (UUID(), ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $_SESSION['user_id'] ?? null,
        $aksi,
        $deskripsi,
        $detailJson,
        $_SERVER['REMOTE_ADDR'] ?? null,
        $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);
}

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function escape(mixed $value): string
{
    if (!is_scalar($value) && $value !== null) return '';
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsonForHtml(mixed $value): string
{
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
}

function postString(string $key, int $maxLength = 255): string
{
    $raw = $_POST[$key] ?? '';
    if (!is_string($raw) && !is_numeric($raw)) return '';
    $value = trim((string)$raw);
    return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
}

function getString(string $key, int $maxLength = 255): string
{
    $raw = $_GET[$key] ?? '';
    if (!is_string($raw) && !is_numeric($raw)) return '';
    $value = trim((string)$raw);
    return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash_' . $type] = $message;
}

function abortRequest(string $message, int $status = 422): never
{
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
        http_response_code($status);
        exit(escape($message));
    }
    if (!empty($_SERVER['HTTP_REFERER'])) {
        $_SESSION['flash_error'] = $message;
        redirect($_SERVER['HTTP_REFERER']);
    }
    http_response_code($status);
    exit(escape($message));
}

function isValidDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function reportPeriod(?string $month, ?string $year): array
{
    $month = preg_match('/^(0[1-9]|1[0-2])$/', (string)$month) ? (string)$month : date('m');
    $year = preg_match('/^20\d{2}$/', (string)$year) ? (string)$year : date('Y');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', "$year-$month-01");
    return [$month, $year, $start->format('Y-m-d'), $start->format('Y-m-t')];
}

function monthNameIndonesian(int $month): string
{
    $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $months[$month] ?? '';
}

function dateIndonesian(?DateTimeInterface $date = null): string
{
    $date ??= new DateTimeImmutable();
    $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    return $days[(int)$date->format('w')] . ', ' . $date->format('d') . ' ' . monthNameIndonesian((int)$date->format('n')) . ' ' . $date->format('Y');
}

function reportRange(): array
{
    [$bulan, $tahun, $startDate, $endDate] = reportPeriod(getString('bulan', 2), getString('tahun', 4));
    $tglMulai = getString('tanggal_mulai', 10);
    $tglSelesai = getString('tanggal_selesai', 10);
    $error = '';
    $isRange = false;
    if ($tglMulai !== '' || $tglSelesai !== '') {
        if (!isValidDate($tglMulai) || !isValidDate($tglSelesai)) {
            $error = 'Isi Tgl Mulai dan Tgl Selesai dengan tanggal yang valid.';
        } elseif ($tglMulai > $tglSelesai) {
            $error = 'Tgl Mulai tidak boleh setelah Tgl Selesai.';
        } elseif ((new DateTimeImmutable($tglMulai))->diff(new DateTimeImmutable($tglSelesai))->days > 366) {
            $error = 'Rentang tanggal maksimal satu tahun.';
        } else {
            $isRange = true;
            $startDate = $tglMulai;
            $endDate = $tglSelesai;
        }
    }
    if (!$isRange) {
        $tglMulai = '';
        $tglSelesai = '';
    }
    $label = $isRange
        ? date('d/m/Y', strtotime($startDate)) . ' - ' . date('d/m/Y', strtotime($endDate))
        : monthNameIndonesian((int)$bulan) . ' ' . $tahun;
    return [
        'bulan' => $bulan, 'tahun' => $tahun, 'start' => $startDate, 'end' => $endDate,
        'tgl_mulai' => $tglMulai, 'tgl_selesai' => $tglSelesai, 'label' => $label,
        'error' => $error, 'is_range' => $isRange,
    ];
}

function xlsxEscape(string $value): string
{
    $value = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value) ?? '';
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function xlsxColumn(int $index): string
{
    $name = '';
    for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
        $name = chr(65 + (($n - 1) % 26)) . $name;
    }
    return $name;
}

function buildXlsx(array $headers, iterable $rows, string $sheetName = 'Laporan', array $titleLines = []): string
{
    $sheetRows = [];
    $r = 1;
    foreach ($titleLines as $line) {
        $sheetRows[] = '<row r="' . $r . '"><c r="A' . $r . '" t="inlineStr" s="1"><is><t>' . xlsxEscape((string)$line) . '</t></is></c></row>';
        $r++;
    }
    if ($titleLines) $r++;
    $cells = '';
    foreach (array_values($headers) as $i => $h) {
        $cells .= '<c r="' . xlsxColumn($i) . $r . '" t="inlineStr" s="1"><is><t>' . xlsxEscape((string)$h) . '</t></is></c>';
    }
    $sheetRows[] = '<row r="' . $r . '">' . $cells . '</row>';
    foreach ($rows as $row) {
        $r++;
        $cells = '';
        foreach (array_values($row) as $i => $v) {
            $cells .= '<c r="' . xlsxColumn($i) . $r . '" t="inlineStr"><is><t xml:space="preserve">' . xlsxEscape((string)($v ?? '')) . '</t></is></c>';
        }
        $sheetRows[] = '<row r="' . $r . '">' . $cells . '</row>';
    }
    $cols = '';
    foreach (array_values($headers) as $i => $h) {
        $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . max(12, mb_strlen((string)$h) + 6) . '" customWidth="1"/>';
    }
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . xlsxEscape(mb_substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols>' . $cols . '</cols><sheetData>' . implode('', $sheetRows) . '</sheetData></worksheet>',
    ];
    return zipStored($files);
}

function zipStored(array $files): string
{
    $data = '';
    $central = '';
    $offset = 0;
    $dosTime = 0;
    $dosDate = (1 << 5) | 1;
    foreach ($files as $name => $content) {
        $crc = crc32($content);
        $size = strlen($content);
        $nameLen = strlen($name);
        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $size, $size, $nameLen, 0) . $name;
        $data .= $local . $content;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $size, $size, $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
        $offset += strlen($local) + $size;
    }
    return $data . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $offset, 0);
}

function sendXlsx(string $filename, string $content): never
{
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
}

function spreadsheetSafe(mixed $value): string
{
    $value = (string)($value ?? '');
    return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
}

function sekolahNama(?PDO $pdo = null): string
{
    $setting = pengaturanSekolah($pdo);
    return $setting['nama_sekolah'] ?? 'SDI Khadijah Sukorejo';
}

function pengaturanSekolah(?PDO $pdo = null): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = ['nama_sekolah' => 'SDI Khadijah Sukorejo', 'kepala_sekolah' => null, 'nip_kepala_sekolah' => null, 'alamat_sekolah' => null];
    $pdo ??= $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) return $cache;
    try {
        $row = $pdo->query('SELECT nama_sekolah, kepala_sekolah, nip_kepala_sekolah, alamat_sekolah FROM pengaturan WHERE id = 1')->fetch();
        if ($row) $cache = array_merge($cache, array_filter($row, fn($v) => $v !== null && $v !== ''));
    } catch (PDOException $e) {
    }
    return $cache;
}
