<?php
/**
 * api.php - Backend "Kopi Senja" (PHP + MySQL via PDO)
 *
 * Konsep OOP yang sama dengan materi Pertemuan 13:
 *   MenuCafe (abstract class)  ->  Makanan, Minuman, Dessert (subclass)
 *   hitungSubtotal() = abstract method, di-override tiap subclass
 *   Dessert: diskon 10% bila jumlah >= 3
 *
 * Endpoint (semua balasan JSON):
 *   GET  ?aksi=menu          daftar menu
 *   POST ?aksi=tambah_menu   tambah menu baru
 *   POST ?aksi=hapus_menu    hapus menu
 *   POST ?aksi=transaksi     simpan transaksi (harga dihitung ulang di server)
 *   GET  ?aksi=riwayat       riwayat + ringkasan penjualan
 *   GET  ?aksi=struk&no=CC-0001
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$cfg = require __DIR__ . '/config.php';

/* =====================================================================
 *  OOP: ABSTRACT CLASS + INHERITANCE + OVERRIDING
 * ===================================================================== */
abstract class MenuCafe
{
    public function __construct(
        protected string $kode,
        protected string $nama,
        protected string $kategori,
        protected int $harga
    ) {}

    public function getKode(): string     { return $this->kode; }
    public function getNama(): string     { return $this->nama; }
    public function getKategori(): string { return $this->kategori; }
    public function getHarga(): int       { return $this->harga; }

    /** Abstract: aturan hitung ditentukan masing-masing subclass. */
    abstract public function hitungSubtotal(int $jumlah): int;

    /** Diskon = harga normal - subtotal setelah aturan subclass. */
    public function hitungDiskon(int $jumlah): int
    {
        return ($this->harga * $jumlah) - $this->hitungSubtotal($jumlah);
    }

    public function infoPromo(): string { return ''; }

    public function toArray(): array
    {
        return [
            'kode'     => $this->kode,
            'nama'     => $this->nama,
            'kategori' => $this->kategori,
            'harga'    => $this->harga,
            'promo'    => $this->infoPromo(),
        ];
    }
}

class Makanan extends MenuCafe
{
    public function hitungSubtotal(int $jumlah): int
    {
        return $this->harga * $jumlah;      // tanpa diskon
    }
}

class Minuman extends MenuCafe
{
    public function hitungSubtotal(int $jumlah): int
    {
        return $this->harga * $jumlah;      // tanpa diskon
    }
}

class Dessert extends MenuCafe
{
    public const MIN_PROMO    = 3;
    public const PERSEN_PROMO = 10;

    public function hitungSubtotal(int $jumlah): int
    {
        $total = $this->harga * $jumlah;
        if ($jumlah >= self::MIN_PROMO) {
            $total -= (int) round($total * self::PERSEN_PROMO / 100);
        }
        return $total;
    }

    public function infoPromo(): string
    {
        return 'Diskon ' . self::PERSEN_PROMO . '% min. ' . self::MIN_PROMO . ' porsi';
    }
}

/* =====================================================================
 *  ERROR HELPER
 * ===================================================================== */
class AppError extends Exception
{
    public function __construct(string $pesan, public int $status = 400)
    {
        parent::__construct($pesan);
    }
}

function kirim(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function rupiah(int $n): string
{
    return 'Rp' . number_format($n, 0, ',', '.');
}

function menuDariRow(array $r): ?MenuCafe
{
    $kat = strtoupper((string) $r['kategori']);
    $args = [(string) $r['kode'], (string) $r['nama'], $kat, (int) $r['harga']];
    return match ($kat) {
        'MAKANAN' => new Makanan(...$args),
        'MINUMAN' => new Minuman(...$args),
        'DESSERT' => new Dessert(...$args),
        default   => null,
    };
}

/* =====================================================================
 *  DATABASE
 * ===================================================================== */
function koneksi(array $c): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $opt = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if ($c['driver'] === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['sqlite_path'], null, null, $opt);
        $pdo->exec('PRAGMA foreign_keys = ON');
    } else {
        $pdo = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['user'], $c['pass'], $opt);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$c['dbname']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$c['dbname']}`");
    }
    siapkanSkema($pdo, $c['driver']);
    return $pdo;
}

function adaKolom(PDO $pdo, string $driver, string $tabel, string $kolom): bool
{
    if ($driver === 'sqlite') {
        foreach ($pdo->query("PRAGMA table_info($tabel)") as $r) {
            if ($r['name'] === $kolom) return true;
        }
        return false;
    }
    $st = $pdo->prepare("SHOW COLUMNS FROM `$tabel` LIKE ?");
    $st->execute([$kolom]);
    return (bool) $st->fetch();
}

/** Membuat tabel bila belum ada (sama dengan file database/db_coffee_cafe.sql). */
function siapkanSkema(PDO $pdo, string $driver): void
{
    $sqlite = $driver === 'sqlite';
    $pk  = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    $pdo->exec("CREATE TABLE IF NOT EXISTS menu_cafe (
        kode     VARCHAR(10) PRIMARY KEY,
        nama     VARCHAR(50) NOT NULL,
        kategori VARCHAR(20) NOT NULL,
        harga    INT         NOT NULL
    )$eng");

    $pdo->exec("CREATE TABLE IF NOT EXISTS transaksi (
        id_transaksi $pk,
        no_struk     VARCHAR(20) NOT NULL,
        tanggal      DATETIME    NOT NULL,
        pelanggan    VARCHAR(50) NOT NULL,
        total_kotor  INT         NOT NULL,
        total_diskon INT         NOT NULL,
        total_bayar  INT         NOT NULL,
        uang_tunai   INT         NOT NULL,
        kembalian    INT         NOT NULL
    )$eng");

    $pdo->exec("CREATE TABLE IF NOT EXISTS detail_transaksi (
        id_detail    $pk,
        id_transaksi INT         NOT NULL,
        kode_menu    VARCHAR(10) NOT NULL,
        nama_menu    VARCHAR(50) NOT NULL,
        kategori     VARCHAR(20) NOT NULL,
        harga        INT         NOT NULL,
        jumlah       INT         NOT NULL,
        diskon       INT         NOT NULL,
        subtotal     INT         NOT NULL,
        catatan      VARCHAR(255) NULL,
        FOREIGN KEY (id_transaksi) REFERENCES transaksi(id_transaksi) ON DELETE CASCADE
    )$eng");

    // Database lama (dari aplikasi Java) belum punya kolom catatan -> tambahkan.
    if (!adaKolom($pdo, $driver, 'detail_transaksi', 'catatan')) {
        $pdo->exec('ALTER TABLE detail_transaksi ADD COLUMN catatan VARCHAR(255) NULL');
    }

    // Isi menu awal bila tabel masih kosong.
    if ((int) $pdo->query('SELECT COUNT(*) FROM menu_cafe')->fetchColumn() === 0) {
        $seed = [
            ['N001', 'Hot Coffee',        'MINUMAN', 18000],
            ['N002', 'Iced Latte',        'MINUMAN', 24000],
            ['N003', 'Espresso',          'MINUMAN', 15000],
            ['N004', 'Cappuccino',        'MINUMAN', 26000],
            ['N005', 'Caramel Macchiato', 'MINUMAN', 28000],
            ['N006', 'Americano',         'MINUMAN', 20000],
            ['M001', 'Chicken Sandwich',  'MAKANAN', 25000],
            ['M002', 'Pasta Carbonara',   'MAKANAN', 32000],
            ['M003', 'Croissant Butter',  'MAKANAN', 22000],
            ['D001', 'Brownies',          'DESSERT', 15000],
            ['D002', 'Cheesecake',        'DESSERT', 22000],
            ['D003', 'Tiramisu',          'DESSERT', 27000],
        ];
        $st = $pdo->prepare('INSERT INTO menu_cafe (kode, nama, kategori, harga) VALUES (?, ?, ?, ?)');
        foreach ($seed as $row) $st->execute($row);
    }
}

/* =====================================================================
 *  INPUT
 * ===================================================================== */
function bacaBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    $d = json_decode($raw, true);
    if (!is_array($d)) throw new AppError('Data yang dikirim tidak valid.', 400);
    return $d;
}

function wajibPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new AppError('Gunakan metode POST.', 405);
    }
}

/* =====================================================================
 *  AKSI
 * ===================================================================== */
function aksiMenu(PDO $pdo): void
{
    $rows = $pdo->query(
        "SELECT * FROM menu_cafe
         ORDER BY CASE kategori WHEN 'MINUMAN' THEN 1 WHEN 'MAKANAN' THEN 2 ELSE 3 END, kode"
    )->fetchAll();
    $menu = [];
    foreach ($rows as $r) {
        $m = menuDariRow($r);
        if ($m) $menu[] = $m->toArray();
    }
    kirim(['ok' => true, 'menu' => $menu]);
}

function aksiTambahMenu(PDO $pdo): void
{
    wajibPost();
    $b = bacaBody();

    $nama  = trim((string) ($b['nama'] ?? ''));
    $kat   = strtoupper(trim((string) ($b['kategori'] ?? '')));
    $harga = filter_var($b['harga'] ?? null, FILTER_VALIDATE_INT);
    $kode  = strtoupper(trim((string) ($b['kode'] ?? '')));

    if (mb_strlen($nama) < 2 || mb_strlen($nama) > 50) {
        throw new AppError('Nama menu harus 2 sampai 50 karakter.', 422);
    }
    if (!in_array($kat, ['MINUMAN', 'MAKANAN', 'DESSERT'], true)) {
        throw new AppError('Kategori harus Minuman, Makanan, atau Dessert.', 422);
    }
    if ($harga === false || $harga < 500 || $harga > 10000000) {
        throw new AppError('Harga harus berupa angka antara Rp500 dan Rp10.000.000.', 422);
    }

    if ($kode === '') {
        $prefix = ['MINUMAN' => 'N', 'MAKANAN' => 'M', 'DESSERT' => 'D'][$kat];
        $st = $pdo->prepare('SELECT kode FROM menu_cafe WHERE kode LIKE ?');
        $st->execute([$prefix . '%']);
        $maks = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) {
            if (preg_match('/^' . $prefix . '(\d+)$/', (string) $k, $mm)) {
                $maks = max($maks, (int) $mm[1]);
            }
        }
        $kode = sprintf('%s%03d', $prefix, $maks + 1);
    } elseif (!preg_match('/^[A-Z0-9]{2,10}$/', $kode)) {
        throw new AppError('Kode hanya boleh huruf/angka (2-10 karakter), contoh N007.', 422);
    }

    $cek = $pdo->prepare('SELECT COUNT(*) FROM menu_cafe WHERE kode = ?');
    $cek->execute([$kode]);
    if ((int) $cek->fetchColumn() > 0) {
        throw new AppError("Kode $kode sudah dipakai menu lain.", 409);
    }

    $pdo->prepare('INSERT INTO menu_cafe (kode, nama, kategori, harga) VALUES (?, ?, ?, ?)')
        ->execute([$kode, $nama, $kat, $harga]);

    kirim(['ok' => true, 'menu' => menuDariRow([
        'kode' => $kode, 'nama' => $nama, 'kategori' => $kat, 'harga' => $harga,
    ])->toArray()], 201);
}

function aksiHapusMenu(PDO $pdo): void
{
    wajibPost();
    $b = bacaBody();
    $kode = strtoupper(trim((string) ($b['kode'] ?? '')));
    $st = $pdo->prepare('DELETE FROM menu_cafe WHERE kode = ?');
    $st->execute([$kode]);
    if ($st->rowCount() === 0) {
        throw new AppError('Menu tidak ditemukan.', 404);
    }
    kirim(['ok' => true]);
}

function ambilStruk(PDO $pdo, string $no): ?array
{
    $st = $pdo->prepare('SELECT * FROM transaksi WHERE no_struk = ?');
    $st->execute([$no]);
    $h = $st->fetch();
    if (!$h) return null;

    $sd = $pdo->prepare('SELECT * FROM detail_transaksi WHERE id_transaksi = ? ORDER BY id_detail');
    $sd->execute([$h['id_transaksi']]);
    $items = [];
    foreach ($sd->fetchAll() as $d) {
        $items[] = [
            'kode'     => $d['kode_menu'],
            'nama'     => $d['nama_menu'],
            'kategori' => $d['kategori'],
            'harga'    => (int) $d['harga'],
            'jumlah'   => (int) $d['jumlah'],
            'diskon'   => (int) $d['diskon'],
            'subtotal' => (int) $d['subtotal'],
            'catatan'  => (string) ($d['catatan'] ?? ''),
        ];
    }
    return [
        'id'           => (int) $h['id_transaksi'],
        'no_struk'     => $h['no_struk'],
        'tanggal'      => $h['tanggal'],
        'pelanggan'    => $h['pelanggan'],
        'total_kotor'  => (int) $h['total_kotor'],
        'total_diskon' => (int) $h['total_diskon'],
        'total_bayar'  => (int) $h['total_bayar'],
        'uang_tunai'   => (int) $h['uang_tunai'],
        'kembalian'    => (int) $h['kembalian'],
        'items'        => $items,
    ];
}

function aksiTransaksi(PDO $pdo): void
{
    wajibPost();
    $b = bacaBody();

    $items = $b['items'] ?? null;
    if (!is_array($items) || count($items) === 0) {
        throw new AppError('Keranjang masih kosong.', 422);
    }
    if (count($items) > 50) {
        throw new AppError('Maksimal 50 baris pesanan per transaksi.', 422);
    }
    $pelanggan = mb_substr(trim((string) ($b['pelanggan'] ?? '')), 0, 50);
    if ($pelanggan === '') $pelanggan = 'Pelanggan';

    $uang = filter_var($b['uang'] ?? null, FILTER_VALIDATE_INT);
    if ($uang === false || $uang < 0) {
        throw new AppError('Nominal uang tunai tidak valid.', 422);
    }

    // Harga SELALU diambil dari database, bukan dari browser.
    $cari = $pdo->prepare('SELECT * FROM menu_cafe WHERE kode = ?');
    $baris = [];
    $kotor = $diskon = $bayar = 0;
    foreach ($items as $it) {
        if (!is_array($it)) throw new AppError('Format pesanan tidak valid.', 422);
        $kode   = strtoupper(trim((string) ($it['kode'] ?? '')));
        $jumlah = filter_var($it['jumlah'] ?? null, FILTER_VALIDATE_INT);
        if ($jumlah === false || $jumlah < 1 || $jumlah > 99) {
            throw new AppError('Jumlah per menu harus 1 sampai 99.', 422);
        }
        $cari->execute([$kode]);
        $row = $cari->fetch();
        $m = $row ? menuDariRow($row) : null;
        if (!$m) {
            throw new AppError("Menu $kode tidak ditemukan (mungkin sudah dihapus).", 404);
        }
        $catatan = mb_substr(trim((string) ($it['catatan'] ?? '')), 0, 200);

        $sub = $m->hitungSubtotal($jumlah);
        $dis = $m->hitungDiskon($jumlah);
        $kotor  += $m->getHarga() * $jumlah;
        $diskon += $dis;
        $bayar  += $sub;
        $baris[] = ['m' => $m, 'jumlah' => $jumlah, 'diskon' => $dis, 'subtotal' => $sub, 'catatan' => $catatan];
    }

    if ($uang < $bayar) {
        throw new AppError('Uang tunai kurang ' . rupiah($bayar - $uang) . '.', 422);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO transaksi (no_struk, tanggal, pelanggan, total_kotor, total_diskon, total_bayar, uang_tunai, kembalian)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['TMP', date('Y-m-d H:i:s'), $pelanggan, $kotor, $diskon, $bayar, $uang, $uang - $bayar]);

        $id = (int) $pdo->lastInsertId();
        $no = sprintf('CC-%04d', $id);
        $pdo->prepare('UPDATE transaksi SET no_struk = ? WHERE id_transaksi = ?')->execute([$no, $id]);

        $ins = $pdo->prepare(
            'INSERT INTO detail_transaksi (id_transaksi, kode_menu, nama_menu, kategori, harga, jumlah, diskon, subtotal, catatan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($baris as $r) {
            $m = $r['m'];
            $ins->execute([
                $id, $m->getKode(), $m->getNama(), $m->getKategori(), $m->getHarga(),
                $r['jumlah'], $r['diskon'], $r['subtotal'], $r['catatan'] === '' ? null : $r['catatan'],
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    kirim(['ok' => true, 'struk' => ambilStruk($pdo, $no)], 201);
}

function aksiRiwayat(PDO $pdo): void
{
    $rows = $pdo->query(
        'SELECT t.no_struk, t.tanggal, t.pelanggan, t.total_diskon, t.total_bayar,
                (SELECT COALESCE(SUM(d.jumlah), 0) FROM detail_transaksi d WHERE d.id_transaksi = t.id_transaksi) AS jumlah_item
         FROM transaksi t ORDER BY t.id_transaksi DESC LIMIT 30'
    )->fetchAll();

    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            'no_struk'     => $r['no_struk'],
            'tanggal'      => $r['tanggal'],
            'pelanggan'    => $r['pelanggan'],
            'total_diskon' => (int) $r['total_diskon'],
            'total_bayar'  => (int) $r['total_bayar'],
            'jumlah_item'  => (int) $r['jumlah_item'],
        ];
    }
    $s = $pdo->query(
        'SELECT COUNT(*) AS n, COALESCE(SUM(total_bayar), 0) AS omzet, COALESCE(SUM(total_diskon), 0) AS disk FROM transaksi'
    )->fetch();

    kirim([
        'ok'        => true,
        'transaksi' => $list,
        'ringkasan' => ['jumlah' => (int) $s['n'], 'pendapatan' => (int) $s['omzet'], 'diskon' => (int) $s['disk']],
    ]);
}

function aksiStruk(PDO $pdo): void
{
    $no = strtoupper(trim((string) ($_GET['no'] ?? '')));
    $s = $no === '' ? null : ambilStruk($pdo, $no);
    if (!$s) throw new AppError('Struk tidak ditemukan.', 404);
    kirim(['ok' => true, 'struk' => $s]);
}

/* =====================================================================
 *  ROUTER
 * ===================================================================== */
function pesanDb(PDOException $e): string
{
    $m = strtolower($e->getMessage());
    if (str_contains($m, 'could not find driver')) {
        return 'Ekstensi PDO MySQL belum aktif di PHP. Pakai PHP dari XAMPP.';
    }
    if (str_contains($m, 'refused') || str_contains($m, 'connection') || str_contains($m, 'no such file')) {
        return 'Tidak bisa terhubung ke MySQL. Pastikan MySQL di XAMPP sudah di-Start.';
    }
    if (str_contains($m, 'access denied')) {
        return 'MySQL menolak login. Cek user/password di file config.php.';
    }
    return 'Terjadi kesalahan database.';
}

try {
    $pdo = koneksi($cfg);
    switch ($_GET['aksi'] ?? '') {
        case 'menu':        aksiMenu($pdo);       break;
        case 'tambah_menu': aksiTambahMenu($pdo); break;
        case 'hapus_menu':  aksiHapusMenu($pdo);  break;
        case 'transaksi':   aksiTransaksi($pdo);  break;
        case 'riwayat':     aksiRiwayat($pdo);    break;
        case 'struk':       aksiStruk($pdo);      break;
        default: throw new AppError('Aksi tidak dikenal.', 404);
    }
} catch (AppError $e) {
    kirim(['ok' => false, 'pesan' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    kirim(['ok' => false, 'pesan' => pesanDb($e), 'teknis' => $e->getMessage()], 500);
} catch (Throwable $e) {
    kirim(['ok' => false, 'pesan' => 'Terjadi kesalahan di server.', 'teknis' => $e->getMessage()], 500);
}
