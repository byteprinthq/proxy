import { http, queryClient } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import type { Domain } from '../api';

export interface Rules {
    open: boolean;
    limit: number;
    eggs: number[];
    nodes: number[];
    addresses: Record<string, string>;
    blocked: string[];
    own: { name: string; open: boolean }[];
    txt: boolean;
    weekly: number;
    person_hour: number;
    person_day: number;
    node_hour: number;
    node_day: number;
    resolver: string;
}

export interface Setup {
    rules: Rules;
    eggs: { id: number; name: string }[];
    nodes: { id: number; name: string }[];
    kept: string[];
    /** The domains of the extension Subdomains; null without it. */
    subdomains: string[] | null;
}

export interface NodeState {
    id: number;
    name: string;
    on: boolean;
    why: string | null;
    missing: boolean;
    addresses: string[];
    internal: boolean;
    names: number;
}

export type AnyDomain = Domain & { server: string; server_id: number | null; node: string | null; maker: string | null; maker_id: number | null };

const base = '/api/admin/extensions/proxy';
const slow = { timeout: 90_000 };

export const useSetup = () => useQuery({ queryKey: ['proxy-admin', 'setup'], queryFn: async () => (await http.get<Setup>(base)).data });
export const useNodes = () => useQuery({ queryKey: ['proxy-admin', 'nodes'], queryFn: async () => (await http.get<{ nodes: NodeState[] }>(`${base}/nodes`, slow)).data.nodes });
export const useDomains = (search: string, troubled: boolean, page: number) =>
    useQuery({
        queryKey: ['proxy-admin', 'domains', search, troubled, page],
        queryFn: async ({ signal }) => (await http.get<{ total: number; page: number; pages: number; domains: AnyDomain[] }>(`${base}/domains`, { params: { search: search || undefined, troubled: troubled ? 1 : undefined, page }, signal })).data,
        refetchInterval: ({ state }) => (state.data?.domains.some((one) => one.looking) ? 1500 : false),
        placeholderData: keepPreviousData,
    });

export const refresh = () => queryClient.invalidateQueries({ queryKey: ['proxy-admin'] });
export const save = async (rules: Rules) => {
    const { data } = await http.put<Setup>(`${base}/rules`, rules);
    queryClient.setQueryData(['proxy-admin', 'setup'], data);
    return data;
};
export const again = async (id: number) => void (await http.post(`${base}/domains/${id}/again`, {}, slow));
export const removeAny = async (id: number, force: boolean) => void (await http.delete(`${base}/domains/${id}`, { ...slow, params: { force: force ? 1 : 0 } }));
