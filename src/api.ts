import { http, queryClient } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Way = 'node' | 'tunnel';
export type Verdict = 'right' | 'missing' | 'wrong' | 'extra' | 'cdn' | 'spreading' | 'unknown' | 'no_place';

export interface Host {
    name: string;
    /** The part in front of the bought domain, @ for the domain itself. */
    short: string;
    shown: string;
    verdict: Verdict;
    /** What stands there instead. */
    found: string[];
    on: boolean;
    ready: boolean;
    until: string | null;
    taken: boolean;
}

export interface Domain {
    id: number;
    name: string;
    shown: string;
    www: boolean;
    state: 'waiting' | 'starting' | 'on' | 'paused' | 'suspended' | 'problem' | 'going';
    problem: string | null;
    said: string | null;
    /** node: visitors come to the machine itself. tunnel: through Cloudflare. */
    via: Way;
    proof: 'points' | 'txt' | 'own' | 'subdomain' | 'holder' | null;
    /** Why a TXT record is needed although the domain leads here or soon will. */
    needs: 'already' | 'before' | 'unsure' | 'several' | 'always' | 'below' | null;
    /** The domain of somebody else it lies below. */
    under: string | null;
    /** A job looks at it right now. */
    looking: boolean;
    record: { name: string; short: string; text: string; verdict: 'right' | 'missing' | 'unknown' };
    /** The addresses of the node. */
    wanted: string[];
    hosts: Host[];
    user: string | null;
    password: boolean;
    headers: Record<string, string>;
    /** It leads elsewhere now. At this time it is switched off. */
    astray: string | null;
    looked: string | null;
    due: string | null;
    made: string;
    address: string | null;
}

export interface Below {
    id: number;
    shown: string;
    server: string;
    allowed: boolean;
}

/** below: names somebody else asks for, or has with the word of this server. */
export type OwnDomain = Domain & { allocation: number | null; below: Below[] };

export interface Allocation {
    id: number;
    address: string;
    main: boolean;
}

export interface Overview {
    domains: OwnDomain[];
    why: string | null;
    open: boolean;
    limit: number | null;
    left: number | null;
    own: string[];
    /** How visitors can come to this server, and the domains people may take a name on through Cloudflare. */
    ways: Way[];
    tunnel: string[];
    offers: string[];
    internal: boolean;
    allocations: Allocation[];
    can: { update: boolean };
}

export interface Change {
    via?: Way;
    allocation?: number;
    www?: boolean;
    paused?: boolean;
    user?: string | null;
    password?: string;
    headers?: Record<string, string>;
}

const base = (uuid: string) => `/api/client/servers/${uuid}/extensions/proxy`;
const key = (uuid: string) => ['proxy', uuid];
// The panel may ask the node before it answers.
const slow = { timeout: 30_000 };

export const useOverview = (uuid: string) =>
    useQuery({
        queryKey: key(uuid),
        queryFn: async () => (await http.get<Overview>(base(uuid))).data,
        // The work is done by a job. While it is at it we ask often, while something is still to come now and then.
        refetchInterval: ({ state }) => {
            const all = state.data?.domains ?? [];
            if (all.some((one) => one.looking)) return 1500;
            return all.some((one) => ['waiting', 'starting', 'going'].includes(one.state)) ? 10_000 : false;
        },
    });

export const useAnswers = (uuid: string, domain: Domain) =>
    useQuery({
        queryKey: [...key(uuid), 'answers', domain.id, domain.address],
        queryFn: async () => (await http.get<{ answers: 'yes' | 'nothing' | 'unknown' }>(`${base(uuid)}/${domain.id}/answers`)).data.answers,
        enabled: domain.state === 'on',
        refetchInterval: ({ state }) => (state.data === 'nothing' ? 20_000 : false),
        retry: false,
    });

/** One domain has changed: shown at once, without asking for the whole page. */
const put = (uuid: string, domain: OwnDomain) => queryClient.setQueryData<Overview>(key(uuid), (all) => all && { ...all, domains: all.domains.map((one) => (one.id === domain.id ? domain : one)) });

export const refresh = (uuid: string) => queryClient.invalidateQueries({ queryKey: key(uuid) });
export const create = async (uuid: string, body: { name: string; www: boolean; allocation: number; via: Way }) => (await http.post<OwnDomain>(base(uuid), body, slow)).data;
export const remove = async (uuid: string, id: number) => {
    // Shown as going away until the answer is there; the list is asked for afterwards in every case.
    const one = queryClient.getQueryData<Overview>(key(uuid))?.domains.find((domain) => domain.id === id);
    if (one) put(uuid, { ...one, state: 'going', problem: null, looking: true });
    await http.delete(`${base(uuid)}/${id}`, slow);
};
export const change = async (uuid: string, id: number, body: Change) => {
    const { data } = await http.patch<OwnDomain>(`${base(uuid)}/${id}`, body, slow);
    put(uuid, data);
    return data;
};
export const allow = async (uuid: string, id: number, other: number, yes: boolean) => put(uuid, (await http.put<OwnDomain>(`${base(uuid)}/${id}/below/${other}`, { allow: yes }, slow)).data);
export const check = async (uuid: string, id: number, again = false) => {
    const { data } = await http.post<OwnDomain>(`${base(uuid)}/${id}/check`, { again }, slow);
    put(uuid, data);
    return data;
};
