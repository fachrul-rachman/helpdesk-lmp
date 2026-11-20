<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>Arsip percakapan siap</title></head>
<body>
    <h1>Arsip percakapan siap diunduh</h1>
    <p>Periode {{ $archive->start_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} sampai {{ $archive->until_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB.</p>
    <p>Arsip berisi {{ number_format($archive->message_count, 0, ',', '.') }} pesan dalam Excel dan JSON. Lampiran disertakan sebagai tautan yang memerlukan login SPV.</p>
    <p><a href="{{ $url }}">Buka Arsip Percakapan</a></p>
    <p>Masuk menggunakan akun SPV yang membuat arsip. Pilih berkas {{ $archive->downloadName() }}. Unduhan tersedia sampai {{ $archive->expires_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB.</p>
</body>
</html>
