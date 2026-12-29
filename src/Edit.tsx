import { Button, Dialog, Input, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { change, type Overview, type OwnDomain, refresh } from './api';
import { PortSelect } from './Create';
import { Field, Ways } from './parts';
import { refusalOf, useWords } from './words';

/** "Name: value", one in a line. */
const write = (headers: Record<string, string>) => Object.entries(headers).map(([name, value]) => `${name}: ${value}`).join('\n');

function read(text: string): Record<string, string> | null {
    const lines = text.split('\n').map((line) => line.trim()).filter(Boolean);
    const pairs = lines.map((line) => [line.slice(0, line.indexOf(':')).trim(), line.slice(line.indexOf(':') + 1).trim()] as const);
    return lines.some((line) => !line.includes(':')) || pairs.some(([name, value]) => !name || !value) ? null : Object.fromEntries(pairs);
}

export default function Edit({ uuid, domain, data, onClose }: { uuid: string; domain: OwnDomain; data: Overview; onClose: () => void }) {
    const { t, problem, dir } = useWords();
    const [allocation, setAllocation] = useState(domain.allocation);
    const [way, setWay] = useState(domain.via);
    const [www, setWww] = useState(domain.www);
    const [asks, setAsks] = useState(domain.password);
    const [user, setUser] = useState(domain.user ?? '');
    const [password, setPassword] = useState('');
    const [headers, setHeaders] = useState(write(domain.headers));
    const [busy, setBusy] = useState(false);
    const [refused, setRefused] = useState<{ reason: string; text: string }>();
    const offers = (what: string, isSet: boolean) => way === 'node' && (data.offers.includes(what) || isSet);
    // Only a name on a domain of the owner can change its way.
    const mayWay = domain.via === 'tunnel' ? data.ways.includes('node') : data.ways.includes('tunnel') && (domain.proof === 'own' || domain.proof === 'subdomain');
    const mayWww = domain.www || (!domain.name.startsWith('www.') && (domain.proof === null || domain.proof === 'points' || domain.proof === 'txt'));

    const save = async () => {
        const lines = read(headers);
        if (!lines) return setRefused({ reason: 'header', text: t('why.header_line') });
        setBusy(true);
        setRefused(undefined);
        try {
            await change(uuid, domain.id, {
                ...(allocation !== null && allocation !== domain.allocation && { allocation }),
                ...(way !== domain.via && { via: way }),
                ...(www !== domain.www && { www }),
                ...(asks && way === 'node' ? { user: user.trim(), ...(password && { password }) } : domain.password && { user: null }),
                ...(way === 'node' && headers !== write(domain.headers) && { headers: lines }),
            });
            toast.success(t('saved'));
            void refresh(uuid);
            onClose();
        } catch (error) {
            const refusal = refusalOf(error);
            if (refusal) setRefused({ reason: refusal.reason, text: problem(error) });
            else toast.error(problem(error));
        } finally {
            setBusy(false);
        }
    };
    const changed = way !== domain.via || allocation !== domain.allocation || www !== domain.www || asks !== domain.password || user !== (domain.user ?? '') || password !== '' || headers !== write(domain.headers);
    const lacks = way === 'node' && asks && (!user.trim() || (!domain.password && password.length < 8) || (password !== '' && password.length < 8));

    return (
        <Dialog open onClose={onClose} title={domain.shown} preventExternalClose={busy || changed}>
            <div dir={dir} className='webdom-dialog webdom:grid webdom:gap-5'>
                <Field id='webdom-e-port' label={t('port')} help={t('port_help')}>
                    <PortSelect id='webdom-e-port' value={allocation} allocations={data.allocations} onChange={setAllocation} />
                </Field>
                {mayWay && <Ways name='webdom-e-way' value={way} onChange={setWay} />}
                {way === 'tunnel' && domain.password && <p className='webdom:text-sm webdom:text-destructive'>{t('way.no_password')}</p>}
                {mayWww && <Switch checked={www} label={t('www')} description={t('www_help', { name: `www.${domain.shown}` })} controlPosition='end' onChange={setWww} />}
                {offers('password', domain.password) && (
                    <div className='webdom:grid webdom:gap-4'>
                        <Switch checked={asks} label={t('password.ask')} description={t('password.help')} controlPosition='end' onChange={setAsks} />
                        {asks && (
                            <div className='webdom-in webdom:grid webdom:gap-4 webdom:sm:grid-cols-2'>
                                <Field id='webdom-e-user' label={t('password.user')}>
                                    <Input id='webdom-e-user' dir='ltr' value={user} maxLength={60} autoComplete='off' autoCapitalize='none' spellCheck={false} onChange={(event) => setUser(event.target.value.replace(/[:{}]/g, ''))} />
                                </Field>
                                <Field id='webdom-e-password' label={t('password.password')} help={domain.password ? t('password.stays') : t('password.least')}>
                                    <Input id='webdom-e-password' dir='ltr' type='password' value={password} maxLength={72} autoComplete='new-password' aria-describedby='webdom-e-password-help' onChange={(event) => setPassword(event.target.value)} />
                                </Field>
                            </div>
                        )}
                    </div>
                )}
                {offers('headers', headers !== '') && (
                    <Field id='webdom-e-headers' label={t('headers')} help={t('headers_help')} error={refused?.reason.startsWith('header') ? refused.text : undefined}>
                        <TextArea id='webdom-e-headers' dir='ltr' rows={3} value={headers} spellCheck={false} placeholder='X-Frame-Options: SAMEORIGIN' aria-describedby='webdom-e-headers-help' onChange={(event) => setHeaders(event.target.value)} />
                    </Field>
                )}
                {refused && !refused.reason.startsWith('header') && (
                    <p role='alert' className='webdom:text-sm webdom:text-destructive'>
                        {refused.text}
                    </p>
                )}
            </div>
            <Dialog.Footer>
                <Button isSecondary disabled={busy} onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button isLoading={busy} disabled={lacks} onClick={() => void save()}>
                    {t('save')}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
