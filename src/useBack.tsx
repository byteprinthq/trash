import { Button, Dialog, http, toast, useServerPermission } from '@pterodactyl/sdk';
import { useRef, useState } from 'react';
import { address, conflictsOf, parts, refresh, why, type Back, type Exists } from './api';
import { useWords } from './words';

type What = { ids: number[] } | { batches: string[] };

/** The last thing that was there, so a dialog keeps its words while it fades out. */
export function useLast<T>(value: T | null): T | null {
    const [last, setLast] = useState(value);
    if (value !== null && value !== last) setLast(value);
    return value ?? last;
}

/** Bringing things back, from the page and from "Undo" alike: asks when a name is taken, says what came back and what did not. */
export function useBack(uuid: string) {
    const { t, dir } = useWords();
    const deletes = useServerPermission('file.delete');
    const [busy, setBusy] = useState(false);
    const [taken, setTaken] = useState<string[] | null>(null);
    const names = useLast(taken);
    const answer = useRef<(choice: Exists | null) => void>(undefined);

    const ask = (names: string[]) =>
        new Promise<Exists | null>((resolve) => {
            answer.current = resolve;
            setTaken(names);
        });
    const choose = (choice: Exists | null) => {
        setTaken(null);
        answer.current?.(choice);
    };

    const bring = async (what: What): Promise<boolean> => {
        const back: string[] = [];
        const failed: Back['failed'] = [];
        let exists: Exists = 'ask';
        setBusy(true);
        try {
            for (const part of 'ids' in what ? parts(what.ids, 200).map((ids) => ({ ids })) : [what]) {
                for (;;) {
                    try {
                        const { data } = await http.post<Back>(`${address(uuid)}/restore`, { ...part, exists }, { timeout: 120_000 });
                        back.push(...data.back);
                        failed.push(...data.failed);
                        break;
                    } catch (error) {
                        const conflict = conflictsOf(error);
                        if (!conflict) throw error;
                        const choice = await ask(conflict.conflicts.map((one) => one.path));
                        if (!choice) return false;
                        exists = choice;
                    }
                }
            }
            return true;
        } catch (error) {
            toast.error(why(error));
            return false;
        } finally {
            setBusy(false);
            if (back.length) toast.success(back.length === 1 ? t('back_to', { path: back[0] }) : t('back_done', { count: back.length }));
            if (failed.length) {
                const names = failed.slice(0, 3).map((one) => one.name);
                toast.error(t('failed', { names: names.join(', ') + (failed.length > 3 ? ' …' : '') }), { description: t(`why_${failed[0].why}`) });
            }
            void refresh(uuid);
        }
    };

    const dialog = (
        <Dialog open={taken !== null} onClose={() => choose(null)} title={t('conflict')}>
            <div dir={dir} className='trash-dialog trash-conflict trash:flex trash:flex-col trash:gap-4 trash:text-sm'>
                <Names names={names ?? []} />
                <p>{deletes ? t('conflict_text') : t('conflict_both')}</p>
            </div>
            <Dialog.Footer>
                <Button.Text onClick={() => choose(null)}>{t('cancel')}</Button.Text>
                {deletes && (
                    <Button isSecondary onClick={() => choose('replace')}>
                        {t('replace')}
                    </Button>
                )}
                <Button onClick={() => choose('both')}>{t('both')}</Button>
            </Dialog.Footer>
        </Dialog>
    );

    return { bring, busy, dialog };
}

/** The first names of a list, and how many more there are. */
export function Names({ names }: { names: string[] }) {
    const { t } = useWords();
    return (
        <ul className='trash-names trash:flex trash:flex-col trash:gap-1 trash:text-foreground'>
            {names.slice(0, 8).map((name) => (
                <li key={name} dir='ltr' className='trash:truncate trash:text-start trash:rtl:text-end' title={name}>
                    {name}
                </li>
            ))}
            {names.length > 8 && <li className='trash:text-muted-foreground'>{t('others', { count: names.length - 8 })}</li>}
        </ul>
    );
}
