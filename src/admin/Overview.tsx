import { Button, Card, Checkbox, Dialog, Empty, EmptyDescription, EmptyHeader, EmptyTitle, Input, PanelLink, Spinner, toast, useDebouncedCallback } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Name, Problem, Status, type Tone } from '../parts';
import { useWords } from '../words';
import { again, type AnyDomain, refresh, removeAny, useDomains } from './api';

const tones: Record<AnyDomain['state'], Tone> = { on: 'good', starting: 'wait', waiting: 'wait', problem: 'bad', paused: 'none', suspended: 'none', going: 'none' };

/** Every domain on every node. */
export default function Overview() {
    const { t, problem, ago, day } = useWords();
    const [search, setSearch] = useState('');
    const [troubled, setTroubled] = useState(false);
    const [page, setPage] = useState(1);
    const [removing, setRemoving] = useState<AnyDomain | null>(null);
    const [trying, setTrying] = useState<number | null>(null);
    const { data, error, isFetching, isPlaceholderData, refetch } = useDomains(search, troubled, page);
    const look = useDebouncedCallback((text: string) => {
        setSearch(text.trim());
        setPage(1);
    }, 250);

    const tryAgain = async (domain: AnyDomain) => {
        setTrying(domain.id);
        try {
            await again(domain.id);
            toast.success(t('looking'));
        } catch (error) {
            toast.error(problem(error));
        } finally {
            setTrying(null);
            void refresh();
        }
    };

    return (
        <Card title={t('admin.all')} className='webdom-all'>
            <div className='webdom:grid webdom:gap-4'>
                <div className='webdom:flex webdom:flex-wrap webdom:items-center webdom:gap-3'>
                    <div className='webdom:min-w-0 webdom:flex-1 webdom:basis-64'>
                        <Input type='search' aria-label={t('admin.search')} placeholder={t('admin.search')} onChange={(event) => look(event.target.value)} />
                    </div>
                    <label className='webdom:flex webdom:min-h-10 webdom:cursor-pointer webdom:items-center webdom:gap-2 webdom:text-sm'>
                        <Checkbox
                            checked={troubled}
                            onChange={(on) => {
                                setTroubled(on);
                                setPage(1);
                            }}
                        />
                        {t('admin.troubled')}
                    </label>
                </div>
                {!data && !error ? (
                    <Spinner centered />
                ) : !data ? (
                    <Problem text={problem(error)} busy={isFetching} onAgain={() => void refetch()} />
                ) : data.domains.length === 0 ? (
                    <Empty size='compact'>
                        <EmptyHeader>
                            <EmptyTitle>{search || troubled ? t('admin.nothing_found') : t('admin.none')}</EmptyTitle>
                            <EmptyDescription>{search || troubled ? t('admin.nothing_found_text') : t('admin.none_text')}</EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <>
                        <ul className='webdom-list' data-old={isPlaceholderData || undefined}>
                            {data.domains.map((domain) => (
                                <li key={domain.id} className='webdom-item webdom-any'>
                                    <div className='webdom:grid webdom:min-w-0 webdom:flex-1 webdom:basis-72 webdom:gap-1'>
                                        <p className='webdom:font-semibold webdom:wrap-anywhere'>
                                            <bdi>
                                                <Name>{domain.shown}</Name>
                                            </bdi>
                                            {domain.shown !== domain.name && <bdi className='webdom:ms-3 webdom:text-sm webdom:font-normal webdom:text-muted-foreground'>{domain.name}</bdi>}
                                        </p>
                                        <p className='webdom:flex webdom:flex-wrap webdom:gap-x-3 webdom:text-sm webdom:text-muted-foreground'>
                                            {domain.server_id ? (
                                                <PanelLink className='webdom-quiet-link webdom:break-all' destination={{ to: '/panel/servers/$id', params: { id: String(domain.server_id) } }}>
                                                    <bdi>{domain.server}</bdi>
                                                </PanelLink>
                                            ) : (
                                                <span>{t('admin.server_gone', { server: domain.server })}</span>
                                            )}
                                            {domain.node && <bdi>{domain.node}</bdi>}
                                            {domain.address && <bdi className='webdom:break-all webdom:tabular-nums'>{domain.address}</bdi>}
                                            <span>{domain.maker ? t('admin.made_by', { user: domain.maker, when: ago(domain.made) }) : ago(domain.made)}</span>
                                        </p>
                                        <Status tone={tones[domain.state]}>
                                            {domain.problem ? t(`problem.${domain.problem}`) : t(`state.${domain.state}`)} {domain.said}
                                        </Status>
                                        {domain.state === 'on' && domain.hosts[0]?.until && (
                                            <p className='webdom:text-sm webdom:text-muted-foreground'>
                                                {t('until')} <bdi className='webdom:tabular-nums'>{day(domain.hosts[0].until)}</bdi>
                                            </p>
                                        )}
                                    </div>
                                    <div className='webdom:flex webdom:flex-wrap webdom:gap-2'>
                                        {['problem', 'waiting', 'going'].includes(domain.state) && (
                                            <Button isSecondary isLoading={trying === domain.id || domain.looking} onClick={() => void tryAgain(domain)}>
                                                {t('again')}
                                            </Button>
                                        )}
                                        <Button isSecondary aria-label={t('remove_one', { name: domain.shown })} onClick={() => setRemoving(domain)}>
                                            {t('remove')}
                                        </Button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                        {data.pages > 1 && (
                            <div className='webdom:flex webdom:flex-wrap webdom:items-center webdom:justify-end webdom:gap-3 webdom:text-sm webdom:text-muted-foreground'>
                                <Button isSecondary disabled={page <= 1} onClick={() => setPage(page - 1)}>
                                    {t('admin.previous')}
                                </Button>
                                <span className='webdom:tabular-nums'>{t('admin.page', { page: data.page, pages: data.pages })}</span>
                                <Button isSecondary disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                                    {t('admin.next')}
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </div>
            {removing && <Remove domain={removing} onClose={() => setRemoving(null)} />}
        </Card>
    );
}

function Remove({ domain, onClose }: { domain: AnyDomain; onClose: () => void }) {
    const { t, problem, dir } = useWords();
    const [force, setForce] = useState(false);
    const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true);
        try {
            await removeAny(domain.id, force);
            toast.success(t('removed', { name: domain.shown }));
            onClose();
        } catch (error) {
            toast.error(problem(error));
        } finally {
            setBusy(false);
            void refresh();
        }
    };
    return (
        <Dialog.Confirm open onClose={onClose} title={t('remove_ask', { name: domain.shown })} confirm={t('remove')} pending={busy} onConfirmed={() => void go()}>
            <div dir={dir} className='webdom-dialog webdom:grid webdom:gap-4'>
                <p>{t(domain.via === 'tunnel' ? 'remove_tunnel' : 'remove_text')}</p>
                {(domain.problem === 'node' || domain.state === 'going') && (
                    <label className='webdom:flex webdom:cursor-pointer webdom:items-start webdom:gap-3'>
                        <Checkbox className='webdom:mt-0.5' checked={force} onChange={setForce} />
                        <span>
                            <span className='webdom:block webdom:font-medium'>{t('admin.force')}</span>
                            <span className='webdom:text-sm webdom:text-muted-foreground'>{t('admin.force_help')}</span>
                        </span>
                    </label>
                )}
            </div>
        </Dialog.Confirm>
    );
}
