import { router } from '@inertiajs/react';
import { xsrf } from '@/lib/save';

export async function postBulkState(url: string, ids: number[], bought: boolean): Promise<{ ok: boolean; message: string | null }> {
    try {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({ ids, bought }),
            credentials: 'same-origin',
            redirect: 'manual',
        });
        if (res.type === 'opaqueredirect' || res.ok) {
            router.flushAll();
            await new Promise<void>((resolve) => router.reload({ async: true, onFinish: () => resolve() }));
            return { ok: true, message: null };
        }
        let message: string | null = null;
        try {
            const body = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
            message = body.errors?.ids?.[0] ?? body.message ?? null;
        } catch {
            message = null;
        }
        return { ok: false, message };
    } catch {
        return { ok: false, message: null };
    }
}
