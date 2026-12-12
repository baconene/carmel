import type { HttpMethod, IwsService, TestCaseDraft } from '@/types/iws';

/** A drill-down link found in a response body: { href, method?, ...ids }. */
export interface ResponseLink {
    href: string;
    method: HttpMethod;
    fields: Record<string, string>;
    /** the link's name in the response ("bills", "payments"), when it has one */
    rel: string | null;
}

export type BodySegment = { text: string } | { href: string };

const METHODS: HttpMethod[] = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
const HREF_IN_JSON = /("href":\s*")((?:[^"\\]|\\.)*)(")/g;

/** Every object with a string `href` in a JSON body, keyed by href. */
export function collectLinks(body: string): Map<string, ResponseLink> {
    const links = new Map<string, ResponseLink>();
    let data: unknown;

    try {
        data = JSON.parse(body);
    } catch {
        return links;
    }

    const walk = (node: unknown) => {
        if (Array.isArray(node)) {
            node.forEach(walk);

            return;
        }

        if (!node || typeof node !== 'object') {
            return;
        }

        const obj = node as Record<string, unknown>;

        if (
            typeof obj.href === 'string' &&
            obj.href.trim() &&
            !links.has(obj.href)
        ) {
            const method = String(
                obj.method ?? 'GET',
            ).toUpperCase() as HttpMethod;
            const fields: Record<string, string> = {};

            for (const [k, v] of Object.entries(obj)) {
                if (
                    !['href', 'method', 'rel'].includes(k) &&
                    (typeof v === 'string' || typeof v === 'number')
                ) {
                    fields[k] = String(v);
                }
            }

            links.set(obj.href, {
                href: obj.href,
                method: METHODS.includes(method) ? method : 'GET',
                fields,
                rel:
                    typeof obj.rel === 'string' && obj.rel.trim()
                        ? obj.rel.trim()
                        : null,
            });
        }

        Object.values(obj).forEach(walk);
    };

    walk(data);

    return links;
}

/** Splits pretty-printed JSON so each "href" value can be rendered as a link. */
export function splitHrefs(
    pretty: string,
    links: Map<string, ResponseLink>,
): BodySegment[] {
    if (!links.size) {
        return [{ text: pretty }];
    }

    const out: BodySegment[] = [];
    let last = 0;

    for (const m of pretty.matchAll(HREF_IN_JSON)) {
        let href: string;

        try {
            href = JSON.parse(`"${m[2]}"`) as string;
        } catch {
            continue;
        }

        if (!links.has(href)) {
            continue;
        }

        const start = m.index! + m[1].length;
        out.push({ text: pretty.slice(last, start) }, { href });
        last = start + m[2].length;
    }

    out.push({ text: pretty.slice(last) });

    return out;
}

/**
 * Turns a link into a new, unsaved request on the IWS service whose path the
 * href starts with (longest match). href may be relative or absolute.
 */
export function linkToDraft(
    link: ResponseLink,
    services: IwsService[],
): { serviceId: number; draft: TestCaseDraft } | { error: string } {
    let path = link.href;
    let search = '';

    try {
        const url = new URL(link.href, 'http://relative.invalid');
        path = url.pathname;
        search = url.search;
    } catch {
        // keep the raw href
    }

    const norm = (p: string) => '/' + p.replace(/^\/+|\/+$/g, '');
    const target = norm(decodeURI(path));
    const service = services
        .filter(
            (s) =>
                s.computed_path &&
                (target === norm(s.computed_path) ||
                    target.startsWith(norm(s.computed_path) + '/')),
        )
        .sort((a, b) => b.computed_path.length - a.computed_path.length)[0];

    if (!service) {
        return {
            error: `No IWS service in the tester matches ${target}. Add the service, then follow the link again.`,
        };
    }

    const operationUri =
        target.slice(norm(service.computed_path).length) || '/';
    const operation = operationUri.split('/').filter(Boolean)[0] ?? '';
    const query = Object.fromEntries(new URLSearchParams(search));
    const sendsBody = link.method !== 'GET' && link.method !== 'DELETE';
    const input = Object.fromEntries(
        Object.entries(link.fields).filter(([, v]) => v !== ''),
    );

    return {
        serviceId: service.id,
        draft: {
            id: null,
            iws_service_id: service.id,
            name: `→ ${operation || service.in_svc_name}`,
            operation_name: null,
            http_method: link.method,
            operation_uri: operationUri,
            path_params: {},
            query_params: query,
            headers: {},
            content_type: sendsBody ? 'application/json' : null,
            // POST links carry their ids as the IWS input group, the CCS REST convention
            body: sendsBody ? JSON.stringify({ input }, null, 2) : null,
            assertions: [{ type: 'status', expected: '200' }],
            is_mutating: false,
            description: `Opened from a response link: ${link.method} ${link.href}`,
        },
    };
}
