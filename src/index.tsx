import './styles.css';
import { definePterodactylExtension, useCurrentServerRequired } from '@pterodactyl/sdk';
import type { ComponentType } from 'react';
import { useOpen } from './plans';
import { Above, Line, RowAction, SelectionAction, Toolbar } from './Files';
import { ServerTrash } from './ServerTrash';
import { named } from './named';

/**
 * A part drawn into the panel's own file manager: nothing where Trash is closed for the server. Then deleting is the panel's own
 * again, so no button of ours and no "Undo" may stand there.
 */
const whenOpen = <P extends object>(Part: ComponentType<P>) =>
    function Open(props: P) {
        return useOpen('trash', useCurrentServerRequired()) ? <Part {...props} /> : null;
    };

export default definePterodactylExtension({
    setup({ screens, slots, views, forms }) {
        forms.extend('admin.server', ServerTrash);
        screens.register('main', named(() => import('./Page')), { visible: ({ server }) => useOpen('trash', server) });
        views.override('server.files.manager.toolbar', Line);
        slots.register('server.files.before', whenOpen(Above));
        slots.register('server.files.toolbar', whenOpen(Toolbar));
        slots.register('server.files.rowActions', whenOpen(RowAction));
        slots.register('server.files.selectionActions', whenOpen(SelectionAction));
    },
});
