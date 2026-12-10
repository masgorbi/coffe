<?php
/**
 * Pengaturan koneksi database (XAMPP).
 * Default XAMPP: user "root", password kosong.
 * Database "db_coffee_cafe" dibuat otomatis kalau belum ada,
 * dan memakai tabel yang sama dengan aplikasi Java kasir (BlueJ).
 */
return [
    'driver'      => getenv('KOPI_DRIVER') ?: 'mysql',
    'host'        => '127.0.0.1',
    'port'        => 3306,
    'dbname'      => 'db_coffee_cafe',
    'user'        => 'root',
    'pass'        => '',
    'sqlite_path' => getenv('KOPI_SQLITE') ?: '',   // hanya untuk pengujian, abaikan
];
