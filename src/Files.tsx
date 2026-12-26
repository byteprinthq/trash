import {
    Alert,
    bytesToString,
    Button,
    ButtonStyle,
    Dialog,
    DropdownMenuItem,
    http,
    PanelLink,
    toast,
    useCurrentServerRequired,
    useServerPermission,
    useServerResources,
    type FileManagerSlotData,
    type FileRowSlotData,
} from '@pterodactyl/sdk';
import type { ViewProps } from '@pterodactyl/sdk/theme';
import { Eraser, Trash2 } from 'lucide-react';
import { useEffect, useEffectEvent, useState, useSyncExternalStore } from 'react';
import { address, refresh, useSum, why } from './api';
import { Names, useBack, useLast } from './useBack';
import { useWords } from './words';
import { apart } from './texts';

/** What is about to be deleted past the trash. The menu that asks for it closes at once, so the question is kept out here. */
interface Wanted {
    root: string;
    files: string[];
}
let wanted: Wanted | null = null;
const listeners = new Set<() => void>();
const want = (next: Wanted | null) => {
    wanted = next;
    listeners.forEach((listener) => listener());
};
const useWanted = () =>
    useSyncExternalStore(
        (listener) => {
            listeners.add(listener);
            return () => void listeners.delete(listener);
        },
        () => wanted
    );

/** Whether the disk of this server is nearly full. 0 means no limit. */
export function useDisk(uuid: string, limit: number) {
    const { data: used } = useServerResources(uuid, (data) => data.attributes.resources.disk_bytes);
    const all = limit * 1024 * 1024;
    return { used: used ?? null, all, full: all > 0 && used !== undefined && used >= all * 0.9 };
}

/** The way into the trash, in the toolbar of the file manager. */
export function Toolbar() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, silent } = useWords();
    const sees = useServerPermission('ext.trash.view');
    const { data } = useSum(uuid, sees);

    if (silent || !sees || !data || (!data.on && !data.count)) return null;
    return (
        <div className='trash-entry trash:mb-4'>
            <ButtonStyle as={PanelLink} destination={{ extension: 'trash', screen: 'main', params: { id: identifier } }} color='grey' isSecondary className='trash-open trash:normal-case trash:tracking-normal trash:inline-flex trash:items-center trash:justify-center trash:gap-2 trash:max-md:w-full'>
                <Trash2 className='trash:size-4' aria-hidden />
                {t('title')}
                {data.count > 0 && (
                    <span key={data.count} className='trash-count trash-pop trash:tabular-nums trash:text-muted-foreground'>
                        {data.count}
                    </span>
                )}
            </ButtonStyle>
        </div>
    );
}

/** Nothing of the panel's toolbar changes. The layer only lets our entry stand in the same line when there is room for it. */
export const Line = ({ Default }: ViewProps<'server.files.manager.toolbar'>) => (
    <div className='trash-line'>
        <Default />
    </div>
);

/** Above the file manager: "Undo" after a delete, a word when the disk is nearly full, and the question before deleting past the trash. */
export function Above() {
    const { uuid, limits } = useCurrentServerRequired().attributes;
    const { t, dir } = useWords();
    const sees = useServerPermission('ext.trash.view');
    const purges = useServerPermission('ext.trash.purge');
    const { data: sum } = useSum(uuid, sees);
    const disk = useDisk(uuid, limits.disk);
    const { bring, dialog } = useBack(uuid);
    const target = useWanted();
    const last = useLast(target);
    const [busy, setBusy] = useState(false);

    // A theme that warns "nobody can bring this back" can see here that it would not be true.
    const keeps = !!sum?.on && !sum.largest;
    useEffect(() => {
        if (!keeps) return;
        document.documentElement.dataset.trash = 'on';
        return () => void delete document.documentElement.dataset.trash;
    }, [keeps]);

    const kept = useEffectEvent((batches: string[], names: string[], count: number, gone: number) => {
        const before = new Set(toast.getToasts().map((one) => one.id));
        const id = toast.success(count === 1 && names.length === 1 ? t('kept_name', { name: names[0] }) : t('kept', { count }), {
            description: gone > 0 ? t('kept_gone', { count: gone }) : undefined,
            duration: 10_000,
            action: batches.length
                ? {
                      label: t('undo'),
                      onClick: () => {
                          toast.dismiss(id);
                          void bring({ batches });
                      },
                  }
                : undefined,
        });
        // The panel says "File deleted" a moment later. One message is enough, and ours is the true one. It is known by being the next
        // good news, not by its words, which another language or a theme may change.
        let looks = 0;
        const timer = setInterval(() => {
            const next = toast.getToasts().find((one) => 'type' in one && one.type === 'success' && one.id !== id && !before.has(one.id));
            if (next) toast.dismiss(next.id);
            if (next || ++looks > 40) clearInterval(timer);
        }, 50);
        void refresh(uuid);
    });

    useEffect(() => {
        const listener = http.interceptors.response.use((response) => {
            const count = Number(response.headers['x-trash-kept'] ?? 0);
            if (count > 0 && response.config.url?.endsWith('/files/delete')) {
                let names: string[] = [];
                try {
                    const body: unknown = typeof response.config.data === 'string' ? JSON.parse(response.config.data) : response.config.data;
                    names = (body as { files?: string[] }).files ?? [];
                } catch {}
                kept(String(response.headers['x-trash'] ?? '').split(',').filter(Boolean), names, count, Number(response.headers['x-trash-gone'] ?? 0));
            }
            return response;
        });
        return () => http.interceptors.response.eject(listener);
    }, []);
    // A question that was left open does not come up again on another server.
    useEffect(() => () => want(null), [uuid]);

    const now = async () => {
        if (!target) return;
        setBusy(true);
        try {
            await http.post(`${address(uuid)}/now`, target, { timeout: 60_000 });
            toast.success(t('removed', { count: target.files.length }));
            want(null);
        } catch (error) {
            toast.error(why(error));
        } finally {
            setBusy(false);
            void refresh(uuid);
        }
    };

    return (
        <>
            {disk.full && sum && sum.size > 0 && (
                <Alert type='warning' className='trash-full trash:mb-4'>
                    <div dir={dir} className='trash:flex trash:w-full trash:flex-wrap trash:items-center trash:justify-between trash:gap-3'>
                        <p>
                            <strong>{t('full')}</strong> {t('full_text', { size: apart(bytesToString(sum.size)) })}
                        </p>
                        {purges && <EmptyButton uuid={uuid} count={sum.count} size={sum.size} />}
                    </div>
                </Alert>
            )}
            {!!sum?.on && sum.largest > 0 && <p dir={dir} className='trash-largest trash:mb-4 trash:text-sm trash:text-muted-foreground'>{t('largest', { size: apart(bytesToString(sum.largest)) })}</p>}
            <Dialog.Confirm open={target !== null} onClose={() => want(null)} title={t('ask_remove')} confirm={t('remove')} pending={busy} onConfirmed={() => void now()}>
                <div dir={dir} className='trash-dialog trash:flex trash:flex-col trash:gap-3'>
                    <Names names={last?.files ?? []} />
                    <p>{t('ask_now_text')}</p>
                </div>
            </Dialog.Confirm>
            {dialog}
        </>
    );
}

export function EmptyButton({ uuid, count, size, disabled }: { uuid: string; count: number; size: number; disabled?: boolean }) {
    const { t, dir } = useWords();
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const empty = async () => {
        setBusy(true);
        try {
            const { data } = await http.post<{ gone: number; later: number }>(`${address(uuid)}/empty`, {}, { timeout: 120_000 });
            toast.success(t('removed', { count: data.gone }), { description: data.later ? t('removed_later') : undefined });
            setOpen(false);
        } catch (error) {
            toast.error(why(error));
        } finally {
            setBusy(false);
            void refresh(uuid);
        }
    };
    return (
        <>
            <Button.Danger isSecondary className='trash-empty-all' disabled={disabled} onClick={() => setOpen(true)}>
                {t('empty')}
            </Button.Danger>
            <Dialog.Confirm open={open} onClose={() => setOpen(false)} title={t('ask_empty')} confirm={t('empty')} pending={busy} onConfirmed={() => void empty()}>
                <p dir={dir} className='trash-dialog'>{t('ask_empty_text', { count, size: apart(bytesToString(size)) })}</p>
            </Dialog.Confirm>
        </>
    );
}

const usePast = () => {
    const purges = useServerPermission('ext.trash.purge');
    const deletes = useServerPermission('file.delete');
    return purges && deletes;
};

export function RowAction({ data }: { data: FileRowSlotData }) {
    const { t, silent } = useWords();
    if (!usePast() || silent) return null;
    return (
        <DropdownMenuItem danger icon={Eraser} description={t('past')} onClick={() => want({ root: data.directory, files: [data.file.attributes.name] })}>
            {t('remove')}
        </DropdownMenuItem>
    );
}

export function SelectionAction({ data }: { data: FileManagerSlotData }) {
    const { t, silent } = useWords();
    if (!usePast() || silent) return null;
    return (
        <Button.Danger isSecondary className='trash-past' onClick={() => want({ root: data.directory, files: [...data.selectedFiles] })}>
            {t('remove')}
        </Button.Danger>
    );
}
