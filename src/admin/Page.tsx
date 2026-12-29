import { Card, PageContentBlock, PageHeading, Spinner } from '@pterodactyl/sdk';
import { Problem, Status } from '../parts';
import { useWords } from '../words';
import { type NodeState, useNodes, useSetup } from './api';
import Overview from './Overview';
import Settings from './Settings';
import Tunnel from './Tunnel';

export default function Page() {
    const { t, problem, ready, dir } = useWords();
    const { data, error, isFetching, refetch } = useSetup();
    // Nothing with words before the words are there.
    if (!ready)
        return (
            <PageContentBlock title=''>
                <Spinner centered />
            </PageContentBlock>
        );
    return (
        <PageContentBlock title={t('title')} className='webdom-page'>
            <div dir={dir}>
                <PageHeading title={t('title')} description={t('admin.about')} />
                {!data && !error ? (
                    <Spinner centered />
                ) : !data ? (
                    <Card>
                        <Problem text={problem(error)} busy={isFetching} onAgain={() => void refetch()} />
                    </Card>
                ) : (
                    <div className='webdom-admin webdom:grid webdom:gap-6'>
                        <Nodes />
                        <Tunnel />
                        <Overview />
                        <Settings key={JSON.stringify(data.rules)} setup={data} />
                    </div>
                )}
            </div>
        </PageContentBlock>
    );
}

/** What the program on every node says. */
function Nodes() {
    const { t, problem } = useWords();
    const { data, error, isFetching, refetch } = useNodes();
    return (
        <Card title={t('admin.nodes')} className='webdom-nodes'>
            {!data && !error ? (
                <Spinner centered />
            ) : !data ? (
                <Problem text={problem(error)} busy={isFetching} onAgain={() => void refetch()} />
            ) : data.length === 0 ? (
                <p>{t('admin.no_nodes')}</p>
            ) : (
                <ul className='webdom-list'>
                    {data.map((node) => (
                        <Node key={node.id} node={node} />
                    ))}
                </ul>
            )}
        </Card>
    );
}

function Node({ node }: { node: NodeState }) {
    const { t } = useWords();
    return (
        <li className='webdom-item webdom-node'>
            <div className='webdom:grid webdom:min-w-0 webdom:flex-1 webdom:basis-72 webdom:gap-1'>
                <p className='webdom:font-semibold webdom:break-words'>
                    <bdi>{node.name}</bdi>
                </p>
                {!node.on ? (
                    <Status tone='none'>{t('admin.node_off')}</Status>
                ) : node.why ? (
                    <Status tone={node.missing ? 'none' : 'bad'}>{node.why}</Status>
                ) : node.addresses.length === 0 ? (
                    <Status tone='bad'>{t('admin.no_address')}</Status>
                ) : (
                    <Status tone='good'>{t('admin.node_works')}</Status>
                )}
                {node.internal && <Status tone='wait'>{t('admin.internal')}</Status>}
            </div>
            <dl className='webdom:grid webdom:content-center webdom:gap-1 webdom:text-sm webdom:text-muted-foreground'>
                {node.addresses.length > 0 && (
                    <div className='webdom:flex webdom:gap-2'>
                        <dt>{t('admin.leads')}</dt>
                        <dd className='webdom:min-w-0 webdom:break-all webdom:text-foreground webdom:tabular-nums'>
                            <bdi>{node.addresses.join(', ')}</bdi>
                        </dd>
                    </div>
                )}
                <div className='webdom:flex webdom:gap-2'>
                    <dt>{t('admin.names')}</dt>
                    <dd className='webdom:text-foreground webdom:tabular-nums'>{node.names}</dd>
                </div>
            </dl>
        </li>
    );
}
