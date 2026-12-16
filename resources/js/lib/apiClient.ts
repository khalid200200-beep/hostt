import axios, { AxiosError, AxiosInstance } from 'axios';

export function createApiClient(apiToken: string | null): AxiosInstance {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    if (apiToken) {
        headers.Authorization = `Bearer ${apiToken}`;
    }

    return axios.create({
        baseURL: '/api/v1',
        headers,
    });
}

export function extractApiError(err: unknown): string {
    if (axios.isAxiosError(err)) {
        const axErr = err as AxiosError<{
            request_id?: string;
            error?: { code?: string; message?: string };
            message?: string;
        }>;
        const apiErr = axErr.response?.data?.error;
        if (apiErr?.message) {
            const reqId = axErr.response?.data?.request_id;
            return `${apiErr.code ? `[${apiErr.code}] ` : ''}${apiErr.message}${reqId ? ` (Ref: ${reqId})` : ''}`;
        }
        if (axErr.response?.data?.message) {
            return axErr.response.data.message;
        }
    }

    return err instanceof Error ? err.message : 'Unexpected network error';
}
