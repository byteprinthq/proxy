import { Button, Input, Select, Switch, toast } from '@pterodactyl/sdk';
import { type FormEvent, useState } from 'react';
import { type Allocation, create, type Overview, refresh, type Way } from './api';
import { Field, Ways } from './parts';
import { refusalOf, useWords } from './words';

/** A domain that was bought as it is, such as example.com or example.co.uk. Only a guess, to offer www at the right time. */
const isWhole = (name: string) => /^[^.\s]+\.[^.\s]{2,}$/.test(name) || /^[^.\s]+\.[a-z]{2,3}\.[a-z]{2}$/.test(name);
const bare = (typed: string) => typed.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/$/, '');

/** Type the domain, choose the port. Everything else comes after. */
export default function Create({ uuid, data }: { uuid: string; data: Overview }) {
    const { t, problem } = useWords();
    const [typed, setTyped] = useState('');
    // The first port is almost always the game, and that is no web page.
    const [allocation, setAllocation] = useState<number>();
    const [www, setWww] = useState(true);
    const [chosenWay, setWay] = useState<Way>();
    const way = chosenWay && data.ways.includes(chosenWay) ? chosenWay : (data.ways[0] ?? 'node');
    const own = way === 'tunnel' ? data.tunnel : data.own;
    const [refused, setRefused] = useState<string>();
    const [busy, setBusy] = useState(false);
    const name = bare(typed);
    const chosen = data.allocations.find((one) => one.id === allocation) ?? data.allocations.find((one) => !one.main) ?? data.allocations[0];
    const offersWww = way === 'node' && isWhole(name) && !data.own.includes(name);

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (busy || !name || !chosen) return;
        setBusy(true);
        setRefused(undefined);
        try {
            const made = await create(uuid, { name, www: offersWww && www, allocation: chosen.id, via: way });
            setTyped('');
            toast.success(made.proof === null ? t('added') : t('added_on', { name: made.shown }));
        } catch (error) {
            if (refusalOf(error)) setRefused(problem(error));
            else toast.error(problem(error));
        } finally {
            setBusy(false);
            void refresh(uuid);
        }
    };

    if (!chosen) return <p>{t('no_port')}</p>;
    return (
        <form className='webdom-create webdom:grid webdom:gap-5' onSubmit={(event) => void submit(event)}>
            {data.ways.length > 1 && (
                <Ways
                    name='webdom-way'
                    value={way}
                    onChange={(one) => {
                        setWay(one);
                        setRefused(undefined);
                    }}
                />
            )}
            <div className='webdom:grid webdom:gap-5 webdom:md:grid-cols-2'>
                <Field id='webdom-name' label={t('domain')} help={way === 'tunnel' ? (own.length ? t('domain_tunnel', { domains: own.join(', ') }) : t('domain_tunnel_none')) : own.length ? t('domain_own', { domains: own.join(', ') }) : t('domain_help')} error={refused}>
                    <Input
                        id='webdom-name'
                        dir='ltr'
                        value={typed}
                        maxLength={255}
                        autoComplete='off'
                        autoCapitalize='none'
                        spellCheck={false}
                        placeholder={own[0] ? `map.${own[0]}` : 'map.example.com'}
                        $hasError={!!refused}
                        aria-invalid={!!refused}
                        aria-describedby='webdom-name-help'
                        onChange={(event) => {
                            setTyped(event.target.value);
                            setRefused(undefined);
                        }}
                    />
                </Field>
                <Field id='webdom-port' label={t('port')} help={chosen.main ? t('port_main') : t('port_help')}>
                    <PortSelect id='webdom-port' value={chosen.id} allocations={data.allocations} onChange={setAllocation} />
                </Field>
            </div>
            {offersWww && (
                <div className='webdom-in'>
                    <Switch checked={www} label={t('www')} description={t('www_help', { name: `www.${name}` })} controlPosition='end' onChange={setWww} />
                </div>
            )}
            <div>
                <Button type='submit' className='webdom:min-h-10' isLoading={busy} disabled={!name}>
                    {t('add')}
                </Button>
            </div>
        </form>
    );
}

export function PortSelect({ id, value, allocations, onChange }: { id: string; value: number | null; allocations: Allocation[]; onChange: (value: number) => void }) {
    const { t } = useWords();
    const label = (one?: Allocation) => (!one ? t('choose_port') : one.main ? t('main', { address: one.address }) : one.address);
    return (
        <Select
            id={id}
            value={value ?? 0}
            // The panel empties the field while it is open. The port that is set stays to be seen.
            placeholder={label(allocations.find((one) => one.id === value))}
            aria-describedby={`${id}-help`}
            options={[...(allocations.some((one) => one.id === value) ? [] : [{ value: 0, label: t('choose_port') }]), ...allocations.map((one) => ({ value: one.id, label: label(one) }))]}
            onChange={(one) => Number(one) && onChange(Number(one))}
        />
    );
}
