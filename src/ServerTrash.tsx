import { Switch, type FormExtension } from '@pterodactyl/sdk';
import { useWords } from './words';

/** On the page of a server in the admin area: whether what is deleted there is kept. */
export const ServerTrash: FormExtension<{ off: boolean | null }, 'admin.server'> = ({ field }) => {
    const { t, silent, dir } = useWords();
    const off = field('off');
    if (silent) return null;
    return (
        <div dir={dir}>
            <Switch checked={!off.value} onChange={(on) => off.setValue(!on)} label={t('of_server.keep')} description={off.error ?? t('of_server.keep_help')} controlPosition='end' />
        </div>
    );
};
