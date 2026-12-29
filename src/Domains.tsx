import { Button, Dialog, toast } from '@pterodactyl/sdk';
import { ExternalLink } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { allow, change, check, type Domain, type Host, type Overview, type OwnDomain, refresh, remove, useAnswers } from './api';
import Edit from './Edit';
import { Copyable, Name, Status, type Tone } from './parts';
import { useWords } from './words';

export default function Domains({ uuid, data, onRemoved }: { uuid: string; data: Overview; onRemoved: () => void }) {
    const [opened, setOpened] = useState<{ what: 'edit' | 'remove'; id: number } | null>(null);
    const domain = data.domains.find((one) => one.id === opened?.id);
    return (
        <>
            <ul className='webdom-list'>
                {data.domains.map((one) => (
                    <Item key={one.id} uuid={uuid} domain={one} data={data} onOpen={(what) => setOpened({ what, id: one.id })} />
                ))}
            </ul>
            {domain && opened?.what === 'edit' && <Edit uuid={uuid} domain={domain} data={data} onClose={() => setOpened(null)} />}
            {domain && opened?.what === 'remove' && <Remove uuid={uuid} domain={domain} onClose={() => setOpened(null)} onRemoved={onRemoved} />}
        </>
    );
}

function Item({ uuid, domain, data, onOpen }: { uuid: string; domain: OwnDomain; data: Overview; onOpen: (what: 'edit' | 'remove') => void }) {
    const { t, problem } = useWords();
    // Until the job has done it. An answer from before is not shown as the new one.
    const [busy, setBusy] = useState<'pause' | 'check' | 'sent pause' | 'sent check' | null>(null);
    const isOn = domain.state === 'on' || domain.state === 'starting';
    const isWaiting = domain.state === 'waiting' || domain.problem === 'astray' || domain.problem === 'taken';
    const mayEdit = data.can.update && domain.state !== 'going';

    // While somebody looks at the page, a new record is noticed within seconds.
    const looks = mayEdit && (domain.state === 'waiting' || domain.state === 'starting');
    useEffect(() => {
        if (!looks) return;
        const timer = setInterval(() => document.visibilityState === 'visible' && void check(uuid, domain.id).catch(() => undefined), 20_000);
        return () => clearInterval(timer);
    }, [uuid, domain.id, looks]);

    const run = async (what: 'pause' | 'check', job: () => Promise<OwnDomain>) => {
        setBusy(what);
        try {
            await job();
            setBusy(`sent ${what}`);
        } catch (error) {
            toast.error(problem(error));
            setBusy(null);
        }
    };
    useEffect(() => {
        if (!busy?.startsWith('sent') || domain.looking) return;
        if (busy === 'sent pause') toast.success(domain.state === 'paused' ? t('paused', { name: domain.shown }) : t('resumed', { name: domain.shown }));
        setBusy(null);
    }, [busy, domain.looking, domain.state, domain.shown, t]);
    const isAsked = busy?.endsWith('check') ?? false;

    return (
        <li className='webdom-item webdom-domain'>
            <div className='webdom:grid webdom:min-w-0 webdom:flex-1 webdom:basis-72 webdom:gap-1'>
                <div className='webdom:flex webdom:min-w-0 webdom:items-center webdom:gap-4'>
                    <Copyable className='webdom-address' text={`https://${domain.name}`} shown={domain.shown} />
                    {isOn && (
                        <a className='webdom-link' href={`https://${domain.name}`} target='_blank' rel='noopener noreferrer'>
                            {t('open')}
                            <ExternalLink aria-hidden size={15} className='webdom:ms-1.5' />
                        </a>
                    )}
                </div>
                {domain.shown !== domain.name && <bdi className='webdom:text-sm webdom:wrap-anywhere webdom:text-muted-foreground'>{domain.name}</bdi>}
                <div aria-live='polite'>
                    <State uuid={uuid} domain={domain} isAsked={isAsked} hasPage={data.offers.includes('closed')} />
                </div>
                {domain.address && (
                    <p className='webdom:text-sm webdom:text-muted-foreground'>
                        {t('leads_to')} <bdi className='webdom:wrap-anywhere webdom:tabular-nums'>{domain.address}</bdi>
                        {domain.via === 'tunnel' && <span className='webdom:ms-3'>{t('way.tunnel')}</span>}
                        {domain.password && <span className='webdom:ms-3'>{t('with_password')}</span>}
                    </p>
                )}
            </div>
            {mayEdit && (
                <div className='webdom:flex webdom:flex-wrap webdom:gap-2'>
                    <Button isSecondary aria-label={t('edit_one', { name: domain.shown })} onClick={() => onOpen('edit')}>
                        {t('edit')}
                    </Button>
                    {(isOn || domain.state === 'paused') && (
                        <Button isSecondary isLoading={busy?.endsWith('pause')} onClick={() => void run('pause', () => change(uuid, domain.id, { paused: domain.state !== 'paused' }))}>
                            {domain.state === 'paused' ? t('resume') : t('pause')}
                        </Button>
                    )}
                    <Button isSecondary aria-label={t('remove_one', { name: domain.shown })} onClick={() => onOpen('remove')}>
                        {t('remove')}
                    </Button>
                </div>
            )}
            {domain.looked !== null && (isWaiting || domain.astray !== null || (isOn && domain.hosts.some((host) => !host.on && !host.taken))) && <Records domain={domain} isAsked={isAsked} />}
            {mayEdit && (isWaiting || domain.state === 'starting' || domain.state === 'problem') && (
                <div className='webdom-again webdom:flex webdom:basis-full webdom:flex-wrap webdom:items-center webdom:gap-x-4 webdom:gap-y-2'>
                    <Button isSecondary isLoading={isAsked} onClick={() => void run('check', () => check(uuid, domain.id, true))}>
                        {domain.problem === 'certificate' ? t('again') : t('check')}
                    </Button>
                    {isWaiting && domain.proof === null && <p className='webdom:min-w-0 webdom:flex-1 webdom:basis-56 webdom:text-sm webdom:text-muted-foreground'>{t('by_itself')}</p>}
                </div>
            )}
            {domain.below.length > 0 && <Below uuid={uuid} domain={domain} mayEdit={mayEdit} />}
        </li>
    );
}

/** Names below this domain that somebody else asks for. */
function Below({ uuid, domain, mayEdit }: { uuid: string; domain: OwnDomain; mayEdit: boolean }) {
    const { t, problem } = useWords();
    const [busy, setBusy] = useState<number | null>(null);
    const say = async (id: number, yes: boolean) => {
        setBusy(id);
        try {
            await allow(uuid, domain.id, id, yes);
        } catch (error) {
            toast.error(problem(error));
        } finally {
            setBusy(null);
        }
    };
    return (
        <div className='webdom-below webdom:grid webdom:basis-full webdom:gap-3'>
            <p className='webdom:text-sm webdom:font-medium'>{t('below.title')}</p>
            <ul className='webdom:grid webdom:gap-3'>
                {domain.below.map((one) => (
                    <li key={one.id} className='webdom:flex webdom:flex-wrap webdom:items-center webdom:justify-between webdom:gap-3'>
                        <span className='webdom:min-w-0 webdom:text-sm webdom:wrap-anywhere'>{t('below.for', { name: one.shown, server: one.server })}</span>
                        {mayEdit && (
                            <Button isSecondary isLoading={busy === one.id} aria-label={t(one.allowed ? 'below.stop_one' : 'below.allow_one', { name: one.shown })} onClick={() => void say(one.id, !one.allowed)}>
                                {t(one.allowed ? 'below.stop' : 'below.allow')}
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

const tones = (host: Host): Tone => (host.verdict === 'right' ? 'good' : ['wrong', 'extra', 'no_place'].includes(host.verdict) ? 'bad' : 'wait');

function State({ uuid, domain, isAsked, hasPage }: { uuid: string; domain: Domain; isAsked: boolean; hasPage: boolean }) {
    const { t, day } = useWords();
    const { data: answers } = useAnswers(uuid, domain);
    const first = domain.hosts[0];
    if (domain.state === 'on')
        return (
            <div className='webdom:grid webdom:gap-1'>
                {domain.astray ? <Status tone='bad'>{t('state.astray', { date: day(domain.astray) })}</Status> : answers === 'nothing' ? <Status tone='wait'>{t('state.nothing')}</Status> : <Status tone='good'>{t('state.on')}</Status>}
                {first?.until && (
                    <p className='webdom:text-sm webdom:text-muted-foreground'>
                        {t('until')} <bdi className='webdom:tabular-nums'>{day(first.until)}</bdi>. {t('renewed')}
                    </p>
                )}
                {domain.hosts.slice(1).map((host) => !host.ready && <WwwState key={host.name} host={host} />)}
            </div>
        );
    if (domain.state === 'problem' && !isAsked)
        return (
            <Status tone='bad'>
                {t(`problem.${domain.problem}`)} {domain.said}
            </Status>
        );
    if (isAsked || (domain.state === 'waiting' && domain.looked === null && !domain.problem))
        return (
            <Status tone='wait' pulse>
                {t('looking')}
            </Status>
        );
    if (domain.state === 'paused' && domain.via === 'tunnel') return <Status tone='none'>{t('state.paused_tunnel')}</Status>;
    if (domain.state === 'paused') return <Status tone='none'>{t(hasPage && first?.on ? 'state.paused_page' : 'state.paused_off')}</Status>;
    if (domain.state === 'waiting' && domain.problem) return <Status tone='wait'>{t(`problem.${domain.problem}`)}</Status>;
    // What is missing, in one sentence: the record that leads here, then the proof.
    if (domain.state === 'waiting' && first) return needsText(domain) && ['right', 'cdn'].includes(first.verdict) ? <Status tone='wait'>{t(`txt.${domain.record.verdict}`)}</Status> : <Verdict host={first} />;
    return (
        <Status tone={domain.state === 'starting' ? 'wait' : 'none'} pulse={domain.state === 'starting' || domain.state === 'going'}>
            {t(`state.${domain.state}`)}
        </Status>
    );
}

function WwwState({ host }: { host: Host }) {
    const { t } = useWords();
    return <Status tone='wait'>{host.taken ? t('www_taken', { name: host.shown }) : host.on ? t('www_starting', { name: host.shown }) : t('www_waiting', { name: host.shown })}</Status>;
}

/** Where a name leads now. */
function Verdict({ host }: { host: Host }) {
    const { t } = useWords();
    return (
        <Status tone={tones(host)}>
            <bdi className='webdom:font-medium webdom:wrap-anywhere webdom:text-foreground'>
                <Name>{host.shown}</Name>
            </bdi>{' '}
            {t(`verdict.${host.verdict}`)}{' '}
            {['wrong', 'extra', 'cdn'].includes(host.verdict) && (
                <span>
                    {t('now')} <bdi className='webdom:wrap-anywhere webdom:tabular-nums'>{host.found.join(', ')}</bdi>
                </span>
            )}
        </Status>
    );
}

const needsText = (domain: Domain) => domain.proof === null && (domain.problem === 'taken' || domain.needs !== null || domain.hosts[0]?.verdict === 'cdn');

/** Which record to set, and what is there now. */
function Records({ domain, isAsked }: { domain: Domain; isAsked: boolean }) {
    const { t } = useWords();
    const isCdn = domain.hosts[0]?.verdict === 'cdn';
    const why = domain.problem === 'taken' ? t('record.txt_taken') : isCdn && domain.needs !== 'below' ? t('record.txt_cdn') : t(`needs.${domain.needs}`, { domain: domain.under ?? '' });
    const cell = (label: string, content: ReactNode) => (
        <>
            <span className='webdom-record-label'>{label}</span>
            {content}
        </>
    );
    // The first one is in the state above already.
    const rest = domain.state === 'waiting' && !domain.problem ? domain.hosts.slice(1) : domain.hosts;
    const row = (type: string, short: string, name: string, value: string) => (
        <div key={type + name + value} className='webdom-record'>
            {cell(t('record.type'), <span className='webdom:font-medium'>{type}</span>)}
            {cell(
                t('record.name'),
                <span className='webdom:grid webdom:min-w-0 webdom:justify-items-start'>
                    <Copyable text={short} />
                    <Copyable text={name} />
                </span>,
            )}
            {cell(t('record.value'), <Copyable text={value} />)}
        </div>
    );
    const head = (
        <div aria-hidden className='webdom-record webdom-record-head'>
            <span>{t('record.type')}</span>
            <span>{t('record.name')}</span>
            <span>{t('record.value')}</span>
        </div>
    );
    return (
        <div className='webdom-dns webdom-in webdom:grid webdom:basis-full webdom:gap-3'>
            {domain.wanted.length > 0 && (
                <>
                    <p className='webdom:text-sm'>{t('record.set')}</p>
                    <div className='webdom-records'>
                        {head}
                        {domain.hosts.flatMap((host) => domain.wanted.map((address) => row(address.includes(':') ? 'AAAA' : 'A', host.short, host.name, address)))}
                    </div>
                </>
            )}
            {!isAsked && rest.length > 0 && (
                <div aria-live='polite' className='webdom:grid webdom:gap-1.5'>
                    {rest.map((host) => (
                        <Verdict key={host.name} host={host} />
                    ))}
                </div>
            )}
            {needsText(domain) && (
                <div className='webdom-in webdom:grid webdom:gap-3'>
                    <p className='webdom:text-sm'>{why}</p>
                    <div className='webdom-records'>
                        {head}
                        {row('TXT', domain.record.short, domain.record.name, domain.record.text)}
                    </div>
                    {!isAsked && rest.length === domain.hosts.length && <Status tone={domain.record.verdict === 'right' ? 'good' : 'wait'}>{t(`txt.${domain.record.verdict}`)}</Status>}
                </div>
            )}
            <p className='webdom:text-sm webdom:text-muted-foreground'>{t('record.short')}</p>
        </div>
    );
}

function Remove({ uuid, domain, onClose, onRemoved }: { uuid: string; domain: Domain; onClose: () => void; onRemoved: () => void }) {
    const { t, problem, dir } = useWords();
    const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true);
        try {
            await remove(uuid, domain.id);
            toast.success(t('removed', { name: domain.shown }));
            onRemoved();
            onClose();
        } catch (error) {
            toast.error(problem(error));
        } finally {
            setBusy(false);
            void refresh(uuid);
        }
    };
    return (
        <Dialog.Confirm open onClose={onClose} title={t('remove_ask', { name: domain.shown })} confirm={t('remove')} pending={busy} onConfirmed={() => void go()}>
            <p dir={dir} className='webdom-dialog'>
                {t(domain.via === 'tunnel' ? 'remove_tunnel' : 'remove_text')}
            </p>
        </Dialog.Confirm>
    );
}
