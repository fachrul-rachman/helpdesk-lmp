import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

import { formatDateTimeId } from '../../components/common/format';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { api } from '../../lib/axios';

type Archive = {
    id: string;
    period: 'month' | 'year';
    email: string;
    status: 'pending' | 'processing' | 'ready' | 'failed' | 'expired';
    email_status: 'pending' | 'sent' | 'failed';
    message_count: number;
    size_bytes: number;
    start_at: string;
    until_at: string;
    created_at: string;
    expires_at: string | null;
    filename: string;
};

type ArchiveList = {
    data: Archive[];
    meta: { page: number; last_page: number };
};

const statuses = {
    pending: 'Menunggu proses',
    processing: 'Sedang diproses',
    ready: 'Siap diunduh',
    failed: 'Gagal dibuat',
    expired: 'Kedaluwarsa',
};

export function SpvArchivesPage() {
    const [period, setPeriod] = useState<'month' | 'year'>('month');
    const [email, setEmail] = useState('');
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [result, setResult] = useState<ArchiveList | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [downloading, setDownloading] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        let active = true;
        let inFlight = false;
        async function load() {
            if (inFlight) {
                return;
            }

            inFlight = true;

            try {
                const response = await api.get<ArchiveList>(
                    '/api/spv/conversation-archives',
                    { params: { page }, signal: controller.signal },
                );

                if (controller.signal.aborted) {
                    return;
                }

                setResult(response.data);
                setLoadError(null);
                active = response.data.data.some(
                    (archive) =>
                        archive.status === 'pending' ||
                        archive.status === 'processing' ||
                        (archive.status === 'ready' &&
                            archive.email_status === 'pending'),
                );
            } catch {
                if (!controller.signal.aborted) {
                    setLoadError('Daftar arsip gagal dimuat. Coba muat ulang.');
                }
            } finally {
                inFlight = false;
            }
        }
        void load();
        const interval = window.setInterval(() => {
            if (active && !document.hidden) {
                void load();
            }
        }, 10000);
        const onVisible = () => {
            if (!document.hidden) {
                void load();
            }
        };
        document.addEventListener('visibilitychange', onVisible);

        return () => {
            controller.abort();
            window.clearInterval(interval);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [page, revision]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setError(null);
        setNotice(null);
        setIsSubmitting(true);

        try {
            await api.post('/api/spv/conversation-archives', {
                period,
                email: email.trim(),
            });
            setNotice(
                'Permintaan arsip diterima. Anda boleh meninggalkan halaman ini. Pemberitahuan akan dikirim melalui email setelah selesai.',
            );
            setPage(1);
        } catch (requestError: any) {
            setError(
                requestError?.response?.data?.message ??
                    'Arsip belum dapat diproses. Silakan coba lagi.',
            );
        } finally {
            setIsSubmitting(false);
            setRevision((value) => value + 1);
        }
    }

    async function download(archive: Archive) {
        setDownloading(archive.id);
        setError(null);

        try {
            const response = await api.get(
                `/api/spv/conversation-archives/${archive.id}/download`,
                { responseType: 'blob' },
            );
            const isLink = String(response.headers['content-type']).includes(
                'application/json',
            );
            const url = isLink
                ? JSON.parse(await response.data.text()).url
                : URL.createObjectURL(response.data);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = archive.filename;
            anchor.referrerPolicy = 'no-referrer';
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();

            if (!isLink) {
                window.setTimeout(() => URL.revokeObjectURL(url), 30000);
            }
        } catch (requestError: any) {
            let message = 'Unduhan gagal. Silakan coba lagi.';

            if (requestError?.response?.data instanceof Blob) {
                try {
                    const data = JSON.parse(
                        await requestError.response.data.text(),
                    );
                    message = data.message ?? message;
                } catch {
                    // Respons unduhan yang gagal tidak selalu berupa JSON.
                }
            }

            setError(message);
            setRevision((value) => value + 1);
        } finally {
            setDownloading(null);
        }
    }

    return (
        <div className="mx-auto max-w-5xl space-y-5">
            <div>
                <h1 className="text-xl font-semibold">Arsip Percakapan</h1>
                <p className="mt-2 text-sm text-slate-600">
                    Unduh riwayat pesan dalam Excel dan satu JSON. Termasuk
                    percakapan tanpa tiket. Foto, video, dan dokumen disertakan
                    sebagai tautan yang memerlukan login SPV dan berkas asal
                    masih tersedia.
                </p>
            </div>
            <form
                onSubmit={submit}
                aria-labelledby="archive-form-title"
                className="space-y-4 rounded-xl border border-slate-200 bg-white p-5"
            >
                <h2 id="archive-form-title" className="font-semibold">
                    Buat arsip
                </h2>
                <fieldset>
                    <legend className="mb-2 text-sm font-medium">
                        Periode pesan
                    </legend>
                    <div className="flex flex-wrap gap-4">
                        {(
                            [
                                ['month', 'Bulan ini'],
                                ['year', 'Tahun ini'],
                            ] as const
                        ).map(([value, label]) => (
                            <label
                                key={value}
                                className="flex min-h-12 items-center gap-2 text-sm"
                            >
                                <input
                                    type="radio"
                                    name="period"
                                    value={value}
                                    checked={period === value}
                                    onChange={() => setPeriod(value)}
                                    disabled={isSubmitting}
                                    className="h-4 w-4 accent-blue-700"
                                />
                                {label}
                            </label>
                        ))}
                    </div>
                    <p className="mt-1 text-xs text-slate-600">
                        Dari awal bulan atau tahun sampai waktu permintaan,
                        berdasarkan waktu pesan dalam WIB.
                    </p>
                </fieldset>
                <div className="max-w-md space-y-2">
                    <label
                        htmlFor="archive-email"
                        className="text-sm font-medium"
                    >
                        Email pemberitahuan (wajib)
                    </label>
                    <Input
                        id="archive-email"
                        name="email"
                        type="email"
                        autoComplete="email"
                        autoCapitalize="none"
                        spellCheck={false}
                        required
                        maxLength={254}
                        value={email}
                        onChange={(event) => setEmail(event.target.value)}
                        disabled={isSubmitting}
                        className="min-h-12 text-base"
                        aria-describedby="archive-email-help"
                    />
                    <p
                        id="archive-email-help"
                        className="text-xs text-slate-600"
                    >
                        Email berisi tautan ke halaman ini. Unduhan hanya
                        tersedia untuk akun SPV yang membuat arsip selama 7 hari
                        setelah arsip selesai.
                    </p>
                </div>
                <Button
                    type="submit"
                    disabled={isSubmitting}
                    className="min-h-12"
                >
                    {isSubmitting ? 'Mengajukan...' : 'Buat arsip percakapan'}
                </Button>
            </form>
            {error && (
                <p role="alert" className="text-sm text-red-700">
                    {error}
                </p>
            )}
            {notice && (
                <p role="status" className="text-sm text-green-800">
                    {notice}
                </p>
            )}
            <section
                aria-labelledby="archive-history-title"
                className="space-y-3"
            >
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="archive-history-title" className="font-semibold">
                        Arsip yang Anda buat
                    </h2>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => setRevision((value) => value + 1)}
                    >
                        Muat ulang
                    </Button>
                </div>
                {loadError && (
                    <p role="alert" className="text-sm text-red-700">
                        {loadError}
                    </p>
                )}
                {!result && !loadError && (
                    <p role="status" className="text-sm">
                        Memuat arsip...
                    </p>
                )}
                {result?.data.length === 0 && (
                    <p className="text-sm text-slate-600">
                        Belum ada permintaan arsip.
                    </p>
                )}
                {result?.data.map((archive) => (
                    <article
                        key={archive.id}
                        className="space-y-3 rounded-xl border border-slate-200 bg-white p-5"
                    >
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h3 className="font-semibold">
                                    {archive.period === 'month'
                                        ? 'Arsip bulan ini'
                                        : 'Arsip tahun ini'}
                                </h3>
                                <p className="mt-1 text-sm text-slate-600">
                                    {formatDateTimeId(archive.start_at)} sampai{' '}
                                    {formatDateTimeId(archive.until_at)} WIB
                                </p>
                            </div>
                            <span
                                role="status"
                                className="text-sm font-semibold"
                            >
                                {statuses[archive.status]}
                            </span>
                        </div>
                        <p className="text-sm break-all text-slate-600">
                            Email: {archive.email}
                        </p>
                        {archive.status === 'ready' && (
                            <>
                                <p className="text-sm">
                                    {archive.message_count.toLocaleString(
                                        'id-ID',
                                    )}{' '}
                                    pesan. Ukuran{' '}
                                    {(
                                        archive.size_bytes / 1048576
                                    ).toLocaleString('id-ID', {
                                        maximumFractionDigits: 2,
                                    })}{' '}
                                    MB. Tersedia sampai{' '}
                                    {formatDateTimeId(archive.expires_at)} WIB.
                                </p>
                                <p className="text-sm text-slate-600">
                                    {archive.email_status === 'sent'
                                        ? 'Email pemberitahuan sudah dikirim.'
                                        : archive.email_status === 'failed'
                                          ? 'Email pemberitahuan gagal dikirim. Arsip tetap bisa diunduh di sini.'
                                          : 'Email pemberitahuan sedang diproses.'}
                                </p>
                                <Button
                                    type="button"
                                    disabled={downloading !== null}
                                    onClick={() => void download(archive)}
                                    aria-label={`Unduh ${archive.filename}`}
                                >
                                    {downloading === archive.id
                                        ? 'Mengunduh...'
                                        : 'Unduh ZIP'}
                                </Button>
                            </>
                        )}
                        {archive.status === 'failed' && (
                            <p className="text-sm text-red-700">
                                Arsip gagal dibuat. Silakan buat permintaan
                                baru. Jika berulang, hubungi pengelola aplikasi.
                            </p>
                        )}
                        {archive.status === 'expired' && (
                            <p className="text-sm text-slate-600">
                                Masa unduh sudah berakhir. Anda dapat membuat
                                arsip baru.
                            </p>
                        )}
                    </article>
                ))}
                {result && result.meta.last_page > 1 && (
                    <div className="flex items-center justify-between gap-3">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={page <= 1}
                            onClick={() => setPage((value) => value - 1)}
                        >
                            Sebelumnya
                        </Button>
                        <span className="text-sm">
                            Halaman {result.meta.page} dari{' '}
                            {result.meta.last_page}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={page >= result.meta.last_page}
                            onClick={() => setPage((value) => value + 1)}
                        >
                            Berikutnya
                        </Button>
                    </div>
                )}
            </section>
        </div>
    );
}
