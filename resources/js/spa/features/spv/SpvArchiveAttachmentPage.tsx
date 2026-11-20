import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';

import { api } from '../../lib/axios';

export function SpvArchiveAttachmentPage() {
    const { id } = useParams();
    const [attachment, setAttachment] = useState<{
        url: string;
        file_name: string;
    } | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        api.get(`/api/spv/conversation-archives/attachments/${id}`, {
            signal: controller.signal,
        })
            .then((response) => {
                if (!controller.signal.aborted) {
                    setAttachment(response.data);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setError(
                        'Lampiran tidak tersedia atau gagal dimuat. Berkas mungkin sudah dihapus.',
                    );
                }
            });

        return () => controller.abort();
    }, [id]);

    return (
        <section className="mx-auto max-w-xl space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <h1 className="text-xl font-semibold">Lampiran Arsip</h1>
            {error ? (
                <p role="alert" className="text-sm text-red-700">
                    {error}
                </p>
            ) : attachment ? (
                <>
                    <p className="text-sm break-all">{attachment.file_name}</p>
                    <a
                        className="inline-flex min-h-12 items-center rounded-md bg-blue-700 px-4 text-sm font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700"
                        href={attachment.url}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        Buka lampiran
                    </a>
                    <p className="text-sm text-slate-600">
                        Jika tautan sudah kedaluwarsa, muat ulang halaman ini
                        untuk mendapatkan tautan baru.
                    </p>
                </>
            ) : (
                <p role="status" className="text-sm">
                    Memuat lampiran...
                </p>
            )}
        </section>
    );
}
