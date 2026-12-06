import { reactive } from 'vue';
import { ApiError } from '@/composables/useApiClient';
import { useApiV2Client } from '@/composables/useApiV2Client';
import type { FrontendContext } from '@/types';

export const session = reactive<{
    context: FrontendContext | null;
    loaded: boolean;
}>({
    context: null,
    loaded: false,
});
let pending: Promise<void> | null = null;
export async function loadSession(): Promise<void> {
    if (pending) return pending;
    pending = (async () => {
        try {
            const response = await useApiV2Client().auth.context();
            if (!response?.data)
                throw new Error('Account information is unavailable.');
            session.context = response.data;
        } catch (error) {
            if (!(error instanceof ApiError) || error.status !== 401)
                throw error;
            session.context = null;
        }
        session.loaded = true;
    })();
    try {
        await pending;
    } finally {
        pending = null;
    }
}
