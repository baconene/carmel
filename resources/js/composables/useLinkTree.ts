import { inject, provide, reactive } from 'vue';
import type { InjectionKey } from 'vue';
import { ApiError, useIwsApi } from '@/composables/useIwsApi';
import { collectLinks } from '@/lib/iwsLinks';
import type { ResponseLink } from '@/lib/iwsLinks';
import type { IwsRun } from '@/types/iws';

/**
 * The tree of links called from one run on the Visualize page: the run is the
 * root, each link in a response is a child, and a called link's own links are
 * its children. Shared by the Links list and the map, so both stay in step.
 */
export type LinkNode = {
    id: string;
    parentId: string | null;
    depth: number;
    /** null for the root run */
    link: ResponseLink | null;
    run: IwsRun | null;
    loading: boolean;
    error: string;
    /** expanded in the Links list */
    open: boolean;
    children: string[];
};

// same prefixes as the server (OpenApiImporter::MUTATING_PREFIXES)
const WRITES =
    /^(update|create|add|delete|remove|link|set|cancel|stop|start|insert|save)/i;

export function linkOperation(link: ResponseLink): string {
    return (
        link.href.split('?')[0].split('/').filter(Boolean).pop() ?? link.href
    );
}

export function isCallable(link: ResponseLink): boolean {
    return (
        (link.method === 'GET' || link.method === 'POST') &&
        !WRITES.test(linkOperation(link))
    );
}

/** "billDetails" plus up to two ids, so repeated rels can be told apart. */
export function linkLabel(link: ResponseLink): { name: string; ids: string } {
    const ids = Object.entries(link.fields)
        .filter(([, v]) => v !== '')
        .slice(0, 2)
        .map(([k, v]) => `${k} ${v}`)
        .join(' · ');

    return { name: link.rel ?? linkOperation(link), ids };
}

export function createLinkTree(root: IwsRun) {
    const api = useIwsApi();
    const nodes = reactive<Record<string, LinkNode>>({});
    let seq = 0;

    function addChildren(parentId: string, body: string | null) {
        const parent = nodes[parentId];

        for (const link of collectLinks(body ?? '').values()) {
            const id = `n${++seq}`;
            nodes[id] = {
                id,
                parentId,
                depth: parent.depth + 1,
                link,
                run: null,
                loading: false,
                error: '',
                open: true,
                children: [],
            };
            parent.children.push(id);
        }
    }

    function removeDescendants(id: string) {
        for (const child of nodes[id].children) {
            removeDescendants(child);
            delete nodes[child];
        }

        nodes[id].children = [];
    }

    async function call(id: string) {
        const node = nodes[id];
        const parentRun = node.parentId ? nodes[node.parentId]?.run : null;

        if (!node.link || !parentRun || !isCallable(node.link)) {
            return;
        }

        node.loading = true;
        node.error = '';
        node.open = true;

        try {
            const run = await api.followLink(
                parentRun.id,
                node.link.href,
                node.link.method === 'POST' ? 'POST' : 'GET',
                node.link.fields,
            );
            node.run = run;
            // a fresh call replaces whatever was found under the old result
            removeDescendants(id);
            addChildren(id, run.response_body);
        } catch (e) {
            node.error = e instanceof ApiError ? e.message : 'The call failed.';
        } finally {
            node.loading = false;
        }
    }

    /** Call every callable child of a node, one at a time. */
    async function callChildren(id: string) {
        for (const child of [...(nodes[id]?.children ?? [])]) {
            const n = nodes[child];

            if (n?.link && isCallable(n.link) && !n.loading) {
                await call(child);
            }
        }
    }

    nodes.root = {
        id: 'root',
        parentId: null,
        depth: 0,
        link: null,
        run: root,
        loading: false,
        error: '',
        open: true,
        children: [],
    };
    addChildren('root', root.response_body);

    return { nodes, call, callChildren };
}

export type LinkTree = ReturnType<typeof createLinkTree>;

const KEY: InjectionKey<LinkTree> = Symbol('link-tree');

export function provideLinkTree(tree: LinkTree) {
    provide(KEY, tree);
}

export function useLinkTree(): LinkTree {
    const tree = inject(KEY);

    if (!tree) {
        throw new Error('useLinkTree() needs provideLinkTree() above it');
    }

    return tree;
}
