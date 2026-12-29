import { Button, Card, httpErrorToHuman, Input, NumberInput, Select, Switch, TextArea, toast, useNavigationBlocker } from '@pterodactyl/sdk';
import { type ReactNode, useState } from 'react';
import { Field } from '../parts';
import { useWords } from '../words';
import { refresh, type Rules, save, type Setup } from './api';

const lines = (text: string) => [...new Set(text.split('\n').map((line) => line.trim().toLowerCase().replace(/^\*\./, '')).filter(Boolean))];

export default function Settings({ setup }: { setup: Setup }) {
    const { t } = useWords();
    const [rules, setRules] = useState<Rules>(setup.rules);
    const [blocked, setBlocked] = useState(setup.rules.blocked.join('\n'));
    const [open, setOpen] = useState(setup.rules.own.filter((one) => one.open).map((one) => one.name).join('\n'));
    const [closed, setClosed] = useState(setup.rules.own.filter((one) => !one.open).map((one) => one.name).join('\n'));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = (more: Partial<Rules>) => setRules((before) => ({ ...before, ...more }));
    const openNames = lines(open);
    const now: Rules = {
        ...rules,
        blocked: lines(blocked),
        own: [...openNames.map((name) => ({ name, open: true })), ...lines(closed).filter((name) => !openNames.includes(name)).map((name) => ({ name, open: false }))],
        addresses: Object.fromEntries(Object.entries(rules.addresses).filter(([, address]) => address.trim())),
        resolver: rules.resolver.trim(),
    };
    const isChanged = JSON.stringify(now) !== JSON.stringify(setup.rules);
    useNavigationBlocker(isChanged && !busy);

    const go = async () => {
        setBusy(true);
        setErrors({});
        try {
            await save(now);
            toast.success(t('saved'));
            void refresh();
        } catch (error) {
            const found = (error as { response?: { data?: { errors?: { detail?: string; meta?: { source_field?: string } }[] } } }).response?.data?.errors ?? [];
            const named: Record<string, string> = {};
            for (const one of found) {
                const [field = '', at] = String(one.meta?.source_field ?? '').split('.');
                if (!field) continue;
                const own = field === 'own' && at !== undefined && now.own[Number(at)]?.open === false ? 'closed' : field;
                named[field === 'addresses' ? `${field}.${at}` : own] = one.detail ?? '';
            }
            setErrors(named);
            toast.error(Object.keys(named).length ? t('admin.look') : httpErrorToHuman(error));
        } finally {
            setBusy(false);
        }
    };
    const number = (key: 'limit' | 'weekly' | 'person_hour' | 'person_day' | 'node_hour' | 'node_day', min: number, max: number, help = `${key}_help`): ReactNode => (
        <Field id={`webdom-s-${key}`} label={t(`admin.${key}`)} help={t(`admin.${help}`)} error={errors[key]}>
            <NumberInput id={`webdom-s-${key}`} value={rules[key]} min={min} max={max} $hasError={!!errors[key]} aria-describedby={`webdom-s-${key}-help`} onValueChange={(value) => set({ [key]: value ?? min })} />
        </Field>
    );
    const list = (key: string, label: string, help: string, value: string, onChange: (text: string) => void): ReactNode => (
        <Field id={`webdom-s-${key}`} label={label} help={help} error={errors[key]}>
            <TextArea id={`webdom-s-${key}`} dir='ltr' rows={4} value={value} spellCheck={false} aria-describedby={`webdom-s-${key}-help`} onChange={(event) => onChange(event.target.value)} />
        </Field>
    );

    return (
        <div className='webdom-settings webdom:grid webdom:gap-6'>
            <Card title={t('admin.who')}>
                <div className='webdom:grid webdom:gap-5 webdom:md:grid-cols-2'>
                    <div className='webdom:md:col-span-2'>
                        <Switch checked={rules.open} label={t('admin.open')} description={t('admin.open_help')} controlPosition='end' onChange={(open) => set({ open })} />
                    </div>
                    <Field id='webdom-s-eggs' label={t('admin.eggs')} help={t('admin.eggs_help')}>
                        <Select id='webdom-s-eggs' multiple value={rules.eggs} placeholder={t('admin.all_eggs')} options={setup.eggs.map((egg) => ({ value: egg.id, label: egg.name }))} aria-describedby='webdom-s-eggs-help' onChange={(eggs) => set({ eggs: eggs.map(Number) })} />
                    </Field>
                    <Field id='webdom-s-nodes' label={t('admin.nodes')} help={t('admin.nodes_help')}>
                        <Select id='webdom-s-nodes' multiple value={rules.nodes} placeholder={t('admin.all_nodes')} options={setup.nodes.map((node) => ({ value: node.id, label: node.name }))} aria-describedby='webdom-s-nodes-help' onChange={(nodes) => set({ nodes: nodes.map(Number) })} />
                    </Field>
                    {number('limit', 0, 1000)}
                    {number('weekly', 1, 50)}
                    {number('person_hour', 1, 100, 'person_help')}
                    {number('person_day', 1, 2400, 'person_help')}
                    {number('node_hour', 1, 100, 'node_help')}
                    {number('node_day', 1, 2400, 'node_help')}
                </div>
            </Card>
            <Card title={t('admin.which')}>
                <div className='webdom:grid webdom:gap-5 webdom:md:grid-cols-2'>
                    <div className='webdom:md:col-span-2'>
                        <Switch checked={rules.txt} label={t('admin.txt')} description={t('admin.txt_help')} controlPosition='end' onChange={(txt) => set({ txt })} />
                    </div>
                    {list('own', t('admin.own'), t('admin.own_help'), open, setOpen)}
                    {list('closed', t('admin.closed'), t('admin.closed_help'), closed, setClosed)}
                    {list('blocked', t('admin.blocked'), t('admin.blocked_help'), blocked, setBlocked)}
                    <div className='webdom:grid webdom:content-start webdom:gap-3 webdom:text-sm webdom:text-muted-foreground'>
                        {setup.kept.length > 0 && (
                            <p>
                                {t('admin.kept')} <bdi className='webdom:break-all'>{setup.kept.join(', ')}</bdi>
                            </p>
                        )}
                        {setup.subdomains && <p>{t('admin.subdomains')}</p>}
                    </div>
                </div>
            </Card>
            <Card title={t('admin.dns')}>
                <div className='webdom:grid webdom:gap-5 webdom:md:grid-cols-2'>
                    {setup.nodes
                        .filter((node) => rules.nodes.length === 0 || rules.nodes.includes(node.id))
                        .map((node) => (
                            <Field key={node.id} id={`webdom-s-address-${node.id}`} label={t('admin.address', { node: node.name })} help={t('admin.address_help')} error={errors[`addresses.${node.id}`]}>
                                <Input
                                    id={`webdom-s-address-${node.id}`}
                                    dir='ltr'
                                    value={rules.addresses[node.id] ?? ''}
                                    placeholder='203.0.113.10'
                                    $hasError={!!errors[`addresses.${node.id}`]}
                                    aria-describedby={`webdom-s-address-${node.id}-help`}
                                    onChange={(event) => set({ addresses: { ...rules.addresses, [node.id]: event.target.value } })}
                                />
                            </Field>
                        ))}
                    <Field id='webdom-s-resolver' label={t('admin.resolver')} help={t('admin.resolver_help')} error={errors.resolver}>
                        <Input id='webdom-s-resolver' dir='ltr' value={rules.resolver} placeholder='1.1.1.1' $hasError={!!errors.resolver} aria-describedby='webdom-s-resolver-help' onChange={(event) => set({ resolver: event.target.value })} />
                    </Field>
                    <Field id='webdom-s-inside' label={t('admin.inside')} help={t('admin.inside_help')} error={errors.inside}>
                        <Input id='webdom-s-inside' dir='ltr' value={rules.inside} placeholder='172.18.0.1' $hasError={!!errors.inside} aria-describedby='webdom-s-inside-help' onChange={(event) => set({ inside: event.target.value })} />
                    </Field>
                    <p className='webdom:text-sm webdom:text-muted-foreground webdom:md:col-span-2'>{t('admin.email')}</p>
                </div>
            </Card>
            <div className='webdom-save' data-changed={isChanged || undefined}>
                {isChanged && (
                    <Button
                        isSecondary
                        disabled={busy}
                        onClick={() => {
                            setRules(setup.rules);
                            setBlocked(setup.rules.blocked.join('\n'));
                            setOpen(setup.rules.own.filter((one) => one.open).map((one) => one.name).join('\n'));
                            setClosed(setup.rules.own.filter((one) => !one.open).map((one) => one.name).join('\n'));
                        }}
                    >
                        {t('admin.discard')}
                    </Button>
                )}
                <Button isLoading={busy} disabled={!isChanged} onClick={() => void go()}>
                    {t('save')}
                </Button>
            </div>
        </div>
    );
}
