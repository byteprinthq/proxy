import { Button, toast } from '@pterodactyl/sdk';
import { Check, Copy } from 'lucide-react';
import { Fragment, type ReactNode, useEffect, useState } from 'react';
import type { Way } from './api';
import { useWords } from './words';

export type Tone = 'good' | 'wait' | 'bad' | 'none';
const tones: Record<Tone, string> = { good: 'webdom:bg-success', wait: 'webdom:bg-warning', bad: 'webdom:bg-destructive', none: 'webdom:bg-muted-foreground' };

/** A name that breaks at its dots, not in the middle of a word. */
export function Name({ children }: { children: string }) {
    return children.split('.').map((part, at) => (
        <Fragment key={at}>
            {at > 0 && (
                <>
                    .<wbr />
                </>
            )}
            {part}
        </Fragment>
    ));
}

/** A small dot and what it means. */
export function Status({ tone, pulse = false, children }: { tone: Tone; pulse?: boolean; children: ReactNode }) {
    return (
        <span className='webdom-status webdom:flex webdom:min-w-0 webdom:items-baseline webdom:gap-2 webdom:text-sm webdom:text-muted-foreground'>
            <span aria-hidden className={`webdom-dot webdom:size-2 webdom:shrink-0 webdom:rounded-full ${tones[tone]} ${pulse ? 'webdom-pulse' : ''}`} />
            <span className='webdom:min-w-0'>{children}</span>
        </span>
    );
}

/** Browsers only offer the clipboard on https. Panels at home often have none, so the old way is tried as well. */
export async function copy(text: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        const field = document.createElement('textarea');
        field.value = text;
        field.style.position = 'fixed';
        field.style.opacity = '0';
        const before = document.activeElement;
        document.body.append(field);
        field.select();
        const good = document.execCommand('copy');
        field.remove();
        if (before instanceof HTMLElement) before.focus();
        return good;
    }
}

/** Something to paste elsewhere: pressing it copies it. */
export function Copyable({ text, shown = text, className = 'webdom-copy' }: { text: string; shown?: string; className?: string }) {
    const { t } = useWords();
    const [done, setDone] = useState(false);
    useEffect(() => {
        if (!done) return;
        const timer = setTimeout(() => setDone(false), 1600);
        return () => clearTimeout(timer);
    }, [done]);
    return (
        <button type='button' className={className} aria-label={t('copy', { name: shown })} onClick={() => void copy(text).then((good) => (good ? setDone(true) : toast.error(t('copy_failed'))))}>
            <bdi dir='ltr' className='webdom:min-w-0 webdom:wrap-anywhere'>
                <Name>{shown}</Name>
            </bdi>
            <span aria-hidden key={String(done)} className='webdom-copy-sign'>
                {done ? <Check size={16} /> : <Copy size={16} />}
            </span>
            <span role='status' className='webdom:sr-only'>
                {done ? t('copied') : ''}
            </span>
        </button>
    );
}

export function Problem({ text, busy, onAgain }: { text: string; busy: boolean; onAgain: () => void }) {
    const { t } = useWords();
    return (
        <div role='alert' className='webdom-problem webdom:flex webdom:flex-wrap webdom:items-center webdom:justify-between webdom:gap-4'>
            <p className='webdom:min-w-0'>{text}</p>
            <Button isSecondary isLoading={busy} onClick={onAgain}>
                {t('again')}
            </Button>
        </div>
    );
}

/** Straight to the machine, or through Cloudflare. */
export function Ways({ name, value, onChange }: { name: string; value: Way; onChange: (way: Way) => void }) {
    const { t } = useWords();
    return (
        <fieldset className='webdom-ways'>
            <legend className='webdom:mb-1.5 webdom:text-sm webdom:font-medium'>{t('way.title')}</legend>
            {(['node', 'tunnel'] as const).map((way) => (
                <label key={way} className='webdom-way'>
                    <input type='radio' className='webdom:sr-only' name={name} checked={value === way} onChange={() => onChange(way)} />
                    <span className='webdom:text-sm webdom:font-medium'>{t(`way.${way}`)}</span>
                    <span className='webdom:text-sm webdom:text-muted-foreground'>{t(`way.${way}_help`)}</span>
                </label>
            ))}
        </fieldset>
    );
}

export function Field({ id, label, help, error, children }: { id: string; label: string; help?: ReactNode; error?: string | undefined; children: ReactNode }) {
    return (
        <div className='webdom-field webdom:grid webdom:min-w-0 webdom:content-start webdom:gap-1.5'>
            <label htmlFor={id} className='webdom:text-sm webdom:font-medium'>
                {label}
            </label>
            {children}
            {(error ?? help) && (
                <p id={`${id}-help`} className={`webdom:text-sm ${error ? 'webdom:text-destructive' : 'webdom:text-muted-foreground'}`}>
                    {error ?? help}
                </p>
            )}
        </div>
    );
}
