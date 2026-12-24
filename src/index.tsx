import './styles.css';
import { useOpen } from './plans';
import { definePterodactylExtension } from '@pterodactyl/sdk';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('proxy', server) });
        screens.register('admin', () => import('./admin/Page'));
    },
});
