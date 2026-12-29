import './styles.css';
import { useOpen } from './plans';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', named(() => import('./Page')), { visible: ({ server }) => useOpen('proxy', server) });
        screens.register('admin', named(() => import('./admin/Page')));
    },
});
