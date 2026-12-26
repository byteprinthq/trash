import {
    Alert,
    bytesToString,
    Button,
    ButtonStyle,
    Card,
    Checkbox,
    Dialog,
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
    EmptyContent,
    http,
    Input,
    PageHeading,
    PanelLink,
    Select,
    ServerContentBlock,
    Spinner,
    toast,
    useCurrentServerRequired,
    useDebouncedCallback,
    useServerPermission,
} from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { File, Folder, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { address, parts, refresh, useList, why, type List, type Sort, type Thing } from './api';
import { EmptyButton, useDisk } from './Files';
import { Names, useBack, useLast } from './useBack';
import { exactly, when } from './when';
import { apart } from './texts';
import { useWords } from './words';

/** What is chosen, on this page and on others, and whether the reader deleted it: one's own things come back with fewer rights. */
type Picked = ReadonlyMap<number, boolean>;

export default function Page() {
    const { uuid, identifier, limits } = useCurrentServerRequired().attributes;
    const { t, silent, dir } = useWords();
    const [search, setSearch] = useState('');
    const [sort, setSort] = useState<Sort>('newest');
    const [page, setPage] = useState(1);
    const [picked, setPicked] = useState<Picked>(new Map());
    const [asking, setAsking] = useState<{ ids: number[]; names: string[] } | null>(null);
    const asked = useLast(asking);
    const [shown, setShown] = useState<Thing | null>(null);
    const [removing, setRemoving] = useState(false);
    const { data, error, isPending, isPlaceholderData, refetch } = useList(uuid, search, sort, page);
    const { bring, busy, dialog } = useBack(uuid);
    const purges = useServerPermission('ext.trash.purge');
    const deletes = useServerPermission('file.delete');
    const creates = useServerPermission('file.create');
    const updates = useServerPermission('file.update');
    const restores = useServerPermission('ext.trash.restore');
    const canRemove = purges && deletes;
    const canBring = restores && creates && updates;
    const picks = (thing: Thing) => canBring || canRemove || (deletes && thing.mine);
    const canBringPicked = canBring || (deletes && [...picked.values()].every(Boolean));

    const look = useDebouncedCallback((text: string) => {
        setSearch(text.trim());
        setPage(1);
        setPicked(new Map());
    }, 250);
    const pick = (things: Thing[], on: boolean) =>
        setPicked((before) => {
            const next = new Map(before);
            things.forEach(({ id, mine }) => (on ? next.set(id, mine) : next.delete(id)));
            return next;
        });
    const drop = (ids: number[]) => setPicked((before) => new Map([...before].filter(([id]) => !ids.includes(id))));
    const bringBack = async (ids: number[]) => {
        if (await bring({ ids })) drop(ids);
    };
    const remove = async () => {
        if (!asking) return;
        setRemoving(true);
        let gone = 0;
        let later = 0;
        try {
            for (const ids of parts(asking.ids, 200)) {
                const { data } = await http.post<{ gone: number; later: number }>(`${address(uuid)}/remove`, { ids }, { timeout: 120_000 });
                gone += data.gone;
                later += data.later;
            }
            drop(asking.ids);
            setAsking(null);
            toast.success(t('removed', { count: gone }), { description: later ? t('removed_later') : undefined });
        } catch (error) {
            toast.error(why(error));
        } finally {
            setRemoving(false);
            void refresh(uuid);
        }
    };
    const pickFound = async () => {
        try {
            const load = async (mine?: 1) => (await http.get<{ ids: number[] }>(`${address(uuid)}/ids`, { params: { search: search || undefined, mine } })).data.ids;
            const own = new Set(canBring ? [] : await load(1));
            setPicked(new Map((canBring || canRemove ? await load() : [...own]).map((id) => [id, own.has(id)])));
        } catch (error) {
            toast.error(why(error));
        }
    };

    const about = !data ? undefined : !data.on ? t('off') : data.days ? t('about', { count: data.days }) : t('about_forever');
    const here = data?.items ?? [];
    const free = here.filter(picks);
    const all = free.length > 0 && free.every((one) => picked.has(one.id));
    const found = !data ? 0 : canBring || canRemove ? data.found : data.found_mine;

    if (silent) return <ServerContentBlock title=''><Spinner size='large' centered /></ServerContentBlock>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='trash-root'>
                <PageHeading title={t('title')} description={about} actions={canRemove && data && data.count > 0 ? <EmptyButton uuid={uuid} count={data.count} size={data.size} disabled={!data.answers} /> : undefined} />
                {isPending ? (
                    <div className='trash-loading trash:flex trash:justify-center trash:py-16'>
                        <Spinner />
                    </div>
                ) : !data ? (
                    <Card className='trash-problem'>
                        <div className='trash:flex trash:flex-wrap trash:items-center trash:justify-between trash:gap-4'>
                            <p>{why(error)}</p>
                            <Button onClick={() => void refetch()}>{t('again')}</Button>
                        </div>
                    </Card>
                ) : (
                    <div className='trash-page trash:flex trash:flex-col trash:gap-4'>
                        {!data.answers && (
                            <Alert type='warning' className='trash-offline'>
                                {t('offline')}
                            </Alert>
                        )}
                        {data.count > 0 && <Use uuid={uuid} limit={limits.disk} list={data} />}
                        {data.removing > 0 && <p className='trash-removing trash:text-sm trash:text-muted-foreground'>{t('removing', { count: data.removing })}</p>}
                        {data.count === 0 ? (
                            <Empty className='trash-nothing'>
                                <EmptyHeader>
                                    <EmptyTitle>{t('empty_title')}</EmptyTitle>
                                    <EmptyDescription>{data.on ? t('empty_text') : t('off')}</EmptyDescription>
                                </EmptyHeader>
                                <EmptyContent>
                                    <ButtonStyle as={PanelLink} destination={{ to: '/server/$id/files', params: { id: identifier } }} isSecondary>
                                        {t('files')}
                                    </ButtonStyle>
                                </EmptyContent>
                            </Empty>
                        ) : (
                            <>
                                <div className='trash-tools trash:flex trash:flex-col trash:gap-3 trash:sm:flex-row'>
                                    <Input className='trash-search trash:sm:flex-1' type='search' placeholder={t('search')} aria-label={t('search')} onChange={(event) => look(event.currentTarget.value)} />
                                    <div className='trash-sort trash:sm:w-52' aria-label={t('sort')} role='group'>
                                        <Select
                                            value={sort}
                                            onChange={(value) => {
                                                setSort(value as Sort);
                                                setPage(1);
                                            }}
                                            options={[
                                                { value: 'newest', label: t('newest') },
                                                { value: 'oldest', label: t('oldest') },
                                                { value: 'name', label: t('by_name') },
                                                { value: 'size', label: t('by_size') },
                                            ]}
                                        />
                                    </div>
                                </div>
                                {here.length === 0 ? (
                                    <Empty className='trash-none'>
                                        <EmptyHeader>
                                            <EmptyTitle>{t('none_title')}</EmptyTitle>
                                            <EmptyDescription>{t('none_text')}</EmptyDescription>
                                        </EmptyHeader>
                                    </Empty>
                                ) : (
                                    <div className='trash-list trash:overflow-hidden trash:rounded-lg trash:border trash:border-border trash:bg-card' aria-busy={isPlaceholderData}>
                                        {free.length > 0 && (
                                            <div className='trash-all trash:flex trash:min-h-12 trash:flex-wrap trash:items-center trash:gap-x-3 trash:border-b trash:border-border trash:px-4 trash:text-sm trash:text-muted-foreground'>
                                                <Checkbox aria-label={t('select_all')} checked={all} indeterminate={!all && here.some((one) => picked.has(one.id))} onChange={(on) => pick(free, on)} />
                                                <span>{t('select_all')}</span>
                                                {all && found > picked.size && (
                                                    <Button.Text size='small' className='trash-pick-found' onClick={() => void pickFound()}>
                                                        {t('select_found', { count: found })}
                                                    </Button.Text>
                                                )}
                                            </div>
                                        )}
                                        <ul>
                                            {here.map((thing) => (
                                                <Row
                                                    key={thing.id}
                                                    thing={thing}
                                                    picked={picked.has(thing.id)}
                                                    onPick={picks(thing) ? (on) => pick([thing], on) : undefined}
                                                    onBack={canBring || (thing.mine && deletes) ? () => void bringBack([thing.id]) : undefined}
                                                    onRemove={canRemove ? () => setAsking({ ids: [thing.id], names: [thing.name] }) : undefined}
                                                    onLook={thing.directory ? undefined : () => setShown(thing)}
                                                    disabled={busy || !data.answers}
                                                />
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                {data.pages > 1 && (
                                    <nav className='trash-pages trash:flex trash:items-center trash:justify-center trash:gap-4 trash:text-sm trash:tabular-nums'>
                                        <Button isSecondary color='grey' disabled={data.page <= 1} onClick={() => setPage(data.page - 1)}>
                                            {t('previous')}
                                        </Button>
                                        <span>{t('pages', { page: data.page, pages: data.pages })}</span>
                                        <Button isSecondary color='grey' disabled={data.page >= data.pages} onClick={() => setPage(data.page + 1)}>
                                            {t('next')}
                                        </Button>
                                    </nav>
                                )}
                            </>
                        )}
                        {picked.size > 0 && (
                            <div className='trash-chosen trash-rise trash:sticky trash:bottom-4 trash:z-20 trash:flex trash:flex-wrap trash:items-center trash:gap-2 trash:rounded-lg trash:border trash:border-border trash:bg-popover trash:p-3 trash:shadow-lg'>
                                <span className='trash:me-auto trash:ps-1 trash:text-sm trash:tabular-nums' aria-live='polite'>
                                    {t('selected', { count: picked.size })}
                                </span>
                                <Button.Text className='trash-clear trash:whitespace-nowrap' onClick={() => setPicked(new Map())}>
                                    {t('clear')}
                                </Button.Text>
                                {canBringPicked && (
                                    <Button className='trash-bring trash:max-sm:flex-1 trash:whitespace-nowrap' isLoading={busy} disabled={!data.answers} onClick={() => void bringBack([...picked.keys()])}>
                                        {t('restore')}
                                    </Button>
                                )}
                                {canRemove && (
                                    <Button.Danger isSecondary className='trash-drop trash:max-sm:flex-1 trash:whitespace-nowrap' disabled={busy || !data.answers} onClick={() => setAsking({ ids: [...picked.keys()], names: here.filter((one) => picked.has(one.id)).map((one) => one.name) })}>
                                        {t('remove')}
                                    </Button.Danger>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </div>
            <Dialog.Confirm open={asking !== null} onClose={() => setAsking(null)} title={t('ask_remove')} confirm={t('remove')} pending={removing} onConfirmed={() => void remove()}>
                <div dir={dir} className='trash-dialog trash:flex trash:flex-col trash:gap-3'>
                    {asked && asked.names.length === asked.ids.length ? <Names names={asked.names} /> : <p>{t('selected', { count: asked?.ids.length ?? 0 })}</p>}
                    <p>{t('ask_remove_text')}</p>
                </div>
            </Dialog.Confirm>
            {shown && <Look uuid={uuid} thing={shown} onClose={() => setShown(null)} />}
            {dialog}
        </ServerContentBlock>
    );
}

/** What the trash takes of the disk. */
function Use({ uuid, limit, list }: { uuid: string; limit: number; list: List }) {
    const { t } = useWords();
    const { used, all, full } = useDisk(uuid, limit);
    const trash = used === null ? list.size : Math.min(list.size, used);
    const other = Math.max(0, (used ?? 0) - trash);
    const share = (bytes: number) => `${all > 0 ? Math.min(100, (bytes / all) * 100) : 0}%`;
    const legend: [string, string, number][] = [
        ['trash-dot-own', t('use_trash'), list.size],
        ...(used !== null ? ([['trash-dot-other', t('use_other'), other]] as [string, string, number][]) : []),
        ...(used !== null && all > 0 ? ([['trash-dot-free', t('use_free'), Math.max(0, all - used)]] as [string, string, number][]) : []),
    ];
    return (
        <Card className='trash-use'>
            <div className='trash:flex trash:flex-col trash:gap-3 trash:text-sm'>
                {full && list.size > 0 && (
                    <p className='trash-use-full'>
                        <strong>{t('full')}</strong> {t('full_text', { size: apart(bytesToString(list.size)) })}
                    </p>
                )}
                {all > 0 && used !== null && (
                    <div className='trash-bar' role='img' aria-label={`${t('use_label')}: ${legend.map(([, name, bytes]) => `${name} ${bytesToString(bytes)}`).join(', ')}`}>
                        <span className='trash-bar-own' style={{ width: share(trash) }} />
                        <span className='trash-bar-other' style={{ width: share(other) }} />
                    </div>
                )}
                <dl className='trash-legend trash:flex trash:flex-wrap trash:gap-x-6 trash:gap-y-1'>
                    {legend.map(([dot, name, bytes]) => (
                        <div key={dot} className='trash:flex trash:items-center trash:gap-2'>
                            <span className={`trash-dot ${dot}`} aria-hidden />
                            <dt className='trash:text-muted-foreground'>{name}</dt>
                            <dd className='trash:tabular-nums' dir='auto'>
                                {bytesToString(bytes)}
                            </dd>
                        </div>
                    ))}
                </dl>
                <p className='trash-note trash:text-muted-foreground'>
                    {t('use_note')} {list.room !== null && t('room', { size: apart(bytesToString(list.room)) })} {list.most > 0 && t('most', { count: list.most })} {list.on && list.largest > 0 && t('largest', { size: apart(bytesToString(list.largest)) })}
                </p>
            </div>
        </Card>
    );
}

interface RowProps {
    thing: Thing;
    picked: boolean;
    disabled: boolean;
    onPick?: (on: boolean) => void;
    onBack?: () => void;
    onRemove?: () => void;
    onLook?: () => void;
}

function Row({ thing, picked, disabled, onPick, onBack, onRemove, onLook }: RowProps) {
    const { t, locale } = useWords();
    const Kind = thing.directory ? Folder : File;
    const size = thing.size === null ? t('counting') : thing.more ? t('at_least', { size: apart(bytesToString(thing.size)) }) : bytesToString(thing.size);
    const deleted = when(thing.at, locale);
    const goes = thing.until && (new Date(thing.until).getTime() < Date.now() + 60_000 ? t('goes_soon') : t('goes', { when: when(thing.until, locale) }));
    const name = <bdi className='trash:truncate'>{thing.name}</bdi>;
    return (
        <li className='trash-row trash:flex trash:flex-wrap trash:sm:flex-nowrap trash:items-center trash:gap-3 trash:border-b trash:border-border trash:px-4 trash:py-3 trash:last:border-b-0' data-picked={picked || undefined}>
            {onPick && <Checkbox aria-label={t('select', { name: thing.name })} checked={picked} onChange={onPick} />}
            <Kind className='trash-kind trash:size-5 trash:shrink-0 trash:text-muted-foreground' aria-label={thing.directory ? t('folder') : t('file')} />
            <div className='trash:min-w-0 trash:flex-1'>
                <div className='trash:flex trash:items-baseline trash:gap-3'>
                    {onLook ? (
                        <button type='button' className='trash-name trash:flex trash:min-w-0 trash:cursor-pointer trash:text-start trash:font-medium trash:hover:underline' aria-label={t('look', { name: thing.name })} onClick={onLook}>
                            {name}
                        </button>
                    ) : (
                        <span className='trash-name trash:flex trash:min-w-0 trash:font-medium'>{name}</span>
                    )}
                    <span className='trash-size trash:shrink-0 trash:text-sm trash:tabular-nums trash:text-muted-foreground'>
                        <bdi>{size}</bdi>
                    </span>
                </div>
                <div className='trash:flex trash:flex-col trash:text-sm trash:text-muted-foreground trash:lg:flex-row trash:lg:gap-x-4'>
                    <span className='trash-from trash:truncate' title={thing.folder}>
                        {thing.folder === '/' ? t('from_top') : t('from', { folder: apart(thing.folder) })}
                    </span>
                    <time className='trash-when trash:shrink-0' dateTime={thing.at} title={exactly(thing.at, locale)}>
                        {thing.by ? t('deleted_by', { when: deleted, name: `\u2068${thing.by}\u2069` }) : t('deleted', { when: deleted })}
                    </time>
                    {goes && (
                        <span className='trash-goes trash:shrink-0' title={exactly(thing.until!, locale)}>
                            {goes}
                        </span>
                    )}
                </div>
            </div>
            <div className='trash-actions trash:flex trash:shrink-0 trash:items-center trash:justify-end trash:gap-1 trash:max-sm:basis-full'>
                {onBack && (
                    <Button isSecondary className='trash-back trash:min-h-10' disabled={disabled} aria-label={t('restore_name', { name: thing.name })} title={t('restore')} onClick={onBack}>
                        {t('restore')}
                    </Button>
                )}
                {onRemove && (
                    <button type='button' className='trash-remove trash-plain' disabled={disabled} aria-label={t('remove_name', { name: thing.name })} title={t('remove')} onClick={onRemove}>
                        <Trash2 className='trash:size-4' aria-hidden />
                    </button>
                )}
            </div>
        </li>
    );
}

/** A small text file, without bringing it back first. */
function Look({ uuid, thing, onClose }: { uuid: string; thing: Thing; onClose: () => void }) {
    const { t, dir } = useWords();
    const { data, error } = useQuery({
        queryKey: ['trash', uuid, 'text', thing.id],
        queryFn: async () => (await http.get<{ text: string }>(`${address(uuid)}/${thing.id}/text`)).data.text,
        retry: false,
        staleTime: 60_000,
    });
    return (
        <Dialog open onClose={onClose} title={<bdi className='trash:break-all'>{thing.name}</bdi>}>
            <div dir={dir} className='trash-dialog trash-look'>
                {error ? <p>{why(error)}</p> : data === undefined ? <Spinner /> : data === '' ? <p>{t('nothing_in')}</p> : <pre dir='ltr' tabIndex={0}>{data}</pre>}
            </div>
            <Dialog.Footer>
                <Button.Text onClick={onClose}>{t('close')}</Button.Text>
            </Dialog.Footer>
        </Dialog>
    );
}
