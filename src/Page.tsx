import { Card, Empty, EmptyDescription, EmptyHeader, EmptyTitle, PageHeading, ServerContentBlock, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useEffect, useRef } from 'react';
import { useOverview } from './api';
import Create from './Create';
import Domains from './Domains';
import { Problem } from './parts';
import { useWords } from './words';

export default function Page() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, problem, ready, dir } = useWords();
    const { data, error, isFetching, refetch } = useOverview(uuid);
    const mayAdd = data?.can.update && data.open && !data.why;

    // The buttons of a removed domain are gone, and the focus with them: who uses the keyboard goes on here, not at the top.
    const page = useRef<HTMLDivElement>(null);
    const removed = useRef(false);
    useEffect(() => {
        if (!removed.current) return;
        const timer = setTimeout(() => (document.activeElement ?? document.body) === document.body && page.current?.focus({ preventScroll: true }), 300);
        return () => clearTimeout(timer);
    }, [data]);

    // Nothing with words before the words are there.
    if (!ready)
        return (
            <ServerContentBlock title=''>
                <Spinner centered />
            </ServerContentBlock>
        );
    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir}>
                <PageHeading title={t('title')} description={t('about')} />
                {!data && !error ? (
                    <Spinner centered />
                ) : !data ? (
                    <Card>
                        <Problem text={problem(error)} busy={isFetching} onAgain={() => void refetch()} />
                    </Card>
                ) : (
                    <div ref={page} tabIndex={-1} role='region' aria-label={t('yours')} className='webdom-page webdom:grid webdom:gap-6'>
                        {data.why && data.domains.length > 0 && (
                            <Card>
                                <Problem text={data.why} busy={isFetching} onAgain={() => void refetch()} />
                            </Card>
                        )}
                        {data.domains.length > 0 && (
                            <Card title={t('yours')}>
                                <Domains uuid={uuid} data={data} onRemoved={() => (removed.current = true)} />
                                {mayAdd && data.left === 0 && <p className='webdom-full webdom:mt-4 webdom:text-sm webdom:text-muted-foreground'>{t('all_used')}</p>}
                            </Card>
                        )}
                        {mayAdd && data.left !== 0 ? (
                            <Card title={data.domains.length ? t('another') : t('first')}>
                                <Create uuid={uuid} data={data} />
                            </Card>
                        ) : (
                            data.domains.length === 0 && (
                                <Card>
                                    <Empty size='compact' className='webdom-none'>
                                        <EmptyHeader>
                                            <EmptyTitle>{t('none')}</EmptyTitle>
                                            <EmptyDescription>{data.why ?? (data.open ? t('none_text') : t('why.closed'))}</EmptyDescription>
                                        </EmptyHeader>
                                    </Empty>
                                </Card>
                            )
                        )}
                    </div>
                )}
            </div>
        </ServerContentBlock>
    );
}
