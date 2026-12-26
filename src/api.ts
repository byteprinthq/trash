import { http, httpErrorToHuman, invalidateServerData, queryClient } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export interface Thing {
    id: number;
    name: string;
    folder: string;
    directory: boolean;
    /** Empty while the folder is still being counted. */
    size: number | null;
    /** Counting stopped early, it is at least this big. */
    more: boolean;
    by: string | null;
    mine: boolean;
    at: string;
    until: string | null;
}
export interface Sum {
    count: number;
    size: number;
    counting: boolean;
    on: boolean;
    days: number;
    /** Files of more bytes go for good at once. 0: every size is kept. */
    largest: number;
}
export interface List extends Sum {
    items: Thing[];
    page: number;
    pages: number;
    found: number;
    found_mine: number;
    answers: boolean;
    removing: number;
    room: number | null;
    /** Things it holds at most. 0: no such limit. */
    most: number;
}
export interface Back {
    back: string[];
    failed: { name: string; why: 'gone' | 'refused' | 'folder' | 'offline' }[];
    conflicts: { id: number; path: string }[];
}
export type Exists = 'ask' | 'replace' | 'both';
export type Sort = 'newest' | 'oldest' | 'name' | 'size';

export const address = (uuid: string) => `/api/client/servers/${uuid}/extensions/trash`;

export const useSum = (uuid: string, wanted: boolean) =>
    useQuery({
        queryKey: ['trash', uuid, 'sum'],
        queryFn: async () => (await http.get<Sum>(`${address(uuid)}/summary`)).data,
        enabled: wanted,
        staleTime: 15_000,
    });

export const useList = (uuid: string, search: string, sort: Sort, page: number) =>
    useQuery({
        queryKey: ['trash', uuid, 'list', search, sort, page],
        queryFn: async () => (await http.get<List>(address(uuid), { params: { search: search || undefined, sort, page } })).data,
        placeholderData: (before) => before,
        // While something is being counted or deleted, look again until it is done.
        refetchInterval: (query) => (query.state.data?.counting || query.state.data?.removing ? 4000 : false),
    });

/** The trash and the files both changed. */
export const refresh = (uuid: string) =>
    Promise.all([queryClient.invalidateQueries({ queryKey: ['trash', uuid] }), invalidateServerData(uuid, ['files', 'resources'])]);

/** The answer inside a refusal, when names are taken. */
export function conflictsOf(error: unknown): Back | null {
    const response = (error as { response?: { status?: number; data?: unknown } } | null)?.response;
    const data = response?.data as Partial<Back> | undefined;
    return response?.status === 409 && Array.isArray(data?.conflicts) && data.conflicts.length > 0 ? (data as Back) : null;
}

/** Laravel puts a plain refusal in `message`, the panel in `errors`; both are for people. */
export function why(error: unknown): string {
    const message = (error as { response?: { data?: { message?: unknown } } } | null)?.response?.data?.message;
    return typeof message === 'string' && message ? message : httpErrorToHuman(error);
}

export const parts = <T>(all: T[], size: number): T[][] => Array.from({ length: Math.ceil(all.length / size) }, (_, n) => all.slice(n * size, (n + 1) * size));
