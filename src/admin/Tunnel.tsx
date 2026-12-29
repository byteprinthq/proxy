import { Button, Card, Dialog, Input, Select, Spinner, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Copyable, copy, Field, Problem, Status } from '../parts';
import { refusalOf, useWords } from '../words';
import { type Account, connectCloudflare, disconnectCloudflare, removeTunnel, setUpTunnel, type TunnelCommand, type TunnelNode, useTunnel } from './api';

type Opened = { what: 'connect' } | { what: 'disconnect' } | { what: 'machine' | 'remove'; node: TunnelNode };

/** Cloudflare Tunnel: a web address without an open port. */
export default function Tunnel() {
    const { t, problem } = useWords();
    const { data, error, isFetching, refetch } = useTunnel();
    const [opened, setOpened] = useState<Opened | null>(null);
    const close = () => setOpened(null);
    return (
        <Card title={t('tunnel.title')} className='webdom-tunnel'>
            {!data && !error ? (
                <Spinner centered />
            ) : !data ? (
                <Problem text={problem(error)} busy={isFetching} onAgain={() => void refetch()} />
            ) : data.account === null ? (
                <div className='webdom:flex webdom:flex-wrap webdom:items-center webdom:justify-between webdom:gap-4'>
                    <p className='webdom:min-w-0 webdom:flex-1 webdom:basis-72 webdom:text-sm webdom:text-muted-foreground'>{t('tunnel.about')}</p>
                    <Button onClick={() => setOpened({ what: 'connect' })}>{t('tunnel.connect')}</Button>
                </div>
            ) : (
                <div className='webdom:grid webdom:gap-5'>
                    <div className='webdom:flex webdom:flex-wrap webdom:items-center webdom:justify-between webdom:gap-4'>
                        <div className='webdom:grid webdom:min-w-0 webdom:flex-1 webdom:basis-72 webdom:gap-1'>
                            <Status tone={data.why ? 'bad' : 'good'}>{data.why ?? <bdi>{data.account}</bdi>}</Status>
                            {data.zones.length > 0 && (
                                <p className='webdom:text-sm webdom:wrap-anywhere webdom:text-muted-foreground'>
                                    {t('tunnel.zones')} <bdi>{data.zones.join(', ')}</bdi>
                                </p>
                            )}
                        </div>
                        <div className='webdom:flex webdom:flex-wrap webdom:gap-2'>
                            <Button isSecondary onClick={() => setOpened({ what: 'connect' })}>
                                {t('tunnel.new_key')}
                            </Button>
                            <Button isSecondary onClick={() => setOpened({ what: 'disconnect' })}>
                                {t('tunnel.disconnect')}
                            </Button>
                        </div>
                    </div>
                    <p className='webdom:text-sm webdom:text-muted-foreground'>{t('tunnel.own')}</p>
                    <ul className='webdom-list'>
                        {data.nodes.map((node) => (
                            <li key={node.id} className='webdom-item'>
                                <div className='webdom:grid webdom:min-w-0 webdom:flex-1 webdom:basis-64 webdom:gap-1'>
                                    <p className='webdom:font-semibold webdom:break-words'>
                                        <bdi>{node.name}</bdi>
                                    </p>
                                    <Status tone={!node.made ? 'none' : node.up ? 'good' : 'wait'}>
                                        {!node.made ? t('tunnel.none') : node.up === null ? t('tunnel.unknown') : node.up ? t('tunnel.up', { count: node.names }) : t('tunnel.down')}
                                    </Status>
                                </div>
                                <div className='webdom:flex webdom:flex-wrap webdom:gap-2'>
                                    <Button isSecondary aria-label={t('tunnel.machine_title', { node: node.name })} onClick={() => setOpened({ what: 'machine', node })}>
                                        {node.made ? t('tunnel.again') : t('tunnel.machine')}
                                    </Button>
                                    {node.made && (
                                        <Button isSecondary aria-label={t('tunnel.remove_ask', { node: node.name })} onClick={() => setOpened({ what: 'remove', node })}>
                                            {t('remove')}
                                        </Button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {opened?.what === 'connect' && <Connect onClose={close} />}
            {opened?.what === 'disconnect' && <Take title={t('tunnel.disconnect_ask')} text={t('tunnel.disconnect_text')} confirm={t('tunnel.disconnect')} command={data?.remove} job={disconnectCloudflare} mayForce onClose={close} />}
            {opened?.what === 'machine' && <Machine node={data?.nodes.find((one) => one.id === opened.node.id) ?? opened.node} onClose={close} />}
            {opened?.what === 'remove' && <Take title={t('tunnel.remove_ask', { node: opened.node.name })} text={t('tunnel.remove_text')} confirm={t('remove')} command={data?.remove} job={() => removeTunnel(opened.node.id)} onClose={close} />}
        </Card>
    );
}

/** The key is typed here once and never shown again. */
function Connect({ onClose }: { onClose: () => void }) {
    const { t, problem, dir } = useWords();
    const [token, setToken] = useState('');
    const [accounts, setAccounts] = useState<Account[]>([]);
    const [account, setAccount] = useState('');
    const [busy, setBusy] = useState(false);
    const [refused, setRefused] = useState<string>();
    const go = async () => {
        if (busy) return;
        setBusy(true);
        setRefused(undefined);
        try {
            const answer = await connectCloudflare(token.trim(), account || undefined);
            if (answer) {
                setAccounts(answer);
                setAccount(answer[0]?.id ?? '');
            } else {
                toast.success(t('tunnel.connected'));
                onClose();
            }
        } catch (error) {
            if (refusalOf(error)) setRefused(problem(error));
            else toast.error(problem(error));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('tunnel.connect')} preventExternalClose={busy || token !== ''}>
            <form
                dir={dir}
                id='webdom-t-form'
                className='webdom-dialog webdom:grid webdom:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    void go();
                }}
            >
                <div className='webdom:grid webdom:gap-1.5 webdom:text-sm'>
                    <p>{t('tunnel.key_how')}</p>
                    <ul className='webdom:grid webdom:gap-1 webdom:text-muted-foreground'>
                        {['Account, Cloudflare Tunnel, Edit', 'Zone, Zone, Read', 'Zone, DNS, Edit'].map((right) => (
                            <li key={right}>
                                <bdi dir='ltr'>{right}</bdi>
                            </li>
                        ))}
                    </ul>
                </div>
                <Field id='webdom-t-key' label={t('tunnel.key')} help={t('tunnel.key_help')} error={refused}>
                    <Input
                        id='webdom-t-key'
                        dir='ltr'
                        type='password'
                        value={token}
                        maxLength={300}
                        autoComplete='off'
                        spellCheck={false}
                        $hasError={!!refused}
                        aria-describedby='webdom-t-key-help'
                        onChange={(event) => {
                            setToken(event.target.value);
                            setAccounts([]);
                            setAccount('');
                            setRefused(undefined);
                        }}
                    />
                </Field>
                {accounts.length > 0 && (
                    <Field id='webdom-t-account' label={t('tunnel.account')}>
                        <Select id='webdom-t-account' value={account} options={accounts.map((one) => ({ value: one.id, label: one.name }))} onChange={(one) => setAccount(String(one))} />
                    </Field>
                )}
            </form>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button type='submit' form='webdom-t-form' isLoading={busy} disabled={!token.trim()}>
                    {t('tunnel.connect_now')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

/** One command to paste on the machine of a node. */
function Machine({ node, onClose }: { node: TunnelNode; onClose: () => void }) {
    const { t, problem, dir } = useWords();
    const [made, setMade] = useState<TunnelCommand>();
    const [failed, setFailed] = useState<string>();
    const [busy, setBusy] = useState(false);
    const go = async () => {
        setBusy(true);
        try {
            setMade(await setUpTunnel(node.id));
        } catch (error) {
            setFailed(problem(error));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Dialog open onClose={onClose} title={t('tunnel.machine_title', { node: node.name })}>
            <div dir={dir} className='webdom-dialog webdom:grid webdom:gap-4'>
                <p className='webdom:text-sm'>{t('tunnel.machine_text')}</p>
                {made && (
                    <>
                        <pre dir='ltr' className='webdom-command'>
                            {made.command}
                        </pre>
                        <Status tone={node.up ? 'good' : 'none'} pulse={!node.up}>
                            {node.up ? t('tunnel.machine_up') : t('tunnel.once', { minutes: made.minutes })}
                        </Status>
                    </>
                )}
                {failed && (
                    <p role='alert' className='webdom:text-sm webdom:text-destructive'>
                        {failed}
                    </p>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary onClick={onClose}>
                    {t('tunnel.close')}
                </Button>
                {made ? (
                    <Button onClick={() => void copy(made.command).then((good) => (good ? toast.success(t('copied')) : toast.error(t('copy_failed'))))}>{t('tunnel.copy')}</Button>
                ) : (
                    <Button isLoading={busy} onClick={() => void go()}>
                        {t('tunnel.make')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

function Take({ title, text, confirm, command, job, mayForce = false, onClose }: { title: string; text: string; confirm: string; command?: string | undefined; job: (force: boolean) => Promise<void>; mayForce?: boolean; onClose: () => void }) {
    const { t, problem, dir } = useWords();
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState<string>();
    const go = async () => {
        setBusy(true);
        try {
            await job(mayForce && failed !== undefined);
            onClose();
        } catch (error) {
            setFailed(problem(error));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Dialog.Confirm open onClose={onClose} title={title} confirm={mayForce && failed ? t('tunnel.force') : confirm} pending={busy} onConfirmed={() => void go()}>
            <div dir={dir} className='webdom-dialog webdom:grid webdom:gap-3'>
                <p>{text}</p>
                {command && <Copyable className='webdom-copy webdom-command' text={command} />}
                {failed && (
                    <p role='alert' className='webdom:text-sm webdom:text-destructive'>
                        {failed} {mayForce && t('tunnel.force_text')}
                    </p>
                )}
            </div>
        </Dialog.Confirm>
    );
}
